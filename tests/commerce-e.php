<?php
/** Seed and verify genuine synthetic WooCommerce checkout and admin saves. */

use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$phase = $args[0] ?? '';
$mode = $args[1] ?? '';
crw_assert( in_array( $phase, array( 'seed', 'check' ), true ) && in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic commerce scenario' );
crw_storage( $mode );

if ( 'seed' === $phase ) {
	update_option( 'woocommerce_default_country', 'PL' );
	update_option( 'woocommerce_currency', 'PLN' );
	update_option( 'woocommerce_enable_guest_checkout', 'yes' );
	update_option( 'woocommerce_coming_soon', 'no' );
	update_option( 'woocommerce_checkout_phone_field', 'required' );
	update_option( 'woocommerce_cod_settings', array( 'enabled' => 'yes', 'enable_for_virtual' => 'yes', 'title' => 'Cash on delivery' ) );
	delete_option( 'crw_e_fault_count' );
	delete_option( 'crw_e_repair_fault_count' );
	delete_option( 'crw_e_mail_receipts' );
	$tag = strtolower( wp_generate_password( 8, false ) );
	$pages = array();
	$checkout = new ReflectionMethod( WC_Install::class, 'get_checkout_block_content' );
	foreach ( array( 'classic' => '[woocommerce_checkout]', 'blocks' => $checkout->invoke( null ) ) as $kind => $content ) {
		$page = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "Synthetic checkout $kind $tag", 'post_content' => $content ), true );
		crw_assert( is_int( $page ) && $page > 0, 'synthetic native checkout page' );
		$pages[ $kind ] = add_query_arg( 'page_id', $page, home_url( '/' ) );
		$pages[ $kind . '_id' ] = $page;
	}
	update_option( 'woocommerce_checkout_page_id', $pages['classic_id'] );
	$product = new WC_Product_Simple();
	$product->set_name( 'Synthetic test order ' . $tag );
	$product->set_regular_price( '10.00' );
	$product->set_virtual( true );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 30 );
	$product->set_catalog_visibility( 'hidden' );
	$product->save();
	$auth = WP_Application_Passwords::create_new_application_password( get_current_user_id(), array( 'name' => 'Local CRW checkout test ' . $tag ) );
	crw_assert( is_array( $auth ) && isset( $auth[0], $auth[1]['uuid'] ), 'local WordPress application password' );
	$fixture = array( 'mode' => $mode, 'base' => home_url(), 'tag' => $tag, 'auth' => $auth[1]['uuid'], 'product' => $product->get_id(), 'pages' => $pages );
	update_option( 'crw_e_commerce', $fixture, false );
	echo wp_json_encode( $fixture + array( 'credentials' => base64_encode( 'synthetic_admin:' . $auth[0] ) ) ) . "\n";
	return;
}

$fixture = get_option( 'crw_e_commerce' );
crw_assert( is_array( $fixture ) && $mode === $fixture['mode'], 'local fixtures exist' );
$changes = get_option( 'crw_e_mail_receipts', array() );
$tag = $fixture['tag'];
$orders = array();
foreach ( array( 'classic' => 'checkout', 'blocks' => 'store-api', 'rest' => 'rest-api', 'manual' => 'admin' ) as $scenario => $created ) {
	crw_case( "$scenario WooCommerce order survives injected CRW failure", static function () use ( $scenario, $created, $tag, $changes, &$orders ): void {
		$email = "crw-e-checkout-$scenario-$tag@example.invalid";
		$result = wc_get_orders( array( 'billing_email' => $email, 'status' => array_keys( wc_get_order_statuses() ), 'limit' => 3 ) );
		crw_same( 1, count( $result ), 'exactly one native order was created' );
		$order = $result[0];
		crw_same( $created, $order->get_created_via(), 'native creation channel' );
		crw_same( 'rest' === $scenario ? 'completed' : 'processing', $order->get_status(), 'native status saved' );
		if ( 'manual' !== $scenario ) {
			crw_same( 'cod', $order->get_payment_method(), 'native COD payment method' );
			crw_same( 10.0, (float) $order->get_total(), 'native item and total' );
			crw_assert( in_array( $email, $changes, true ), 'native WooCommerce customer email reached the local mail stub' );
		}
		$orders[] = $order->get_id();
	} );
}
crw_case( 'Failure isolation and eventual index repair', static function () use ( $fixture, $orders ): void {
	crw_assert( get_option( 'crw_e_fault_count', 0 ) >= 4, 'CRW write faults triggered by native saves' );
	crw_assert( get_option( 'crw_e_repair_fault_count', 0 ) >= 2, 'at least two follow-up repair writes also failed' );
	crw_assert( get_option( Resources::REPAIR ), 'a failed CRW save queued a repair' );
	crw_same( 27, (int) wc_get_product( $fixture['product'] )->get_stock_quantity(), 'WooCommerce reduced each paid or COD order once' );
	crw_drain();
	foreach ( $orders as $id ) {
		crw_same( Index::READY, (int) Index::projection( $id )['phase'], 'real worker repaired the failed projection' );
		crw_assert( ! is_wp_error( History::page( $id ) ), 'repaired order is accessible through production history API' );
	}
	crw_assert( Worker::status()['complete'], 'repair completed' );
} );
WP_Application_Passwords::delete_application_password( get_current_user_id(), $fixture['auth'] );
crw_done();
