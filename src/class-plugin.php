<?php
/**
 * Plugin bootstrap and lifecycle entry points.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use libphonenumber\PhoneNumberUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the site-scoped services after WooCommerce has loaded.
 */
final class Plugin {

	public const VERSION = '1.0.1';
	public const MIN_WP  = '7.0';
	public const MIN_WC  = '11.2.2';

	/**
	 * Main plugin file.
	 *
	 * @var string
	 */
	private static string $file;

	/**
	 * Register lifecycle hooks even when WooCommerce is absent.
	 *
	 * @param string $file Main plugin file.
	 */
	public static function register( string $file ): void {
		self::$file = $file;

		spl_autoload_register(
			static function ( string $qualified_name ): void {
				$prefix = __NAMESPACE__ . '\\';
				if ( 0 === strncmp( $qualified_name, $prefix, strlen( $prefix ) ) ) {
					$parts = explode( '\\', substr( $qualified_name, strlen( $prefix ) ) );
					foreach ( $parts as $part ) {
						if ( ! preg_match( '/^[a-zA-Z][a-zA-Z0-9_]*$/D', $part ) ) {
							return;
						}
					}

					$filename = 'class-' . strtolower( array_pop( $parts ) ) . '.php';
					$parts[]  = $filename;
					$path     = __DIR__ . '/' . implode( '/', $parts );
					if ( is_readable( $path ) ) {
						require $path;
					}
				}
			}
		);

		register_activation_hook( $file, array( self::class, 'activate' ) );
		register_deactivation_hook( $file, array( Lifecycle::class, 'deactivate' ) );
		add_action( 'before_woocommerce_init', array( self::class, 'compatible' ) );
		add_action( 'plugins_loaded', array( self::class, 'boot' ), 20 );
	}

	/** Check the complete runtime before creating any plugin data. */
	public static function activate(): void {
		if ( ! self::load_runtime() ) {
			wp_die( esc_html( self::requirements_message() ), '', array( 'back_link' => true ) );
		}
		Lifecycle::activate();
	}

	/** Declare compatibility before WooCommerce initializes features. */
	public static function compatible(): void {
		if ( self::supported() && class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', self::$file, true );
		}
	}

	/**
	 * Check the runtime before loading Composer packages.
	 *
	 * @param bool $with_woo Check the loaded WooCommerce version.
	 * @return bool
	 */
	public static function supported( bool $with_woo = true ): bool {
		global $wp_version;

		return PHP_VERSION_ID >= 80300
			&& version_compare( $wp_version, self::MIN_WP, '>=' )
			&& extension_loaded( 'intl' )
			&& extension_loaded( 'mbstring' )
			// SQLite adapters may emulate the lock and engine queries without providing the supported MySQL/MariaDB contract.
			&& ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE )
			&& ( ! defined( 'DATABASE_TYPE' ) || 'sqlite' !== DATABASE_TYPE )
			&& is_readable( dirname( self::$file ) . '/vendor/autoload.php' )
			&& ( ! $with_woo || ( defined( 'WC_VERSION' ) && version_compare( WC_VERSION, self::MIN_WC, '>=' ) ) );
	}

	/** Attach services once the support checks pass. */
	public static function boot(): void {
		if ( ! self::load_runtime() ) {
			if ( PHP_VERSION_ID >= 80300 ) {
				Hooks::register_inactive();
			}
			add_action( 'admin_notices', array( self::class, 'requirements_notice' ) );
			add_action( 'network_admin_notices', array( self::class, 'requirements_notice' ) );
			return;
		}

		Lifecycle::register( plugin_basename( self::$file ) );
		Hooks::register();
		if ( is_admin() ) {
			Admin::register( self::$file );
		}
	}

	/**
	 * Load the bundled phone normalizer without disrupting WooCommerce on failure.
	 *
	 * @return bool Whether the runtime can start.
	 */
	private static function load_runtime(): bool {
		if ( ! self::supported() ) {
			return false;
		}
		try {
			require_once dirname( self::$file ) . '/vendor/autoload.php';
			return class_exists( PhoneNumberUtil::class );
		} catch ( \Throwable $exception ) {
			return false;
		}
	}

	/** Show dependency errors to users who can manage plugins. */
	public static function requirements_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$related = in_array( $screen->id, array( 'plugins', 'plugins-network', 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders' ), true )
			|| ( 'woocommerce_page_wc-settings' === $screen->id && AdminSettings::current() );
		if ( $related ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( self::requirements_message() ) . '</p></div>';
		}
	}

	/** Describe the conditions the user can check before retrying. */
	private static function requirements_message(): string {
		return __( 'Customer Reliability for WooCommerce needs WordPress 7.0, WooCommerce 11.2.2, PHP 8.3 or newer, the intl and mbstring extensions, MySQL or MariaDB with InnoDB and GET_LOCK, and the bundled Composer dependencies.', 'customer-reliability-for-woocommerce' );
	}
}
