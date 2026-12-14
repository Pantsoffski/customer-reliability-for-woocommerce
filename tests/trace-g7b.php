<?php
/** Local G7A diagnostic. Run only on the synthetic 100k bench with the G7A ZIP. */
global $wpdb;
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'CRW_TEST_LOCAL' ) || 'crw_b' !== DB_NAME
	|| 'bench_' !== $wpdb->prefix || 'http://127.0.0.1:8093' !== home_url() ) {
	throw new RuntimeException( 'Dedicated local benchmark only.' );
}
$source = file_get_contents( WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/src/class-history.php' );
crw_trace_load( $source );
function crw_trace_load( string $source ): void {
	if ( class_exists( CustomerReliabilityForWooCommerce\History::class, false ) ) {
		throw new RuntimeException( 'History loaded before test instrumentation.' );
	}
	// Inject counters into a private, disposable copy. The installed files are never changed.
	$changes = [
		'$pending  = self::pending( $state );' => '$pending  = self::pending( $state ); $GLOBALS["trace_start"] = hrtime(true); $GLOBALS["trace_stamp"] = microtime(true);',
		'$limited  = self::uncertain( $seeds,' => '$GLOBALS["trace_search"] = hrtime(true); $limited  = self::uncertain( $seeds,',
		'if ( ! current_user_can( \'edit_shop_order\', $id ) ) {' => 'if ( ! current_user_can( \'edit_shop_order\', $id ) ) { $GLOBALS["trace_reason"]="denied";',
		'if ( ! $order ) {' => 'if ( ! $order ) { $GLOBALS["trace_reason"]="missing";',
		'if ( ! $state[\'history_complete\'] || $state[\'worker_error\'] || count( $pending ) > self::PENDING_LIMIT ) {' =>
			'if ( ! $state["history_complete"] || $state["worker_error"] || count( $pending ) > self::PENDING_LIMIT ) { $GLOBALS["trace_reason"]=count($pending)>8?"overflow":"other";',
		'return Index::pending( self::PENDING_LIMIT + 1 ) === $pending ? $limited : $seeds;' =>
			'$end = Index::pending( self::PENDING_LIMIT + 1 );
			$GLOBALS["trace_end"] = hrtime(true);
			$GLOBALS["trace_sizes"]=[count($pending),count($end)];
			$GLOBALS["trace_reason"]=count($end)>8?"overflow":(array_keys($end)!==array_keys($pending)?"ids":($end!==$pending?"revision":"stable"));
			$GLOBALS["trace_matches"]=$limited;
			return $end === $pending ? $limited : $seeds;',
		'return $result;' . "\n\t\t} catch" => '\crw_trace_result($result);return $result;' . "\n\t\t} catch",
	];
	foreach ( $changes as $from => $to ) {
		$source = str_replace( $from, $to, $source, $hits );
		if ( ! $hits ) {
			throw new RuntimeException( 'Wrong diagnostic baseline.' );
		}
	}
	$file = tempnam( sys_get_temp_dir(), 'g7b-diag-' );
	try {
		file_put_contents( $file, $source );
		require $file;
	} finally {
		unlink( $file );
	}
}
function crw_trace_result( $result ) {
	if ( ! isset( $GLOBALS['trace_start'], $GLOBALS['trace_search'] ) ) {
		return;
	}
	$counts = [];
	foreach ( $result as $id => $r ) {
		$category = match ( true ) {
			isset( $GLOBALS['trace_matches'][ $id ] ) => 'possible',
			! $r['index_complete'] => $GLOBALS['trace_reason'] ?? 'other',
			$r['scope_limited'] => 'chronology_or_scope',
			$r['source_excluded'] => 'other',
			default => 'complete',
		};
		$counts[ $category ] = 1 + ( $counts[ $category ] ?? 0 );
	}
	$elapsed = ( ( $GLOBALS['trace_end'] ?? hrtime(true) ) - $GLOBALS['trace_start'] ) / 1e6;
	$search = ( $GLOBALS['trace_search'] - $GLOBALS['trace_start'] ) / 1e6;
	$GLOBALS['samples'][] = [ 'start' => $GLOBALS['trace_stamp'], 'n' => $GLOBALS['trace_sizes'] ?? [], 'counts' => $counts, 'search_ms' => round( $search, 3 ), 'window_ms' => round( $elapsed, 3 ) ];
	unset( $GLOBALS['trace_start'], $GLOBALS['trace_search'], $GLOBALS['trace_reason'], $GLOBALS['trace_matches'], $GLOBALS['trace_end'], $GLOBALS['trace_sizes'] );
}
$timings = '/tmp/g7a-stream-' . $args[0] . '.times';
file_put_contents( $timings, '' );
putenv( 'CUSTREFO_TRACE_TIMES=' . ( 'delayed' === ( $args[1] ?? '' ) ? 'delayed' : 'regular' ) );
$args[1] = 'stream';
require __DIR__ . '/benchmark-g7a.php';
echo wp_json_encode( [ 'gap_ms' => array_map( static function ( $line ) {
	[ $first, $second ] = json_decode( $line );
	return round( ( $second - $first ) * 1000, 3 );
}, file( $timings ) ) ] ) . "\n";
$samples = array_slice( $GLOBALS['samples'], 1, -1 );
foreach ( $samples as &$sample ) {
	foreach ( file( $timings ) as $line ) {
		[ $first, $second ] = json_decode( $line );
		if ( $first <= $sample['start'] ) {
			$sample['start_ms'] = round( ( $sample['start'] - $first ) * 1000, 3 );
			$sample['second_ms'] = round( ( $second - $first ) * 1000, 3 );
		}
	}
	unset( $sample['start'] );
}
echo wp_json_encode( [ 'trace' => $samples ] ) . "\n";
