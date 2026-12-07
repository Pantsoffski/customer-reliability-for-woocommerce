<?php
/** Cross-site and expired cursor checks with a real native admin AJAX request. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\AdminCursor;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

crw_assert( is_multisite(), 'isolated network is required' );
$path = '/tmp/crw-d-network-cursor.json';
$phase = $args[0] ?? '';

if ( 'target' === $phase ) {
	crw_case( 'secondary site prepares a native order and a valid site-bound cursor', static function () use ( $path ): void {
		$id = crw_order( array( 'billing' => array( 'email' => 'secondary-network@example.invalid' ) ) )->get_id();
		crw_drain();
		$settings = Settings::get();
		$generation = Worker::status()['generation'];
		$issuer = new AdminCursor( $id, $generation, $settings );
		$key = ( new ReflectionProperty( AdminCursor::class, 'key' ) )->getValue( $issuer );
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$body = wp_json_encode( array( time() - MINUTE_IN_SECONDS, array( 'note' => null ) ) );
		$expired = 'v1.' . sodium_bin2base64( $nonce . sodium_crypto_secretbox( $body, $nonce, hash_hmac( 'sha256', 'history', $key, true ) ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		$data = array( 'id' => $id, 'generation' => $generation, 'settings' => $settings, 'local' => $issuer->issue( 'history', array( 'note' => null ) ), 'expired' => $expired );
		file_put_contents( $path, wp_json_encode( $data ) );
	} );
} elseif ( 'foreign' === $phase ) {
	crw_case( 'initial site issues a cursor for the same numeric order and generation', static function () use ( $path ): void {
		$data = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
		$data['foreign'] = ( new AdminCursor( $data['id'], $data['generation'], $data['settings'] ) )->issue( 'history', array( 'note' => null ) );
		file_put_contents( $path, wp_json_encode( $data ) );
	} );
} else {
	crw_case( 'real secondary-site POST rejects a cursor issued on another site or expired', static function () use ( $path ): void {
		$data = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
		$nonce_action = AdminAjax::nonce_action( $data['id'], 'read' );
		$body = array( 'action' => AdminAjax::ACTION, 'order' => $data['id'], 'operation' => 'history' );
		$valid = json_decode( crw_ajax( $body + array( 'cursor' => $data['local'] ), $nonce_action, 200, 'nonce' ), true, 16, JSON_THROW_ON_ERROR );
		crw_assert( $valid['success'], 'local control token accepted' );
		foreach ( array( 'foreign', 'expired' ) as $reason ) {
			$denied = json_decode( crw_ajax( $body + array( 'cursor' => $data[$reason] ), $nonce_action, 409, 'nonce' ), true, 16, JSON_THROW_ON_ERROR );
			crw_same( 'custrefo_stale_cursor', $denied['data']['code'], 'generic stale cursor response' );
			crw_assert( ! isset( $denied['data']['html'] ), 'response contains no private data' );
		}
	} );
}
crw_done();
