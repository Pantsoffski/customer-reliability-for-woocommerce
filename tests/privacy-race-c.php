<?php
/**
 * Stop a publisher after its WooCommerce snapshot and erase on a second connection.
 */

use CustomerReliabilityForWooCommerce\Identity\Normalizer;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$phase = $args[0] ?? '';
$mode = $args[1] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic storage mode' );
$path = '/tmp/crw-c-race-' . get_current_blog_id() . '-' . $mode;

function crw_race_wait( string $file ): void {
	// The eraser deliberately finishes a full rebuild before signaling the publisher.
	$deadline = microtime( true ) + ( str_ends_with( $file, '.erased' ) ? 180 : 15 );
	do {
		clearstatcache( true, $file );
		if ( is_file( $file ) ) {
			return;
		}
		usleep( 50000 );
	} while ( microtime( true ) < $deadline );
	throw new RuntimeException( 'Timed out waiting for the other synthetic process.' );
}

if ( 'seed' === $phase ) {
	crw_case( "$mode creates a real indexed order for the cross-process erasure test", static function () use ( $mode, $path ): void {
		crw_storage( $mode );
		foreach ( array( "$path.ready", "$path.erased" ) as $flag ) {
			if ( is_file( $flag ) ) {
				unlink( $flag );
			}
		}
		$order = crw_order( array( 'billing' => array( 'email' => 'crw-race-' . wp_generate_password( 12, false ) . '@example.invalid' ) ) );
		crw_assert( true === Records::add_event( $order->get_id(), 'other_issue' ), 'native order event' );
		crw_drain();
		file_put_contents( $path, (string) $order->get_id() );
	} );
} elseif ( 'publish' === $phase ) {
	crw_case( "$mode rejects a real pre-erasure WooCommerce snapshot in a different process", static function () use ( $path ): void {
		global $wpdb;
		$id = (int) file_get_contents( $path );
		$row = Index::projection( $id );
		$order = wc_get_order( $id );
		$tokens = Normalizer::tokens( Normalizer::profile( $order ), Worker::key() );
		crw_assert( Index::READY === (int) $row['phase'] && $tokens, 'publisher captured real contact signals' );
		touch( "$path.ready" );
		crw_race_wait( "$path.erased" );
		crw_same( false, Index::publish( $id, $row['revision'], (int) $row['generation'], $row['created_gmt'], $tokens ), 'the pre-erasure snapshot cannot republish' );
		crw_same( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE order_id=%d', $wpdb->prefix . Resources::TOKENS, $id ) ), 'old signals remain physically absent' );
		crw_assert( is_wp_error( Records::add_event( $id, 'failed_delivery', 'Stale synthetic description.' ) ), 'new operator edits respect the same exclusion' );
	} );
} elseif ( 'erase' === $phase ) {
	crw_case( "$mode native WooCommerce erases while the previous publisher is paused", static function () use ( $path ): void {
		$id = (int) file_get_contents( $path );
		crw_race_wait( "$path.ready" );
		WC_Privacy_Erasers::remove_order_personal_data( wc_get_order( $id ) );
		Worker::request_rebuild();
		crw_drain();
		crw_same( array( $id ), Index::excluded( array( $id ) ), 'erasure fence survives reconstruction' );
		touch( "$path.erased" );
	} );
}
crw_done();
