<?php
/**
 * Short-lived opaque admin continuation and pair tokens.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Encrypts and authenticates boundaries with WordPress' Sodium runtime. */
final class AdminCursor {

	/**
	 * Context-specific key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * Check the native or WordPress-provided Sodium API for protected tokens.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'sodium_crypto_secretbox_open' )
			&& function_exists( 'sodium_bin2base64' ) && function_exists( 'sodium_base642bin' )
			&& defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) && defined( 'SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING' );
	}

	/**
	 * Bind all tokens from this response to the requesting user and index scope.
	 *
	 * @param int   $order Anchor order ID.
	 * @param int   $generation Current usable index generation.
	 * @param array $settings Validated retention and history windows.
	 */
	public function __construct( int $order, int $generation, array $settings ) {
		$context   = wp_json_encode( array( 'custrefo-admin-v1', get_current_blog_id(), get_current_user_id(), $order, $generation, $settings ) );
		$this->key = hash_hmac( 'sha256', $context, Worker::key(), true );
	}

	/**
	 * Issue an opaque continuation or action token.
	 *
	 * @param string $operation Token purpose.
	 * @param array  $value Position or authorized action parameters.
	 * @return string
	 */
	public function issue( string $operation, array $value ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$body  = wp_json_encode( array( time() + 15 * MINUTE_IN_SECONDS, $value ) );
		$seal  = sodium_crypto_secretbox( $body, $nonce, hash_hmac( 'sha256', $operation, $this->key, true ) );
		return 'v1.' . sodium_bin2base64( $nonce . $seal, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
	}

	/**
	 * Open a token only in its original context.
	 *
	 * @param string $operation Expected purpose.
	 * @param string $token Browser-provided opaque value.
	 * @return array|null
	 */
	public function open( string $operation, string $token ): ?array {
		if ( ! preg_match( '/\Av1\.[A-Za-z0-9_-]{56,420}\z/', $token ) ) {
			return null;
		}
		try {
			$raw   = sodium_base642bin( substr( $token, 3 ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$seal  = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$body  = sodium_crypto_secretbox_open( $seal, $nonce, hash_hmac( 'sha256', $operation, $this->key, true ) );
			$data  = false === $body ? array() : json_decode( $body, true, 12, JSON_THROW_ON_ERROR );
			return ( $data[0] ?? 0 ) >= time() && is_array( $data[1] ?? null ) ? $data[1] : null;
		} catch ( \Throwable $exception ) {
			return null;
		}
	}
}
