<?php
/** Exercise CRW and WooCommerce admin nonces with local WordPress sessions. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\AdminCursor;
use CustomerReliabilityForWooCommerce\AdminNonce;
use CustomerReliabilityForWooCommerce\AdminSettings;
use CustomerReliabilityForWooCommerce\NoteOrigin;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

function custrefo_nonce_session( int $user, callable $exercise ): void {
	$original_user = get_current_user_id();
	$original_cookie = $_COOKIE[ LOGGED_IN_COOKIE ] ?? null;
	$manager = WP_Session_Tokens::get_instance( $user );
	$expires = time() + HOUR_IN_SECONDS;
	$session = $manager->create( $expires );
	wp_set_current_user( $user );
	$logged = wp_generate_auth_cookie( $user, $expires, 'logged_in', $session );
	$auth = wp_generate_auth_cookie( $user, $expires, 'auth', $session );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
	try {
		$exercise( array( 'Cookie' => LOGGED_IN_COOKIE . '=' . $logged . '; ' . AUTH_COOKIE . '=' . $auth ) );
	} finally {
		$manager->destroy( $session );
		wp_set_current_user( $original_user );
		if ( null === $original_cookie ) {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		} else {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $original_cookie;
		}
	}
}

function custrefo_nonce_post( string $url, array $headers, array $body, int $status ): array {
	$response = wp_remote_post( $url, array( 'timeout' => 12, 'redirection' => 0, 'headers' => $headers, 'body' => $body ) );
	crw_assert( ! is_wp_error( $response ), 'native local HTTP request' );
	crw_same( $status, wp_remote_retrieve_response_code( $response ), 'native local HTTP status' );
	return $response;
}

function custrefo_invalid_nonce_forms( string $nonce ): array {
	return array(
		array( $nonce ),
		str_repeat( 'a', 8192 ),
		'<b>' . $nonce . '</b>',
		' ' . $nonce,
		$nonce . "\n",
		$nonce . "\0",
		$nonce . '%2F',
		$nonce . '\\',
		'0000000000',
	);
}

$mode = $args[0] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic storage mode' );
crw_storage( $mode );
$operator = get_current_user_id();
$ajax = admin_url( 'admin-ajax.php' );
$settings = admin_url( 'admin.php?page=wc-settings&tab=' . AdminSettings::TAB );
$email = 'nonce-fixture-' . strtolower( wp_generate_password( 12, false ) ) . '@example.invalid';
$contact = array( 'email' => $email, 'country' => 'PL', 'phone' => '504' . random_int( 100000, 999999 ) );
$peer = crw_order( array( 'date' => time() - 3 * DAY_IN_SECONDS, 'billing' => $contact ) )->get_id();
$id = crw_order( array( 'billing' => $contact ) )->get_id();
crw_drain();

crw_case( 'Nonce reader rejects non-text and values altered by the native sanitizer', static function (): void {
	$key = 'custrefo_test_input';
	$valid = 'abcdef1234';
	$filter = static fn( string $clean, string $raw ): string => $raw === $valid ? '0123456789' : $clean;
	try {
		$_POST[ $key ] = $valid;
		crw_same( $valid, AdminNonce::post( $key ), 'canonical value unchanged' );
		add_filter( 'sanitize_text_field', $filter, 10, 2 );
		crw_same( '', AdminNonce::post( $key ), 'a filter cannot rewrite the nonce' );
		remove_filter( 'sanitize_text_field', $filter, 10 );
		foreach ( array( new stdClass(), 1234567890, false, null ) as $malformed ) {
			$_POST[ $key ] = $malformed;
			crw_same( '', AdminNonce::post( $key ), 'reject non-text' );
		}
	} finally {
		remove_filter( 'sanitize_text_field', $filter, 10 );
		unset( $_POST[ $key ] );
	}
} );

crw_case( 'All ten AJAX operations accept a nonce from their own group and retain native access controls', static function () use ( $operator, $ajax, $id, $peer ): void {
	custrefo_nonce_session( $operator, static function ( array $headers ) use ( $ajax, $id, $peer ): void {
		$state = Worker::status();
		$cursor = new AdminCursor( $id, $state['generation'], Settings::get() );
		$operations = array(
			'history' => array( 'read', array() ),
			'subsequent' => array( 'read', array() ),
			'events' => array( 'read', array() ),
			'excluded' => array( 'read', array() ),
			'add_event' => array( 'event', array( 'code' => 'other_issue', 'description' => 'Synthetic event' ) ),
			'change_event' => array( 'event', array( 'code' => 'other_issue', 'replacement' => 'no_contact' ) ),
			'remove_event' => array( 'event', array( 'code' => 'no_contact' ) ),
			'exclude' => array( 'pair', array( 'cursor' => $cursor->issue( 'exclude', array( 'other' => $peer ) ) ) ),
			'restore' => array( 'pair', array( 'cursor' => $cursor->issue( 'restore', array( 'other' => $peer ) ) ) ),
			'progress' => array( 'progress', array() ),
		);
		foreach ( $operations as $operation => [ $group, $fields ] ) {
			$body = array( 'action' => AdminAjax::ACTION, 'operation' => $operation, 'order' => $id ) + $fields;
			$action = AdminAjax::nonce_action( 'progress' === $group ? 0 : $id, $group );
			custrefo_nonce_post( $ajax, $headers, $body + array( 'nonce' => wp_create_nonce( 'wrong:' . $action ) ), 403 );
			$result = custrefo_nonce_post( $ajax, $headers, $body + array( 'nonce' => wp_create_nonce( $action ) ), 200 );
			crw_assert( json_decode( wp_remote_retrieve_body( $result ), true, 32, JSON_THROW_ON_ERROR )['success'], $operation . ' accepts its nonce' );
			crw_assert( str_contains( wp_remote_retrieve_header( $result, 'cache-control' ), 'no-store' ), 'private response' );
		}
		crw_same( array(), Records::events( $id ), 'valid event lifecycle returned to an empty state' );
		crw_same( array(), Records::excluded_pairs( $id )['pairs'], 'valid pair lifecycle restored the match' );
	} );
} );

crw_case( 'AJAX rejects missing, malformed, expired, wrong-action and wrong-anchor nonces', static function () use ( $operator, $ajax, $id, $peer ): void {
	custrefo_nonce_session( $operator, static function ( array $headers ) use ( $ajax, $id, $peer ): void {
		foreach ( array( 'history' => 'read', 'add_event' => 'event', 'exclude' => 'pair', 'progress' => 'progress' ) as $operation => $group ) {
			$anchor = 'progress' === $group ? 0 : $id;
			$action = AdminAjax::nonce_action( $anchor, $group );
			$nonce = wp_create_nonce( $action );
			$expired_tick = wp_nonce_tick( $action ) - 2;
			$session = wp_get_session_token();
			$expired = substr( wp_hash( "$expired_tick|$action|" . get_current_user_id() . "|$session", 'nonce' ), -12, 10 );
			crw_same( false, wp_verify_nonce( $expired, $action ), 'native verifier rejects the expired fixture' );
			$body = array( 'action' => AdminAjax::ACTION, 'operation' => $operation, 'order' => $id, 'code' => 'other_issue' );
			custrefo_nonce_post( $ajax, $headers, $body, 403 );
			$invalid = array_merge( custrefo_invalid_nonce_forms( $nonce ), array( $expired, wp_create_nonce( AdminAjax::nonce_action( $peer, $group ) ), wp_create_nonce( "crw_wc_panel:$group:$anchor" ) ) );
			foreach ( $invalid as $value ) {
				custrefo_nonce_post( $ajax, $headers, $body + array( 'nonce' => $value ), 403 );
			}
		}
		crw_same( array(), Records::events( $id ), 'invalid event requests never wrote a record' );
	} );
} );

crw_case( 'A different user or session and a prohibited order fail with otherwise valid tokens', static function () use ( $operator, $ajax, $id ): void {
	$read_action = AdminAjax::nonce_action( $id, 'read' );
	$body = array( 'action' => AdminAjax::ACTION, 'operation' => 'history', 'order' => $id );
	custrefo_nonce_session( $operator, static function ( array $headers ) use ( $operator, $ajax, $id, $body, $read_action ): void {
		$nonce = wp_create_nonce( $read_action );
		custrefo_nonce_session( $operator, static function ( array $second_headers ) use ( $ajax, $body, $nonce ): void {
			custrefo_nonce_post( $ajax, $second_headers, $body + array( 'nonce' => $nonce ), 403 );
		} );
		$limited = get_user_by( 'login', 'synthetic_limited' );
		crw_assert( $limited instanceof WP_User, 'restricted synthetic shop operator exists' );
		$fixture = get_option( 'crw_d_fixture', array() );
		try {
			update_option( 'crw_d_fixture', array( 'denied' => array( $id ) ), false );
			custrefo_nonce_session( $limited->ID, static function ( array $limited_headers ) use ( $ajax, $body, $read_action, $nonce ): void {
				custrefo_nonce_post( $ajax, $limited_headers, $body + array( 'nonce' => $nonce ), 403 );
				custrefo_nonce_post( $ajax, $limited_headers, $body + array( 'nonce' => wp_create_nonce( $read_action ) ), 403 );
			} );
		} finally {
			update_option( 'crw_d_fixture', $fixture, false );
		}
	} );
} );

crw_case( 'The native WooCommerce private note still receives its provenance marker', static function () use ( $operator, $ajax, $id ): void {
	custrefo_nonce_session( $operator, static function ( array $headers ) use ( $ajax, $id ): void {
		$body = array( 'action' => 'woocommerce_add_order_note', 'post_id' => $id, 'note_type' => '', 'note' => 'Synthetic private note for nonce audit.' );
		$nonce = wp_create_nonce( 'add-order-note' );
		custrefo_nonce_post( $ajax, $headers, $body, 403 );
		foreach ( array( array( $nonce ), " $nonce", '<b>' . $nonce . '</b>', wp_create_nonce( AdminAjax::nonce_action( $id, 'read' ) ) ) as $invalid ) {
			custrefo_nonce_post( $ajax, $headers, $body + array( 'security' => $invalid ), 403 );
		}
		$response = custrefo_nonce_post( $ajax, $headers, $body + array( 'security' => $nonce ), 200 );
		crw_assert( preg_match( '/<li rel="([0-9]+)"/', wp_remote_retrieve_body( $response ), $match ), 'native note ID' );
		crw_same( NoteOrigin::NATIVE, get_comment_meta( (int) $match[1], Resources::NOTE_ORIGIN, true ), 'manual provenance' );
	} );
} );

crw_case( 'The native settings form requires both WooCommerce and CRW nonces in their own fields', static function () use ( $operator, $settings ): void {
	custrefo_nonce_session( $operator, static function ( array $headers ) use ( $settings ): void {
		$original = Settings::get();
		$new_months = 12 === $original['history_months'] ? 24 : 12;
		$replacement = array_replace( $original, array( 'history_months' => $new_months ) );
		$nonce = wp_create_nonce( 'custrefo_save_settings' );
		$field = 'custrefo_settings_nonce';
		$fields = array( 'save' => 'Save changes', 'custrefo_windows' => array_map( 'strval', $replacement ) );
		$body = $fields + array( '_wpnonce' => wp_create_nonce( 'woocommerce-settings' ) );
		try {
			custrefo_nonce_post( $settings, $headers, $body, 403 );
			custrefo_nonce_post( add_query_arg( $field, $nonce, $settings ), $headers, $body, 403 );
			custrefo_nonce_post( $settings, $headers, $fields + array( $field => $nonce ), 403 );
			$wrong = array_merge( custrefo_invalid_nonce_forms( $nonce ), array( wp_create_nonce( 'woocommerce-settings' ), wp_create_nonce( 'crw_wc_settings' ) ) );
			foreach ( $wrong as $value ) {
				custrefo_nonce_post( $settings, $headers, $body + array( $field => $value ), 403 );
			}
			wp_cache_flush_runtime();
			crw_same( $original, Settings::get(), 'denied requests did not save settings' );
			custrefo_nonce_post( $settings, $headers, $body + array( $field => $nonce ), 200 );
			wp_cache_flush_runtime();
			crw_same( $new_months, Settings::get()['history_months'], 'both native tokens allow a valid save' );
		} finally {
			Settings::update( $original );
		}
	} );
} );

crw_done();
