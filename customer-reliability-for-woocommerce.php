<?php
/**
 * Plugin Name: Customer Reliability for WooCommerce
 * Description: Find related WooCommerce orders and record private order events.
 * Version: 1.0.0
 * Requires at least: 7.0.9
 * Requires PHP: 8.3
 * Requires Plugins: woocommerce
 * WC requires at least: 11.2.2
 * WC tested up to: 11.3.1
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: customer-reliability-for-woocommerce
 * Domain Path: /languages
 *
 * @package CustomerReliabilityForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/class-plugin.php';

\CustomerReliabilityForWooCommerce\Plugin::register( __FILE__ );
