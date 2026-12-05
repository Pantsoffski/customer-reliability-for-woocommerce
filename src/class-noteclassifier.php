<?php
/**
 * Conservative classification of WooCommerce internal notes.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Checks native metadata and complete, locally translated WooCommerce patterns. */
final class NoteClassifier {

	public const MANUAL   = 'confirmed_manual';
	public const ROUTINE  = 'recognized_routine';
	public const POSSIBLE = 'possible_system';
	public const UNKNOWN  = 'unknown_internal';
	public const PUBLIC   = 'excluded_customer';

	private const CHANGED  = 'Order status changed from %1$s to %2$s.';
	private const SET      = 'Order status set to %s.';
	private const COD      = 'Payment to be made upon delivery.';
	private const REDUCED  = 'Stock levels reduced:';
	private const RESTORED = 'Stock levels increased:';

	/**
	 * Classify one note from a batch authorized by the caller.
	 *
	 * @param array  $meta Raw note metadata grouped by key.
	 * @param string $content Original note content.
	 * @param string $date Creation date in UTC.
	 * @param string $origin_cutoff Earliest retained manual marker.
	 * @param array  $patterns Lazily populated pattern set local to this page.
	 * @return string
	 */
	public static function classify( array $meta, string $content, string $date, string $origin_cutoff, ?array &$patterns = null ): string {
		foreach ( $meta['is_customer_note'] ?? array() as $visibility ) {
			if ( '0' !== $visibility ) {
				return self::PUBLIC;
			}
		}
		$origins = $meta[ Resources::NOTE_ORIGIN ] ?? array();
		$native  = array( NoteOrigin::NATIVE ) === $origins;
		if ( $date >= $origin_cutoff && $native ) {
			return self::MANUAL;
		}
		$groups = $meta['note_group'] ?? array();
		if ( in_array( 'error', $groups, true ) || in_array( 'payment', $groups, true ) ) {
			return self::UNKNOWN;
		}
		if ( $date >= $origin_cutoff && array( NoteOrigin::STOCK ) === $origins && array( 'product_stock' ) === $groups ) {
			return self::ROUTINE;
		}
		if ( strlen( $content ) > 4096 ) {
			return self::UNKNOWN;
		}

		$content    = self::normalize( $content );
		$patterns ??= self::patterns();
		foreach ( $patterns as $group => $expressions ) {
			foreach ( $expressions as $expression ) {
				if ( 1 === preg_match( $expression, $content ) ) {
					return array( $group ) === $groups && ( ! $origins || $native ) ? self::ROUTINE : self::POSSIBLE;
				}
			}
		}
		return self::UNKNOWN;
	}

	/**
	 * Collect trusted source patterns and currently available local translations.
	 *
	 * @return array
	 */
	private static function patterns(): array {
		$patterns = array(
			'order_update'  => array(),
			'product_stock' => array(),
		);
		$locales  = array_unique( array_merge( array( determine_locale(), 'en_US', get_locale(), get_user_locale() ), array_slice( get_available_languages(), 0, 12 ) ) );
		foreach ( $locales as $locale ) {
			$switched = switch_to_locale( $locale );
			if ( ! $switched && determine_locale() !== $locale ) {
				continue;
			}
			try {
				self::append_patterns( $patterns );
			} finally {
				if ( $switched ) {
					restore_previous_locale();
				}
			}
		}
		return array_map( 'array_unique', $patterns );
	}

	/**
	 * Compile status and inventory patterns for the current locale.
	 *
	 * @param array $patterns Patterns grouped by native note group.
	 */
	private static function append_patterns( array &$patterns ): void {
		$labels = array_values( wc_get_order_statuses() );
		// WooCommerce falls back to the raw status slug for unregistered labels.
		$labels[] = wc_get_order_status_name( 'checkout-draft' );
		$labels[] = 'checkout-draft';
		$labels   = array_filter( $labels, static fn( mixed $label ): bool => is_string( $label ) && '' !== $label && strlen( $label ) <= 200 );
		$labels   = array_map( static fn( string $label ): string => preg_quote( self::normalize( $label ), '~' ), $labels );
		$status   = '(?:' . implode( '|', array_unique( $labels ) ) . ')';

		// These are WooCommerce-owned message IDs, looked up in its local catalog.
		// phpcs:disable WordPress.WP.I18n.TextDomainMismatch, WordPress.WP.I18n.NonSingularStringLiteralText
		$changed = self::status_pattern( __( self::CHANGED, 'woocommerce' ), 2, $status );
		$set     = self::status_pattern( __( self::SET, 'woocommerce' ), 1, $status );
		$cod     = self::literal( __( self::COD, 'woocommerce' ) );
		$stock   = array( self::literal( __( self::REDUCED, 'woocommerce' ) ), self::literal( __( self::RESTORED, 'woocommerce' ) ) );
		// phpcs:enable WordPress.WP.I18n.TextDomainMismatch, WordPress.WP.I18n.NonSingularStringLiteralText

		if ( '' !== $changed ) {
			$patterns['order_update'][] = '~\A' . $changed . '\z~u';
			if ( '' !== $cod ) {
				$patterns['order_update'][] = '~\A' . $cod . ' ' . $changed . '\z~u';
			}
		}
		if ( '' !== $set ) {
			$patterns['order_update'][] = '~\A' . $set . '\z~u';
		}
		$amount     = '[+\-−]?\p{Nd}{1,14}(?:[.,٫]\p{Nd}{1,8})?';
		$transition = $amount . ' ?(?:→|->|⇒) ?' . $amount;
		$item       = '[^<>\r\n]{1,512}? (?:\(' . $transition . '\)|' . $transition . ')';
		foreach ( array_filter( $stock ) as $prefix ) {
			$patterns['product_stock'][] = '~\A' . $prefix . ' ' . $item . '(?:[,;] ' . $item . '){0,49}\z~u';
		}
	}

	/**
	 * Replace regular or positional sprintf placeholders with known status labels.
	 *
	 * @param string $template Native or translated message.
	 * @param int    $count Expected number of parameters.
	 * @param string $status Regular expression for a known status label.
	 * @return string
	 */
	private static function status_pattern( string $template, int $count, string $status ): string {
		$parts = preg_split( '/(%(?:[1-2]\$)?s)/', self::normalize( $template ), -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( count( $parts ) !== 2 * $count + 1 || mb_strlen(
			trim(
				implode(
					'',
					array_intersect_key(
						$parts,
						array(
							0 => true,
							2 => true,
							4 => true,
						)
					)
				)
			)
		) < 5
			|| ! preg_match( '/[.!؟。！]$/u', $template ) ) {
			return '';
		}
		$pattern = '';
		$args    = array();
		foreach ( $parts as $index => $part ) {
			if ( 0 === $index % 2 ) {
				$pattern .= preg_quote( $part, '~' );
				continue;
			}
			$args[]   = '%s' === $part ? (int) ( ( $index + 1 ) / 2 ) : (int) $part[1];
			$pattern .= $status;
		}
		sort( $args );
		return range( 1, $count ) === $args ? $pattern : '';
	}

	/**
	 * Quote a trusted literal message prefix without accepting a bare placeholder.
	 *
	 * @param string $value Native prefix.
	 * @return string
	 */
	private static function literal( string $value ): string {
		$value = self::normalize( $value );
		return mb_strlen( $value ) >= 5 && ! str_contains( $value, '%' ) ? preg_quote( $value, '~' ) : '';
	}

	/**
	 * Normalize only comparison whitespace and equivalent entities.
	 *
	 * @param string $value String to compare.
	 * @return string
	 */
	private static function normalize( string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = str_replace( array( "\u{061C}", "\u{200E}", "\u{200F}" ), '', $value );
		return trim( preg_replace( '/[\p{Z}\s]+/u', ' ', $value ) ?? $value );
	}
}
