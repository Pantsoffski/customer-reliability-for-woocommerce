<?php
/**
 * Versioned schema installation and upgrades.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Installs the CRW-owned projection and records tables for a site. */
final class Schema {

	public const VERSION = 1;

	/**
	 * Bring a site schema up to date under the site worker lock.
	 *
	 * @return bool True if this schema can be used.
	 */
	public static function ensure(): bool {
		$version = (int) get_option( Resources::SCHEMA, 0 );
		if ( self::VERSION === $version ) {
			return true;
		}
		if ( self::VERSION < $version || ! Resources::acquire() ) {
			return false;
		}

		try {
			wp_cache_delete( Resources::SCHEMA, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$version = (int) get_option( Resources::SCHEMA, 0 );
			if ( self::VERSION === $version ) {
				return true;
			}
			if ( self::VERSION < $version ) {
				return false;
			}
			$engines = array_column( Database::rows( 'SHOW ENGINES' ), 'Support', 'Engine' );
			if ( ! in_array( $engines['InnoDB'] ?? '', array( 'DEFAULT', 'YES' ), true ) ) {
				return false;
			}
			return self::migrate( $version );
		} finally {
			Resources::release();
		}
	}

	/**
	 * Run the supported schema step and checkpoint after every table exists.
	 *
	 * @param int $version Existing version.
	 * @return bool Whether the schema is ready.
	 */
	private static function migrate( int $version ): bool {
		if ( 0 !== $version ) {
			return false;
		}
		self::install();
		return update_option( Resources::SCHEMA, self::VERSION, false );
	}

	/** Install the initial layout. Each CREATE can be repeated after an interruption. */
	private static function install(): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Installation of a CRW-owned table.
		Database::execute(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
				record_id bigint unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint unsigned NOT NULL,
				related_order_id bigint unsigned NOT NULL DEFAULT 0,
				kind varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				created_gmt datetime NOT NULL,
				description text CHARACTER SET utf8mb4 NULL,
				PRIMARY KEY (record_id),
				UNIQUE KEY order_kind (order_id,kind,related_order_id),
				KEY related_order (related_order_id,kind,order_id),
				KEY expiry (kind,created_gmt,record_id),
				KEY event_expiry (related_order_id,created_gmt,record_id)
				) ENGINE=InnoDB',
				$wpdb->prefix . Resources::RECORDS
			) . ' ' . $charset_collate
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Installation of a CRW-owned table.
		Database::execute(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
			order_id bigint unsigned NOT NULL,
			revision binary(16) NOT NULL,
			phase tinyint unsigned NOT NULL DEFAULT 1,
			generation bigint unsigned NOT NULL DEFAULT 0,
			created_gmt datetime DEFAULT NULL,
			PRIMARY KEY (order_id),
			KEY queue (phase,order_id),
			KEY generation (generation,order_id),
			KEY expiry (created_gmt,order_id)
		) ENGINE=InnoDB',
				$wpdb->prefix . Resources::ORDERS
			) . ' ' . $charset_collate
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Installation of a CRW-owned table.
		Database::execute(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
			order_id bigint unsigned NOT NULL,
			kind tinyint unsigned NOT NULL,
			digest binary(32) NOT NULL,
			created_gmt datetime NOT NULL,
			PRIMARY KEY (order_id,kind,digest),
			KEY lookup (kind,digest,created_gmt,order_id)
		) ENGINE=InnoDB',
				$wpdb->prefix . Resources::TOKENS
			) . ' ' . $charset_collate
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Installation of a CRW-owned table.
		Database::execute(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
				category_id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				owner varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				meaning varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				PRIMARY KEY (category_id)
				) ENGINE=InnoDB',
				$wpdb->prefix . Resources::EVENT_CATEGORIES
			) . ' ' . $charset_collate
		);
	}
}
