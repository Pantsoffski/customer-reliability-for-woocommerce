<?php
/** Indexed list and detail coverage with real authenticated native admin HTTP. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Hooks;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$mode = $args[0] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known order store' );
crw_storage( $mode );
crw_assert( ! is_wp_error( Settings::update( Settings::DEFAULTS ) ), 'original retention windows restored' );
$email = 'stage-e-' . strtolower( wp_generate_password( 12, false ) ) . '@example.invalid';
$contact = array( 'email' => $email, 'phone' => '501' . sprintf( '%06d', random_int( 0, 999999 ) ), 'country' => 'PL', 'first_name' => 'Ewa', 'last_name' => 'Kwalifikacja', 'address_1' => 'Zakresowa ' . random_int( 100000, 999999 ), 'city' => 'Warszawa', 'postcode' => '01-234' );
$older = crw_order( array( 'date' => time() - 490 * DAY_IN_SECONDS, 'billing' => $contact, 'status' => 'completed' ) );
$anchor = crw_order( array( 'date' => time() + HOUR_IN_SECONDS, 'billing' => $contact ) );
$current = $anchor->get_id();
$prior = $older->get_id();
$list = 'hpos' === $mode ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
$list = admin_url( $list );
$filter = add_query_arg( array( ( 'hpos' === $mode ? 'status' : 'post_status' ) => 'wc-processing', 's' => rawurlencode( $email ), 'orderby' => 'date', 'order' => 'asc' ), $list );
$operator = get_current_user_id();

function crw_e_badge( string $url, int $current, int $prior, string $tone, string $label ): void {
	$uid = get_current_user_id();
	$until = time() + HOUR_IN_SECONDS;
	$session = WP_Session_Tokens::get_instance( $uid );
	$key = $session->create( $until );
	try {
		$cookie = LOGGED_IN_COOKIE . '=' . wp_generate_auth_cookie( $uid, $until, 'logged_in', $key )
			. '; ' . AUTH_COOKIE . '=' . wp_generate_auth_cookie( $uid, $until, 'auth', $key );
		$page = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0, 'headers' => array( 'Cookie' => $cookie ) ) );
		crw_same( 200, wp_remote_retrieve_response_code( $page ), 'native list HTTP status ' . wp_remote_retrieve_header( $page, 'location' ) );
		$html = wp_remote_retrieve_body( $page );
		crw_assert( str_contains( $html, 'data-custrefo-list-order="' . $current . '"' ), 'anchor is on the rendered native page' );
		crw_assert( ! str_contains( $html, 'data-custrefo-list-order="' . $prior . '"' ), 'historical order is off-page' );
		crw_assert( preg_match( '/var custrefoList = (\{[^\n]+\});/', $html, $matches ), 'native summary response' );
		$badges = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
		crw_same( $tone, $badges[ $current ]['tone'], 'badge class' );
		crw_same( $label, $badges[ $current ]['label'], 'badge text' );
	} finally {
		$session->destroy( $key );
	}
}

function crw_e_detail( int $id ): string {
	$body = array( 'action' => AdminAjax::ACTION, 'operation' => 'history', 'order' => $id );
	$response = json_decode( crw_ajax( $body, AdminAjax::nonce_action( $id, 'read' ), 200, 'nonce' ), true, 64, JSON_THROW_ON_ERROR );
	crw_assert( $response['success'], 'authorized detail AJAX' );
	return $response['data']['html'];
}

crw_drain();
crw_case( 'Off-page completed order with independent list pagination, filter and sort', static function () use ( $filter, $list, $current, $prior ): void {
	crw_e_badge( $list, $current, $prior, 'positive', 'Returning' );
	crw_e_badge( $filter, $current, $prior, 'positive', 'Returning' );
	crw_assert( str_contains( crw_e_detail( $current ), 'Order #' . $prior ), 'same completed order in detail history' );
} );
crw_case( 'Live list and history AJAX distinguish an unrelated write from a backdated match before cron', static function () use ( $filter, $contact, $current, $prior ): void {
	$queued = crw_order( array( 'billing' => array( 'email' => wp_generate_uuid4() . '@example.invalid' ), 'date' => time() - 600, 'status' => 'completed' ) );
	try {
		crw_assert( ! Worker::status()['complete'], 'live queue is present' );
		crw_e_badge( $filter, $current, $prior, 'positive', 'Returning' );
		crw_assert( str_contains( crw_e_detail( $current ), 'History ready' ), 'unrelated updates leave the panel complete' );
		$queued->set_address( $contact, 'billing' );
		$queued->save();
		crw_e_badge( $filter, $current, $prior, 'neutral', 'Indexing…' );
		$html = crw_e_detail( $current );
		crw_assert( str_contains( $html, 'History may be incomplete' ) && str_contains( $html, 'Order #' . $prior ), 'panel retains confirmed history and warns' );
	} finally {
		$queued->delete( true );
		crw_drain();
	}
	crw_e_badge( $filter, $current, $prior, 'positive', 'Returning' );
} );
crw_case( 'Cancelled history is amber and an explicit authorized event is red', static function () use ( $older, $filter, $current, $prior ): void {
	$older->set_status( 'cancelled' );
	$older->save();
	crw_assert( Worker::status()['complete'], 'operational save needs no cron' );
	crw_e_badge( $filter, $current, $prior, 'review', 'Review history' );
	crw_same( true, Records::add_event( $prior, 'no_contact' ), 'native matching order event' );
	crw_e_badge( $filter, $current, $prior, 'issue', 'Issue in history' );
	crw_assert( str_contains( crw_e_detail( $current ), 'No response' ), 'same recorded issue in authorized detail history' );
} );
crw_case( 'Restricted operator receives a neutral link for only-denied history', static function () use ( $filter, $current, $prior, $operator ): void {
	$limited = get_user_by( 'login', 'synthetic_limited' );
	crw_assert( $limited instanceof WP_User, 'restricted browser account' );
	$fixture = get_option( 'crw_d_fixture', array() );
	update_option( 'crw_d_fixture', array( 'denied' => array( $prior ) ), false );
	wp_set_current_user( $limited->ID );
	try {
		crw_e_badge( $filter, $current, $prior, 'neutral', 'Check details' );
		$history = crw_e_detail( $current );
		crw_assert( ! str_contains( $history, 'Order #' . $prior ) && ! str_contains( $history, 'No response' ), 'no unauthorized order link or event' );
	} finally {
		wp_set_current_user( $operator );
		update_option( 'crw_d_fixture', $fixture, false );
	}
} );
crw_case( 'Pair exclusion and bounded retention apply equally to both views', static function () use ( $filter, $current, $prior ): void {
	crw_same( true, Records::set_pair_excluded( $current, $prior, true ), 'pair excluded' );
	crw_e_badge( $filter, $current, $prior, 'neutral', 'No history' );
	crw_assert( ! str_contains( crw_e_detail( $current ), 'Order #' . $prior ), 'excluded pair missing from detail' );
	crw_same( true, Records::set_pair_excluded( $current, $prior, false ), 'pair restored' );
	crw_e_badge( $filter, $current, $prior, 'issue', 'Issue in history' );
	crw_assert( ! is_wp_error( Settings::update( array( 'retention_months' => 12 ) ) ), 'shorten physical retention' );
	crw_drain();
	crw_e_badge( $filter, $current, $prior, 'neutral', 'No history' );
	crw_assert( History::page( $current )['retention_limited'], 'panel describes the narrower index retention' );
	crw_assert( ! str_contains( crw_e_detail( $current ), 'Order #' . $prior ), 'expired history stays out of details' );
	crw_assert( ! is_wp_error( Settings::update( Settings::DEFAULTS ) ), 'restore retention before next test' );
	crw_drain();
} );
crw_case( 'Stale ready projection cannot disclose an event after unrelated live contact edits', static function () use ( $contact, $filter, $current, $prior ): void {
	$before = Index::projection( $prior );
	$edited = wc_get_order( $prior );
	remove_action( 'woocommerce_update_order', array( Hooks::class, 'saved' ), 100 );
	try {
		$edited->set_address( array( 'email' => 'unrelated-' . $prior . '@example.invalid', 'country' => 'PL' ), 'billing' );
		foreach ( array( 'phone', 'first_name', 'last_name', 'city', 'postcode', 'address_1' ) as $field ) {
			$edited->{'set_billing_' . $field}( '' );
		}
		$edited->save();
		crw_same( $before, Index::projection( $prior ), 'native contact changed with old ready tokens intact' );
		crw_e_badge( $filter, $current, $prior, 'neutral', 'Indexing…' );
		crw_assert( ! History::page( $current )['index']['complete'], 'mismatched ready projection cannot prove absence' );
		crw_assert( ! str_contains( crw_e_detail( $current ), 'Order #' . $prior ), 'live data also revalidated by detail API' );
	} finally {
		add_action( 'woocommerce_update_order', array( Hooks::class, 'saved' ), 100, 2 );
		$edited->set_address( $contact, 'billing' );
		$edited->save();
		crw_drain();
	}
} );
crw_case( 'Partial generation is neutral until a real worker rebuilds the history', static function () use ( $filter, $current, $prior ): void {
	crw_assert( Worker::request_rebuild(), 'queue a partial rebuild' );
	crw_e_badge( $filter, $current, $prior, 'neutral', 'Indexing…' );
	crw_assert( ! History::page( $current )['index']['complete'], 'detail reports partial generation' );
	crw_drain();
	crw_e_badge( $filter, $current, $prior, 'issue', 'Issue in history' );
} );
crw_case( 'Current issue wins over historical problems and remains visible during a rebuild', static function () use ( $filter, $current, $prior ): void {
	crw_same( true, Records::add_event( $current, 'other_issue', 'Private list marker description.' ), 'source-only event' );
	crw_e_badge( $filter, $current, $prior, 'issue', 'Order issue' );
	crw_assert( Worker::request_rebuild(), 'queue rebuild' );
	crw_e_badge( $filter, $current, $prior, 'issue', 'Order issue' );
	crw_drain();
} );
crw_done();
