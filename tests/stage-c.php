<?php
/**
 * Synthetic Stage C tests against native WooCommerce, including authenticated HTTP.
 */

use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Maintenance;
use CustomerReliabilityForWooCommerce\NoteClassifier;
use CustomerReliabilityForWooCommerce\NoteOrigin;
use CustomerReliabilityForWooCommerce\Notes;
use CustomerReliabilityForWooCommerce\Privacy;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$mode = $args[0] ?? 'hpos';
$languages = 'locales' === ( $args[1] ?? '' );
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known storage mode' );
crw_storage( $mode );
crw_assert( ! is_wp_error( Settings::update( Settings::DEFAULTS ) ), 'set default settings' );
echo wp_json_encode( array( 'wordpress' => get_bloginfo( 'version' ), 'woo' => WC_VERSION, 'php' => PHP_VERSION, 'mode' => $mode, 'redis' => wp_using_ext_object_cache() ) ) . "\n";

$suffix = wp_generate_password( 12, false );
$email = "crw-c-$suffix@example.invalid";
$date = time() - DAY_IN_SECONDS;
$contact = array( 'email' => $email, 'phone' => '512' . sprintf( '%06d', random_int( 0, 999999 ) ), 'country' => 'PL', 'city' => 'Kraków', 'postcode' => '30-001', 'address_1' => 'Synthetic ' . random_int( 100000, 999999 ), 'first_name' => 'Test', 'last_name' => $suffix );
$fixture = array( 'billing' => $contact, 'date' => $date );
$anchor = crw_order( array_replace( $fixture, array( 'date' => $date + 100 ) ) );
$reference = crw_order( array_replace( $fixture, array( 'status' => 'pending' ) ) );

function crw_note_scope( int $anchor, int $limit = 40, ?int $before = null ): array {
	$history = Notes::history( $anchor, 20, null, $limit, $before );
	crw_assert( ! is_wp_error( $history ), is_wp_error( $history ) ? $history->get_error_code() : 'history details' );
	return $history;
}

function crw_classifications( int $anchor ): array {
	return array_column( crw_note_scope( $anchor )['notes']['strong'], 'origin', 'id' );
}

$reference_ids = array();
crw_case( '#7966 flows through native AJAX, COD, stock and manual metabox in completed order', static function () use ( $reference, $anchor, &$reference_ids ): void {
	$id = $reference->get_id();
	$product = new WC_Product_Simple();
	$product->set_name( 'Synthetic stock product' );
	$product->set_regular_price( '10' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( 50 );
	$product->save();
	$reference->add_product( $product );
	$reference->set_payment_method( 'cod' );
	$reference->calculate_totals();
	$reference->save();
	foreach ( wc_get_order_notes( array( 'order_id' => $id ) ) as $initial ) {
		wc_delete_order_note( $initial->id );
	}
	$draft = $reference->add_order_note( 'Order status changed from checkout-draft to Pending payment.' );
	(new WC_Gateway_COD())->process_payment( $id );
	crw_same( 49, (int) wc_get_product( $product->get_id() )->get_stock_quantity(), 'real decrement' );
	$manual = crw_native_ajax( $id, 'Syntetyczna notatka dotycząca sprawy gwarancyjnej.' );
	$_POST['order_status'] = 'wc-completed';
	$_POST['_payment_method'] = 'cod';
	$created = $reference->get_date_created()->getTimestamp();
	$_POST['order_date'] = wp_date( 'Y-m-d', $created );
	$_POST['order_date_hour'] = wp_date( 'H', $created );
	$_POST['order_date_minute'] = wp_date( 'i', $created );
	$_POST['order_date_second'] = wp_date( 's', $created );
	try {
		WC_Meta_Box_Order_Data::save( $id );
	} finally {
		unset( $_POST['order_status'], $_POST['_payment_method'], $_POST['order_date'], $_POST['order_date_hour'], $_POST['order_date_minute'], $_POST['order_date_second'] );
	}
	wp_cache_flush_runtime();
	crw_same( 'completed', wc_get_order( $id )->get_status(), 'source remains completed' );
	$original = wc_get_order_notes( array( 'order_id' => $id ) );
	crw_same( 5, count( $original ), 'exact five reference notes' );
	$status = $original[0]->id;
	crw_same( get_comment( $status )->comment_author, get_comment( $manual )->comment_author, 'status and manual note have the same author' );
	crw_same( get_comment( $status )->comment_author_email, get_comment( $manual )->comment_author_email, 'same author email' );
	$reference_ids = array( $manual, $status, $original[2]->id, $original[3]->id, $draft );
	crw_drain();
	$actual = crw_classifications( $anchor->get_id() );
	crw_same( array( NoteClassifier::MANUAL, NoteClassifier::ROUTINE, NoteClassifier::ROUTINE, NoteClassifier::ROUTINE, NoteClassifier::POSSIBLE ), array_map( static fn( int $note ): string => $actual[$note], $reference_ids ), 'new classifications leave manual and unmarked draft visible' );
	crw_same( NoteOrigin::NATIVE, get_comment_meta( $manual, Resources::NOTE_ORIGIN, true ), 'native form marker persisted' );
} );

crw_case( 'historical #7966 without any marker or group leaves all five notes visible', static function () use ( $reference, $anchor, $reference_ids, $fixture ): void {
	crw_same( 5, count( $reference_ids ), 'new reference fixture produced five originals' );
	$historical = crw_order( array_replace( $fixture, array( 'status' => 'completed', 'date' => time() - 3 * DAY_IN_SECONDS ) ) );
	$ids = array();
	foreach ( $reference_ids as $note_id ) {
		$original = (array) get_comment( $note_id );
		unset( $original['comment_ID'] );
		$original['comment_post_ID'] = $historical->get_id();
		$ids[] = wp_insert_comment( $original );
	}
	crw_drain();
	$actual = crw_classifications( $anchor->get_id() );
	crw_same( array( NoteClassifier::UNKNOWN, NoteClassifier::POSSIBLE, NoteClassifier::POSSIBLE, NoteClassifier::POSSIBLE, NoteClassifier::POSSIBLE ), array_map( static fn( int $note ): string => $actual[$note], $ids ), 'no group means no automatic collapse' );
	crw_same( 'completed', wc_get_order( $reference->get_id() )->get_status(), 'reference order unchanged' );
} );

crw_case( 'native public, nested and PHP notes are never marked and invalid nonce is rejected', static function () use ( $reference, $anchor ): void {
	$id = $reference->get_id();
	$public = crw_native_ajax( $id, 'CRW synthetic public note.', 'customer' );
	$custom_type = crw_native_ajax( $id, 'CRW synthetic unknown form option.', 'private' );
	$outer = crw_native_ajax( $id, 'CRW synthetic outer note.' );
	$failed_marker = crw_native_ajax( $id, 'CRW synthetic marker write failure.' );
	$php = $reference->add_order_note( 'CRW synthetic PHP note.', 0, true );
	$request = new WP_REST_Request( 'POST', '/wc/v3/orders/' . $id . '/notes' );
	$request->set_param( 'note', 'CRW synthetic API note.' );
	$rest = rest_do_request( $request );
	crw_same( 201, $rest->get_status(), 'native WooCommerce REST note created' );
	$rest_method = $rest->get_data()['id'];
	crw_native_ajax( $id, 'CRW synthetic invalid note.', '', false );
	wp_cache_flush_runtime();
	$all = array_column( wc_get_order_notes( array( 'order_id' => $id, 'limit' => 40 ) ), 'id', 'content' );
	$nested = $all['CRW synthetic nested note.'] ?? null;
	crw_assert( $nested && ! isset( $all['CRW synthetic invalid note.'] ), 'nested stored, invalid absent' );
	foreach ( array( $nested, $public, $php, $rest_method, $custom_type, $failed_marker ) as $untagged ) {
		crw_same( array(), get_comment_meta( $untagged, Resources::NOTE_ORIGIN, false ), 'only the direct private AJAX path is marked' );
	}
	$actual = crw_classifications( $anchor->get_id() );
	crw_same( NoteClassifier::MANUAL, $actual[$outer], 'outer is manually confirmed' );
	crw_same( NoteClassifier::UNKNOWN, $actual[$nested], 'nested remains visible' );
	crw_same( NoteClassifier::UNKNOWN, $actual[$failed_marker], 'native note survives a blocked marker write' );
	crw_assert( ! isset( $actual[$public] ), 'customer content excluded' );
} );

crw_case( 'metadata conflicts, text lookalikes, prefixes, errors, XSS and note keyset', static function () use ( $reference, $anchor ): void {
	$template = 'Order status changed from Processing to Completed.';
	$manual = crw_native_ajax( $reference->get_id(), $template );
	$guess = $reference->add_order_note( $template );
	$prefix = $reference->add_order_note( 'Merchant context. ' . $template, 0, false, array( 'note_group' => 'order_update' ) );
	$error = $reference->add_order_note( $template, 0, false, array( 'note_group' => 'error' ) );
	$group = $reference->add_order_note( $template, 0, false, array( 'note_group' => 'extension_group' ) );
	$zero = $reference->add_order_note( 'Private explicit zero.' );
	add_comment_meta( $zero, 'is_customer_note', '0' );
	$odd = $reference->add_order_note( 'Customer visibility is ambiguous.' );
	add_comment_meta( $odd, 'is_customer_note', 'false' );
	$conflict = crw_native_ajax( $reference->get_id(), 'Conflicting visibility on historical import.' );
	add_comment_meta( $conflict, 'is_customer_note', '0' );
	add_comment_meta( $conflict, 'is_customer_note', '1' );
	$raw = '<strong>Treść</strong><a href="javascript:alert(1)" onclick="alert(1)">link</a><script>alert(1)</script>';
	$xss = $reference->add_order_note( $raw );
	$history = crw_note_scope( $anchor->get_id() );
	$actual = array_column( $history['notes']['strong'], 'origin', 'id' );
	foreach ( array( $manual => NoteClassifier::MANUAL, $guess => NoteClassifier::POSSIBLE, $prefix => NoteClassifier::UNKNOWN, $error => NoteClassifier::UNKNOWN, $group => NoteClassifier::POSSIBLE, $zero => NoteClassifier::UNKNOWN ) as $id => $expected ) {
		crw_same( $expected, $actual[$id], "expected provenance for note $id" );
	}
	crw_assert( ! isset( $actual[$odd] ) && ! isset( $actual[$conflict] ), 'malformed and contradictory visibility excluded' );
	$safe = array_column( $history['notes']['strong'], 'content', 'id' )[$xss];
	crw_assert( str_contains( $safe, '<strong>Treść</strong>' ) && ! preg_match( '/javascript:|onclick=|<script/', $safe ), 'safe original-language HTML' );
	crw_same( $raw, get_comment( $xss )->comment_content, 'source note untouched' );
	$first = crw_note_scope( $anchor->get_id(), 2 );
	$second = crw_note_scope( $anchor->get_id(), 2, $first['note_next'] );
	crw_assert( $first['note_more'] && $second['note_next'] < $first['note_next'], 'strict keyset advances across excluded customer notes' );
	crw_same( array(), array_intersect( array_column( $first['notes']['strong'], 'id' ), array_column( $second['notes']['strong'], 'id' ) ), 'no duplicate notes between pages' );
} );

if ( $languages ) {
	crw_case( 'Polish, English and Arabic templates follow local Woo catalogs across locale changes', static function () use ( $anchor, $reference ): void {
		$ids = array();
		$request_locale = determine_locale();
		foreach ( array( 'pl_PL', 'ar' ) as $locale ) {
			$switched = switch_to_locale( $locale );
			crw_assert( $switched || determine_locale() === $locale, "installed locale $locale" );
			try {
				$translated = __( 'Order status changed from %1$s to %2$s.', 'woocommerce' );
				crw_assert( $translated !== 'Order status changed from %1$s to %2$s.', 'catalog translation is present' );
				$text = sprintf( $translated, wc_get_order_status_name( 'processing' ), wc_get_order_status_name( 'completed' ) );
				$ids[] = $reference->add_order_note( $text, 0, false, array( 'note_group' => 'order_update' ) );
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}
		crw_same( $request_locale, determine_locale(), 'request locale restored' );
		$actual = crw_classifications( $anchor->get_id() );
		foreach ( $ids as $id ) {
			crw_same( NoteClassifier::ROUTINE, $actual[$id], 'catalog available in another locale' );
		}
	} );
}

crw_case( 'custom localized labels, reordered placeholders and unavailable translations', static function () use ( $anchor, $reference ): void {
	$custom = static function ( array $statuses ): array {
		$statuses['wc-processing'] = 'In Bearbeitung';
		$statuses['wc-completed'] = 'Abgeschlossen';
		return $statuses;
	};
	$format = static fn( string $translation, string $text, string $domain ): string => 'woocommerce' === $domain && 'Order status changed from %1$s to %2$s.' === $text
		? 'Neuer Status %2$s, alter Status %1$s.' : $translation;
	add_filter( 'wc_order_statuses', $custom );
	add_filter( 'gettext_woocommerce', $format, 10, 3 );
	try {
		$note = $reference->add_order_note( 'Neuer Status Abgeschlossen, alter Status In Bearbeitung.', 0, false, array( 'note_group' => 'order_update' ) );
		crw_same( NoteClassifier::ROUTINE, crw_classifications( $anchor->get_id() )[$note], 'positional translation with nondefault labels' );
	} finally {
		remove_filter( 'wc_order_statuses', $custom );
		remove_filter( 'gettext_woocommerce', $format, 10 );
	}
	crw_same( NoteClassifier::UNKNOWN, crw_classifications( $anchor->get_id() )[$note], 'unknown old catalog leaves original visible' );
} );

crw_case( 'optional event edits preserve registration and never alter native orders or notes', static function () use ( $anchor, $reference ): void {
	$id = $reference->get_id();
	$note_count = count( wc_get_order_notes( array( 'order_id' => $id ) ) );
	crw_same( array(), Records::events( $id ), 'completed order starts unmarked' );
	crw_same( true, Records::add_event( $id, 'failed_delivery' ), 'event added' );
	crw_same( false, Records::add_event( $id, 'failed_delivery' ), 'duplicate forbidden' );
	crw_same( true, Records::add_event( $id, 'no_contact' ), 'different event coexists' );
	$date = array_column( Records::events( $id ), 'registered_gmt', 'code' )['failed_delivery'];
	crw_same( true, Records::change_event( $id, 'failed_delivery', 'cancelled_after_confirmation' ), 'event corrected' );
	crw_same( $date, array_column( Records::events( $id ), 'registered_gmt', 'code' )['cancelled_after_confirmation'], 'clock preserved' );
	crw_same( true, Records::remove_event( $id, 'no_contact' ), 'event removed' );
	crw_same( array( 'cancelled_after_confirmation' ), array_column( crw_note_scope( $anchor->get_id() )['events_by_order'][$id], 'code' ), 'event is on authorized history page' );
	crw_same( true, History::summaries( array( $anchor ), array( $reference ) )[$anchor->get_id()]['has_strong_with_event'], 'scoped list reports an event without loading note content' );
	crw_same( 'completed', wc_get_order( $id )->get_status(), 'native status unchanged' );
	crw_same( $note_count, count( wc_get_order_notes( array( 'order_id' => $id ) ) ), 'no duplicate Woo note' );
} );

crw_case( 'undirected pair correction works in both APIs and does not propagate', static function () use ( $anchor, $reference, $fixture ): void {
	$third = crw_order( array_replace( $fixture, array( 'date' => time() - 4 * DAY_IN_SECONDS ) ) );
	crw_drain();
	$a = $anchor->get_id();
	$b = $reference->get_id();
	$c = $third->get_id();
	crw_same( true, Records::set_pair_excluded( $a, $b, true ), 'pair excluded in descending ID order' );
	crw_same( false, Records::set_pair_excluded( $b, $a, true ), 'same pair in reverse is idempotent' );
	$history = crw_note_scope( $a );
	crw_assert( ! in_array( $b, array_column( $history['strong'], 'id' ), true ) && ! isset( $history['events_by_order'][$b] ), 'pair hidden from details and events' );
	crw_assert( in_array( $c, array_column( $history['strong'], 'id' ), true ), 'A–C retained' );
	crw_assert( in_array( $c, array_column( History::page( $b )['strong'], 'id' ), true ), 'B–C retained' );
	crw_same( false, History::summaries( array( $anchor ), array( $reference ) )[$a]['has_strong'], 'pair exclusion affects list summary' );
	crw_same( false, History::summaries( array( $anchor ), array( $reference ) )[$a]['has_strong_with_event'], 'excluded pair event cannot create a list badge' );
	crw_same( true, History::summaries( array( $anchor ), array( $third ) )[$a]['has_strong'], 'another pair available in list' );
	crw_same( true, Records::set_pair_excluded( $b, $a, false ), 'restore in reversed direction' );
	crw_same( true, History::summaries( array( $anchor ), array( $reference ) )[$a]['has_strong'], 'list reports restored matching' );
} );

crw_case( 'weak notes keep separate probable and possible context', static function () use ( $anchor, $fixture, $contact ): void {
	$probable = crw_order( array_replace( $fixture, array( 'billing' => array_replace( $contact, array( 'email' => '', 'phone' => '' ) ) ) ) );
	$possible = crw_order( array_replace( $fixture, array( 'billing' => array_replace( $contact, array( 'email' => 'different-account@example.invalid', 'phone' => '' ) ) ) ) );
	$first = $probable->add_order_note( 'Synthetic probable history; separate from confirmed orders.' );
	$second = $possible->add_order_note( 'Synthetic possible history; separate from confirmed orders.' );
	crw_drain();
	$notes = crw_note_scope( $anchor->get_id() )['notes'];
	crw_assert( in_array( $first, array_column( $notes['probable'], 'id' ), true ), 'probable note stays in its own bucket' );
	crw_assert( in_array( $second, array_column( $notes['possible'], 'id' ), true ), 'possible note stays in its own bucket' );
	crw_same( array(), array_intersect( array( $first, $second ), array_column( $notes['strong'], 'id' ) ), 'weak notes cannot enter confirmed history' );
} );

crw_case( 'operator and per-order authorization protect notes, events, and both pair sides', static function () use ( $anchor, $reference, $crw_operator ): void {
	$id = $reference->get_id();
	wp_set_current_user( 0 );
	try {
		crw_assert( is_wp_error( Notes::history( $anchor->get_id() ) ) && is_wp_error( Records::events( $id ) ) && is_wp_error( Records::add_event( $id, 'other_issue' ) ), 'anonymous reads and writes denied' );
		crw_same( array(), Privacy::export( 'synthetic@example.invalid' )['data'], 'anonymous exporter does not disclose' );
	} finally {
		wp_set_current_user( $crw_operator->ID );
	}
	$restrict = static fn( array $caps, string $cap, int $user, array $params ): array => in_array( $cap, array( 'edit_post', 'edit_shop_order' ), true ) && $id === (int) ( $params[0] ?? 0 ) ? array( 'do_not_allow' ) : $caps;
	add_filter( 'map_meta_cap', $restrict, 100, 4 );
	try {
		crw_assert( ! in_array( $id, array_column( crw_note_scope( $anchor->get_id() )['notes']['strong'], 'order_id' ), true ), 'unauthorized candidate notes omitted' );
		crw_assert( is_wp_error( Records::events( $id ) ) && is_wp_error( Records::remove_event( $id, 'cancelled_after_confirmation' ) ), 'event read and write denied' );
		crw_assert( is_wp_error( Records::set_pair_excluded( $anchor->get_id(), $id, true ) ), 'second pair order also requires permission' );
	} finally {
		remove_filter( 'map_meta_cap', $restrict, 100 );
	}
} );

crw_case( 'independent retention hides expired events, markers and corrections before cleanup', static function () use ( $anchor, $reference, $reference_ids, $fixture ): void {
	global $wpdb;
	$id = $reference->get_id();
	$manual = $reference_ids[0];
	$older = crw_order( array_replace( $fixture, array( 'date' => strtotime( '-30 months' ) ) ) );
	crw_same( true, Records::add_event( $older->get_id(), 'other_issue' ), 'new event on old order allowed' );
	crw_assert( ! isset( crw_note_scope( $anchor->get_id() )['events_by_order'][$older->get_id()] ), 'old order cannot bypass history cutoff' );
	crw_same( true, Records::set_pair_excluded( $anchor->get_id(), $id, true ), 'temporary pair fixture' );
	$past = gmdate( 'Y-m-d H:i:s', strtotime( '-25 months' ) );
	$wpdb->update( $wpdb->prefix . Resources::RECORDS, array( 'created_gmt' => $past ), array( 'order_id' => $id ) );
	$wpdb->update( $wpdb->prefix . Resources::RECORDS, array( 'created_gmt' => $past ), array( 'related_order_id' => $id, 'kind' => Records::PAIR ) );
	$wpdb->update( $wpdb->comments, array( 'comment_date_gmt' => $past ), array( 'comment_ID' => $manual ) );
	clean_comment_cache( $manual );
	crw_assert( ! is_wp_error( Settings::update( array( 'correction_months' => 12, 'note_origin_months' => 12 ) ) ), 'independent windows saved' );
	crw_same( array(), Records::events( $id ), 'event expires from independent registration date' );
	crw_same( NoteClassifier::UNKNOWN, crw_classifications( $anchor->get_id() )[$manual], 'expired provenance degrades and correction is already inactive' );
	crw_same( NoteOrigin::NATIVE, get_comment_meta( $manual, Resources::NOTE_ORIGIN, true ), 'origin still on disk before worker' );
	for ( $i = 0; $i < 30 && get_comment_meta( $manual, Resources::NOTE_ORIGIN, true ); ++$i ) {
		Worker::tick();
	}
	crw_same( '', get_comment_meta( $manual, Resources::NOTE_ORIGIN, true ), 'bounded maintenance physically removed marker' );
	crw_assert( get_comment( $manual ) instanceof WP_Comment, 'native note still exists' );
	crw_same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id=%d OR related_order_id=%d', $wpdb->prefix . Resources::RECORDS, $id, $id ) ), 'expired events and pairs removed from disk' );
	crw_assert( ! is_wp_error( Settings::update( Settings::DEFAULTS ) ), 'default windows restored' );
} );

crw_case( 'WordPress export and erasure isolate registered, guest, shared contacts and operators across pages', static function () use ( $contact, $suffix, $crw_operator ): void {
	$guest_email = "privacy-guest-$suffix@example.invalid";
	$user_email  = "privacy-account-$suffix@example.invalid";
	$account = wp_create_user( "crw-c-$suffix", wp_generate_password( 20 ), $user_email );
	crw_assert( is_int( $account ), 'registered fixture exists' );
	$owned = crw_order( array( 'user' => $account, 'billing' => array_replace( $contact, array( 'email' => "older-$suffix@example.invalid" ) ) ) );
	$guest = crw_order( array( 'billing' => array_replace( $contact, array( 'email' => $guest_email ) ) ) );
	$same_email = crw_order( array( 'user' => $account, 'billing' => array( 'email' => $guest_email ) ) );
	$other = crw_order( array( 'billing' => array_replace( $contact, array( 'email' => "privacy-other-$suffix@example.invalid" ) ) ) );
	$sensitive = crw_native_ajax( $guest->get_id(), 'Synthetic private provenance, do not export this text.' );
	$guest_ids = array( $guest->get_id() );
	for ( $i = 0; $i < 11; ++$i ) {
		$order = crw_order( array( 'billing' => array( 'email' => $guest_email ) ) );
		$guest_ids[] = $order->get_id();
	}
	foreach ( array_merge( $guest_ids, array( $owned->get_id(), $other->get_id(), $same_email->get_id() ) ) as $id ) {
		crw_same( true, Records::add_event( $id, 'other_issue' ), 'privacy event recorded' );
	}
	crw_same( true, Records::set_pair_excluded( $other->get_id(), $guest->get_id(), true ), 'guest is higher or lower side of pair as normalized' );
	$exps = apply_filters( 'wp_privacy_personal_data_exporters', array() );
	$eras = apply_filters( 'wp_privacy_personal_data_erasers', array() );
	crw_same( 'customer-reliability-for-woocommerce', array_key_first( $eras ), 'derived eraser runs before Woo source data erasure' );
	$export = $exps['customer-reliability-for-woocommerce']['callback'];
	$erase = $eras['customer-reliability-for-woocommerce']['callback'];
	$export_id = wp_create_user_request( $guest_email, 'export_personal_data', array(), 'confirmed' );
	$erase_id = wp_create_user_request( $guest_email, 'remove_personal_data', array(), 'confirmed' );
	crw_assert( is_int( $export_id ) && is_int( $erase_id ), 'native confirmed privacy requests' );
	$export_index = array_search( 'customer-reliability-for-woocommerce', array_keys( $exps ), true ) + 1;
	$privacy_ajax = static function ( string $operation, int $request, int $index, int $page ): array {
		$index_key = 'export' === $operation ? 'exporter' : 'eraser';
		$reply = crw_ajax(
			array( 'action' => "wp-privacy-$operation-personal-data", 'id' => $request, $index_key => $index, 'page' => $page ),
			"wp-privacy-$operation-personal-data-$request"
		);
		$data = json_decode( $reply, true, 512, JSON_THROW_ON_ERROR );
		crw_assert( $data['success'] ?? false, "native WordPress privacy AJAX failed for $operation page $page: " . wp_json_encode( $data['data'] ?? null ) );
		return $data['data'];
	};
	$page1 = $privacy_ajax( 'export', $export_id, $export_index, 1 );
	$page2 = $privacy_ajax( 'export', $export_id, $export_index, 2 );
	crw_assert( ! $page1['done'] && $page2['done'], 'real export drives bounded pages' );
	$all = array_merge( $page1['data'], $page2['data'] );
	crw_same( array_map( static fn( int $id ): string => "custrefo-order-$id", $guest_ids ), array_column( $all, 'item_id' ), 'all and only guest-owned order IDs' );
	$json = wp_json_encode( $all );
	crw_assert( ! str_contains( $json, 'do not export this text' ) && ! str_contains( $json, Worker::key() ), 'export has no raw note or key' );
	crw_same( array( 'custrefo-order-' . $owned->get_id(), 'custrefo-order-' . $same_email->get_id() ), array_column( $export( $user_email )['data'], 'item_id' ), 'account matches native ID even with different billing email' );
	crw_same( array(), $export( $crw_operator->user_email )['data'], 'only acting as operator creates no personal CRW record' );
	crw_same( false, $erase( $crw_operator->user_email )['items_removed'], 'operator-only request has no records to erase' );
	$erased1 = $privacy_ajax( 'erase', $erase_id, 1, 1 );
	$erased2 = $privacy_ajax( 'erase', $erase_id, 1, 2 );
	wp_cache_flush_runtime();
	crw_assert( ! $erased1['done'] && $erased2['done'] && $erased1['items_removed'] && $erased2['items_removed'] && $erased2['items_retained'], 'eraser progress and ID-only retention' );
	crw_assert( get_comment( $sensitive ) && ! get_comment_meta( $sensitive, Resources::NOTE_ORIGIN, true ), 'only marker erased from native note' );
	crw_same( 0, Records::correction_count( $other->get_id(), Settings::get() ), 'pair removed even when erased order is second side' );
	crw_same( array( 'other_issue' ), array_column( Records::events( $other->get_id() ), 'code' ), 'shared contact does not erase unrelated order' );
	crw_same( array( 'other_issue' ), array_column( Records::events( $same_email->get_id() ), 'code' ), 'same email on another account is outside guest scope' );
	crw_assert( $erase( $user_email )['items_removed'] && is_wp_error( Records::add_event( $owned->get_id(), 'no_contact' ) ), 'registered data erased and new writes fenced' );
} );

crw_case( 'native Woo anonymity fences stale publishers and hard deletion removes either pair side', static function () use ( $fixture ): void {
	$first = crw_order( $fixture );
	$second = crw_order( $fixture );
	$third = crw_order( $fixture );
	$id = $second->get_id();
	Records::set_pair_excluded( $first->get_id(), $id, true );
	Records::add_event( $id, 'other_issue' );
	$marker = crw_native_ajax( $id, 'Synthetic marker awaiting anonymization.' );
	crw_drain();
	$stale = Index::projection( $id );
	$before_woo = static function () use ( $marker ): void {
		crw_assert( get_comment( $marker ) && ! get_comment_meta( $marker, Resources::NOTE_ORIGIN, true ), 'CRW only strips marker before Woo handles original notes' );
	};
	add_action( 'woocommerce_privacy_before_remove_order_personal_data', $before_woo, 20 );
	try {
		WC_Privacy_Erasers::remove_order_personal_data( $second );
	} finally {
		remove_action( 'woocommerce_privacy_before_remove_order_personal_data', $before_woo, 20 );
	}
	crw_same( array( $id ), Index::excluded( array( $id ) ), 'native privacy hook publishes exclusion' );
	crw_same( false, Index::publish( $id, $stale['revision'], Worker::status()['generation'], $stale['created_gmt'], array( 1 => array( str_repeat( 'ab', 32 ) ) ) ), 'concurrently captured revision cannot publish after erasure' );
	crw_same( 0, Records::correction_count( $first->get_id(), Settings::get() ), 'native anonymization removed pair' );
	crw_assert( ! get_comment( $marker ), 'native WooCommerce eraser owns the separate removal of its source note' );
	Records::set_pair_excluded( $first->get_id(), $third->get_id(), true );
	$third->delete( true );
	crw_same( 0, Records::correction_count( $first->get_id(), Settings::get() ), 'native delete removes pair record' );
	Worker::request_rebuild();
	crw_drain();
	crw_same( array( $id ), Index::excluded( array( $id ) ), 'explicit rebuild preserves exclusion' );
} );

crw_done();
