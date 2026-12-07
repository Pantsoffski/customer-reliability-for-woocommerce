<?php
/**
 * Registry of resources owned by CRW.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Uses exact names for installation, scheduling and teardown. */
final class Resources {

	// WordPress stores both native screen identifiers in shared user preferences.
	public const ADMIN_COLUMN         = 'custrefo_history';
	public const ADMIN_BOX            = 'custrefo_history';
	public const ADMIN_SCREEN_OPTIONS = array(
		'manageedit-shop_ordercolumnshidden',
		'managewoocommerce_page_wc-orderscolumnshidden',
		'closedpostboxes_shop_order',
		'closedpostboxes_woocommerce_page_wc-orders',
		'metaboxhidden_shop_order',
		'metaboxhidden_woocommerce_page_wc-orders',
		'meta-box-order_shop_order',
		'meta-box-order_woocommerce_page_wc-orders',
	);

	public const ORDERS           = 'custrefo_orders';
	public const TOKENS           = 'custrefo_tokens';
	public const RECORDS          = 'custrefo_records';
	public const EVENT_CATEGORIES = 'custrefo_event_categories';
	public const TABLES           = array( self::ORDERS, self::TOKENS, self::RECORDS, self::EVENT_CATEGORIES );

	public const SCHEMA         = 'custrefo_schema_version';
	public const SETTINGS       = 'custrefo_settings';
	public const KEY            = 'custrefo_hmac_key';
	public const STATE          = 'custrefo_index_state';
	public const PAUSED         = 'custrefo_paused';
	public const REPAIR         = 'custrefo_repair_required';
	public const WORKER_ERROR   = 'custrefo_worker_error';
	public const MAINTENANCE    = 'custrefo_records_maintenance';
	public const SCOPE_CHANGED  = 'custrefo_scope_changed';
	public const OPTIONS        = array( self::SCHEMA, self::SETTINGS, self::KEY, self::STATE, self::PAUSED, self::REPAIR, self::WORKER_ERROR, self::MAINTENANCE, self::SCOPE_CHANGED );
	public const NETWORK_CURSOR = 'custrefo_uninstall_cursor';

	public const TICK         = 'custrefo_index_tick';
	public const AS_GROUP     = 'custrefo_index';
	public const AS_HOOKS     = array( self::TICK );
	public const NOTE_ORIGIN  = '_custrefo_note_origin';
	public const COMMENT_META = array( self::NOTE_ORIGIN );
	public const TRANSIENTS   = array();
	public const CACHE_KEYS   = array();
	public const CACHE_GROUP  = 'custrefo';

	/**
	 * Name of the per-site lock on the current database connection.
	 *
	 * @return string
	 */
	public static function lock_name(): string {
		global $wpdb;
		return 'custrefo_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 48 );
	}

	/**
	 * Acquire the site lock. Database connections release it on termination.
	 *
	 * @return bool
	 */
	public static function acquire(): bool {
		global $wpdb;
		$row = Database::rows( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0) AS acquired', self::lock_name() ) );
		return 1 === (int) ( $row[0]['acquired'] ?? 0 );
	}

	/** Release the site lock after finishing. */
	public static function release(): void {
		global $wpdb;
		Database::rows( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) );
	}
}
