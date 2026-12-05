<?php
/** Measure local native HTTP requests while the production scheduler indexes synthetic orders. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\Hooks;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$phase = $args[0] ?? '';
$marker = '/tmp/crw-f2-load';
crw_assert( in_array( $phase, array( 'idle', 'active', 'stress' ), true ), 'known synthetic measurement phase' );

if ( 'stress' === $phase ) {
	try {
		touch( $marker );
		$batches = 0;
		$start = microtime( true );
		do {
			if ( Worker::status()['complete'] ) {
				crw_assert( Worker::request_rebuild(), 'synthetic load generation queued' );
			}
			wp_cache_flush_runtime();
			Hooks::tick();
			$status = Worker::status();
			crw_assert( empty( $status['worker_error'] ), 'scheduled worker healthy' );
			++$batches;
		} while ( microtime( true ) - $start < 24 );
		echo wp_json_encode( array( 'batches' => $batches, 'elapsed_s' => round( microtime( true ) - $start, 3 ) ) ) . "\n";
	} finally {
		unlink( $marker );
	}
	return;
}

$fixture = get_option( 'crw_e_commerce' );
crw_assert( isset( $fixture['product'], $fixture['pages']['classic'] ), 'local checkout fixture' );
if ( 'active' === $phase ) {
	$deadline = microtime( true ) + 10;
	while ( ! is_file( $marker ) && microtime( true ) < $deadline ) {
		clearstatcache( true, $marker );
		usleep( 25000 );
	}
}
$cart = wp_remote_post(
	add_query_arg( 'wc-ajax', 'add_to_cart', home_url( '/' ) ),
	array( 'body' => array( 'product_id' => $fixture['product'], 'quantity' => 1 ), 'timeout' => 10 )
);
crw_same( 200, wp_remote_retrieve_response_code( $cart ), 'real WooCommerce session' );
crw_assert( wp_remote_retrieve_cookies( $cart ), 'checkout cart cookie' );

$uid = get_current_user_id();
$manager = WP_Session_Tokens::get_instance( $uid );
$until = time() + HOUR_IN_SECONDS;
$token = $manager->create( $until );
$logged = wp_generate_auth_cookie( $uid, $until, 'logged_in', $token );
$auth = wp_generate_auth_cookie( $uid, $until, 'auth', $token );
$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
$headers = array( 'Cookie' => LOGGED_IN_COOKIE . '=' . $logged . '; ' . AUTH_COOKIE . '=' . $auth );
$list = 'hpos' === $fixture['mode'] ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
$endpoints = array(
	'front' => array( home_url( '/' ), array() ),
	'checkout' => array( get_permalink( $fixture['pages']['classic_id'] ), array( 'cookies' => wp_remote_retrieve_cookies( $cart ) ) ),
	'orders' => array( admin_url( $list ), array( 'headers' => $headers ) ),
);
if ( Schema::VERSION >= 4 ) {
	$endpoints['progress'] = array(
		admin_url( 'admin-ajax.php' ),
		array(
			'method' => 'POST',
			'headers' => $headers,
			'body' => array( 'action' => AdminAjax::ACTION, 'operation' => 'progress', 'nonce' => wp_create_nonce( AdminAjax::nonce_action( 0, 'progress' ) ) ),
		)
	);
}
$metrics = array();
$busy = array();
try {
	for ( $round = 0; $round <= 15; ++$round ) {
		foreach ( $endpoints as $name => list( $url, $options ) ) {
			clearstatcache( true, $marker );
			crw_same( 'active' === $phase, is_file( $marker ), 'request executed in its intended load window' );
			$locked = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', Resources::lock_name() ) );
			$start = hrtime( true );
			$result = wp_remote_request( $url, $options + array( 'timeout' => 12, 'redirection' => 0 ) );
			$ms = round( ( hrtime( true ) - $start ) / 1e6, 2 );
			crw_same( 200, wp_remote_retrieve_response_code( $result ), "authenticated/local HTTP response $name" );
			$body = wp_remote_retrieve_body( $result );
			if ( 'progress' === $name ) {
				crw_assert( json_decode( $body, true, 16, JSON_THROW_ON_ERROR )['success'], 'authorized JSON progress' );
			} elseif ( 'checkout' === $name ) {
				crw_assert( str_contains( $body, 'woocommerce-checkout' ), 'native checkout document with a cart' );
			}
			if ( $round > 0 ) {
				$metrics[ $name ]['ms'][] = $ms;
				$metrics[ $name ]['bytes'] = strlen( $body );
				$busy[ $name ] = ( $busy[ $name ] ?? 0 ) + (int) $locked;
			}
		}
	}
} finally {
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	$manager->destroy( $token );
}
$sql = $wpdb->num_queries;
Worker::status( true );
$status_reads = $wpdb->num_queries - $sql;
foreach ( $metrics as $name => $samples ) {
	sort( $samples['ms'] );
	echo wp_json_encode( array(
		'phase' => $phase, 'request' => $name, 'count' => count( $samples['ms'] ), 'p50_ms' => $samples['ms'][7],
		'p95_ms' => $samples['ms'][14], 'bytes' => $samples['bytes'], 'worker_busy_at_start' => $busy[ $name ],
		'warm_worker_status_queries' => 'progress' === $name ? $status_reads : null,
	) ) . "\n";
}
