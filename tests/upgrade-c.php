<?php
/**
 * Capture the exact version 0.1.0 projection and compare after an in-place update.
 */

use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$phase = $args[0] ?? '';
$path = '/tmp/crw-c-upgrade-' . get_current_blog_id() . '.json';
$plugin = 'customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php';
$snapshot = static function () use ( $wpdb ): array {
	$result = array();
	foreach ( array( Resources::ORDERS, Resources::TOKENS ) as $table ) {
		$content = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY order_id', $wpdb->prefix . $table ), ARRAY_N );
		$result[ $table ] = hash( 'sha256', serialize( $content ) );
	}
	foreach ( array( Resources::SETTINGS, Resources::KEY, Resources::STATE, Resources::REPAIR, Resources::PAUSED, 'active_plugins' ) as $option ) {
		$result[ $option ] = hash( 'sha256', serialize( get_option( $option ) ) );
	}
	$result['next_tick'] = wp_next_scheduled( Resources::TICK );
	return $result;
};

if ( 'before' === $phase ) {
	crw_case( 'active 0.1.0 stores nondefault settings, real tokens, exclusion, partial cursor', static function () use ( $path, $snapshot, $plugin ): void {
		$header = get_file_data( WP_PLUGIN_DIR . '/' . $plugin, array( 'version' => 'Version' ) );
		crw_same( '0.1.0', $header['version'], 'real version of active code' );
		crw_same( 2, (int) get_option( Resources::SCHEMA ), 'original schema' );
		crw_assert( ! is_wp_error( Settings::update( array( 'history_months' => 12, 'retention_months' => 36 ) ) ), 'custom settings saved' );
		for ( $i = 0; $i < 9; ++$i ) {
			$order = crw_order( array( 'billing' => array( 'email' => "upgrade-$i@example.invalid" ) ) );
		}
		$excluded = $order->get_id();
		Index::exclude( $excluded );
		Worker::tick( 2 );
		$state = get_option( Resources::STATE );
		crw_assert( $state['cursor'] > 0 && $state['cursor'] < $state['high_water'] && ! $state['finished'], 'partial cursor exists' );
		crw_same( Index::EXCLUDED, (int) Index::projection( $excluded )['phase'], 'real exclusion' );
		file_put_contents( $path, wp_json_encode( array( 'snapshot' => $snapshot(), 'excluded' => $excluded, 'generation' => $state['generation'] ) ) );
	} );
} else {
	crw_case( 'in-place 0.2.0 adds its table without rewriting a byte of the v2 projection', static function () use ( $wpdb, $path, $snapshot, $plugin ): void {
		$captured = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		$header = get_file_data( WP_PLUGIN_DIR . '/' . $plugin, array( 'version' => 'Version' ) );
		crw_same( '0.2.0', $header['version'], 'new version of active code' );
		crw_same( 3, (int) get_option( Resources::SCHEMA ), 'new schema' );
		crw_same( $captured['snapshot'], $snapshot(), 'same native activation, key, settings, schedule, tokens and cursor' );
		crw_same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . Resources::RECORDS ) ), 'empty additive records table' );
		crw_same( 24, Settings::get()['event_months'], 'new defaults apply without rewriting options' );
		crw_drain( 2 );
		crw_same( $captured['generation'], Worker::status()['generation'], 'same generation completed' );
		crw_same( Index::EXCLUDED, (int) Index::projection( $captured['excluded'] )['phase'], 'exclusion remains active' );
	} );
}
crw_done();
