<?php
/**
 * Standalone teardown for site-scoped plugin data.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Removes exact owned resources without loading WooCommerce. */
final class Uninstaller {

	/** Remove owned resources from all sites and checkpoint multisite progress. */
	public static function all(): void {
		$deadline = microtime( true ) + ( defined( 'WP_CLI' ) && WP_CLI ? 3600 : 12 );
		if ( ! is_multisite() ) {
			self::site( $deadline );
			self::screen_options( '', $deadline );
			return;
		}

		$network = get_current_network_id();
		$last    = (int) get_network_option( $network, Resources::NETWORK_CURSOR, 0 );
		$ids     = self::sites_after( $last );
		while ( $ids ) {
			foreach ( $ids as $id ) {
				switch_to_blog( $id );
				try {
					self::site( $deadline );
				} finally {
					restore_current_blog();
				}
				$last = $id;
				update_network_option( $network, Resources::NETWORK_CURSOR, $last );
			}
			$ids = self::sites_after( $last );
		}
		self::screen_options( '', $deadline );
		delete_network_option( $network, Resources::NETWORK_CURSOR );
	}

	/**
	 * Get a bounded page of sites using the stable network-wide blog ID.
	 *
	 * @param int $after Last site processed.
	 * @param int $network Filter to a network, or zero to include all.
	 * @return int[]
	 */
	public static function sites_after( int $after, int $network = 0 ): array {
		global $wpdb;
		$rows = Database::rows(
			$wpdb->prepare( 'SELECT blog_id FROM %i WHERE blog_id>%d AND (%d=0 OR site_id=%d) ORDER BY blog_id LIMIT 50', $wpdb->blogs, $after, $network, $network )
		);
		return array_map( 'intval', array_column( $rows, 'blog_id' ) );
	}

	/**
	 * Clean a single site.
	 *
	 * @param float $deadline Stop rather than allow core to delete files after partial cleanup.
	 * @throws \RuntimeException When the site's owned resources could not be removed.
	 */
	public static function site( float $deadline ): void {
		global $wpdb;

		if ( microtime( true ) >= $deadline || ! Resources::acquire() ) {
			throw new \RuntimeException( 'CRW cleanup must be resumed.' );
		}
		try {
			$cleared = wp_unschedule_hook( Resources::TICK, true );
			if ( false === $cleared || is_wp_error( $cleared ) ) {
				throw new \RuntimeException( 'CRW could not unschedule its WP-Cron work.' );
			}
			SchedulerCleanup::clean( true, $deadline );
			self::comment_meta( $deadline );
			self::screen_options( $wpdb->prefix, $deadline );

			foreach ( Resources::TABLES as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the registry's exact CRW-owned tables.
				Database::execute( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
			}
			foreach ( Resources::TRANSIENTS as $name ) {
				delete_transient( $name );
			}
			foreach ( Resources::CACHE_KEYS as $key ) {
				wp_cache_delete( $key, Resources::CACHE_GROUP );
			}
			foreach ( Resources::OPTIONS as $option ) {
				delete_option( $option );
				if ( false !== get_option( $option, false ) ) {
					throw new \RuntimeException( 'CRW could not remove an option.' );
				}
			}
		} finally {
			Resources::release();
		}
	}

	/**
	 * Remove CRW entries without deleting or resetting shared screen options.
	 *
	 * @param string $prefix Site prefix or an empty string for global preferences.
	 * @param float  $deadline Bootstrap teardown time budget.
	 * @throws \RuntimeException When metadata cleanup must be resumed.
	 */
	private static function screen_options( string $prefix, float $deadline ): void {
		global $wpdb;
		$needle = '%' . $wpdb->esc_like( Resources::ADMIN_BOX ) . '%';
		foreach ( Resources::ADMIN_SCREEN_OPTIONS as $option ) {
			$last = 0;
			$key  = $prefix . $option;
			do {
				if ( microtime( true ) >= $deadline ) {
					throw new \RuntimeException( 'CRW screen preference cleanup ran out of time.' );
				}
				$rows = Database::rows(
					$wpdb->prepare(
						'SELECT umeta_id,user_id,meta_value FROM %i WHERE meta_key=%s AND BINARY meta_key=%s AND meta_value LIKE %s AND umeta_id>%d ORDER BY umeta_id LIMIT 100',
						$wpdb->usermeta,
						$key,
						$key,
						$needle,
						$last
					)
				);
				foreach ( $rows as $row ) {
					$last  = (int) $row['umeta_id'];
					$value = maybe_unserialize( $row['meta_value'] );
					if ( ! is_array( $value ) ) {
						continue;
					}
					$updated = self::remove_screen_entry( $value, str_starts_with( $option, 'meta-box-order_' ) );
					if ( $updated !== $value ) {
						$changed = Database::execute(
							$wpdb->prepare( 'UPDATE %i SET meta_value=%s WHERE umeta_id=%d AND BINARY meta_key=%s AND BINARY meta_value=%s', $wpdb->usermeta, maybe_serialize( $updated ), $last, $key, $row['meta_value'] )
						);
						if ( ! $changed ) {
							throw new \RuntimeException( 'CRW screen preference cleanup must be retried after a concurrent update.' );
						}
						wp_cache_delete( (int) $row['user_id'], 'user_meta' );
					}
				}
				$remaining = 100 === count( $rows );
			} while ( $remaining );
		}
	}

	/**
	 * Preserve other values in the native checkbox and metabox ordering formats.
	 *
	 * @param array $value Existing user option.
	 * @param bool  $layout True for the map of comma-separated metabox layouts.
	 * @return array
	 */
	private static function remove_screen_entry( array $value, bool $layout ): array {
		if ( ! $layout ) {
			return array_filter( $value, static fn( mixed $id ): bool => Resources::ADMIN_BOX !== $id );
		}
		foreach ( $value as $area => $ids ) {
			if ( is_string( $ids ) ) {
				$value[ $area ] = implode( ',', array_filter( explode( ',', $ids ), static fn( string $id ): bool => Resources::ADMIN_BOX !== $id ) );
			}
		}
		return $value;
	}

	/**
	 * Remove reserved metadata keys on order notes and orphaned rows.
	 *
	 * @param float $deadline Time budget.
	 * @throws \RuntimeException When metadata cleanup must be resumed.
	 */
	private static function comment_meta( float $deadline ): void {
		global $wpdb;

		foreach ( Resources::COMMENT_META as $key ) {
			do {
				if ( microtime( true ) >= $deadline ) {
					throw new \RuntimeException( 'CRW comment metadata cleanup ran out of time.' );
				}
				$rows = Database::rows(
					$wpdb->prepare(
						'SELECT m.meta_id FROM %i m LEFT JOIN %i c ON c.comment_ID=m.comment_id
						WHERE m.meta_key=%s AND BINARY m.meta_key=%s AND (c.comment_ID IS NULL OR c.comment_type=%s) ORDER BY m.meta_id LIMIT 200',
						$wpdb->commentmeta,
						$wpdb->comments,
						$key,
						$key,
						'order_note'
					)
				);
				foreach ( $rows as $row ) {
					$id   = (int) $row['meta_id'];
					$meta = get_metadata_by_mid( 'comment', $id );
					if ( $meta && $key === $meta->meta_key && ! delete_metadata_by_mid( 'comment', $id ) ) {
						throw new \RuntimeException( 'CRW could not remove its note metadata.' );
					}
				}
				$batch_size = count( $rows );
			} while ( 200 === $batch_size );
		}
	}
}
