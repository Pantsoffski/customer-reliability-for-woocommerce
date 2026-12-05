<?php
/** Local fixture for F4 browser screenshots and native order list checks. */

use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Settings;

require __DIR__ . '/bootstrap.php';

$mode = $args[0] ?? '';
$g2 = 'g2' === ( $args[1] ?? '' );
$g1 = $g2 || 'g1' === ( $args[1] ?? '' );
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic store mode' );
crw_storage( $mode );
Settings::update( Settings::DEFAULTS );

$result = array( 'mode' => $mode, 'base' => home_url() );
if ( $g1 ) {
	$result['group'] = ( $g2 ? 'g2-' : 'g1-' ) . strtolower( wp_generate_password( 10, false ) );
	add_filter( 'woocommerce_email_enabled_customer_refunded_order', '__return_false', PHP_INT_MAX );
}
if ( $g2 ) {
	add_filter( 'woocommerce_email_enabled_customer_partially_refunded_order', '__return_false', PHP_INT_MAX );
}
foreach ( array(
	'positive' => array( 0, 0, 0, 0, 0 ),
	'mixed'    => array( 0, 0, 0, 100, 25 ),
	'full'     => array( 100, 100 ),
	'issues'   => array( 0, 100 ),
	'large'    => array_fill( 0, 17, 0 ),
) as $name => $amounts ) {
	$tag = strtolower( wp_generate_password( 10, false ) );
	$email = $g1 ? "{$result['group']}-$name@example.invalid" : "f4-$name-$tag@example.invalid";
	$contact = array( 'email' => $email, 'phone' => '535' . random_int( 100000, 999999 ), 'country' => 'PL', 'first_name' => 'Alicja', 'last_name' => 'Próbna', 'address_1' => 'Testowa ' . random_int( 1000, 9999 ), 'city' => 'Warszawa', 'postcode' => '01-234' );
	if ( $g1 ) {
		$contact = array_replace( $contact, array( 'first_name' => 'Avery', 'last_name' => 'Sample' ) );
	}
	if ( $g2 ) {
		$contact = array_replace(
			$contact,
			array( 'phone' => '', 'country' => 'US', 'state' => 'DC', 'address_1' => random_int( 100000, 999999 ) . ' Sample Way', 'city' => 'Washington', 'postcode' => '20001' )
		);
	}
	$ids = array();
	foreach ( $amounts as $i => $refunded ) {
		$order = crw_order( array( 'date' => time() - ( $i + 1 ) * MONTH_IN_SECONDS, 'billing' => $contact, 'status' => 'completed' ) );
		$order->set_total( '100.00' );
		$order->set_currency( $g2 ? 'USD' : 'PLN' );
		$order->save();
		$ids[] = $order->get_id();
		if ( $g1 && 'mixed' === $name && 0 === $i ) {
			$order->add_order_note( 'Support confirmed the delivery window with the customer.' );
			$order->add_order_note( 'The customer asked to use the front entrance for delivery.' );
		}
		if ( $g2 && 'issues' === $name && 0 === $i ) {
			$order->add_order_note( 'Support confirmed the delivery window with the customer.' );
		}
		if ( $refunded ) {
			$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $refunded, 'reason' => 'Synthetic private reason.' ) );
			crw_assert( $refund instanceof WC_Order_Refund, 'native refund fixture' );
		}
	}
	$anchor = crw_order( array( 'date' => time() - 10, 'billing' => $contact, 'status' => 'processing' ) );
	if ( $g2 ) {
		$anchor->set_total( '126.00' );
		$anchor->set_currency( 'USD' );
		$anchor->save();
	}
	if ( 'issues' === $name ) {
		Records::add_event( $anchor->get_id(), 'no_contact', $g1 ? 'The customer did not respond to two attempts to confirm the delivery address.' : 'Próba kontaktu w sprawie bieżącego zamówienia.' );
		Records::add_event( $ids[1], 'return_issue', $g1 ? 'The return was received with one part missing from the set.' : 'Przy odbiorze przesyłki stwierdzono brak części zestawu.' );
	}
	$result[ $name ] = array( 'anchor' => $anchor->get_id(), 'history' => $ids, 'email' => $email );
}
crw_drain();
echo wp_json_encode( $result ) . "\n";
