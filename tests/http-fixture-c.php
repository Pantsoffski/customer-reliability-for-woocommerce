<?php
/**
 * Test-only MU plugin for synthetic loops through WooCommerce admin-ajax.php.
 */

if ( ! defined( 'DB_NAME' ) || 'crw_b' !== DB_NAME || '1' !== getenv( 'CRW_TEST_LOCAL' )
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	return;
}

add_filter( 'pre_wp_mail', '__return_true' );
add_filter(
	'add_comment_metadata',
	static function ( $check, $id, $key ) {
		if ( '_custrefo_note_origin' === $key && 'CRW synthetic marker write failure.' === get_comment( $id )->comment_content ) {
			return false;
		}
		return $check;
	},
	10,
	3
);
add_filter(
	'woocommerce_new_order_note_data',
	static function ( array $data, array $context ): array {
		if ( doing_action( 'wp_ajax_woocommerce_add_order_note' ) && 'CRW synthetic outer note.' === $data['comment_content'] ) {
			wc_get_order( $context['order_id'] )->add_order_note( 'CRW synthetic nested note.', 0, true );
		}
		return $data;
	},
	10,
	2
);
