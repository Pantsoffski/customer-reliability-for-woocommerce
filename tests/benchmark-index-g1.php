<?php
/** Measure real initial indexing and an incremental series in the 1,000 order lab. */

use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$mode = $args[0] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ) && 'bench_' === $wpdb->prefix && 8093 === wp_parse_url( home_url(), PHP_URL_PORT ), 'dedicated synthetic performance store' );
crw_storage( $mode );
crw_same( 1000, get_option( 'crw_e_benchmark_fixture' )['count'], 'fixed initial order count' );
crw_drain();
crw_assert( Worker::request_rebuild(), 'start a new generation' );
$start = hrtime( true );
$queries = $wpdb->num_queries;
$batches = 0;
do {
	wp_cache_flush_runtime();
	Worker::tick();
	++$batches;
	crw_assert( $batches <= 40, 'bounded 1,000 order scan completes' );
	$status = Worker::status();
} while ( ! $status['complete'] );
crw_same( 1000, $status['checked_orders'], 'worker visited all native shop orders' );
echo wp_json_encode( array( 'mode' => $mode, 'initial_orders' => $status['checked_orders'], 'batches' => $batches, 'elapsed_ms' => ( hrtime( true ) - $start ) / 1e6, 'queries' => $wpdb->num_queries - $queries, 'peak_bytes' => memory_get_peak_usage() ) ) . "\n";

$ids = array();
$start = hrtime( true );
for ( $i = 0; $i < 25; ++$i ) {
	$order = crw_order( array( 'billing' => array( 'email' => "g1-batch-$i@example.invalid" ) ) );
	$order->set_billing_phone( '523' . ( 100000 + $i ) );
	$order->save();
	$ids[] = $order->get_id();
}
$save_ms = ( hrtime( true ) - $start ) / 1e6;
$queries = $wpdb->num_queries;
$start = hrtime( true );
crw_drain();
echo wp_json_encode( array( 'mode' => $mode, 'incremental_orders' => count( $ids ), 'native_create_and_update_ms' => $save_ms, 'worker_elapsed_ms' => ( hrtime( true ) - $start ) / 1e6, 'worker_queries' => $wpdb->num_queries - $queries ) ) . "\n";
foreach ( $ids as $id ) {
	crw_same( Index::READY, (int) Index::projection( $id )['phase'], 'incremental order published' );
	wc_get_order( $id )->delete( true );
}
crw_drain();
crw_same( 1000, (int) wc_get_orders( array( 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) )->total, 'incremental fixtures are removed before the next release' );
