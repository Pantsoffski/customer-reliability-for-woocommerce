<?php
/** Verify the installed release dependencies and Sodium runtime in the local lab. */

use CustomerReliabilityForWooCommerce\AdminCursor;
use CustomerReliabilityForWooCommerce\Hooks;
use CustomerReliabilityForWooCommerce\Identity\Normalizer;
use CustomerReliabilityForWooCommerce\Plugin;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$case = $args[0] ?? '';
if ( 'phone' === $case ) {
	crw_case( 'Real release and legacy phone metadata coexist in distinct namespaces', static function (): void {
		$release = new ReflectionClass( CustomerReliabilityForWooCommerce\Vendor\libphonenumber\PhoneNumberUtil::class );
		$legacy = new ReflectionClass( libphonenumber\PhoneNumberUtil::class );
		crw_assert( str_starts_with( $release->getFileName(), WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/vendor/' ), 'package-only dependency path' );
		crw_assert( str_starts_with( $legacy->getFileName(), '/tmp/crw-other-phone/vendor/' ), 'independent legacy dependency path' );
		foreach ( array( array( '501222333', 'PL', '+48501222333' ), array( '02079460018', 'GB', '+442079460018' ), array( '2025550128', 'US', '+12025550128' ) ) as list( $number, $region, $expected ) ) {
			crw_same( $expected, Normalizer::phone( $number, $region ), 'scoped data classes support native numbering metadata' );
			$util = libphonenumber\PhoneNumberUtil::getInstance();
			crw_same( $expected, $util->format( $util->parse( $number, $region ), libphonenumber\PhoneNumberFormat::E164 ), 'legacy client remains functional' );
		}
	} );
} elseif ( in_array( $case, array( 'missing-loader', 'corrupt-loader', 'below-php', 'missing-intl' ), true ) ) {
	crw_case( "$case leaves WooCommerce order writes functional", static function (): void {
		crw_same( false, has_action( 'woocommerce_new_order', array( Hooks::class, 'saved' ) ), 'broken package runtime was not registered' );
		$id = crw_order( array( 'billing' => array( 'email' => 'dependency-failure@example.invalid' ) ) )->get_id();
		crw_same( 'processing', wc_get_order( $id )->get_status(), 'native order persisted' );
	} );
} elseif ( 'php-85' === $case ) {
	crw_case( 'PHP 8.5 runs the exact release, Unicode normalization and native order saves', static function (): void {
		crw_assert( 80500 <= PHP_VERSION_ID && 80600 > PHP_VERSION_ID && Plugin::supported(), PHP_VERSION );
		crw_same( '+48501222333', Normalizer::phone( '501222333', 'PL' ), 'namespaced phone data available' );
		$order = crw_order( array( 'billing' => array( 'email' => 'g1-php85@example.invalid' ) ) );
		crw_drain();
		crw_same( 'processing', wc_get_order( $order->get_id() )->get_status(), 'native source persisted and CRW worker reconciled' );
	} );
} elseif ( 'unavailable' === $case ) {
	crw_case( 'Unavailable Sodium API gives a controlled private history failure', static function (): void {
		crw_same( false, AdminCursor::available(), 'missing operation detected' );
		$order = crw_order( array( 'billing' => array( 'email' => 'sodium-disabled@example.invalid' ) ) );
		$route = new ReflectionMethod( CustomerReliabilityForWooCommerce\AdminAjax::class, 'route' );
		$result = $route->invoke( null, $order->get_id(), 'history', 'read' );
		crw_assert( is_wp_error( $result ) && 'custrefo_index_unavailable' === $result->get_error_code(), 'generic unavailable response' );
	} );
} else {
	crw_case( "$case Sodium seals and opens real cursor values", static function () use ( $case ): void {
		crw_assert( AdminCursor::available(), 'supported secretbox and URL-safe encoding functions' );
		$function = new ReflectionFunction( 'sodium_crypto_secretbox' );
		crw_same( 'native' === $case, $function->isInternal(), 'actual implementation type' );
		$context = new AdminCursor( 1, Worker::status()['generation'], Settings::get() );
		$payload = array( 'other' => 100 );
		$token = $context->issue( 'exclude', $payload );
		crw_same( $payload, $context->open( 'exclude', $token ), 'eligible use' );
		crw_same( null, $context->open( 'restore', $token ), 'purpose remains authenticated' );
	} );
}
crw_done();
