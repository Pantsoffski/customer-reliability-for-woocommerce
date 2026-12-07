<?php
/**
 * Site settings and time bounds for customer history.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Provides separate history and retention windows. */
final class Settings {

	public const WINDOWS  = array( 12, 24, 36, 60, 0 );
	public const DEFAULTS = array(
		'history_months'     => 24,
		'retention_months'   => 24,
		'event_months'       => 24,
		'correction_months'  => 0,
		'note_origin_months' => 0,
	);

	/**
	 * Read validated settings.
	 *
	 * @return array
	 */
	public static function get(): array {
		$stored = get_option( Resources::SETTINGS, array() );
		$result = self::DEFAULTS;
		foreach ( $result as $name => $default ) {
			$value = is_array( $stored ) ? ( $stored[ $name ] ?? $default ) : $default;
			if ( in_array( $value, self::WINDOWS, true ) ) {
				$result[ $name ] = $value;
			}
		}
		return $result;
	}

	/**
	 * Update a window through the internal administrator API.
	 *
	 * @param array $changes Settings to update.
	 * @return array|\WP_Error
	 */
	public static function update( array $changes ): array|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error( 'custrefo_forbidden', __( 'You cannot change customer history settings.', 'customer-reliability-for-woocommerce' ) );
		}
		foreach ( $changes as $name => $value ) {
			if ( ! array_key_exists( $name, self::DEFAULTS ) || ! in_array( $value, self::WINDOWS, true ) ) {
				return new \WP_Error( 'custrefo_invalid_settings', __( 'Choose a supported customer history interval.', 'customer-reliability-for-woocommerce' ) );
			}
		}
		if ( ! Resources::acquire() ) {
			return new \WP_Error( 'custrefo_busy', __( 'Customer history indexing is busy. Try again shortly.', 'customer-reliability-for-woocommerce' ) );
		}
		try {
			wp_cache_delete( Resources::SETTINGS, 'options' );
			$current = self::get();
			$updated = array_replace( $current, $changes );
			if ( isset( $changes['history_months'] ) && ! isset( $changes['retention_months'] )
				&& self::cutoff( $updated['history_months'] ) < self::cutoff( $current['history_months'] )
				&& self::cutoff( $updated['history_months'] ) < self::cutoff( $current['retention_months'] ) ) {
				$updated['retention_months'] = $updated['history_months'];
			}
			if ( $updated !== $current && ! update_option( Resources::SETTINGS, $updated, false ) ) {
				return new \WP_Error( 'custrefo_write_failed', __( 'Customer history settings could not be saved.', 'customer-reliability-for-woocommerce' ) );
			}
			return $updated;
		} finally {
			Resources::release();
		}
	}

	/**
	 * Get a UTC cutoff with end-of-month clamping. Zero means no age limit.
	 *
	 * @param int      $months Number of calendar months.
	 * @param int|null $now Current time, injectable for tests.
	 * @return string
	 */
	public static function cutoff( int $months, ?int $now = null ): string {
		if ( 0 === $months ) {
			return '1000-01-01 00:00:00';
		}
		$date  = new \DateTimeImmutable( '@' . ( $now ?? time() ) );
		$month = $date->modify( 'first day of this month' )->modify( '-' . $months . ' months' );
		$day   = min( (int) $date->format( 'd' ), (int) $month->format( 't' ) );
		return $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'm' ), $day )->format( 'Y-m-d H:i:s' );
	}
}
