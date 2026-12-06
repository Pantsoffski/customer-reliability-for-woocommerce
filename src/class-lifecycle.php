<?php
/**
 * WordPress activation, upgrade and deactivation integration.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Initializes sites lazily and suspends indexing without erasing data. */
final class Lifecycle {

	public const INTERVAL = 'crw_wc_minute';

	/**
	 * Plugin file relative to the installed plugins directory.
	 *
	 * @var string
	 */
	private static string $basename;

	/**
	 * Register site maintenance and local scheduling.
	 *
	 * @param string $basename WordPress plugin basename.
	 */
	public static function register( string $basename ): void {
		self::$basename = $basename;
		// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- The site lock and 1.5 s work budget bound indexing overhead.
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		add_action( 'init', array( self::class, 'ensure' ), 30 );
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 20 );
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ), 9 );
	}

	/**
	 * Add a private schedule.
	 *
	 * @param array $schedules Available schedules.
	 * @return array
	 */
	public static function schedules( array $schedules ): array {
		$schedules[ self::INTERVAL ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Customer reliability indexing interval', 'customer-reliability-for-woocommerce' ),
		);
		return $schedules;
	}

	/** Activate the current site. Other network sites initialize on their first request. */
	public static function activate(): void {
		// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- Initial registration of the same bounded worker.
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		if ( ! self::ensure() ) {
			wp_die(
				esc_html__( 'Customer Reliability for WooCommerce could not start its index. Check that the database supports InnoDB and GET_LOCK, that WordPress can create and alter tables, and that WP-Cron can schedule events. Then try activating again.', 'customer-reliability-for-woocommerce' ),
				'',
				array( 'back_link' => true )
			);
		}
	}

	/**
	 * Establish the schema, key and one scheduled event.
	 *
	 * @return bool Whether the index can be scheduled.
	 */
	public static function ensure(): bool {
		try {
			// A storefront request can continue to queue native writes during the additive upgrade.
			if ( in_array( (int) get_option( Resources::SCHEMA ), array( 3, 4 ), true ) && ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
				return false;
			}
			if ( ! Schema::ensure() ) {
				return false;
			}
			if ( false === get_option( Resources::KEY ) ) {
				add_option( Resources::KEY, bin2hex( random_bytes( 32 ) ), '', false );
				Worker::key();
			}
			if ( get_option( Resources::PAUSED ) ) {
				if ( ! Worker::request_rebuild() ) {
					return false;
				}
				delete_option( Resources::PAUSED );
			}
			if ( ! wp_next_scheduled( Resources::TICK ) && Resources::acquire() ) {
				try {
					wp_cache_delete( 'cron', 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					if ( ! wp_next_scheduled( Resources::TICK ) ) {
						$result = wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, Resources::TICK, array(), true );
						if ( is_wp_error( $result ) ) {
							update_option( Resources::WORKER_ERROR, true, false );
						}
					}
				} finally {
					Resources::release();
				}
			}
		} catch ( \Throwable $exception ) {
			// An interrupted schema or scheduler operation is retried on the next eligible request.
			return false;
		}
		return false !== wp_next_scheduled( Resources::TICK );
	}

	/**
	 * Prepare a new site when both plugins are network-active.
	 *
	 * @param \WP_Site $site Initialized site.
	 */
	public static function initialize_site( \WP_Site $site ): void {
		$active = (array) get_network_option( (int) $site->network_id, 'active_sitewide_plugins', array() );
		if ( ! isset( $active[ self::$basename ], $active['woocommerce/woocommerce.php'] ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		try {
			self::ensure();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Remove CRW custom tables before WordPress removes its own site tables.
	 *
	 * @param \WP_Site $site Site being removed.
	 */
	public static function uninitialize_site( \WP_Site $site ): void {
		switch_to_blog( (int) $site->blog_id );
		try {
			Uninstaller::site( microtime( true ) + 12 );
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Stop tasks on deactivation, including network-wide deactivation.
	 *
	 * @param bool $network_wide Deactivating across this network.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( ! is_multisite() || ! $network_wide ) {
			self::pause( true );
			return;
		}
		$last = 0;
		$ids  = Uninstaller::sites_after( $last, get_current_network_id() );
		while ( $ids ) {
			foreach ( $ids as $id ) {
				switch_to_blog( $id );
				try {
					self::pause( true );
				} finally {
					restore_current_blog();
				}
				$last = $id;
			}
			$ids = Uninstaller::sites_after( $last, get_current_network_id() );
		}
	}

	/**
	 * Suspend indexing and cancel this site's work without erasing orders.
	 *
	 * @param bool $clean_scheduler Clean reserved Action Scheduler jobs.
	 */
	public static function pause( bool $clean_scheduler = false ): void {
		if ( get_option( Resources::SCHEMA ) || get_option( Resources::KEY ) ) {
			update_option( Resources::PAUSED, true, false );
		}
		wp_unschedule_hook( Resources::TICK );
		if ( $clean_scheduler ) {
			SchedulerCleanup::clean( false );
		}
	}
}
