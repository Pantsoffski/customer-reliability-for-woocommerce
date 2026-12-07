<?php
/** F2 upgrade, progress and stock-note integration scenarios. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\Lifecycle;
use CustomerReliabilityForWooCommerce\NoteClassifier;
use CustomerReliabilityForWooCommerce\OrderSource;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

global $wpdb;
$phase = $args[0] ?? '';
$path = '/tmp/crw-f2-upgrade-' . get_current_blog_id() . '.json';
$snapshot = static function () use ( $wpdb ): string {
	$state = array_map( 'get_option', array( Resources::STATE, Resources::KEY, Resources::SETTINGS ) );
	foreach ( array( Resources::ORDERS, Resources::TOKENS ) as $table ) {
		$state[] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY order_id', $wpdb->prefix . $table ), ARRAY_N );
	}
	$state[] = $wpdb->get_results( $wpdb->prepare( 'SELECT record_id,order_id,related_order_id,created_gmt FROM %i WHERE kind=%s ORDER BY record_id', $wpdb->prefix . Resources::RECORDS, Records::PAIR ), ARRAY_N );
	return hash( 'sha256', serialize( $state ) );
};

if ( 'before' === $phase ) {
	crw_case( 'Active 0.4.0 creates separate delivery events and a complete index', static function () use ( $path, $snapshot, $wpdb ): void {
		crw_same( 3, Schema::VERSION, 'legacy runtime' );
		$id = crw_order( array( 'billing' => array( 'email' => 'upgrade-f2@example.invalid' ) ) )->get_id();
		$other = crw_order( array() )->get_id();
		$dates = array( gmdate( 'Y-m-d H:i:s', strtotime( '-13 months' ) ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		foreach ( array( 'uncollected', 'refused' ) as $i => $kind ) {
			crw_same( true, Records::add_event( $id, $kind ), 'legacy event created' );
			$wpdb->update( $wpdb->prefix . Resources::RECORDS, array( 'created_gmt' => $dates[ $i ] ), array( 'order_id' => $id, 'kind' => $kind ) );
		}
		crw_same( true, Records::set_pair_excluded( $id, $other, true ), 'pair correction created' );
		$note = crw_native_ajax( $id, 'Synthetic upgrade note.' );
		crw_drain();
		file_put_contents( $path, wp_json_encode( array( 'id' => $id, 'dates' => $dates, 'note' => $note, 'marker' => get_comment_meta( $note, Resources::NOTE_ORIGIN, true ), 'snapshot' => $snapshot() ) ) );
	} );
} elseif ( 'after' === $phase || 'after-g1' === $phase ) {
	crw_case( 'Upgrade keeps the key, whole index, progress checkpoint, settings and corrections', static function () use ( $path, $snapshot, $phase ): void {
		$old = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
		crw_same( 'after-g1' === $phase ? 5 : 4, Schema::VERSION, 'new runtime' );
		crw_same( $old['snapshot'], $snapshot(), 'preserved checkpoint and index' );
		crw_same( $old['marker'], get_comment_meta( $old['note'], Resources::NOTE_ORIGIN, true ), 'native note marker preserved' );
		crw_assert( Worker::status()['complete'], 'migration did not queue a rebuild' );
	} );
	crw_case( 'One delivery category preserves both dates and preserves independent expiry', static function () use ( $path ): void {
		$old = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
		$id = $old['id'];
		$events = Records::events( $id );
		crw_same( array( 'failed_delivery' ), array_column( $events, 'code' ), 'one visible delivery issue' );
		crw_same( $old['dates'], array_values( $events[0]['dates'] ), 'both timestamps preserved' );
		crw_same( false, Records::add_event( $id, 'failed_delivery' ), 'no duplicate category' );
		update_option( Resources::SCHEMA, 3, false );
		crw_assert( Schema::ensure(), 'migration replay' );
		crw_same( $events, Records::events( $id ), 'idempotent migration' );
		crw_assert( ! is_wp_error( Settings::update( array( 'event_months' => 12 ) ) ), 'retention shortened' );
		crw_same( array( $old['dates'][1] ), array_values( Records::events( $id )[0]['dates'] ), 'old date retains its own expiry' );
		Settings::update( Settings::DEFAULTS );
		crw_same( true, Records::add_event( $id, 'cancelled_after_confirmation' ), 'full code fits in strict mode' );
	} );
} else {
	crw_storage( $args[1] ?? '' );
	crw_case( 'Actual counted scope, scope invalidation and restart', static function (): void {
		for ( $i = 0; $i < 9; ++$i ) {
			$last = crw_order( array() );
		}
		crw_assert( Worker::request_rebuild() && Worker::tick( 2 ), 'bounded generation started' );
		$first = Worker::status( true );
		crw_same( 2, $first['checked_orders'], 'first checkpoint' );
		crw_same( OrderSource::count_range( $first['high_water'], Settings::cutoff( Settings::get()['retention_months'] ) ), $first['total'], 'native total' );
		crw_assert( $first['total'] >= 9 && $first['activity'] > 0, 'workset and activity' );
		$last->delete( true );
		crw_same( null, Worker::status( true )['total'], 'changed workset suppresses percentage' );
		$new = crw_order( array() );
		crw_assert( $new->get_id() > $first['high_water'], 'new arrival follows the historical cursor' );
		crw_drain( 7, 400 );
		$end = Worker::status( true );
		crw_same( $end['total'], $end['checked_orders'], 'completed total equals effective inspected scope' );
		crw_same( $end['checked_orders'], $end['indexed'] + $end['skipped'], 'outcomes counted once' );
		crw_same( 'complete', $end['phase'], 'final state' );
	} );
	crw_case( 'Failed publication retains its cursor and respects the retry clock', static function () use ( $wpdb ): void {
		$fault = static function ( string $sql ) use ( $wpdb ): string {
			if ( str_starts_with( $sql, 'UPDATE `' . $wpdb->prefix . Resources::ORDERS . '` SET phase=0,generation=' ) ) {
				throw new RuntimeException( 'Synthetic projection failure.' );
			}
			return $sql;
		};
		crw_assert( Worker::request_rebuild(), 'retry fixture' );
		add_filter( 'query', $fault );
		try {
			crw_same( false, Worker::tick( 10, true ), 'scheduled error recorded' );
			$state = Worker::status( true );
			crw_same( 0, $state['checked_orders'], 'failed order was not counted' );
			crw_same( 1, $state['retry'], 'one historical candidate awaits retry' );
			crw_assert( get_option( Resources::WORKER_ERROR )['retry_at'] > time(), 'retry scheduled after backoff' );
			crw_same( false, Worker::tick( 10, true ), 'early retry did no work' );
		} finally {
			remove_filter( 'query', $fault );
			delete_option( Resources::WORKER_ERROR );
		}
		crw_drain();
	} );
	crw_case( 'Progress separates preparation, activity, an ordinary wait, delay and persistent failure', static function (): void {
		$previous = wp_next_scheduled( Resources::TICK );
		wp_clear_scheduled_hook( Resources::TICK );
		try {
			crw_assert( wp_schedule_event( time() + MINUTE_IN_SECONDS, Lifecycle::INTERVAL, Resources::TICK ), 'next actual worker task' );
			crw_assert( Worker::request_rebuild(), 'prepare a new generation' );
			crw_same( 'preparing', Worker::status( true )['phase'], 'before opening the next workset' );
			crw_assert( Worker::tick( 1 ), 'one order checkpoint' );
			crw_same( 'waiting', Worker::status( true )['phase'], 'scheduled work is between passes' );
			crw_assert( Resources::acquire(), 'active worker owns the lock' );
			try {
				crw_same( 'running', Worker::status( true )['phase'], 'lock represents current activity' );
			} finally {
				Resources::release();
			}
			wp_clear_scheduled_hook( Resources::TICK );
			crw_same( 'delayed', Worker::status( true )['phase'], 'missing schedule is distinct from a wait' );
			update_option( Resources::WORKER_ERROR, array( 'attempts' => 3, 'retry_at' => time() + 240 ), false );
			crw_same( 'error', Worker::status( true )['phase'], 'repeated errors require attention' );
		} finally {
			wp_clear_scheduled_hook( Resources::TICK );
			wp_schedule_event( $previous ?: time() + MINUTE_IN_SECONDS, Lifecycle::INTERVAL, Resources::TICK );
			delete_option( Resources::WORKER_ERROR );
			crw_drain();
		}
	} );
	crw_case( 'Protected progress endpoint requires its own nonce', static function (): void {
		$body = array( 'action' => AdminAjax::ACTION, 'operation' => 'progress' );
		crw_ajax( $body, 'wrong-action', 403, 'nonce' );
		$message = json_decode( crw_ajax( $body, AdminAjax::nonce_action( 0, 'progress' ), 200, 'nonce' ), true, 16, JSON_THROW_ON_ERROR );
		crw_assert( $message['success'] && $message['data']['complete'] && str_contains( $message['data']['html'], '<progress' ), 'protected progress markup' );
	} );
	crw_case( 'Native stock notes handle signed, decimal, Unicode and multiple quantities', static function (): void {
		$date = gmdate( 'Y-m-d H:i:s' );
		foreach ( array(
			'Stock levels reduced: Product (8→0)',
			'Stock levels reduced: Product (SKU_TEST) -6→-26',
			'Stock levels reduced: Product (−6,25 → 0,5), Other (٠٫٥ -> ١٫٢)',
			'Zmniejszenie stanu magazynowego: Produkt testowy (SKU_TEST) -6→-26',
		) as $text ) {
			crw_same( NoteClassifier::POSSIBLE, NoteClassifier::classify( array(), $text, $date, '1000-01-01' ), 'missing provenance remains possible' );
			crw_same( NoteClassifier::ROUTINE, NoteClassifier::classify( array( 'note_group' => array( 'product_stock' ) ), $text, $date, '1000-01-01' ), 'native group confirms routine' );
		}
		crw_same( NoteClassifier::UNKNOWN, NoteClassifier::classify( array(), 'Stock levels reduced: Please call before delivery.', $date, '1000-01-01' ), 'prefix alone is insufficient' );
	} );
}
crw_done();
