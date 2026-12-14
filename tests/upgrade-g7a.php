<?php
/** Compare an active 1.0.2 installation across an in-place update using only synthetic data. */
use CustomerReliabilityForWooCommerce\{Index,Plugin,Privacy,Records,Resources,Schema,Worker};

require __DIR__ . '/bootstrap.php';
global $wpdb;
$phase = $args[0];
crw_storage( $args[1] );
$path = '/tmp/g7a-update-' . get_current_blog_id() . '.json';
$state = static function () use ( $wpdb ) {
	$parts = array_map( 'get_option', Resources::OPTIONS );
	foreach ( Resources::TABLES as $table ) {
		$rows = array_map( 'serialize', $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . $table ), ARRAY_N ) );
		sort( $rows, SORT_STRING );
		$parts[] = $rows;
	}
	$parts[] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meta_key=%s ORDER BY meta_id', $wpdb->commentmeta, Resources::NOTE_ORIGIN ), ARRAY_N );
	$parts[] = wp_next_scheduled( Resources::TICK );
	return hash( 'sha256', serialize( $parts ) );
};
crw_case( "$phase active plugin, schema 1 and partially drained queue", static function () use ( $phase, $state, $path ) {
	crw_assert( is_plugin_active( 'customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php' ), 'active installation' );
	crw_same( 1, Schema::VERSION, 'schema' );
	if ( 'before' === $phase ) {
		crw_same( '1.0.2', Plugin::VERSION, 'official baseline' );
		crw_drain();
		$suppressed = crw_order( [] )->get_id();
		Privacy::erase_order( $suppressed, true );
		$order = crw_order( [] )->get_id();
		crw_same( true, Records::add_event( $order, 'other_issue', 'Synthetic update test' ), 'retained event' );
		for ( $i = 0; $i < 38; ++$i ) {
			crw_order( [ 'billing' => [ 'email' => "g7a-update-$i@example.invalid" ] ] );
		}
		$initial = count( Index::dirty( 100 ) );
		Worker::tick( 10 );
		$waiting = count( Index::dirty( 100 ) );
		crw_same( $initial - 10, $waiting, 'first ten consumed' );
		file_put_contents( $path, wp_json_encode( [ $state(), Worker::status()['generation'], $waiting, $suppressed, $order ] ) );
		echo "Before update: $waiting pending\n";
		return;
	}
	[ $expected, $generation, $waiting, $suppressed, $order ] = json_decode( file_get_contents( $path ), true );
	crw_same( '1.0.3', Plugin::VERSION, 'candidate' );
	crw_assert( hash_equals( $expected, $state() ), 'all four tables, settings, key, checkpoint, scheduled job and markers unchanged' );
	crw_same( $waiting, count( Index::dirty( 100 ) ), 'queue preserved' );
	crw_assert( Worker::status()['history_complete'] && Worker::status()['updating'], 'historical coverage preserved' );
	crw_drain();
	crw_same( $generation, Worker::status()['generation'], 'no rebuild' );
	crw_same( Index::EXCLUDED, (int) Index::projection( $suppressed )['phase'], 'erasure preserved' );
	crw_same( 'Synthetic update test', Records::events( $order )[0]['description'], 'description preserved' );
} );
crw_done();
