<?php
/** Compare active plugin data across the in-place D or E upgrade. */

use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\NoteOrigin;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$stage_e = 'stage-e' === ( $args[1] ?? '' );
$from = $stage_e ? '0.3.0' : '0.2.0';
$to = $stage_e ? '0.4.0' : '0.3.0';
$path = '/tmp/crw-upgrade-' . $to . '-' . get_current_blog_id() . '.json';
$header = get_file_data( WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php', array( 'version' => 'Version' ) );
$snapshot = static function ( int $note ): array {
	global $wpdb;
	$state = array();
	foreach ( Resources::TABLES as $table ) {
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY order_id', $wpdb->prefix . $table ), ARRAY_N );
		$state[$table] = hash( 'sha256', serialize( $rows ) );
	}
	foreach ( array_merge( Resources::OPTIONS, array( 'active_plugins' ) ) as $option ) {
		$state[$option] = hash( 'sha256', serialize( get_option( $option ) ) );
	}
	$state['marker'] = get_comment_meta( $note, Resources::NOTE_ORIGIN, false );
	$state['schedule'] = wp_next_scheduled( Resources::TICK );
	return $state;
};

if ( 'before' === ( $args[0] ?? '' ) ) {
	crw_case( "active $from contains real events, pair exclusion, note provenance and a partial index", static function () use ( $path, $header, $snapshot, $from ): void {
		crw_same( $from, $header['version'], 'baseline plugin version' );
		crw_assert( ! is_wp_error( Settings::update( array( 'history_months' => 12, 'retention_months' => 36, 'event_months' => 60 ) ) ), 'nondefault settings' );
		$ids = array();
		for ( $i = 0; $i < 9; ++$i ) {
			$ids[] = crw_order( array( 'billing' => array( 'email' => "upgrade-d-$i@example.invalid" ) ) )->get_id();
		}
		crw_same( true, Records::add_event( $ids[0], 'refused' ), 'native order event' );
		crw_same( true, Records::set_pair_excluded( $ids[0], $ids[1], true ), 'explicit pair exclusion present' );
		$note = crw_native_ajax( $ids[0], 'Synthetic note checked across the version update.' );
		wp_cache_flush_runtime();
		crw_same( NoteOrigin::NATIVE, get_comment_meta( $note, Resources::NOTE_ORIGIN, true ), 'native marker before changing plugin code' );
		Index::exclude( $ids[8] );
		Worker::request_rebuild();
		Worker::tick( 2 );
		crw_assert( ! Worker::status()['complete'] && Worker::status()['cursor'] > 0, 'partial generation exists' );
		file_put_contents( $path, wp_json_encode( array( 'note' => $note, 'state' => $snapshot( $note ), 'generation' => Worker::status()['generation'] ) ) );
	} );
} else {
	crw_case( "$to loads active without touching the $from database resources", static function () use ( $path, $header, $snapshot, $to ): void {
		crw_same( $to, $header['version'], 'new plugin version' );
		$old = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		crw_same( $old['state'], $snapshot( $old['note'] ), 'schema, settings, key, rows, active plugins and native marker identical' );
		crw_drain( 2 );
		crw_same( $old['generation'], Worker::status()['generation'], 'same generation resumes' );
	} );
}
crw_done();
