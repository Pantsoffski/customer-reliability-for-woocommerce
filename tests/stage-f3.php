<?php
/** Exact package upgrade, directional history and private event coverage. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\EventCategories;
use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Maintenance;
use CustomerReliabilityForWooCommerce\Notes;
use CustomerReliabilityForWooCommerce\Privacy;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

global $wpdb;
$phase = $args[0] ?? '';
$mode = $args[1] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic store mode' );
crw_storage( $mode );
$path = '/tmp/crw-f3-upgrade-' . $mode . '.json';
$snapshot = static function () use ( $wpdb ): string {
	$data = array_map( 'get_option', array( Resources::KEY, Resources::STATE, Resources::SETTINGS, Resources::REPAIR ) );
	foreach ( array( Resources::ORDERS, Resources::TOKENS ) as $table ) {
		$data[] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY order_id', $wpdb->prefix . $table ), ARRAY_N );
	}
	$data[] = $wpdb->get_results( $wpdb->prepare( 'SELECT record_id,order_id,related_order_id,kind,variant,created_gmt FROM %i ORDER BY record_id', $wpdb->prefix . Resources::RECORDS ), ARRAY_N );
	return hash( 'sha256', serialize( $data ) );
};

if ( 'before' === $phase ) {
	crw_case( 'The active 0.4.1 ZIP holds migrated delivery dates, privacy, corrections and a partial generation', static function () use ( $path, $snapshot, $wpdb ): void {
		crw_same( 4, Schema::VERSION, 'legacy runtime' );
		for ( $i = 0; $i < 9; ++$i ) {
			$orders[] = crw_order( array( 'billing' => array( 'email' => "f3-upgrade-$i@example.invalid" ) ) )->get_id();
		}
		crw_same( true, Records::add_event( $orders[0], 'failed_delivery' ), 'native event row' );
		$table = $wpdb->prefix . Resources::RECORDS;
		$first = gmdate( 'Y-m-d H:i:s', strtotime( '-13 months' ) );
		$second = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$wpdb->update( $table, array( 'created_gmt' => $first, 'variant' => 1 ), array( 'order_id' => $orders[0], 'kind' => 'failed_delivery' ) );
		$wpdb->insert( $table, array( 'order_id' => $orders[0], 'kind' => 'failed_delivery', 'variant' => 2, 'created_gmt' => $second ) );
		crw_same( true, Records::set_pair_excluded( $orders[1], $orders[2], true ), 'correction exists' );
		Privacy::erase_order( $orders[3], true );
		$note = crw_native_ajax( $orders[0], 'Native private note for the F3 upgrade.' );
		crw_drain();
		crw_assert( Worker::request_rebuild() && Worker::tick( 3 ), 'persist progress before upgrade' );
		crw_assert( ! Worker::status()['complete'], 'partial generation' );
		file_put_contents( $path, wp_json_encode( array( 'order' => $orders[0], 'dates' => array( $first, $second ), 'note' => $note, 'marker' => get_comment_meta( $note, Resources::NOTE_ORIGIN, true ), 'snapshot' => $snapshot() ) ) );
	} );
	crw_done();
	return;
}

if ( 'after' === $phase ) {
	crw_case( 'The schema 5 upgrade preserves precise index state, events, settings, notes and the erasure fence', static function () use ( $path, $snapshot ): void {
		$old = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
		crw_same( 5, Schema::VERSION, 'new runtime' );
		crw_same( $old['snapshot'], $snapshot(), 'exact legacy state and rows' );
		crw_same( $old['marker'], get_comment_meta( $old['note'], Resources::NOTE_ORIGIN, true ), 'manual origin preserved' );
		crw_same( $old['dates'], array_values( Records::events( $old['order'] )[0]['dates'] ), 'both expiry clocks preserved' );
		crw_same( '', Records::events( $old['order'] )[0]['description'], 'old rows are editable without text' );
		crw_same( true, Records::change_event( $old['order'], 'failed_delivery', 'failed_delivery', 'Description added after upgrade.' ), 'old event can be edited' );
		update_option( Resources::SCHEMA, 4, false );
		crw_assert( Schema::ensure(), 'replay after DDL but before version checkpoint' );
		$event = Records::events( $old['order'] )[0];
		crw_same( $old['dates'], array_values( $event['dates'] ), 'replayed schema preserves both dates' );
		crw_same( 'Description added after upgrade.', $event['description'], 'replayed schema preserves descriptions' );
	} );
	crw_done();
	return;
}

if ( str_starts_with( $phase, 'extension-' ) ) {
	crw_case( $phase, static function () use ( $phase, $wpdb ): void {
		$code = 'f3-lab:handover';
		$kind = substr( $phase, strlen( 'extension-' ) );
		$extension_mode = match ( $kind ) {
			'add', 'again' => 'on',
			'remove', 'expire' => 'off',
			default => $kind,
		};
		update_option( 'crw_f3_extension', $extension_mode, false );
		if ( 'add' === $kind ) {
			crw_same( array( 'failed_delivery', 'no_contact', 'cancelled_after_confirmation', 'other_issue', 'return_issue', $code ), array_keys( EventCategories::available() ), 'built-in and extension API' );
			crw_same( array( true, false, false, false ), $GLOBALS['crw_f3_registered'], 'duplicate, built-in and unsafe values refused' );
			$id = crw_order( array() )->get_id();
			crw_same( true, Records::add_event( $id, $code, 'Extension description.' ), 'available category accepts event' );
			update_option( 'crw_f3_extension_order', $id, false );
			return;
		}
		$id = (int) get_option( 'crw_f3_extension_order' );
		$event = Records::events( $id )[0];
		crw_same( 'Extension description.', $event['description'], 'stored description survives the extension state' );
		crw_same( 'again' === $kind, EventCategories::get( $code )['active'], 'safe reactivation and unknown fallback' );
		if ( 'conflict' === $kind ) {
			crw_same( false, $GLOBALS['crw_f3_registered'][0], 'retired ID cannot be rebound to a different meaning' );
		}
		if ( 'remove' === $kind ) {
			crw_same( true, Records::remove_event( $id, $code ), 'unavailable type can be removed' );
			crw_same( array(), Records::events( $id ), 'no orphan description' );
		}
		if ( 'expire' === $kind ) {
			$wpdb->update( $wpdb->prefix . Resources::RECORDS, array( 'created_gmt' => '2010-01-01 00:00:00' ), array( 'order_id' => $id, 'kind' => $code ) );
			Maintenance::tick( Settings::get(), microtime( true ) + 1 );
			crw_assert( ! $wpdb->get_var( $wpdb->prepare( 'SELECT record_id FROM %i WHERE order_id=%d AND kind=%s', $wpdb->prefix . Resources::RECORDS, $id, $code ) ), 'retention physically removes unavailable extension records' );
		}
	} );
	crw_done();
	return;
}

Settings::update( Settings::DEFAULTS );
$tag = strtolower( wp_generate_password( 12, false ) );
$email = "f3-$tag@example.invalid";
$contact = array( 'email' => $email, 'phone' => '572' . random_int( 100000, 999999 ), 'country' => 'PL', 'first_name' => 'Anna', 'last_name' => 'Przykładowa', 'address_1' => 'Testowa ' . random_int( 1000, 9999 ), 'city' => 'Warszawa', 'postcode' => '01-234' );
$time = time() - DAY_IN_SECONDS;
$later = crw_order( array( 'date' => $time, 'billing' => $contact, 'status' => 'cancelled' ) )->get_id();
$early = crw_order( array( 'date' => $time - 300 * DAY_IN_SECONDS, 'billing' => $contact, 'status' => 'completed' ) )->get_id();
$third = crw_order( array( 'date' => $time, 'billing' => $contact, 'status' => 'completed' ) )->get_id();
$probable = crw_order( array( 'date' => $time + 10, 'billing' => array_replace( $contact, array( 'email' => '', 'phone' => '' ) ) ) )->get_id();
$possible = crw_order( array( 'date' => $time + 20, 'billing' => array_replace( $contact, array( 'email' => 'other-' . $email, 'phone' => '' ) ) ) )->get_id();
Records::add_event( $later, 'cancelled_after_confirmation', 'Cancelled after confirming dispatch.' );
wc_get_order( $later )->add_order_note( 'Synthetic later private note.' );
crw_drain();

crw_case( 'Both directions use creation time, deterministic ties and separately authorized note/event pages', static function () use ( $early, $later, $third, $probable, $possible ): void {
	crw_assert( $early > $later, 'synthetic #8709 was created in storage after #11360' );
	crw_same( array( $early ), array_column( History::page( $later )['strong'], 'id' ), 'earlier order matches by date' );
	crw_same( array(), History::page( $early )['strong'], 'later records never enter earlier history' );
	$page = Notes::history( $early, 1, null, 40, null, true );
	crw_same( array( $later ), array_column( $page['strong'], 'id' ), 'first later order is nearest' );
	crw_same( 'Cancelled after confirming dispatch.', $page['events_by_order'][ $later ][0]['description'], 'later event details' );
	crw_assert( in_array( 'Synthetic later private note.', array_column( $page['notes']['strong'], 'content' ), true ), 'later note present' );
	crw_assert( is_wp_error( History::page( $early, 1, $page['next'] ) ), 'later cursor cannot be reused on earlier history' );
	crw_same( array( $third ), array_column( History::page( $early, 1, $page['next'], true )['strong'], 'id' ), 'chronological tie uses ID in forward pagination' );
	crw_same( array( $probable => 'probable', $possible => 'possible' ), array_column( History::page( $early, 20, null, true )['possible'], 'confidence', 'id' ), 'weak groups remain distinct' );
	crw_same( true, Records::set_pair_excluded( $early, $later, true ), 'exclude matching pair' );
	crw_assert( ! in_array( $later, array_column( History::page( $early, 20, null, true )['strong'], 'id' ), true ), 'later-direction exclusion' );
	crw_assert( ! in_array( $early, array_column( History::page( $later )['strong'], 'id' ), true ), 'earlier-direction exclusion' );
	Records::set_pair_excluded( $later, $early, false );
} );

crw_case( 'Descriptions are optional, sanitized plain text and limited to 1,000 Unicode code points', static function () use ( $later, $email ): void {
	$code = 'other_issue';
	$text = "Żółć 😀\n<b>Literal text</b> [example]";
	crw_same( true, Records::add_event( $later, $code ), 'empty description' );
	$date = array_column( Records::events( $later ), 'registered_gmt', 'code' )[ $code ];
	crw_same( true, Records::change_event( $later, $code, $code, $text ), 'description-only edit' );
	$rows = array_column( Records::events( $later ), null, 'code' );
	crw_same( "Żółć 😀\nLiteral text [example]", $rows[ $code ]['description'], 'native sanitizer removes markup and keeps literal shortcode syntax' );
	crw_same( $date, $rows[ $code ]['registered_gmt'], 'editing does not restart retention' );
	crw_same( 'custrefo_event_conflict', Records::change_event( $later, $code, 'cancelled_after_confirmation', 'Unwanted replacement' )->get_error_code(), 'existing category and description protected' );
	$export = Privacy::export( $email );
	$fields = array_merge( ...array_column( $export['data'], 'data' ) );
	crw_assert( str_contains( implode( "\n", array_column( $fields, 'value' ) ), 'Literal text [example]' ), 'authorized export includes sanitized text' );
	crw_assert( ! str_contains( wp_json_encode( Privacy::export( 'unrelated@example.invalid' ) ), 'Literal text' ), 'unrelated identity cannot export the text' );
	crw_same( true, Records::change_event( $later, $code, 'no_contact', str_repeat( '😀', 1000 ) ), 'valid 1,000 Unicode code points' );
	crw_assert( is_wp_error( Records::change_event( $later, 'no_contact', 'no_contact', str_repeat( '😀', 1001 ) ) ), 'overlong Unicode rejected' );
	crw_assert( is_wp_error( Records::change_event( $later, 'no_contact', 'no_contact', "\xC3\x28" ) ), 'invalid UTF-8 rejected' );
	crw_same( true, Records::change_event( $later, 'no_contact', 'no_contact', '' ), 'remove only description' );
	crw_same( '', array_column( Records::events( $later ), 'description', 'code' )['no_contact'], 'event remains' );
} );

crw_case( 'Admin AJAX requires the right nonce, rejects unregistered and malformed input, and escapes descriptions', static function () use ( $early, $later ): void {
	$add = array( 'action' => AdminAjax::ACTION, 'order' => $early, 'operation' => 'add_event' );
	crw_ajax( $add + array( 'code' => 'not-registered' ), AdminAjax::nonce_action( $early, 'event' ), 400, 'nonce' );
	crw_ajax( $add + array( 'code' => 'other_issue', 'description' => array( 'invalid' ) ), AdminAjax::nonce_action( $early, 'event' ), 400, 'nonce' );
	crw_ajax( $add + array( 'code' => 'other_issue' ), AdminAjax::nonce_action( $early, 'read' ), 403, 'nonce' );
	$request = array( 'action' => AdminAjax::ACTION, 'order' => $early, 'operation' => 'subsequent' );
	$body = json_decode( crw_ajax( $request, AdminAjax::nonce_action( $early, 'read' ), 200, 'nonce' ), true, 16, JSON_THROW_ON_ERROR );
	crw_assert( str_contains( $body['data']['html'], 'href="' . esc_url( wc_get_order( $later )->get_edit_order_url() ) . '"' ), 'authorized on-demand direction' );
	crw_assert( ! isset( $body['data']['events_html'] ), 'forward route does not reload the anchor editor' );
} );

crw_case( 'Erasure and hard deletion physically remove their private descriptions', static function () use ( $wpdb, $later, $third ): void {
	Records::add_event( $third, 'other_issue', 'Hard deletion payload.' );
	Privacy::erase_order( $later, true );
	crw_assert( is_wp_error( Records::add_event( $later, 'other_issue', 'Old edits cannot restore erased text.' ) ), 'privacy fencing' );
	wc_get_order( $third )->delete( true );
	$left = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id IN (%d,%d) AND description IS NOT NULL', $wpdb->prefix . Resources::RECORDS, $later, $third ) );
	crw_same( '0', $left, 'no orphan payloads' );
} );
crw_done();
