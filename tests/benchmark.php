<?php
/**
 * Benchmark the complete history path on synthetic WooCommerce orders.
 */

use Automattic\WooCommerce\Utilities\OrderUtil;
use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\OrderSource;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$command = $args[0] ?? 'read';
$quantity = (int) ( $args[1] ?? 1000 );
crw_assert( in_array( $quantity, array( 1000, 10000, 100000, 1000000 ), true ), 'allowed benchmark sizes' );
$dataset = getenv( 'CRW_TEST_DATASET' ) ?: '';
crw_assert( '' === $dataset || preg_match( '/^[a-z0-9-]{1,24}$/D', $dataset ), 'local dataset name' );
$path = '/tmp/crw-b-benchmark-' . get_current_blog_id() . $dataset . '.json';
$fixture = is_readable( $path ) ? json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ) : array( 'count' => 0, 'orders' => array() );

if ( 'seed' === $command ) {
	$start = hrtime( true );
	$base = time() - DAY_IN_SECONDS;
	for ( $i = $fixture['count']; $i < $quantity; ++$i ) {
		$family = intdiv( $i, 6 );
		$order = crw_order(
			array(
				'date' => $base + ( $i % HOUR_IN_SECONDS ),
				'billing' => array(
					'email' => "benchmark-$family@example.invalid",
					'phone' => '512' . sprintf( '%06d', $family ),
					'first_name' => 'Synthetic',
					'last_name' => "Fixtures $family",
					'address_1' => 'Testowa ' . ( $family + 1 ),
					'city' => 'Warszawa',
					'country' => 'PL',
					'postcode' => '01-234',
				),
			)
		);
		$fixture['orders'][ $family ][] = $order->get_id();
		if ( count( $fixture['orders'] ) > 30 ) {
			$oldest = array_key_first( $fixture['orders'] );
			unset( $fixture['orders'][ $oldest ] );
		}
		if ( 0 === $i % 100 ) {
			wp_cache_flush_runtime();
		}
	}
	$fixture['count'] = max( $fixture['count'], $quantity );
	file_put_contents( $path, wp_json_encode( $fixture ) );
	echo wp_json_encode( array( 'orders' => $fixture['count'], 'seed_seconds' => ( hrtime( true ) - $start ) / 1e9 ) ) . "\n";
	return;
}

if ( in_array( $command, array( 'hpos', 'cpt' ), true ) ) {
	crw_storage( $command );
}
crw_same( $quantity, $fixture['count'], 'dataset matches requested size' );

$start = hrtime( true );
$ticks = 0;
do {
	wp_cache_flush_runtime();
	Worker::tick();
	++$ticks;
	crw_assert( $ticks <= 3 * ceil( $quantity / Worker::BATCH_SIZE ) + 400, 'benchmark indexing bounds' );
} while ( ! Worker::status()['complete'] );
$indexing = ( hrtime( true ) - $start ) / 1e9;

global $wpdb;
$sets = array_slice( array_values( $fixture['orders'] ), -21, 20 );
$anchor_ids = array_map( static fn( array $group ): int => end( $group ), $sets );
$scope_ids = array_merge( ...$sets );
$scope = OrderSource::load( $scope_ids );
$sources = array_intersect_key( $scope, array_fill_keys( $anchor_ids, true ) );
$anchor = end( $anchor_ids );

function crw_benchmark( callable $call, int $runs = 30 ): array {
	global $wpdb;

	$times = array();
	$query_counts = array();
	for ( $i = -3; $i < $runs; ++$i ) {
		wp_cache_flush_runtime();
		$start = hrtime( true );
		$before = $wpdb->num_queries;
		$out = $call();
		crw_assert( ! is_wp_error( $out ), 'benchmark API returned an error' );
		if ( $i >= 0 ) {
			$times[] = ( hrtime( true ) - $start ) / 1e6;
			$query_counts[] = $wpdb->num_queries - $before;
		}
	}
	sort( $times );
	return array(
		'p50_ms' => round( $times[ (int) ceil( $runs * 0.50 ) - 1 ], 3 ),
		'p95_ms' => round( $times[ (int) ceil( $runs * 0.95 ) - 1 ], 3 ),
		'min_queries' => min( $query_counts ),
		'max_queries' => max( $query_counts ),
	);
}

$page = History::page( $anchor );
crw_assert( ! is_wp_error( $page ) && count( $page['strong'] ) >= 4, 'benchmark observes an actual hydrated history' );
$metrics = array(
	'mode' => OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'cpt',
	'wordpress' => get_bloginfo( 'version' ),
	'woocommerce' => WC_VERSION,
	'php' => PHP_VERSION,
	'db' => $wpdb->get_var( 'SELECT VERSION()' ),
	'cache' => (bool) wp_using_ext_object_cache(),
	'orders' => $quantity,
	'index_ticks' => $ticks,
	'index_seconds' => round( $indexing, 3 ),
	'matched' => count( $page['strong'] ),
	'page' => crw_benchmark( static fn() => History::page( $anchor ) ),
	'scoped_list_1' => crw_benchmark( static fn() => History::summaries( array_slice( $sources, 0, 1 ), $scope ) ),
	'scoped_list_20' => crw_benchmark( static fn() => History::summaries( $sources, $scope ) ),
);
echo wp_json_encode( $metrics ) . "\n";
