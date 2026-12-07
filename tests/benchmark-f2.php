<?php
/** Measure a full synthetic initial index with controllable intervals between real worker passes. */

use CustomerReliabilityForWooCommerce\Hooks;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
crw_assert( 'bench_' === $wpdb->prefix && 8093 === wp_parse_url( home_url(), PHP_URL_PORT ), 'dedicated F2 performance database' );
$fixture = get_option( 'crw_e_benchmark_fixture' );
$size    = (int) ( $args[0] ?? 0 );
$delay   = (int) ( $args[1] ?? 10000 );
crw_same( $size, $fixture['count'], 'expected native fixture size' );
crw_same( $size, (int) wc_get_orders( array( 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) )->total, 'native order count' );
foreach ( array( Resources::ORDERS, Resources::TOKENS ) as $table ) {
	crw_assert( false !== $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . $table ) ), 'reset generated projections only' );
}
foreach ( array( Resources::STATE, Resources::WORKER_ERROR, Resources::REPAIR ) as $option ) {
	delete_option( $option );
}
update_option( Resources::SCHEMA, Schema::VERSION, false );
$starts = hrtime( true );
$active = $queries = $peak = $batches = 0;
do {
	wp_cache_flush_runtime();
	memory_reset_peak_usage();
	$before = hrtime( true );
	$sql = $wpdb->num_queries;
	Hooks::tick();
	$last = ( hrtime( true ) - $before ) / 1e9;
	$active += $last;
	$queries += $wpdb->num_queries - $sql;
	$peak = max( $peak, memory_get_peak_usage() );
	++$batches;
	$state = Worker::status();
	crw_assert( ! $state['worker_error'], 'worker error in the benchmark' );
	if ( ! $state['complete'] && $delay > 0 ) {
		usleep( $delay );
	}
	crw_assert( $batches < $size + 10, 'bounded benchmark' );
} while ( ! $state['complete'] );
crw_same( $size, $state['checked_orders'], 'every native order checked exactly once' );
crw_same( $size, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE phase=0', $wpdb->prefix . Resources::ORDERS ) ), 'every native order projected' );
echo wp_json_encode( array(
	'version' => Schema::VERSION === 4 ? '0.4.1' : '0.4.0',
	'orders' => $size, 'opcache' => (bool) ini_get( 'opcache.enable_cli' ), 'interval_us' => $delay,
	'batches' => $batches, 'wall_s' => round( ( hrtime( true ) - $starts ) / 1e9, 3 ), 'php_s' => round( $active, 3 ),
	'rate' => round( $size / $active, 1 ), 'queries' => $queries, 'peak_mib' => round( $peak / 1048576, 2 ),
	'scheduled_s_at_one_minute' => round( ( $batches - 1 ) * 60 + $last, 2 ),
) ) . "\n";
