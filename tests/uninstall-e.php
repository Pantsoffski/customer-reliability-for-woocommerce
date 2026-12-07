<?php
/** Test busy network checkpoints and compare native records after bulk teardown. */

use CustomerReliabilityForWooCommerce\Resources;

require __DIR__ . '/bootstrap.php';

global $wpdb;
$phase = $args[0] ?? '';

if ( 'lock' === $phase ) {
	crw_assert( is_multisite() && 'crw_net' === DB_NAME && 2 === get_current_blog_id(), 'only the dedicated second test site' );
	crw_assert( Resources::acquire(), 'another process owns the worker lock' );
	file_put_contents( '/tmp/custrefo-worker-locked', 'locked' );
	try {
		for ( $i = 0; $i < 200 && ! file_exists( '/tmp/custrefo-worker-release' ); ++$i ) {
			usleep( 200000 );
		}
	} finally {
		Resources::release();
		file_put_contents( '/tmp/custrefo-worker-unlocked', 'unlocked' );
	}
	return;
}

if ( 'checkpoint' === $phase ) {
	crw_case( 'Incomplete multisite uninstall checkpoints only cleaned sites', static function () use ( $wpdb ): void {
		crw_assert( is_multisite() && 'crw_net' === DB_NAME && 1 === get_current_blog_id(), 'root of dedicated test network' );
		crw_same( 1, (int) get_network_option( get_current_network_id(), 'custrefo_uninstall_cursor' ), 'checkpoint retains first cleaned site' );
		$first_table = $wpdb->get_blog_prefix( 1 ) . 'custrefo_orders';
		$second_table = $wpdb->get_blog_prefix( 2 ) . 'custrefo_orders';
		$first = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $first_table ) ) );
		$second = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $second_table ) ) );
		crw_assert( ! $first && $second_table === $second, 'clean site and untouched locked site' );
		crw_assert( is_file( WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php' ), 'files retained for restart' );
	} );
	crw_done();
	return;
}

crw_assert( 'bench_' === $wpdb->prefix && 8089 === wp_parse_url( home_url(), PHP_URL_PORT ), 'only the dedicated performance database' );
$signature = static function () use ( $wpdb ): array {
	$tables = array( 'bench_posts', 'bench_postmeta', 'bench_wc_orders', 'bench_wc_order_addresses', 'bench_wc_order_operational_data', 'bench_woocommerce_order_items', 'bench_woocommerce_order_itemmeta', 'bench_comments' );
	$counts = array();
	foreach ( $tables as $table ) {
		$counts[ $table ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}
	$counts['sample'] = wp_hash( wp_json_encode( array_map( static fn( int $id ): array => wc_get_order( $id )->get_data(), array( 10000042, 10500000, 10900000 ) ) ) );
	return $counts;
};
$path = '/tmp/crw-e-bulk-uninstall.json';

if ( 'seed' === $phase ) {
	crw_case( 'Large teardown fixture has 1M projections and substantial event/correction tables', static function () use ( $wpdb, $signature, $path ): void {
		crw_same( 1000000, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM bench_custrefo_orders' ), 'physical projection size' );
		$events = $wpdb->query( "INSERT IGNORE INTO bench_custrefo_records (order_id,related_order_id,kind,created_gmt)
			SELECT id,0,'no_contact',UTC_TIMESTAMP() FROM bench_wc_orders WHERE id BETWEEN 10000001 AND 10100000" );
		$pairs = $wpdb->query( "INSERT IGNORE INTO bench_custrefo_records (order_id,related_order_id,kind,created_gmt)
			SELECT id,id+100000,'excluded_pair',UTC_TIMESTAMP() FROM bench_wc_orders WHERE id BETWEEN 10000001 AND 10100000" );
		crw_assert( false !== $events && false !== $pairs, 'bulk owned records prepared' );
		$summary = array(
			'projections' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM bench_custrefo_orders' ),
			'tokens' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM bench_custrefo_tokens' ),
			'events_and_pairs' => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM bench_custrefo_records' ),
		);
		echo wp_json_encode( $summary ) . "\n";
		file_put_contents( $path, wp_json_encode( $signature() ) );
	} );
} else {
	crw_assert( 'check' === $phase, 'known bulk teardown check' );
	crw_case( 'Large uninstall preserves native tables and removes all CRW resources', static function () use ( $wpdb, $signature, $path ): void {
		crw_same( json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR ), $signature(), 'exact native counts and sampled WooCommerce records preserved' );
		crw_same( array(), $wpdb->get_col( "SHOW TABLES LIKE 'bench\\_custrefo\\_%'" ), 'all custom tables and indexes absent' );
		crw_same( array(), $wpdb->get_col( "SELECT option_name FROM bench_options WHERE option_name LIKE 'custrefo\\_%'" ), 'all owned options absent' );
		crw_same( false, wp_next_scheduled( 'custrefo_index_tick' ), 'local job removed' );
	} );
}
crw_done();
