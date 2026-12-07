<?php
/** Measure native admin HTML and the real CRW request over isolated HTTP. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\Worker;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Resources;

require __DIR__ . '/bootstrap.php';

$mode = $args[0] ?? '';
$quantity = (int) ( $args[1] ?? 1000 );
$stage_e = 'stage-e' === ( $args[3] ?? '' );
$hot = 'hot' === ( $args[2] ?? '' );
$f3 = 'stage-f3' === ( $args[4] ?? '' );
$g1 = 'stage-g1' === ( $args[4] ?? '' );
$f4 = $g1 || 'stage-f4' === ( $args[4] ?? '' );
$admin_prefix = 'custrefo_panel' === AdminAjax::ACTION ? 'custrefo' : 'crw';
$has_subsequent = 'custrefo' === $admin_prefix || Schema::VERSION >= 5;
$list_slot = 'data-' . $admin_prefix . '-list-order';
$list_variable = 'var ' . $admin_prefix . 'List';
$order_slot = 'data-' . $admin_prefix . '-order=';
define( 'CRW_BENCHMARK_REFUNDS', $f4 );
define( 'CRW_BENCHMARK_CAPS', $g1 );
crw_assert( in_array( $mode, array( 'cpt', 'hpos' ), true ) && in_array( $quantity, $stage_e ? array( 1000, 10000, 100000, 1000000 ) : array( 1000, 10000 ), true ), 'approved benchmark case' );
crw_storage( $mode );
$data = $stage_e ? get_option( 'crw_e_benchmark_fixture' ) : json_decode( file_get_contents( '/tmp/crw-c-bench-' . get_current_blog_id() . '.json' ), true, 512, JSON_THROW_ON_ERROR );
crw_same( $quantity, $data['count'], 'fixture count matches requested dataset' );
crw_same( $quantity, (int) wc_get_orders( array( 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) )->total, 'exact order count in native store, excluding refund objects' );
do {
	wp_cache_flush_runtime();
	Worker::tick();
} while ( ! Worker::status()['complete'] );

$order = wc_get_order( $data['anchor'] );
$list = 'hpos' === $mode ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
$filter = 'hpos' === $mode ? '&status=wc-on-hold' : '&post_status=wc-on-hold';
$list = admin_url( $list . ( $hot ? ( $stage_e ? $filter : '&orderby=date&order=asc' ) : '' ) );
$uid = get_current_user_id();
$session = WP_Session_Tokens::get_instance( $uid );
$until = time() + HOUR_IN_SECONDS;
$token = $session->create( $until );
$logged = wp_generate_auth_cookie( $uid, $until, 'logged_in', $token );
$auth = wp_generate_auth_cookie( $uid, $until, 'auth', $token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
$cookie = LOGGED_IN_COOKIE . '=' . $logged . '; ' . AUTH_COOKIE . '=' . $auth;
$nonce = wp_create_nonce( AdminAjax::nonce_action( $order->get_id(), 'read' ) );
$form = array( 'action' => AdminAjax::ACTION, 'operation' => 'history', 'order' => $order->get_id(), 'nonce' => $nonce );
if ( $f3 && $has_subsequent ) {
	global $wpdb;
	crw_assert( 'bench_' === $wpdb->prefix && 8093 === wp_parse_url( home_url(), PHP_URL_PORT ), 'only the dedicated synthetic benchmark store' );
	$wpdb->update(
		$wpdb->prefix . Resources::RECORDS,
		array( 'description' => str_repeat( 'Synthetic private context for an order event. ', 19 ) ),
		array( 'kind' => 'no_contact', 'related_order_id' => 0 )
	);
}

function crw_admin_probe( string $url, string $cookie, string $mode, array $post = array() ): array {
	$before = hrtime( true );
	$options = array( 'timeout' => 30, 'redirection' => 0, 'headers' => array( 'Cookie' => $cookie, 'X-CRW-Bench' => $mode ) );
	if ( CRW_BENCHMARK_REFUNDS ) {
		$options['headers']['X-CRW-Bench-Refunds'] = '1';
	}
	if ( CRW_BENCHMARK_CAPS ) {
		$options['headers']['X-CRW-Bench-Caps'] = '1';
	}
	$reply = $post ? wp_remote_post( $url, $options + array( 'body' => $post ) ) : wp_remote_get( $url, $options );
	$duration = ( hrtime( true ) - $before ) / 1e6;
	crw_assert( ! is_wp_error( $reply ), is_wp_error( $reply ) ? $reply->get_error_message() : 'HTTP request' );
	crw_same( 200, wp_remote_retrieve_response_code( $reply ), 'admin HTTP status' );
	$raw = wp_remote_retrieve_header( $reply, 'server-timing' );
	preg_match_all( '/([a-z]+);(?:dur=|desc=")([\d.]+)/', $raw, $matches );
	$timing = array_combine( $matches[1], array_map( 'floatval', $matches[2] ) );
	crw_assert( isset( $timing['app'], $timing['queries'], $timing['peak'] ), 'instrumented native response' );
	crw_assert( ! CRW_BENCHMARK_REFUNDS || isset( $timing['refund'], $timing['refundq'] ), 'instrumented refund metrics' );
	crw_assert( ! CRW_BENCHMARK_CAPS || isset( $timing['auth'], $timing['authq'], $timing['authn'] ), 'instrumented native authorization' );
	$html = wp_remote_retrieve_body( $reply );
	return $timing + array( 'wall' => $duration, 'html' => $html );
}

function crw_admin_caps( array $rows ): array {
	crw_assert( ! CRW_BENCHMARK_CAPS || $rows[0]['authn'] > 0, 'measured individual order checks' );
	return array(
		'order_auth_ms' => crw_admin_stat( $rows, 'auth' ),
		'order_auth_queries' => crw_admin_stat( $rows, 'authq' ),
		'order_auth_checks' => crw_admin_stat( $rows, 'authn' ),
	);
}

function crw_admin_stat( array $rows, string $key, float $divisor = 1 ): array {
	$values = array_column( $rows, $key );
	sort( $values );
	$n = count( $values );
	return array(
		'p50' => round( $values[(int) ceil( $n * .50 ) - 1] / $divisor, 3 ),
		'p95' => round( $values[(int) ceil( $n * .95 ) - 1] / $divisor, 3 ),
		'min' => round( min( $values ) / $divisor, 3 ),
		'max' => round( max( $values ) / $divisor, 3 ),
	);
}

function crw_admin_compare( array $off, array $on, array $ajax = array() ): array {
	$delta = array();
	foreach ( $on as $index => $response ) {
		$delta[] = array(
			'wall' => $response['wall'] - $off[$index]['wall'] + ( $ajax[$index]['wall'] ?? 0 ),
			'app' => $response['app'] - $off[$index]['app'] + ( $ajax[$index]['app'] ?? 0 ),
			'queries' => $response['queries'] - $off[$index]['queries'] + ( $ajax[$index]['queries'] ?? 0 ),
		);
	}
	$stats = array(
		'off_wall_ms' => crw_admin_stat( $off, 'wall' ),
		'on_wall_ms' => crw_admin_stat( $on, 'wall' ),
		'extra_wall_ms' => crw_admin_stat( $delta, 'wall' ),
		'extra_app_ms' => crw_admin_stat( $delta, 'app' ),
		'off_queries' => crw_admin_stat( $off, 'queries' ),
		'on_queries' => crw_admin_stat( $on, 'queries' ),
		'extra_queries' => crw_admin_stat( $delta, 'queries' ),
		'off_peak_kib' => crw_admin_stat( $off, 'peak', 1024 ),
		'on_peak_kib' => crw_admin_stat( $on, 'peak', 1024 ),
	);
	if ( $ajax ) {
		$stats['ajax_wall_ms'] = crw_admin_stat( $ajax, 'wall' );
	}
	return $stats;
}

try {
	foreach ( array( 20, 100 ) as $rows ) {
		update_user_meta( $uid, 'edit_shop_order_per_page', $rows );
		$on = array();
		$off = array();
		$first = array();
		for ( $i = -3; $i < 20; ++$i ) {
			if ( 0 === $i % 2 ) {
				$enabled = crw_admin_probe( $list, $cookie, 'on' );
				$disabled = crw_admin_probe( $list, $cookie, 'off' );
			} else {
				$disabled = crw_admin_probe( $list, $cookie, 'off' );
				$enabled = crw_admin_probe( $list, $cookie, 'on' );
			}
			crw_same( $rows, substr_count( $enabled['html'], $list_slot . '="' ), 'exact count of native rows in CRW column' );
			crw_assert( str_contains( $enabled['html'], $list_variable ), 'native row decisions produced authorized link data' );
			crw_assert( ! str_contains( $disabled['html'], $list_slot . '=' ), 'inactive request contains no CRW column' );
			if ( $stage_e && ! $hot && -3 === $i ) {
				crw_assert( preg_match( '/' . preg_quote( $list_variable, '/' ) . ' = (\{[^\n]+\});/', $enabled['html'], $matches ), 'native list data' );
				$badges = json_decode( $matches[1], true, 512, JSON_THROW_ON_ERROR );
				crw_same( 'issue', $badges[ $data['standard']['current'] ]['tone'] ?? null, 'visible badge for the earlier recorded issue' );
				crw_assert( ! str_contains( $enabled['html'], $list_slot . '="' . $data['standard']['earlier'] . '"' ), 'historical source is off-page' );
			}
			unset( $enabled['html'], $disabled['html'] );
			if ( -3 === $i ) {
				$first = array( 'off_ms' => round( $disabled['wall'], 3 ), 'on_ms' => round( $enabled['wall'], 3 ) );
			}
			if ( $i >= 0 ) {
				$on[] = $enabled;
				$off[] = $disabled;
			}
		}
		$trace = $f4 ? array( 'refund_ms' => crw_admin_stat( $on, 'refund' ), 'refund_queries' => crw_admin_stat( $on, 'refundq' ) ) : array();
		$authorization = $g1 ? crw_admin_caps( $on ) : array(
			'scope_ms' => crw_admin_stat( $on, 'scope' ), 'summaries_ms' => crw_admin_stat( $on, 'summaries' ),
			'candidate_auth_ms' => crw_admin_stat( $on, 'auth' ), 'candidate_auth_queries' => crw_admin_stat( $on, 'authq' ),
		);
		echo wp_json_encode( array( 'mode' => $mode, 'orders' => $quantity, 'list_rows' => $rows, 'hot' => $hot, 'first' => $first ) + crw_admin_compare( $off, $on ) + $trace + $authorization ) . "\n";
	}

	if ( $stage_e && $hot ) {
		return;
	}
	$on = array();
	$off = array();
	$ajax = array();
	for ( $i = -3; $i < 20; ++$i ) {
		$disabled = crw_admin_probe( $order->get_edit_order_url(), $cookie, 'off' );
		$enabled = crw_admin_probe( $order->get_edit_order_url(), $cookie, 'on' );
		$panel = crw_admin_probe( admin_url( 'admin-ajax.php' ), $cookie, 'on', $form );
		crw_assert( ! str_contains( $disabled['html'], $order_slot ) && str_contains( $enabled['html'], $order_slot ), 'native edit screen comparison' );
		$payload = json_decode( $panel['html'], true, 32, JSON_THROW_ON_ERROR );
		crw_assert( $payload['success'] && $payload['data']['next_order'] && $payload['data']['next_note'], 'full panel includes both continuations' );
		crw_same( 20, substr_count( $payload['data']['html'], 'class="' . $admin_prefix . '-order"' ), 'first page has 20 candidates and their real notes' );
		$notes = substr_count( $payload['data']['html'], 'class="' . $admin_prefix . '-note ' );
		crw_assert( $stage_e ? $notes >= 20 && $notes < 40 : 32 === $notes, 'private notes are rendered within the page budget' );
		unset( $enabled['html'], $disabled['html'], $panel['html'] );
		if ( $i >= 0 ) {
			$on[] = $enabled;
			$off[] = $disabled;
			$ajax[] = $panel;
		}
	}
	$trace = $f4 ? array( 'refund_ms' => crw_admin_stat( $ajax, 'refund' ), 'refund_queries' => crw_admin_stat( $ajax, 'refundq' ) ) : array();
	$authorization = $g1 ? crw_admin_caps( $ajax ) : array();
	echo wp_json_encode(
		array( 'mode' => $mode, 'orders' => $quantity, 'edit' => crw_admin_compare( $off, $on ), 'edit_with_panel' => crw_admin_compare( $off, $on, $ajax ) ) +
		$trace + $authorization + array( 'panel_wall_ms' => crw_admin_stat( $ajax, 'wall' ), 'panel_app_ms' => crw_admin_stat( $ajax, 'app' ), 'panel_queries' => crw_admin_stat( $ajax, 'queries' ), 'panel_peak_kib' => crw_admin_stat( $ajax, 'peak', 1024 ) )
	) . "\n";
	if ( ( $f3 || $f4 ) && $has_subsequent ) {
		$forward = $form;
		$forward['operation'] = 'subsequent';
		$forward['order'] = $data['hot_first'];
		$forward['nonce'] = wp_create_nonce( AdminAjax::nonce_action( $forward['order'], 'read' ) );
		$measure = array();
		for ( $i = -3; $i < 20; ++$i ) {
			$sample = crw_admin_probe( admin_url( 'admin-ajax.php' ), $cookie, 'on', $forward );
			$payload = json_decode( $sample['html'], true, 32, JSON_THROW_ON_ERROR );
			crw_assert( $payload['success'] && $payload['data']['next_order'] && strlen( $payload['data']['html'] ) > 0, 'real lazy forward page with pagination' );
			if ( $f3 ) {
				crw_assert( str_contains( $payload['data']['html'], 'Synthetic private context' ), 'native response includes retained descriptions' );
			}
			if ( $f4 && class_exists( CustomerReliabilityForWooCommerce\Refunds::class ) ) {
				crw_assert( str_contains( $payload['data']['html'], 'class="' . $admin_prefix . '-refund ' ), 'native response includes authorized refund facts' );
			}
			if ( $i >= 0 ) {
				$measure[] = $sample;
			}
		}
		$trace = $f4 ? array( 'refund_ms' => crw_admin_stat( $measure, 'refund' ), 'refund_queries' => crw_admin_stat( $measure, 'refundq' ) ) : array();
		$authorization = $g1 ? crw_admin_caps( $measure ) : array();
		echo wp_json_encode( array( 'mode' => $mode, 'orders' => $quantity, 'subsequent_wall_ms' => crw_admin_stat( $measure, 'wall' ), 'subsequent_queries' => crw_admin_stat( $measure, 'queries' ), 'subsequent_peak_kib' => crw_admin_stat( $measure, 'peak', 1024 ) ) + $trace + $authorization ) . "\n";
	}
} finally {
	delete_user_meta( $uid, 'edit_shop_order_per_page' );
	$session->destroy( $token );
}
