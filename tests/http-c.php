<?php
/** Synthetic requests to WooCommerce admin-ajax.php. Require tests/bootstrap.php first. */

function crw_native_ajax( int $id, string $text, string $type = '', bool $valid = true ): int {
	$reply = crw_ajax(
		array(
			'action' => 'woocommerce_add_order_note',
			'post_id' => $id,
			'note_type' => $type,
			'note' => $text,
		),
		$valid ? 'add-order-note' : null,
		$valid ? 200 : 403
	);
	if ( ! $valid ) {
		return 0;
	}
	crw_assert( preg_match( '/<li rel="([0-9]+)"/', $reply, $matches ), 'native AJAX returned a note with ID' );
	return (int) $matches[1];
}

function crw_ajax( array $body, ?string $nonce_action, int $status = 200, string $nonce_field = 'security' ): string {
	$uid = get_current_user_id();
	$expiry = time() + HOUR_IN_SECONDS;
	$manager = WP_Session_Tokens::get_instance( $uid );
	$token = $manager->create( $expiry );
	$logged = wp_generate_auth_cookie( $uid, $expiry, 'logged_in', $token );
	$auth = wp_generate_auth_cookie( $uid, $expiry, 'auth', $token );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
	try {
		$reply = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout' => 12,
				'redirection' => 0,
				'headers' => array( 'Cookie' => LOGGED_IN_COOKIE . '=' . $logged . '; ' . AUTH_COOKIE . '=' . $auth ),
				'body' => $body + array( $nonce_field => $nonce_action ? wp_create_nonce( $nonce_action ) : 'invalid-test-nonce' ),
			)
		);
		crw_assert( ! is_wp_error( $reply ), is_wp_error( $reply ) ? $reply->get_error_message() : 'HTTP response' );
		crw_same( $status, wp_remote_retrieve_response_code( $reply ), 'native AJAX HTTP status' );
		return wp_remote_retrieve_body( $reply );
	} finally {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$manager->destroy( $token );
	}
}
