<?php
/** Populate only isolated WooCommerce benchmark stores with refund records. */

use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$fixture = get_option( 'crw_e_benchmark_fixture' );
$size = (int) ( $args[0] ?? 0 );
crw_assert( 'bench_' === $wpdb->prefix && 8093 === wp_parse_url( home_url(), PHP_URL_PORT ) && $size === $fixture['count'], 'only the dedicated synthetic benchmark database' );
crw_storage( 'hpos' );

$start = (int) get_option( 'crw_f4_refund_seed_size', 0 );
if ( ! $start ) {
	crw_assert( false !== $wpdb->query( 'ALTER TABLE bench_wc_orders AUTO_INCREMENT=18000000' ), 'reserve native refund IDs beyond bulk orders' );
	crw_assert( false !== $wpdb->query( 'ALTER TABLE bench_posts AUTO_INCREMENT=18000000' ), 'reserve equivalent CPT refund IDs' );
	$anchor = wc_get_order( $fixture['anchor'] );
	$family = wc_get_orders( array( 'customer_id' => $anchor->get_customer_id(), 'status' => 'on-hold', 'limit' => 140, 'orderby' => 'ID', 'order' => 'ASC' ) );
	crw_same( 136, count( $family ), 'large matching family' );
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
	foreach ( $family as $index => $order ) {
		if ( 0 !== $index % 3 || $order->get_refunds() ) {
			continue;
		}
		$order->set_total( '100' );
		$order->save();
		foreach ( array( '19.99', '10.01' ) as $amount ) {
			$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $amount ) );
			crw_assert( $refund instanceof WC_Order_Refund, 'real native benchmark refund' );
		}
	}
	$sync = wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
	while ( $batch = $sync->get_next_batch_to_process( 100 ) ) {
		$sync->process_batch( $batch );
		wp_cache_flush_runtime();
	}
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	crw_drain();
}

$floor = 10000000 + max( 0, $start - $fixture['native_count'] );
$ceiling = 10000000 + $size - $fixture['native_count'];
$exec = static function ( string $sql ) use ( $wpdb ): void {
	crw_assert( false !== $wpdb->query( $sql ), $wpdb->last_error );
};

if ( $start < $size ) {
	$exec( 'CREATE TEMPORARY TABLE crw_f4_refund_fixture (id BIGINT UNSIGNED PRIMARY KEY, parent_id BIGINT UNSIGNED, created DATETIME, amount DECIMAL(26,8)) ENGINE=InnoDB' );
	$exec( "INSERT INTO crw_f4_refund_fixture SELECT 20000000+(o.id-10000000)*2+f.seq,o.id,o.date_created_gmt,IF(f.seq=1,19.99,29.01)
		FROM bench_wc_orders o CROSS JOIN seq_1_to_2 f WHERE o.type='shop_order' AND o.id>$floor AND o.id<=$ceiling AND o.id%23=0" );
	$exec( "INSERT INTO bench_wc_orders (id,status,currency,type,total_amount,parent_order_id,date_created_gmt,date_updated_gmt)
		SELECT id,'wc-completed','PLN','shop_order_refund',-amount,parent_id,created,created FROM crw_f4_refund_fixture" );
	$exec( "INSERT INTO bench_posts (ID,post_date,post_date_gmt,post_modified,post_modified_gmt,post_status,post_type,post_parent,post_content,post_title,post_excerpt,post_content_filtered,to_ping,pinged)
		SELECT id,created,created,created,created,'wc-completed','shop_order_refund',parent_id,'','Synthetic refund','','','','' FROM crw_f4_refund_fixture" );
	$exec( "INSERT INTO bench_postmeta (post_id,meta_key,meta_value)
		SELECT id,ELT(f.seq,'_refund_amount','_order_total','_order_currency'),IF(f.seq=3,'PLN',IF(f.seq=1,amount,-amount))
		FROM crw_f4_refund_fixture CROSS JOIN seq_1_to_3 f" );
	update_option( 'crw_f4_refund_seed_size', $size, false );
}

echo wp_json_encode( array( 'orders' => $size, 'refunds' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM bench_wc_orders WHERE type='shop_order_refund'" ) ) ) . "\n";
