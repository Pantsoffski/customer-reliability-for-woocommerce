<?php
/** Prepare and observe the native one-minute schedule in the isolated multisite lab. */

use CustomerReliabilityForWooCommerce\Lifecycle;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
crw_assert( is_multisite() && 'network_' === $wpdb->prefix, 'dedicated synthetic multisite root' );

switch ( $args[0] ?? '' ) {
	case 'seed':
		crw_storage( 'hpos' );
		$query = array( 'limit' => 1, 'paginate' => true, 'return' => 'ids' );
		$existing = (int) wc_get_orders( $query )->total;
		crw_assert( $existing <= 349, 'only the 349-order cadence fixture' );
		for ( $i = $existing; $i < 349; ++$i ) {
			crw_order( array( 'billing' => array( 'email' => "cadence-$i@example.invalid" ) ) );
		}
		crw_same( 349, (int) wc_get_orders( $query )->total, 'exactly 349 eligible native synthetic orders' );
		break;
	case 'prepare':
		update_option( Resources::STATE, array(), false );
		crw_assert( Worker::request_rebuild(), 'initial generation queued for native WP-Cron' );
		wp_clear_scheduled_hook( Resources::TICK );
		crw_assert( wp_schedule_event( time(), Lifecycle::INTERVAL, Resources::TICK ), 'native schedule next due now' );
		break;
	case 'status':
		$status = Worker::status();
		echo wp_json_encode( array( 'complete' => $status['complete'], 'checked' => $status['checked_orders'], 'next' => wp_next_scheduled( Resources::TICK ) ) ) . "\n";
		break;
	default:
		throw new RuntimeException( 'Unknown synthetic cadence phase.' );
}
