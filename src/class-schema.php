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

	public const VERSION = 5;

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
			self::migrate( $version );
			return update_option( Resources::SCHEMA, self::VERSION, false );
		} finally {
			Resources::release();
		}
	}

	/**
	 * Create missing tables and add the v2 publication fence to v1.
	 *
	 * @param int $version Existing version.
	 */
	private static function migrate( int $version ): void {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Installation of a CRW-owned table.
		Database::execute(
			$wpdb->prepare(
				'CREATE TABLE IF NOT EXISTS %i (
				record_id bigint unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint unsigned NOT NULL,
				related_order_id bigint unsigned NOT NULL DEFAULT 0,
				kind varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				created_gmt datetime NOT NULL,
				PRIMARY KEY (record_id),
				UNIQUE KEY order_kind (order_id,kind,related_order_id),
				KEY related_order (related_order_id,kind,order_id),
				KEY expiry (kind,created_gmt,record_id)
				) ENGINE=InnoDB',
				$wpdb->prefix . Resources::RECORDS
			) . ' ' . $charset_collate
		);
		if ( $version < 4 ) {
			self::migrate_events();
		}
		self::add_event_descriptions();
		if ( $version >= 2 ) {
			return;
		}

		$orders = $wpdb->prefix . Resources::ORDERS;
		$tokens = $wpdb->prefix . Resources::TOKENS;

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
				$orders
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
				$tokens
			) . ' ' . $charset_collate
		);

		$column = Database::rows( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field = %s', $orders, 'generation' ) );
		if ( ! $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Additive migration of a CRW-owned table.
			Database::execute( $wpdb->prepare( 'ALTER TABLE %i ADD generation bigint unsigned NOT NULL DEFAULT 0, ADD KEY generation (generation,order_id)', $orders ) );
		}

		if ( $version > 0 ) {
			update_option( Resources::REPAIR, true, false );
		}
	}

	/** Widen the event code and retain both legacy occurrences with their own dates. */
	private static function migrate_events(): void {
		global $wpdb;
		$table = $wpdb->prefix . Resources::RECORDS;
		if ( ! Database::rows( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field=%s', $table, 'variant' ) ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Additive change to the CRW-owned records table.
			Database::execute(
				$wpdb->prepare(
					'ALTER TABLE %i MODIFY kind varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
					ADD variant tinyint unsigned NOT NULL DEFAULT 0, DROP KEY order_kind, ADD UNIQUE KEY order_kind (order_id,kind,related_order_id,variant)',
					$table
				)
			);
		}
		Database::execute(
			$wpdb->prepare(
				'UPDATE %i SET variant=IF(kind=%s,1,2),kind=%s WHERE related_order_id=0 AND kind IN (%s,%s)',
				$table,
				'uncollected',
				'failed_delivery',
				'uncollected',
				'refused'
			)
		);
	}

	/** Add private description storage and reserve stable extension category identities. */
	private static function add_event_descriptions(): void {
		global $wpdb;
		$table = $wpdb->prefix . Resources::RECORDS;
		if ( ! Database::rows( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field=%s', $table, 'description' ) ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Additive change to the CRW-owned records table.
			Database::execute( $wpdb->prepare( 'ALTER TABLE %i MODIFY kind varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, ADD description text CHARACTER SET utf8mb4 NULL, ADD KEY event_expiry (related_order_id,created_gmt,record_id)', $table ) );
		}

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
			) . ' ' . $wpdb->get_charset_collate()
		);
	}
}
