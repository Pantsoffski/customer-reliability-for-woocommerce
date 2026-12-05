<?php
/**
 * Synthetic local tests. Executed only by WP-CLI in the CRW test containers.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || '1' !== getenv( 'CRW_TEST_LOCAL' )
	|| ! defined( 'DB_NAME' ) || ! ( 'crw_b' === DB_NAME || ( 'crw_net' === DB_NAME && is_multisite() ) )
	|| '127.0.0.1' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	throw new RuntimeException( 'The CRW fixtures require the isolated, explicitly enabled local test database.' );
}

$crw_operator = get_user_by( 'login', 'synthetic_admin' );
if ( ! $crw_operator ) {
	throw new RuntimeException( 'The synthetic operator is missing.' );
}
wp_set_current_user( $crw_operator->ID );
add_filter( 'pre_wp_mail', '__return_true' );
foreach ( array( 'new_order', 'customer_processing_order', 'customer_completed_order', 'customer_new_account', 'customer_note' ) as $email ) {
	add_filter( 'woocommerce_email_enabled_' . $email, '__return_false', PHP_INT_MAX );
}

$GLOBALS['crw_counts'] = array( 'PASS' => 0, 'FAIL' => 0, 'SKIP' => 0 );

function crw_case( string $name, callable $test ): void {
	global $crw_counts;
	try {
		$test();
		++$crw_counts['PASS'];
		echo "PASS $name\n";
	} catch ( Throwable $error ) {
		++$crw_counts['FAIL'];
		echo "FAIL $name — " . $error->getMessage() . "\n";
	}
}

function crw_assert( mixed $condition, string $reason ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $reason );
	}
}

function crw_same( mixed $expected, mixed $actual, string $reason ): void {
	crw_assert( $expected === $actual, $reason . ' · expected ' . wp_json_encode( $expected ) . ' received ' . wp_json_encode( $actual ) );
}

function crw_done(): void {
	global $crw_counts;
	echo wp_json_encode( $crw_counts ) . "\n";
	if ( $crw_counts['FAIL'] ) {
		exit( 1 );
	}
}

function crw_order( array $values ): WC_Order {
	$order = new WC_Order();
	$order->set_created_via( 'crw-synthetic-test' );
	$order->set_status( $values['status'] ?? 'processing', false );
	$order->set_date_created( $values['date'] ?? time() - HOUR_IN_SECONDS );
	$order->set_customer_id( $values['user'] ?? 0 );
	$order->set_address( $values['billing'] ?? array(), 'billing' );
	$order->set_address( $values['shipping'] ?? array(), 'shipping' );
	$order->save();
	return $order;
}

function crw_storage( string $mode ): void {
	$hpos = 'hpos' === $mode;
	if ( $hpos !== Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		$sync = wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
		while ( $batch = $sync->get_next_batch_to_process( 100 ) ) {
			$sync->process_batch( $batch );
			wp_cache_flush_runtime();
		}
		update_option( 'woocommerce_custom_orders_table_enabled', $hpos ? 'yes' : 'no' );
	}
	update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
	crw_same( $hpos, Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(), 'authoritative storage mode' );
}

function crw_drain( int $limit = 100, int $attempts = 200 ): void {
	for ( $i = 0; $i < $attempts; ++$i ) {
		CustomerReliabilityForWooCommerce\Worker::tick( $limit );
		if ( CustomerReliabilityForWooCommerce\Worker::status()['complete'] ) {
			return;
		}
	}
	throw new RuntimeException( 'The test index did not finish in its allowed batches.' );
}
