<?php
/**
 * Benchmark native history including authorized notes and events, with a hot identity.
 */

use Automattic\WooCommerce\Utilities\OrderUtil;
use CustomerReliabilityForWooCommerce\Notes;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$phase = $args[0] ?? 'read';
$quantity = (int) ( $args[1] ?? 1000 );
crw_assert( in_array( $quantity, array( 1000, 10000 ), true ), 'approved benchmark sizes' );
$path = '/tmp/crw-c-bench-' . get_current_blog_id() . '.json';
$data = is_readable( $path ) ? json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ) : array( 'count' => 0, 'base' => time() - DAY_IN_SECONDS );

if ( 'seed' === $phase ) {
	crw_storage( 'hpos' );
	if ( ! isset( $data['customer'] ) ) {
		$data['customer'] = wp_create_user( 'benchmark_hot', wp_generate_password( 20 ), 'benchmark-hot@example.invalid' );
		crw_assert( is_int( $data['customer'] ), 'regular hot account' );
	}
	$started = hrtime( true );
	for ( $i = $data['count']; $i < $quantity; ++$i ) {
		$hot = $i < 72;
		$family = $hot ? 'hot' : (string) intdiv( $i, 6 );
		$instance = crw_order(
			array(
				'user' => $hot ? $data['customer'] : 0,
				'date' => $data['base'] + ( $i % HOUR_IN_SECONDS ),
				'billing' => array(
					'email' => "load-$family@example.invalid",
					'phone' => $hot ? '512000000' : '512' . sprintf( '%06d', (int) $family ),
					'first_name' => 'Synthetic',
					'last_name' => "Fixtures $family",
					'address_1' => 'Testowa ' . ( (int) $family + 1 ),
					'city' => 'Warszawa',
					'country' => 'PL',
					'postcode' => '01-234',
				),
			)
		);
		if ( $hot ) {
			$data['anchor'] = $instance->get_id();
			for ( $note = 0; $note < 5; ++$note ) {
				$instance->add_order_note(
					0 === $note ? 'Order status changed from Pending payment to Processing.' : '<strong>Synthetic private benchmark note</strong> ' . str_repeat( 'Synthetic content. ', 18 ),
					4 === $note ? 1 : 0,
					false,
					0 === $note ? array( 'note_group' => 'order_update' ) : array()
				);
			}
			crw_same( true, Records::add_event( $instance->get_id(), 'no_contact' ), 'native hot order has a structured event' );
		}
		if ( 0 === $i % 40 ) {
			wp_cache_flush_runtime();
		}
		if ( 0 === ( $i + 1 ) % 1000 ) {
			$data['count'] = $i + 1;
			file_put_contents( $path, wp_json_encode( $data ) );
			echo wp_json_encode( array( 'seeded_orders' => $data['count'], 'seconds' => round( ( hrtime( true ) - $started ) / 1e9, 3 ) ) ) . "\n";
		}
	}
	return;
}

crw_storage( $phase );
crw_same( $quantity, $data['count'], 'benchmark dataset checkpoint' );
crw_same( $quantity, (int) wc_get_orders( array( 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) )->total, 'exact size in authoritative Woo store' );

$start = hrtime( true );
$ticks = 0;
do {
	wp_cache_flush_runtime();
	Worker::tick();
	$status = Worker::status();
	crw_assert( ++$ticks < 4 * ( $quantity / Worker::BATCH_SIZE ) + 400, 'indexing completes within bounded number of worker calls' );
} while ( ! $status['complete'] || $status['high_water'] < $data['anchor'] );
$indexing = ( hrtime( true ) - $start ) / 1e9;

global $wpdb;
$times = array();
$queries = array();
$memory = array();
for ( $i = -3; $i < 30; ++$i ) {
	wp_cache_flush_runtime();
	memory_reset_peak_usage();
	$base = memory_get_usage();
	$count = $wpdb->num_queries;
	$start = hrtime( true );
	$result = Notes::history( $data['anchor'] );
	$elapsed = ( hrtime( true ) - $start ) / 1e6;
	if ( $i >= 0 ) {
		$times[] = $elapsed;
		$queries[] = $wpdb->num_queries - $count;
		$memory[] = memory_get_peak_usage() - $base;
	}
	crw_assert( ! is_wp_error( $result ), 'full history returned' );
	crw_same( 20, count( $result['strong'] ), 'fully occupied candidate page' );
	crw_same( 20, count( $result['events_by_order'] ), 'structured history is included' );
	crw_same( 32, count( $result['notes']['strong'] ), '40 native notes considered, eight customer notes omitted' );
	crw_assert( $result['more'] && $result['note_more'], 'both cursors advance' );
	unset( $result );
}
sort( $times );
echo wp_json_encode(
	array(
		'mode' => OrderUtil::custom_orders_table_usage_is_enabled() ? 'hpos' : 'cpt',
		'orders' => $quantity,
		'wordpress' => get_bloginfo( 'version' ),
		'woocommerce' => WC_VERSION,
		'php' => PHP_VERSION,
		'db' => $wpdb->get_var( 'SELECT VERSION()' ),
		'redis' => (bool) wp_using_ext_object_cache(),
		'index_ticks' => $ticks,
		'index_seconds' => round( $indexing, 3 ),
		'p50_ms' => round( $times[14], 3 ),
		'p95_ms' => round( $times[28], 3 ),
		'min_queries' => min( $queries ),
		'max_queries' => max( $queries ),
		'max_peak_extra_kib' => round( max( $memory ) / 1024, 1 ),
	)
) . "\n";
