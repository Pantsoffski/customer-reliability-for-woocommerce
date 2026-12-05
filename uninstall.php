<?php
/**
 * Remove Customer Reliability for WooCommerce data.
 *
 * @package CustomerReliabilityForWooCommerce
 */

( defined( 'ABSPATH' ) && defined( 'WP_UNINSTALL_PLUGIN' ) ) || exit;

require_once __DIR__ . '/src/class-database.php';
require_once __DIR__ . '/src/class-resources.php';
require_once __DIR__ . '/src/class-schedulercleanup.php';
require_once __DIR__ . '/src/class-uninstaller.php';

try {
	\CustomerReliabilityForWooCommerce\Uninstaller::all();
} catch ( \Throwable $exception ) {
	wp_die( esc_html__( 'Customer Reliability for WooCommerce could not finish removing its data. Retry the deletion or run the WordPress CLI uninstall command for this plugin.', 'customer-reliability-for-woocommerce' ) );
}
