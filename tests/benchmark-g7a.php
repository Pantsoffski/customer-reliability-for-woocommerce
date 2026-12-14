<?php
/** Local-only operational writes, queue throughput and concurrent reads on the G1 fixture. */
use CustomerReliabilityForWooCommerce\{History,Index,OrderList,OrderSource,Plugin,Worker};
use CustomerReliabilityForWooCommerce\Identity\Normalizer;

require __DIR__ . '/bootstrap.php';
global $wpdb;
crw_assert( 'bench_' === $wpdb->prefix && 8093 === wp_parse_url( home_url(), PHP_URL_PORT ), 'dedicated benchmark site' );
$mode = $args[0];
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known storage' );
crw_storage( $mode );
$run = $args[1] ?? 'bulk';
$start = 10003000;
$path = '/tmp/g7a-stream-' . $mode;
function g7_out( array $data ): void {
	echo wp_json_encode( [ 'version' => Plugin::VERSION ] + $data ) . "\n";
}
function g7_queue(): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM bench_custrefo_orders WHERE phase=1' );
}
function g7_work(): array {
	global $wpdb;
	$cpu = static function () {
		$r = getrusage();
		return $r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec'] + ( $r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec'] ) / 1e6;
	};
	$cpu_time = 0;
	$sql = 0;
	$seconds = 0;
	$batches = [];
	$durations = [];
	$waiting = g7_queue();
	memory_reset_peak_usage();
	while ( $waiting ) {
		wp_cache_flush_runtime();
		$q = $wpdb->num_queries;
		$c = $cpu();
		$timer = hrtime( true );
		crw_assert( Worker::tick( 400, true ), 'scheduled worker' );
		$elapsed = ( hrtime( true ) - $timer ) / 1e9;
		$cpu_time += $cpu() - $c;
		$sql += $wpdb->num_queries - $q;
		$seconds += $elapsed;
		$durations[] = round( $elapsed, 4 );
		$next = g7_queue();
		$batches[] = $waiting - $next;
		crw_assert( count( $batches ) < 200 && $next <= $waiting, 'bounded drain' );
		$waiting = $next;
	}
	return [ 'seconds' => round( $seconds, 4 ), 'cpu_s' => round( $cpu_time, 4 ), 'worker_sql' => $sql, 'passes' => count( $batches ), 'batch' => $batches, 'durations' => $durations,
		'rate' => round( array_sum( $batches ) / max( 0.00001, $seconds ), 1 ), 'peak_mib' => round( memory_get_peak_usage() / 1048576, 2 ) ];
}
function g7_badges( array $ids ): array {
	$badge = new ReflectionMethod( OrderList::class, 'badge' );
	return array_map( fn( $row ) => $badge->invoke( null, $row, false ), History::summaries( array_map( 'wc_get_order', $ids ), null ) );
}
function g7_verify( array $ids ): void {
	global $wpdb;
	$generation = Worker::status()['generation'];
	foreach ( array_chunk( $ids, 16 ) as $chunk ) {
		$orders = OrderSource::load( $chunk );
		$rows = $wpdb->get_results( 'SELECT o.order_id,o.phase,o.generation,o.created_gmt,t.kind,LOWER(HEX(t.digest)) AS digest,t.created_gmt AS stamp FROM bench_custrefo_orders o LEFT JOIN bench_custrefo_tokens t USING(order_id) WHERE o.order_id IN (' . implode( ',', array_map( 'intval', $chunk ) ) . ')' );
		$actual = [];
		foreach ( $rows as $row ) {
			crw_assert( 0 === (int) $row->phase && $generation === (int) $row->generation && $row->stamp === $row->created_gmt && $row->stamp === OrderSource::created( $orders[ $row->order_id ] ), 'fresh timestamp and generation' );
			$actual[ $row->order_id ][ $row->kind ][] = $row->digest;
		}
		foreach ( $chunk as $id ) {
			crw_assert( isset( $orders[ $id ], $actual[ $id ] ) && Normalizer::tokens( Normalizer::profile( $orders[ $id ] ), Worker::key() ) == $actual[ $id ], 'all current signals' );
		}
		wp_cache_flush_runtime();
	}
}
function g7_probe(): array {
	// First ID in each family is newest except at the wrap of the 320-day fixture.
	$ids = range( 10006000, 10006057, 3 );
	$badges = g7_badges( $ids );
	return array_map( fn( $badge ) => [ $badge['tone'], $badge['label'], $badge['counts'] ?? null ], $badges );
}

if ( 'writer' === $run ) {
	$created = [];
	if ( getenv( 'CUSTREFO_TRACE_TIMES' ) ) {
		add_action( 'woocommerce_new_order', static function () use ( &$marked ) {
			$marked = microtime( true );
		}, 101 );
		add_action( 'woocommerce_update_order', static function () use ( &$edited ) {
			$edited = microtime( true );
		}, 101 );
	}
	for ( $i = 0; $i < 10; ++$i ) {
		$new = crw_order( [ 'date' => time(), 'billing' => [ 'email' => "stream-$i@example.invalid" ] ] );
		$created_at = microtime( true );
		$created[] = $new->get_id();
		$changed = wc_get_order( $start + $i );
		$changed->set_billing_email( "stream-old-$i@example.invalid" );
		$changed->save();
		if ( getenv( 'CUSTREFO_TRACE_TIMES' ) ) {
			file_put_contents( $path . '.times', wp_json_encode( [ $marked, $edited, $created_at ] ) . "\n", FILE_APPEND );
		}
		wc_get_order( $start + 100 + $i )->update_status( 'processing' );
		file_put_contents( $path . '.ready', wp_json_encode( $created ), LOCK_EX );
		usleep( 240000 );
	}
	file_put_contents( $path . '.done', 'ok' );
	return;
}

crw_assert( 100000 === (int) wc_get_orders( [ 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ] )->total && Worker::status()['complete'], 'clean reference workset' );
if ( 'profile' === $run ) {
	// Worker-only control. Requeue the same projections without timing any native saves.
	$ids = range( $start, $start + 999 );
	foreach ( $ids as $id ) {
		Index::mark( $id );
	}
	crw_same( 1000, g7_queue(), 'worker profiling set' );
	$work = g7_work();
	g7_verify( $ids );
	g7_out( [ 'case' => 'worker-only' ] + $work );
	return;
}
$normal = g7_probe();
crw_assert( count( $normal ) === 20 && count( array_filter( $normal, fn( $b ) => $b[0] === 'positive' ) ) >= 18, 'control badges' );
if ( 'stream' === $run ) {
	foreach ( [ '.ready', '.done' ] as $suffix ) {
		if ( is_file( $path . $suffix ) ) {
			unlink( $path . $suffix );
		}
	}
	$producer = proc_open( [ PHP_BINARY, '-d', 'memory_limit=512M', '/tmp/wp-cli.phar', '--allow-root', 'eval-file', '/crw/tests/benchmark-g7a.php', $mode, 'writer' ], [], $pipes );
	$start_time = microtime( true );
	$available = $total = $active = 0;
	$depths = [];
	while ( ! is_file( $path . '.done' ) || g7_queue() ) {
		crw_assert( microtime( true ) - $start_time < 60, 'writer timeout' );
		if ( ! is_file( $path . '.ready' ) || ! g7_queue() ) {
			usleep( 10000 );
			continue;
		}
		$depths[] = g7_queue();
		if ( 'delayed' === getenv( 'CUSTREFO_TRACE_TIMES' ) ) {
			usleep( 50000 );
		}
		$now = g7_probe();
		foreach ( $normal as $id => $badge ) {
			$available += (int) ( $badge === $now[ $id ] );
			++$total;
		}
		$t = microtime( true );
		crw_assert( Worker::tick( 400, true ), 'worker during writes' );
		$active += microtime( true ) - $t;
		wp_cache_flush_runtime();
		usleep( 50000 );
	}
	crw_same( 0, proc_close( $producer ), 'concurrent writer completed' );
	$created = json_decode( file_get_contents( $path . '.ready' ), true );
	g7_out( [ 'case' => 'C', 'seconds' => microtime( true ) - $start_time, 'active' => $active, 'queue' => $depths, 'final' => g7_queue(), 'available' => $available, 'total' => $total ] );
	g7_verify( array_merge( $created, range( $start, $start + 9 ), range( $start + 100, $start + 109 ) ) );
	foreach ( $created as $id ) {
		wc_get_order( $id )->delete( true );
	}
	for ( $i = 0; $i < 10; ++$i ) {
		$o = wc_get_order( $start + $i );
		$o->set_billing_email( 'bulk-' . intdiv( $start + $i - 10000000, 3 ) . '@example.invalid' );
		$o->save();
		wc_get_order( $start + 100 + $i )->update_status( 'completed' );
	}
	g7_work();
	crw_same( $normal, g7_probe(), 'normal after stream' );
	g7_out( [ 'case' => 'C verified' ] );
	return;
}
$ids = range( $start, $start + ( 'repeat' === $run ? 99 : 999 ) );
$measure = [ 'hook_ms' => 0, 'hook_queries' => 0, 'projection_reads' => 0, 'dirty_writes' => 0, 'token_insert' => 0, 'token_delete' => 0, 'save_ms' => 0, 'sql' => 0 ];
$before = function () use ( &$timer, &$queries, $wpdb ) {
	$queries = $wpdb->num_queries;
	$timer = hrtime( true );
};
$after = function () use ( &$measure, &$timer, &$queries, $wpdb ) {
	$measure['hook_ms'] += ( hrtime( true ) - $timer ) / 1e6;
	$measure['hook_queries'] += $wpdb->num_queries - $queries;
};
$meter = function ( $sql ) use ( &$measure ) {
	if ( str_contains( $sql, 'bench_custrefo_' ) ) {
		$measure['projection_reads'] += (int) str_starts_with( $sql, 'SELECT t.kind,' );
		$measure['dirty_writes'] += (int) str_starts_with( $sql, 'INSERT INTO ' . chr(96) . 'bench_custrefo_orders' );
		$measure['token_insert'] += (int) str_starts_with( $sql, 'INSERT INTO ' . chr(96) . 'bench_custrefo_tokens' );
		$measure['token_delete'] += (int) str_starts_with( $sql, 'DELETE FROM ' . chr(96) . 'bench_custrefo_tokens' );
	}
	return $sql;
};
add_action( 'woocommerce_update_order', $before, 99 );
add_action( 'woocommerce_update_order', $after, 101 );
add_filter( 'query', $meter );
foreach ( $ids as $i => $id ) {
	$order = wc_get_order( $id );
	crw_same( 'completed', $order->get_status(), 'initial fixture status' );
	$q = $wpdb->num_queries;
	$t = hrtime( true );
	crw_assert( $order->update_status( 'processing' ), 'native status' );
	$measure['save_ms'] += ( hrtime( true ) - $t ) / 1e6;
	$measure['sql'] += $wpdb->num_queries - $q;
	if ( 0 === $i % 40 ) {
		wp_cache_flush_runtime();
	}
}
$measure['dirty'] = g7_queue();
$actual = g7_probe();
$measure['available'] = count( array_filter( array_keys( $normal ), fn( $id ) => $normal[ $id ] === $actual[ $id ] ) );
$work = g7_work();
remove_filter( 'query', $meter );
remove_action( 'woocommerce_update_order', $before, 99 );
remove_action( 'woocommerce_update_order', $after, 101 );
g7_verify( $ids );
g7_out( [ 'case' => 'A' ] + $measure + $work );
foreach ( in_array( $run, [ 'repeat', 'target' ], true ) ? [ count( $ids ) ] : [ 100, 500, 1000 ] as $size ) {
	$series = array_slice( $ids, 0, $size );
	foreach ( $series as $i => $id ) {
		$o = wc_get_order( $id );
		if ( count( $ids ) === $size ) {
			$o->set_status( 'completed' );
		}
		$o->set_billing_email( "change-$size-$i@example.invalid" );
		$o->save();
		if ( 0 === $i % 40 ) {
			wp_cache_flush_runtime();
		}
	}
	crw_same( $size, g7_queue(), 'deduplicated series' );
	$uncertain = g7_probe();
	crw_assert( ! array_filter( $uncertain, fn( $b ) => 'positive' === $b[0] || 'No history' === $b[1] || null !== $b[2] ), 'D: no optimistic badges on overflow' );
	$work = g7_work();
	g7_verify( $series );
	g7_out( [ 'case' => 'B', 'size' => $size, 'overflow_safe' => count( $uncertain ) ] + $work );
}
foreach ( $ids as $i => $id ) {
	$o = wc_get_order( $id );
	$o->set_billing_email( 'bulk-' . intdiv( $id - 10000000, 3 ) . '@example.invalid' );
	$o->save();
	if ( 0 === $i % 40 ) {
		wp_cache_flush_runtime();
	}
}
g7_work();
g7_verify( $ids );
g7_out( [ 'case' => 'restored' ] );
