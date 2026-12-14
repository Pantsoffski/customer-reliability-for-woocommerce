<?php
/** Deterministic two-process interleavings against a locally installed ZIP. */
use CustomerReliabilityForWooCommerce\{History,Index,OrderList,OrderSource,Privacy,Resources,Worker};

require __DIR__ . '/bootstrap.php';
global $wpdb, $mode, $path;
$mode = $args[0];
crw_assert( in_array( $mode, [ 'hpos', 'cpt' ], true ) && 'bench_' !== $wpdb->prefix, 'functional test site only' );
crw_storage( $mode );
$path = '/tmp/g7b-race-' . $wpdb->prefix . $mode . '.json';
if ( isset( $args[1] ) ) {
	$fixture = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
	$id = $fixture['id'];
	$task = $args[1];
	$o = wc_get_order( $id );
	if ( 'erase' === $task ) {
		Privacy::erase_order( $id, true );
	} elseif ( 'generation' === $task ) {
		crw_assert( Worker::request_rebuild() && Worker::tick( 3 ), 'new generation' );
	} elseif ( 'restore' === $task ) {
		if ( 'hpos' === $mode ) {
			wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class )->untrash_order( $o );
		} else {
			wp_untrash_post( $id );
		}
	} elseif ( 'insert' === $task ) {
		crw_order( [ 'date' => time(), 'billing' => $fixture['contact'] ] );
	} else {
		if ( 'date' === $task ) {
			$o->set_date_created( time() - 1500 );
		} else {
			$o->set_address( $fixture['contact'], 'billing' );
		}
		$o->save();
		if ( 'publish' === $task ) {
			crw_drain();
		}
	}
	echo "WRITTEN\n";
	return;
}
function g7b_write( string $task, WC_Order $order, array $contact = [] ): void {
	global $path, $mode;
	file_put_contents( $path, wp_json_encode( [ 'id' => $order->get_id(), 'contact' => $contact ] ) );
	try {
		$proc = proc_open( [ PHP_BINARY, '-d', 'memory_limit=512M', '/tmp/wp-cli.phar', '--allow-root', '--url=' . home_url( '/' ), 'eval-file', '/crw/tests/concurrency-g7b.php', $mode, $task ], [ 1 => [ 'pipe', 'w' ] ], $pipes );
		$result = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		crw_assert( 0 === proc_close( $proc ) && str_contains( $result, 'WRITTEN' ), 'independent writer finished' );
	} finally {
		unlink( $path );
	}
}
function g7b_during( callable $read, callable $writer, int $changes = 1 ) {
	$count = 0;
	$filter = static function ( $sql ) use ( $writer, &$count, $changes ) {
		// Freeze the reader after hydration, just before the final consistent read.
		if ( str_contains( $sql, '0 AS source_id,0 AS branch' ) && ++$count <= $changes ) {
			$writer( $count );
		}
		return $sql;
	};
	add_filter( 'query', $filter, PHP_INT_MAX );
	try {
		$result = $read();
		crw_assert( $count >= $changes && $count <= 2, 'controlled write happened, at most one retry' );
		return $result;
	} finally {
		remove_filter( 'query', $filter, PHP_INT_MAX );
	}
}
function g7b_contact(): array {
	$tag = wp_generate_password( 12, false );
	return [ 'email' => "$tag@example.invalid", 'first_name' => 'Ewa', 'last_name' => 'Test', 'country' => 'PL', 'city' => 'Radom', 'address_1' => "Sample $tag", 'postcode' => '26-600' ];
}
function g7b_fixture( int $offset = -1000 ): array {
	$a = g7b_contact();
	$b = g7b_contact();
	$c = g7b_contact();
	$past = crw_order( [ 'date' => time() + $offset, 'billing' => $a, 'status' => 'completed' ] );
	$green = crw_order( [ 'date' => time() - 500, 'billing' => $a ] );
	$empty = crw_order( [ 'date' => time() - 500, 'billing' => $b ] );
	crw_order( [ 'date' => time() - 800, 'billing' => $c, 'status' => 'completed' ] );
	$control = crw_order( [ 'date' => time() - 500, 'billing' => $c ] );
	crw_drain();
	return [ $past, $a, $b, [ $green, $empty, $control ] ];
}
function g7b_read( array $orders ): array {
	$rows = History::summaries( $orders, null );
	crw_assert( is_array( $rows ) && count( $rows ) === count( $orders ), 'entire authorized batch returned' );
	return array_map( fn( $row ) => ( new ReflectionMethod( OrderList::class, 'badge' ) )->invoke( null, $row, false ), array_values( $rows ) );
}
function g7b_expect( array $badges, array $kinds ): void {
	foreach ( $kinds as $i => $kind ) {
		$badge = $badges[ $i ];
		if ( 'limited' === $kind ) {
			crw_assert( ! isset( $badge['counts'] ) && 'positive' !== $badge['tone'] && __( 'No history', 'customer-reliability-for-woocommerce' ) !== $badge['label'], "row $i remains uncertain" );
		} elseif ( 'empty' === $kind ) {
			crw_same( __( 'No history', 'customer-reliability-for-woocommerce' ), $badge['label'], "confirmed empty row $i" );
		} else {
			crw_same( $kind, $badge['tone'], "confirmed row $i" );
			crw_same( [ '1', '0' ], array_column( $badge['counts'], 'value' ), 'verified counters' );
		}
	}
}
function g7b_case( string $name, callable $test ): void {
	crw_case( $name, static function () use ( $test ) {
		wp_cache_flush_runtime();
		crw_drain();
		$test();
	} );
}
g7b_case( 'Newest unrelated insert during validation', function () {
	[ $past, $a, , $orders ] = g7b_fixture();
	$r = g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'insert', $past, $a ) );
	g7b_expect( $r, [ 'positive', 'empty', 'positive' ] );
} );
g7b_case( 'Revision-only change B, stale primed pending object', function () {
	[ $past, , $b, $orders ] = g7b_fixture();
	$x = crw_order( [ 'date' => time() - 900, 'billing' => g7b_contact() ] );
	$before = Index::pending( 9 );
	wc_get_order( $x->get_id() );
	$r = g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'change', $x, $b ) );
	crw_same( array_keys( $before ), array_keys( Index::pending( 9 ) ), 'same IDs' );
	crw_assert( $before !== Index::pending( 9 ), 'different revision' );
	g7b_expect( $r, [ 'positive', 'limited', 'positive' ] );
} );
g7b_case( 'Revision-only unrelated change stays available', function () {
	[ , , , $orders ] = g7b_fixture();
	$x = crw_order( [ 'date' => time() - 900, 'billing' => g7b_contact() ] );
	g7b_expect( g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'change', $x, g7b_contact() ) ), [ 'positive', 'empty', 'positive' ] );
} );
g7b_case( 'ABA: dirty and published A to B with identical empty queues', function () {
	[ $past, , $b, $orders ] = g7b_fixture();
	g7b_expect( g7b_read( $orders ), [ 'positive', 'empty', 'positive' ] );
	crw_same( [], Index::pending( 9 ), 'empty before' );
	$r = g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'publish', $past, $b ) );
	crw_same( [], Index::pending( 9 ), 'empty after' );
	g7b_expect( $r, [ 'limited', 'limited', 'positive' ] );
	wp_cache_flush_runtime();
	g7b_expect( g7b_read( $orders ), [ 'empty', 'positive', 'positive' ] );
} );
g7b_case( 'ABA: unrelated publication keeps verified results', function () {
	[ , , , $orders ] = g7b_fixture();
	$x = crw_order( [ 'billing' => g7b_contact() ] );
	crw_drain();
	g7b_expect( g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'publish', $x, g7b_contact() ) ), [ 'positive', 'empty', 'positive' ] );
} );
g7b_case( 'Change date from newer to earlier', function () {
	[ $past, , , $orders ] = g7b_fixture( -100 );
	g7b_expect( g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'date', $past ) ), [ 'limited', 'empty', 'positive' ] );
} );
g7b_case( 'Restore from trash', function () {
	[ $past, , , $orders ] = g7b_fixture();
	$id = $past->get_id();
	$past->delete( false );
	crw_drain();
	g7b_expect( g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'restore', wc_get_order( $id ) ) ), [ 'limited', 'empty', 'positive' ] );
} );
g7b_case( 'Erasure during detail read strips previously loaded order', function () {
	[ $past, , , $orders ] = g7b_fixture();
	$page = g7b_during( fn() => History::page( $orders[0]->get_id() ), fn() => g7b_write( 'erase', $past ) );
	crw_assert( ! $page['index']['complete'] && ! $page['strong'] && ! $page['possible'], 'no stale disclosure' );
} );
g7b_case( 'Stale source object after publication', function () {
	[ , , $b, $orders ] = g7b_fixture();
	g7b_write( 'publish', $orders[0], $b );
	// Both anchors share a timestamp. The changed source is now an earlier
	// candidate for the second anchor, so neither stale snapshot proves absence.
	g7b_expect( g7b_read( $orders ), [ 'limited', 'limited', 'positive' ] );
	wp_cache_flush_runtime();
	$fresh = array_map( fn( $o ) => wc_get_order( $o->get_id() ), $orders );
	$badges = g7b_read( $fresh );
	crw_same( 'returning', $badges[1]['tone'], 'current processing candidate for B' );
} );
g7b_case( 'Worker primed before another writer changes identity', function () {
	[ $past, , $b, $orders ] = g7b_fixture();
	wc_get_order( $past->get_id() );
	g7b_write( 'change', $past, $b );
	crw_assert( Worker::tick( 20, true ), 'worker used the new revision' );
	wp_cache_flush_runtime();
	g7b_expect( g7b_read( $orders ), [ 'empty', 'positive', 'positive' ] );
} );
g7b_case( 'Generation changes while options are cached', function () {
	[ $past, , , $orders ] = g7b_fixture();
	g7b_expect( g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'generation', $past ) ), [ 'limited', 'limited', 'limited' ] );
} );
g7b_case( 'Unstable second snapshot stops at one retry', function () {
	[ $past, , , $orders ] = g7b_fixture();
	g7b_expect( g7b_during( fn() => g7b_read( $orders ), fn() => g7b_write( 'insert', $past, g7b_contact() ), 2 ), [ 'limited', 'limited', 'limited' ] );
} );
g7b_case( 'Overflow cannot claim complete counts', function () {
	[ , , , $orders ] = g7b_fixture();
	for ( $i = 0; $i < 9; ++$i ) {
		crw_order( [ 'billing' => g7b_contact() ] );
	}
	g7b_expect( g7b_read( $orders ), [ 'limited', 'limited', 'limited' ] );
} );
crw_drain();
crw_done();
