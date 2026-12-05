<?php
/** Create synthetic order examples consumed by the browser integration suite. */

use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Settings;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$mode = $args[0] ?? 'hpos';
$capture = 'capture' === ( $args[1] ?? '' );
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known order storage' );
crw_storage( $mode );
crw_assert( ! is_wp_error( Settings::update( Settings::DEFAULTS ) ), 'default scope' );
foreach ( array( 'synthetic_shop', 'synthetic_limited' ) as $name ) {
	if ( ! username_exists( $name ) ) {
		$id = wp_create_user( $name, 'synthetic-local', "$name@example.invalid" );
		crw_assert( is_int( $id ), 'synthetic shop manager created' );
		( new WP_User( $id ) )->set_role( 'shop_manager' );
	}
	update_user_meta( username_exists( $name ), 'locale', 'en_US' );
}

$suffix = strtolower( wp_generate_password( 12, false ) );
$base = time() - 120;
$contact = array(
	'email' => "family-$suffix@example.invalid",
	'phone' => '512' . sprintf( '%06d', random_int( 0, 999999 ) ),
	'first_name' => 'Alicja',
	'last_name' => 'Przykładowa-' . $suffix,
	'address_1' => 'Testowa ' . random_int( 100000, 999999 ),
	'city' => 'Warszawa',
	'country' => 'PL',
	'postcode' => '01-234',
);
$make = static fn( array $billing, int $offset, string $status = 'completed', int $user = 0 ): WC_Order =>
	crw_order( array( 'date' => $base + $offset, 'status' => $status, 'user' => $user, 'billing' => $billing ) );

$legacy = $make( $contact, -140 * DAY_IN_SECONDS );
$legacy_notes = array(
	'Sprawa gwarancyjna: sprzedawca chce porównać opis uszkodzenia ze wcześniejszym zgłoszeniem.',
	'Order status changed from Processing to Completed.',
	'Payment to be made upon delivery. Order status changed from Pending payment to Processing.',
	'Stock levels reduced: Produkt testowy (rodzaj) — Wariant (SKU_TEST) -6&rarr;-26',
	'Order status changed from checkout-draft to Pending payment.',
);
foreach ( $legacy_notes as $note ) {
	$legacy->add_order_note( $note, 0, true );
}
$recorded = $make( $contact, -110 * DAY_IN_SECONDS, 'cancelled' );
crw_assert( true === Records::add_event( $recorded->get_id(), 'failed_delivery', "Klient odmówił odbioru po kontakcie z kurierem.\nPrzesyłka wróciła do magazynu." ), 'structured issue fixture' );
$modern = $make( $contact, -50 );
crw_native_ajax( $modern->get_id(), "Klient przesłał informacje o gwarancji.\nSprawdzić dokumentację." );
$modern->add_order_note( 'Order status changed from Processing to Completed.', 0, true, array( 'note_group' => 'order_update' ) );
$modern->add_order_note(
	$capture
		? 'Sprzedawca potwierdził przyjęcie zgłoszenia. Oczekuje na dokumentację.'
		: '<p>Treść do odczytu</p><img src="https://example.invalid/crw-pixel.png"><script>window.crwExecuted = true</script><a href="javascript:alert(1)">tekst</a>'
);
$modern->add_order_note( 'Public note must stay out of the CRW panel.', 1 );
$make( array_replace( $contact, array( 'email' => '', 'phone' => '' ) ), -40 );
$make( array_replace( $contact, array( 'email' => "other-$suffix@example.invalid", 'phone' => '' ) ), -30 );
$return = $make( $contact, 10, 'processing' );

$plain_contact = array(
	'email' => "return-$suffix@example.invalid",
	'country' => 'PL',
	'phone' => '536' . sprintf( '%06d', random_int( 0, 999999 ) ),
);
$plain1 = $make( $plain_contact, -110 * DAY_IN_SECONDS );
$plain1->add_order_note( 'Ustalono własny termin dostawy. Wcześniejsze zamówienie zrealizowane.' );
$plain = $make( $plain_contact, 20, 'processing' );
$empty = $make( array( 'email' => "empty-$suffix@example.invalid" ), 30, 'processing' );

$remote_contact = array( 'email' => "remote-$suffix@example.invalid", 'country' => 'PL', 'phone' => '502' . sprintf( '%06d', random_int( 0, 999999 ) ) );
$remote_old = $make( $remote_contact, -490 * DAY_IN_SECONDS, 'cancelled' );
crw_assert( true === Records::add_event( $remote_old->get_id(), 'failed_delivery' ), 'off-page issue fixture' );
$remote = $make( $remote_contact, 40, 'processing' );

$account = wp_create_user( 'paging_' . $suffix, wp_generate_password( 20 ), "paging-$suffix@example.invalid" );
crw_assert( is_int( $account ), 'non-staff hot account' );
$shared = array( 'email' => "paging-$suffix@example.invalid" );
$paging_history = array();
for ( $i = 0; $i < 24; ++$i ) {
	$earlier = $make( $shared, -450 + $i, 'completed', $account );
	$paging_history[] = $earlier->get_id();
	if ( 23 === $i ) {
		$earlier->add_order_note( 'Private note reached after the first empty notes page.' );
		for ( $n = 0; $n < 41; ++$n ) {
			$earlier->add_order_note( "Public paging fixture $n.", 1 );
		}
	}
}
$limited_paging = $make( $shared, 4, 'processing', $account );
$paging = $make( $shared, 5, 'processing', $account );

$data = array(
	'mode' => $mode,
	'base' => home_url(),
	'empty' => $empty->get_id(),
	'plain' => $plain->get_id(),
	'plain_earlier' => $plain1->get_id(),
	'return' => $return->get_id(),
	'recorded' => $recorded->get_id(),
	'modern' => $modern->get_id(),
	'legacy' => $legacy->get_id(),
	'remote' => $remote->get_id(),
	'remote_earlier' => $remote_old->get_id(),
	'remote_email' => $remote_contact['email'],
	'paging' => $paging->get_id(),
	'limited_paging' => $limited_paging->get_id(),
	'denied' => array( $recorded->get_id(), $legacy->get_id(), $remote_old->get_id() ),
	'denied_paging' => array_slice( $paging_history, -20 ),
);
update_option( 'crw_d_fixture', $data, false );
crw_drain();
echo wp_json_encode( $data ) . "\n";
