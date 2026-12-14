<?php
/** Native REST controller, extension writes and retention during queued work. */
use CustomerReliabilityForWooCommerce\{History,Index,Records,Resources,Settings,Worker};

require __DIR__ . '/bootstrap.php';
crw_storage( $args[0] );
crw_drain();
crw_case( 'WooCommerce REST update and extension writes preserve only unchanged projections', function () {
	$o = crw_order( [ 'billing' => [ 'email' => wp_generate_uuid4() . '@example.invalid' ] ] );
	crw_drain();
	$id = $o->get_id();
	$before = Index::projection( $id );
	$put = static function ( array $body ) use ( $id ) {
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $id );
		$request->set_body_params( $body );
		$reply = rest_do_request( $request );
		crw_same( 200, $reply->get_status(), 'REST status' );
	};
	$put( [ 'status' => 'completed', 'payment_method' => 'cod', 'meta_data' => [ [ 'key' => 'synthetic_parcel', 'value' => 'fixture' ] ] ] );
	crw_same( 'completed', wc_get_order( $id )->get_status(), 'REST persisted status' );
	crw_same( $before, Index::projection( $id ), 'REST operational edit kept revision' );
	$put( [ 'billing' => [ 'email' => wp_generate_uuid4() . '@example.invalid' ] ] );
	crw_same( Index::DIRTY, (int) Index::projection( $id )['phase'], 'REST identity queued' );
	crw_drain();
	$before = Index::projection( $id );
	$extension = static function ( $object ) {
		$object->update_meta_data( 'synthetic_parcel', 'replacement' );
	};
	add_action( 'woocommerce_before_order_object_save', $extension );
	try {
		wc_get_order( $id )->save();
	} finally {
		remove_action( 'woocommerce_before_order_object_save', $extension );
	}
	crw_same( 'replacement', wc_get_order( $id )->get_meta( 'synthetic_parcel' ), 'native extension changed metadata' );
	crw_same( $before, Index::projection( $id ), 'extension operational edit kept revision' );
	$o = wc_get_order( $id );
	// Keep the operator-only export control in stage-c independent of these orders.
	$customer = wp_create_user( 'fixture-' . wp_generate_password( 12, false ), wp_generate_password() );
	crw_assert( is_int( $customer ), 'dedicated synthetic customer' );
	$o->set_customer_id( $customer );
	$o->save();
	crw_same( Index::DIRTY, (int) Index::projection( $id )['phase'], 'changed account is material' );
	crw_drain();
} );
crw_case( 'Event retention and expired projection purge make progress alongside dirty work', function () {
	global $wpdb;
	Settings::update( [ 'event_months' => 24, 'retention_months' => 24, 'history_months' => 24 ] );
	$control = crw_order( [] )->get_id();
	crw_drain();
	crw_same( true, Records::add_event( $control, 'other_issue' ), 'retention control' );
	$expired = gmdate( 'Y-m-d H:i:s', time() - 900 * DAY_IN_SECONDS );
	$wpdb->update( $wpdb->prefix . Resources::RECORDS, [ 'created_gmt' => $expired ], [ 'order_id' => $control ] );
	$wpdb->update( $wpdb->prefix . Resources::ORDERS, [ 'created_gmt' => $expired ], [ 'order_id' => $control ] );
	for ( $i = 0; $i < 38; ++$i ) {
		crw_order( [] );
	}
	crw_assert( Worker::tick( 20, true ) && Index::dirty( 1 ), 'updates remain' );
	crw_assert( ! Index::projection( $control ), 'aged projection purged' );
	crw_same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id=%d', $wpdb->prefix . Resources::RECORDS, $control ) ), 'old event purged' );
	wc_get_order( $control )->save();
	crw_drain();
	crw_same( Index::READY, (int) Index::projection( $control )['phase'], 'missing projection repaired from real order' );
} );
crw_done();
