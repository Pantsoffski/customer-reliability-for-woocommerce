<?php
/**
 * Strict parsing for WordPress nonces submitted by the admin UI.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Provides sanitized nonce strings to the pluggable WordPress verifier. */
final class AdminNonce {

	/**
	 * Read a nonce from POST without accepting input changed by sanitization.
	 *
	 * @param string $name Nonce field name selected by the caller.
	 * @return string An empty string for invalid or missing input.
	 */
	public static function post( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Type and format must be checked before sanitizing input for the caller's nonce verification.
		$raw = $_POST[ $name ] ?? '';
		if ( ! is_string( $raw ) || 1 !== preg_match( '/\A[a-zA-Z0-9]{10}\z/', $raw ) ) {
			return '';
		}
		$clean = sanitize_text_field( wp_unslash( $raw ) );
		return $clean === $raw ? $clean : '';
	}
}
