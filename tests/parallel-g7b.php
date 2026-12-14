<?php
/** Fixed-rate, local read-only load, independent of the plugin under test. */
require __DIR__ . '/bootstrap.php';
global $wpdb;
crw_assert( 'bench_' === $wpdb->prefix && 'http://127.0.0.1:8093' === home_url(), 'dedicated benchmark only' );
crw_assert( preg_match( '/^[a-z0-9-]+$/D', $args[0] ), 'known run label' );
$base = '/tmp/g7b-load-' . $args[0];
$t = microtime( true );
$n = 0;
while ( ! is_file( $base . '.stop' ) && microtime( true ) - $t < 900 ) {
	$orders = wc_get_orders( [ 'type' => 'shop_order', 'status' => 'completed', 'limit' => 20, 'orderby' => 'ID', 'order' => 'DESC' ] );
	crw_same( 20, count( $orders ), 'twenty orders under load' );
	foreach ( $orders as $order ) {
		$order->get_billing_email( 'edit' );
		current_user_can( 'edit_shop_order', $order->get_id() );
	}
	wp_cache_flush_runtime();
	if ( ! $n++ ) {
		touch( $base . '.ready' );
	}
	usleep( (int) max( 0, ( $t + $n * .25 - microtime( true ) ) * 1e6 ) );
	clearstatcache();
}
echo wp_json_encode( [ 'samples' => $n, 'seconds' => round( microtime( true ) - $t, 3 ) ] ), "\n";
