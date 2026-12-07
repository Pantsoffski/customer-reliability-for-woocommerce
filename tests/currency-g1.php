<?php
/** Real order, refund, currency settings, and authenticated HTML for both stores. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\Notes;
use CustomerReliabilityForWooCommerce\Refunds;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$mode = $args[0] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic store mode' );
crw_storage( $mode );

function crw_g1_currency_orders( string $currency, string $total, string $amount ): array {
	$contact = array( 'email' => 'g1-currency-' . wp_generate_password( 12, false ) . '@example.invalid' );
	$order = crw_order( array( 'billing' => $contact, 'date' => time() - DAY_IN_SECONDS, 'status' => 'completed' ) );
	$order->set_currency( $currency );
	$order->set_total( $total );
	$order->save();
	$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $amount ) );
	crw_assert( $refund instanceof WC_Order_Refund, 'WooCommerce saved the refund' );
	$anchor = crw_order( array( 'billing' => $contact ) );
	crw_drain();
	return array( $anchor->get_id(), $order->get_id() );
}

function crw_g1_currency_html( int $id ): string {
	$reply = json_decode( crw_ajax( array( 'action' => AdminAjax::ACTION, 'order' => $id, 'operation' => 'history' ), AdminAjax::nonce_action( $id, 'read' ), 200, 'nonce' ), true, 16, JSON_THROW_ON_ERROR );
	crw_assert( $reply['success'] && str_contains( $reply['data']['html'], 'class="custrefo-refund ' ), 'authorized refund card' );
	return $reply['data']['html'];
}

function crw_g1_check_amount( string $html, string $currency, string $total, string $amount, bool $iso ): void {
	foreach ( array( $amount, $total ) as $value ) {
		crw_assert( str_contains( $html, wp_kses_post( wc_price( $value, array( 'currency' => $currency ) ) ) ), 'native price for this order currency and settings' );
	}
	crw_same( $iso, str_contains( $html, 'class="custrefo-refund-currency" dir="ltr">' . $currency . '</bdi>' ), 'currency code only for an ambiguous symbol' );
}

$fields = array( 'woocommerce_currency', 'woocommerce_currency_pos', 'woocommerce_price_decimal_sep', 'woocommerce_price_thousand_sep', 'woocommerce_price_num_decimals' );
$backup = array_map( 'get_option', $fields );
try {
	update_option( 'woocommerce_currency', 'AUD' );
	foreach ( array(
		array( 'PLN', 'right_space', ',', ' ', 2, '100.000', '25.000', false ),
		array( 'EUR', 'left_space', '.', ',', 2, '2599.690', '1000.010', false ),
		array( 'USD', 'left', '.', ',', 2, '2599.690', '1000.020', true ),
		array( 'CAD', 'right', ',', '.', 2, '2599.690', '1000.030', true ),
		array( 'GBP', 'right_space', '.', ' ', 2, '2599.690', '1000.040', true ),
		array( 'JPY', 'left', '.', ',', 0, '2599', '1001', true ),
		array( 'BHD', 'right_space', ',', ' ', 3, '2599.696', '1000.089', false ),
	) as list( $currency, $position, $decimal, $group, $places, $total, $amount, $iso ) ) {
		crw_case( "$currency uses the saved WooCommerce currency position, separators and precision", static function () use ( $currency, $position, $decimal, $group, $places, $total, $amount, $iso ): void {
			update_option( 'woocommerce_currency_pos', $position );
			update_option( 'woocommerce_price_decimal_sep', $decimal );
			update_option( 'woocommerce_price_thousand_sep', $group );
			update_option( 'woocommerce_price_num_decimals', $places );
			list( $anchor, $order ) = crw_g1_currency_orders( $currency, $total, $amount );
			$state = Notes::history( $anchor )['refunds_by_order'][ $order ];
			crw_same( Refunds::PARTIAL, $state['state'], 'exact monetary classification is independent of display' );
			crw_g1_check_amount( crw_g1_currency_html( $anchor ), $currency, $total, $amount, $iso );
			if ( 'PLN' === $currency ) {
				update_option( 'woocommerce_currency_pos', 'left_space' );
				update_option( 'woocommerce_price_decimal_sep', '.' );
				update_option( 'woocommerce_price_num_decimals', 0 );
				crw_g1_check_amount( crw_g1_currency_html( $anchor ), $currency, $total, $amount, $iso );
				crw_same( $state, Notes::history( $anchor )['refunds_by_order'][ $order ], 'settings change leaves stored refund and classification unchanged' );
			}
		} );
	}
	crw_case( 'A full historical refund stays full after lowering the display precision', static function (): void {
		update_option( 'woocommerce_price_num_decimals', 2 );
		list( $anchor, $order ) = crw_g1_currency_orders( 'PLN', '100.25', '100.25' );
		$state = Notes::history( $anchor )['refunds_by_order'][ $order ];
		crw_same( Refunds::FULL, $state['state'], 'original full classification' );
		update_option( 'woocommerce_price_num_decimals', 0 );
		crw_same( $state, Notes::history( $anchor )['refunds_by_order'][ $order ], 'both stored amounts retain their original precision' );
		crw_g1_check_amount( crw_g1_currency_html( $anchor ), 'PLN', '100.25', '100.25', false );
	} );
	crw_case( 'WooCommerce symbol and wc_price_args filters still control the displayed order currency', static function (): void {
		update_option( 'woocommerce_price_num_decimals', 2 );
		list( $anchor ) = crw_g1_currency_orders( 'CAD', '100', '25' );
		update_option( 'crw_g1_currency_fixture', 'on', false );
		try {
			$html = crw_g1_currency_html( $anchor );
			$view = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			crw_assert( 1 === preg_match( '/25,000\h+CA\$/u', $view ), 'native filter changes precision, position and symbol without a duplicate code' );
			crw_assert( ! str_contains( $html, 'custrefo-refund-currency' ), 'unambiguous filtered symbol' );
		} finally {
			delete_option( 'crw_g1_currency_fixture' );
		}
	} );
} finally {
	foreach ( array_combine( $fields, $backup ) as $name => $value ) {
		update_option( $name, $value );
	}
}
crw_done();
