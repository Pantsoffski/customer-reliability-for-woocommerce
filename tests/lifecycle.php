<?php
/**
 * Native-state and job ownership comparison across WordPress uninstallation.
 */

use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\NoteOrigin;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

const CRW_TEST_PLUGIN = 'customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php';
crw_assert( in_array( $args[1] ?? 'current', array( 'legacy', 'current' ), true ), 'known resource profile' );
define( 'CRW_TEST_PREFIX', 'legacy' === ( $args[1] ?? '' ) ? 'crw_wc' : 'custrefo' );
define( 'CRW_TEST_JOB', crw_test_resource( 'index_tick' ) );
define( 'CRW_TEST_GROUP', crw_test_resource( 'index' ) );
const CRW_TEST_CONTROL_OPTION = 'custrefo_settings_control';

function crw_test_resource( string $name ): string {
	return CRW_TEST_PREFIX . '_' . $name;
}

$phase = $args[0] ?? '';
$path = '/tmp/crw-b-lifecycle-' . get_current_blog_id() . '.json';
global $wpdb;

function crw_test_table( string $name ): bool {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
}

function crw_test_db_rows( string $table, string $key, int $id ): array {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i=%d', $table, $key, $id ), ARRAY_A );
}

function crw_test_snapshot( array $fixture ): array {
	global $wpdb;
	$order = $fixture['order'];
	$note = $fixture['note'];
	$user = $fixture['user'];
	$data = array(
		'posts'       => crw_test_db_rows( $wpdb->posts, 'ID', $order ),
		'postmeta'    => crw_test_db_rows( $wpdb->postmeta, 'post_id', $order ),
		'notes'       => crw_test_db_rows( $wpdb->comments, 'comment_ID', $note ),
		'commentmeta' => crw_test_db_rows( $wpdb->commentmeta, 'comment_id', $note ),
		'users'       => crw_test_db_rows( $wpdb->users, 'ID', $user ),
		'usermeta'    => crw_test_db_rows( $wpdb->usermeta, 'user_id', $user ),
		'foreign_option' => get_option( CRW_TEST_CONTROL_OPTION ),
		'foreign_cron'   => wp_next_scheduled( 'fixture_control_cron' ),
		'foreign_transient' => get_transient( 'fixture_control_transient' ),
	);
	foreach ( array( 'wc_orders', 'wc_order_addresses', 'wc_order_operational_data', 'wc_orders_meta' ) as $index => $table ) {
		if ( crw_test_table( $wpdb->prefix . $table ) ) {
			$data[ $table ] = crw_test_db_rows( $wpdb->prefix . $table, 0 === $index ? 'id' : 'order_id', $order );
		}
	}
	$refund = $fixture['refund'];
	$data['refund_post'] = crw_test_db_rows( $wpdb->posts, 'ID', $refund );
	$data['refund_postmeta'] = crw_test_db_rows( $wpdb->postmeta, 'post_id', $refund );
	if ( crw_test_table( $wpdb->prefix . 'wc_orders' ) ) {
		$data['refund_hpos'] = crw_test_db_rows( $wpdb->prefix . 'wc_orders', 'id', $refund );
		$data['refund_hpos_meta'] = crw_test_db_rows( $wpdb->prefix . 'wc_orders_meta', 'order_id', $refund );
	}
	foreach ( $fixture['foreign_jobs'] as $action ) {
		$data[ 'action_' . $action ] = crw_test_db_rows( $wpdb->prefix . 'actionscheduler_actions', 'action_id', $action );
		$data[ 'logs_' . $action ] = crw_test_db_rows( $wpdb->prefix . 'actionscheduler_logs', 'action_id', $action );
	}
	return $data;
}

function crw_test_job( string $hook, string $group, string $status ): int {
	$id = as_schedule_single_action( time() + DAY_IN_SECONDS, $hook, array( wp_generate_uuid4() ), $group );
	crw_assert( $id > 0, 'Action Scheduler accepted fixture' );
	ActionScheduler::logger()->log( $id, 'Synthetic fixture log.' );
	if ( 'complete' === $status ) {
		ActionScheduler::store()->mark_complete( $id );
	} elseif ( 'canceled' === $status ) {
		// Record a recent attempt so the scheduler's own age-based cleanup does not erase the control.
		ActionScheduler::store()->log_execution( $id );
		ActionScheduler::store()->cancel_action( $id );
	}
	return $id;
}

function crw_test_screen_preferences( int $user, bool $include_crw ): void {
	global $wpdb;
	$column = $include_crw ? array( 'order_total', crw_test_resource( 'history' ) ) : array( 'order_total' );
	$closed = $include_crw ? array( 'woocommerce-order-notes', crw_test_resource( 'history' ) ) : array( 'woocommerce-order-notes' );
	$order = $include_crw ? 'order_data,' . crw_test_resource( 'history' ) . ',woocommerce-order-notes' : 'order_data,woocommerce-order-notes';
	foreach ( array( '', $wpdb->prefix ) as $prefix ) {
		update_user_meta( $user, $prefix . 'manageedit-shop_ordercolumnshidden', $column );
		update_user_meta( $user, $prefix . 'managewoocommerce_page_wc-orderscolumnshidden', $column );
		update_user_meta( $user, $prefix . 'metaboxhidden_shop_order', $closed );
		update_user_meta( $user, $prefix . 'closedpostboxes_woocommerce_page_wc-orders', $closed );
		update_user_meta( $user, $prefix . 'meta-box-order_shop_order', array( 'normal' => $order, 'side' => 'foreign-metabox' ) );
	}
}

if ( 'before' === $phase ) {
	crw_case( 'baseline captured before CRW installation', function () use ( $path, $wpdb ): void {
		crw_assert( ! crw_test_table( $wpdb->prefix . crw_test_resource( 'orders' ) ), 'no existing CRW schema' );
		$user = wp_create_user( 'fixture_' . wp_generate_password( 12, false ), wp_generate_password() );
		crw_assert( is_int( $user ), 'native user fixture' );
		crw_test_screen_preferences( $user, false );
		$order = crw_order(
			array(
				'user' => $user,
				'billing' => array( 'email' => 'lifecycle@example.invalid', 'country' => 'PL', 'phone' => '512345678' ),
			)
		);
		$order->set_total( '100' );
		$order->save();
		$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 25, 'reason' => 'Native synthetic refund control.' ) );
		crw_assert( $refund instanceof WC_Order_Refund, 'native refund fixture' );
		$note = $order->add_order_note( 'Synthetic business note.' );
		crw_assert( $note > 0, 'native order note' );
		$ajax_order = crw_order( array( 'billing' => array( 'email' => 'lifecycle-origin@example.invalid' ) ) );
		add_comment_meta( $note, 'fixture_foreign_meta', 'keep' );
		update_option( CRW_TEST_CONTROL_OPTION, 'keep', false );
		set_transient( 'fixture_control_transient', 'keep', WEEK_IN_SECONDS );
		wp_schedule_single_event( time() + DAY_IN_SECONDS, 'fixture_control_cron' );
		$foreign = array(
			crw_test_job( 'foreign_action_hook', CRW_TEST_GROUP, 'complete' ),
			crw_test_job( CRW_TEST_JOB, 'foreign_action_group', 'canceled' ),
			crw_test_job( 'foreign_action_hook', 'foreign_action_group', 'pending' ),
		);
		$fixture = array( 'order' => $order->get_id(), 'refund' => $refund->get_id(), 'note' => $note, 'ajax_order' => $ajax_order->get_id(), 'user' => $user, 'foreign_jobs' => $foreign );
		$fixture['baseline'] = array_map( static fn( mixed $part ): string => hash( 'sha256', wp_json_encode( $part ) ), crw_test_snapshot( $fixture ) );
		file_put_contents( $path, wp_json_encode( $fixture ) );
	} );
	crw_done();
	return;
}

if ( 'missing' === $phase ) {
	crw_case( 'missing WooCommerce leaves CRW dormant', function () use ( $wpdb ): void {
		crw_assert( ! defined( 'WC_VERSION' ), 'WooCommerce is not loaded' );
		require WP_PLUGIN_DIR . '/' . CRW_TEST_PLUGIN;
		CustomerReliabilityForWooCommerce\Plugin::boot();
		crw_assert( ! crw_test_table( $wpdb->prefix . crw_test_resource( 'orders' ) ), 'no CRW schema created' );
		crw_same( false, has_action( CRW_TEST_JOB ), 'no worker registered' );
	} );
	crw_done();
	return;
}

if ( 'network' === $phase ) {
	crw_case( 'multisite uses independent HMAC keys and per-site index tables', function () use ( $wpdb ): void {
		crw_assert( is_multisite(), 'network fixture' );
		$keys = array();
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $id ) {
			switch_to_blog( (int) $id );
			try {
				crw_assert( crw_test_table( $wpdb->prefix . Resources::ORDERS ), 'site-local table for site ' . $id );
				crw_assert( crw_test_table( $wpdb->prefix . Resources::RECORDS ), 'site-local records table for site ' . $id );
				crw_assert( wp_next_scheduled( Resources::TICK ), 'site-local job' );
				$keys[] = Worker::key();
			} finally {
				restore_current_blog();
			}
		}
		crw_assert( count( $keys ) >= 2 && count( array_unique( $keys ) ) === count( $keys ), 'site keys are isolated' );
	} );
	crw_done();
	return;
}

if ( 'network-after' === $phase ) {
	crw_case( 'network uninstall removes each site schema, settings, schedule and network checkpoint', static function () use ( $wpdb ): void {
		crw_assert( is_multisite(), 'network fixture' );
		foreach ( get_sites( array( 'fields' => 'ids' ) ) as $id ) {
			switch_to_blog( (int) $id );
			try {
				foreach ( array( crw_test_resource( 'orders' ), crw_test_resource( 'tokens' ), crw_test_resource( 'records' ) ) as $table ) {
					crw_assert( ! crw_test_table( $wpdb->prefix . $table ), 'owned site table removed' );
				}
				crw_same( false, get_option( crw_test_resource( 'records_maintenance' ) ), 'site cursor gone' );
				crw_same( false, wp_next_scheduled( CRW_TEST_JOB ), 'site schedule gone' );
			} finally {
				restore_current_blog();
			}
		}
		crw_same( false, get_network_option( get_current_network_id(), crw_test_resource( 'uninstall_cursor' ) ), 'network cursor gone' );
	} );
	crw_done();
	return;
}

$fixture = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );

switch ( $phase ) {
	case 'reinstalled':
		crw_case( 'Fresh installation starts with a new key and rebuilds preserved WooCommerce data', static function () use ( $fixture ): void {
			crw_same( 'custrefo', CRW_TEST_PREFIX, 'current resource profile' );
			crw_same( 1, (int) get_option( Resources::SCHEMA ), 'initial version of the new namespace' );
			crw_assert( Worker::key() !== $fixture['key'], 'new site key, without carrying forward the old value' );
			crw_same( Settings::DEFAULTS, Settings::get(), 'fresh retention settings' );
			crw_same( array(), Records::events( $fixture['order'] ), 'old event is not imported' );
			crw_same( array(), Records::excluded_pairs( $fixture['order'] )['pairs'], 'old correction is not imported' );
			crw_same( $fixture['ajax_snapshot'], hash( 'sha256', serialize( get_comment( $fixture['ajax_note'] ) ) ), 'old native note stays intact' );
			crw_same( 25.0, (float) wc_get_order( $fixture['refund'] )->get_amount(), 'original refund still available' );
			crw_drain();
			crw_same( Index::READY, (int) Index::projection( $fixture['order'] )['phase'], 'preserved native order reindexed' );
			crw_assert( ! is_wp_error( Settings::update( array( 'event_months' => 36, 'note_origin_months' => 12 ) ) ), 'operator reapplies retention choices' );
			crw_same( 36, Settings::get()['event_months'], 'new settings stored under the current namespace' );
		} );
		break;
	case 'seed':
		crw_case( 'real scheduler contains own pending, complete and canceled jobs', function () use ( &$fixture, $path, $wpdb ): void {
			crw_drain();
			crw_assert( wp_next_scheduled( CRW_TEST_JOB ), 'own WP-Cron event exists' );
			crw_test_screen_preferences( $fixture['user'], true );
			$fixture['ajax_note'] = crw_native_ajax( $fixture['ajax_order'], 'Native private note used for the Stage C lifecycle test.' );
			wp_cache_flush_runtime();
			crw_same( NoteOrigin::NATIVE, get_comment_meta( $fixture['ajax_note'], Resources::NOTE_ORIGIN, true ), 'native AJAX marker recorded' );
			$fixture['ajax_snapshot'] = hash( 'sha256', serialize( get_comment( $fixture['ajax_note'] ) ) );
			$fixture['event_code'] = is_multisite() && ! is_main_site() ? 'cancelled_after_confirmation' : 'failed_delivery';
			crw_same( true, Records::add_event( $fixture['order'], $fixture['event_code'], 'Synthetic private description for lifecycle verification.' ), 'structured event recorded' );
			crw_same( true, Records::set_pair_excluded( $fixture['order'], $fixture['ajax_order'], true ), 'explicit pair correction' );
			$wpdb->insert( $wpdb->commentmeta, array( 'comment_id' => 99999999, 'meta_key' => Resources::NOTE_ORIGIN, 'meta_value' => NoteOrigin::NATIVE ) );
			$fixture['orphan'] = $wpdb->insert_id;
			crw_assert( (bool) get_metadata_by_mid( 'comment', $fixture['orphan'] ), 'orphaned owned metadata present' );
			$fixture['foreign_comment'] = wp_insert_comment( array( 'comment_post_ID' => 0, 'comment_content' => 'Unrelated comment in an isolated test.', 'comment_type' => 'comment' ) );
			crw_assert( add_comment_meta( $fixture['foreign_comment'], Resources::NOTE_ORIGIN, 'unrelated control' ), 'other comment kind with same metadata key' );
			Settings::update( array( 'event_months' => 36, 'note_origin_months' => 24 ) );
			$fixture['jobs'] = array(
				crw_test_job( CRW_TEST_JOB, CRW_TEST_GROUP, 'pending' ),
				crw_test_job( CRW_TEST_JOB, CRW_TEST_GROUP, 'complete' ),
				crw_test_job( CRW_TEST_JOB, CRW_TEST_GROUP, 'canceled' ),
			);
			$states = array();
			foreach ( $fixture['jobs'] as $job ) {
				$states[] = crw_test_db_rows( $wpdb->prefix . 'actionscheduler_actions', 'action_id', $job )[0]['status'];
				crw_assert( crw_test_db_rows( $wpdb->prefix . 'actionscheduler_logs', 'action_id', $job ), 'own logs exist before uninstall' );
			}
			crw_same( array( 'pending', 'complete', 'canceled' ), $states, 'all required states exercised' );
			$fixture['key'] = Worker::key();
			$fixture['generation'] = Worker::status()['generation'];
			file_put_contents( $path, wp_json_encode( $fixture ) );
		} );
		break;
	case 'partial':
		crw_case( 'Uninstall starts with a genuinely partial generation', static function (): void {
			Worker::request_rebuild();
			Worker::tick( 1 );
			$state = Worker::status();
			crw_assert( ! $state['complete'] && $state['cursor'] > 0, 'published partial generation' );
		} );
		break;
	case 'paused':
		crw_case( 'deactivation stops WP-Cron and Action Scheduler without erasing data', function () use ( $fixture, $wpdb ): void {
			crw_same( false, wp_next_scheduled( CRW_TEST_JOB ), 'own cron event gone' );
			crw_same( $fixture['key'], get_option( crw_test_resource( 'hmac_key' ) ), 'site key preserved' );
			crw_assert( crw_test_table( $wpdb->prefix . crw_test_resource( 'tokens' ) ), 'derived data table preserved' );
			crw_assert( crw_test_table( $wpdb->prefix . crw_test_resource( 'records' ) ), 'records table preserved' );
			crw_same( 'native_manual_private_v1', get_comment_meta( $fixture['ajax_note'], '_' . crw_test_resource( 'note_origin' ), true ), 'provenance preserved on deactivation' );
			crw_assert( get_option( crw_test_resource( 'paused' ) ), 'site marked paused' );
			crw_same( 'canceled', crw_test_db_rows( $wpdb->prefix . 'actionscheduler_actions', 'action_id', $fixture['jobs'][0] )[0]['status'], 'pending own scheduler action canceled' );
		} );
		break;
	case 'resumed':
		crw_case( 'reactivation keeps the key and finishes a new generation', function () use ( $fixture ): void {
			crw_same( $fixture['key'], Worker::key(), 'same key after reactivation' );
			crw_assert( wp_next_scheduled( CRW_TEST_JOB ), 'worker rescheduled' );
			crw_drain();
			crw_assert( Worker::status()['generation'] > $fixture['generation'], 'reauthoritative reconciliation' );
			crw_same( Index::READY, (int) Index::projection( $fixture['order'] )['phase'], 'native fixture reindexed' );
			crw_assert( ! is_wp_error( History::progress() ), 'history API available' );
			crw_same( array( $fixture['event_code'] ), array_column( Records::events( $fixture['order'] ), 'code' ), 'site-specific event survives reactivation' );
			crw_same( NoteOrigin::NATIVE, get_comment_meta( $fixture['ajax_note'], Resources::NOTE_ORIGIN, true ), 'provenance survives reactivation' );
			crw_same( 36, Settings::get()['event_months'], 'independent retention settings survive' );
		} );
		break;
	case 'after':
		crw_case( 'uninstall removes only CRW schema, options, note marker, cron and all jobs/logs', function () use ( $fixture, $wpdb ): void {
			$after = array_map( static fn( mixed $part ): string => hash( 'sha256', wp_json_encode( $part ) ), crw_test_snapshot( $fixture ) );
			crw_same( array_keys( $fixture['baseline'] ), array_keys( $after ), 'original data and foreign queue parts present' );
			foreach ( $after as $part => $digest ) {
				crw_same( $fixture['baseline'][ $part ], $digest, 'unchanged native data in ' . $part );
			}
			crw_same( false, wp_next_scheduled( CRW_TEST_JOB ), 'own cron gone' );
			foreach ( array( 'schema_version', 'settings', 'hmac_key', 'index_state', 'paused', 'repair_required', 'worker_error', 'records_maintenance', 'scope_changed' ) as $option ) {
				crw_same( null, get_option( crw_test_resource( $option ), null ), 'exact owned option removed: ' . $option );
			}
			foreach ( array( crw_test_resource( 'orders' ), crw_test_resource( 'tokens' ), crw_test_resource( 'records' ), crw_test_resource( 'event_categories' ) ) as $table ) {
				crw_assert( ! crw_test_table( $wpdb->prefix . $table ), 'owned table and indexes removed' );
			}
			crw_same( array(), get_comment_meta( $fixture['ajax_note'], '_' . crw_test_resource( 'note_origin' ) ), 'only the reserved marker is gone' );
			crw_same( false, get_metadata_by_mid( 'comment', $fixture['orphan'] ), 'an orphaned reserved marker was removed' );
			crw_same( 'unrelated control', get_comment_meta( $fixture['foreign_comment'], '_' . crw_test_resource( 'note_origin' ), true ), 'foreign comment metadata retained exactly' );
			crw_same( $fixture['ajax_snapshot'], hash( 'sha256', serialize( get_comment( $fixture['ajax_note'] ) ) ), 'original AJAX note retained exactly' );
			foreach ( $fixture['jobs'] as $job ) {
				crw_same( array(), crw_test_db_rows( $wpdb->prefix . 'actionscheduler_actions', 'action_id', $job ), 'owned action ID removed' );
				crw_same( array(), crw_test_db_rows( $wpdb->prefix . 'actionscheduler_logs', 'action_id', $job ), 'owned log rows removed' );
			}
		} );
		break;
	default:
		throw new RuntimeException( 'Unknown lifecycle test phase.' );
}
crw_done();
