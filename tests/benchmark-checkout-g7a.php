<?php
/** Native server-side checkout cost and mixed arrivals at modeled one-minute intervals. */
use CustomerReliabilityForWooCommerce\{History,Index,OrderList,Plugin,Worker};
require __DIR__ . '/bootstrap.php';
global $wpdb;
crw_assert( 'bench_' === $wpdb->prefix && 8093 === wp_parse_url( home_url(), PHP_URL_PORT ), 'dedicated synthetic site' );
crw_storage( $args[0] );
crw_assert( Worker::status()['complete'], 'clean starting queue' );
if ( ! WC()->cart ) {
	wc_load_cart();
}
$checkout = WC()->checkout();
$created = [];
$cost = [];
$hook = [];
$sql = [];
$start = static function () use ( &$timer, &$queries, $wpdb ) {
	$timer = hrtime( true );
	$queries = $wpdb->num_queries;
};
$end = static function () use ( &$timer, &$queries, &$hook, &$sql, $wpdb ) {
	$hook[] = ( hrtime( true ) - $timer ) / 1e6;
	$sql[] = $wpdb->num_queries - $queries;
};
add_action( 'woocommerce_new_order', $start, 99 );
add_action( 'woocommerce_new_order', $end, 101 );
try {
	for ( $i = -3; $i < 40; ++$i ) {
		WC()->session->set( 'order_awaiting_payment', 0 );
		$t = hrtime( true );
		$id = $checkout->create_order( [ 'billing_email' => "checkout-$i@example.invalid", 'billing_first_name' => 'Ewa', 'billing_last_name' => 'Sample', 'billing_country' => 'PL', 'payment_method' => 'cod', 'ship_to_different_address' => false ] );
		$ms = ( hrtime( true ) - $t ) / 1e6;
		crw_assert( ! is_wp_error( $id ) && $id > 0 && ! isset( $created[ $id ] ), 'unique native checkout order' );
		$created[ $id ] = true;
		if ( $i >= 0 ) {
			$cost[] = $ms;
		}
	}
	crw_same( 43, count( $hook ), 'native creation hook once per order' );
	$hook = array_slice( $hook, 3 );
	sort( $cost );
	sort( $hook );
	echo wp_json_encode( [ 'checkout' => Plugin::VERSION, 'n' => 40, 'create_p50' => $cost[19], 'create_p95' => $cost[37], 'hook_p50' => $hook[19], 'hook_p95' => $hook[37], 'hook_queries' => array_sum( array_slice( $sql, 3 ) ) ] ) . "\n";
} finally {
	remove_action( 'woocommerce_new_order', $start, 99 );
	remove_action( 'woocommerce_new_order', $end, 101 );
	foreach ( array_keys( $created ) as $id ) {
		wc_get_order( $id )->delete( true );
	}
	crw_drain();
}

$group = static function () {
	$tag = wp_generate_password( 12, false );
	return [ 'email' => "$tag@example.invalid", 'first_name' => 'Ewa', 'last_name' => 'Test', 'country' => 'PL', 'city' => 'Radom', 'address_1' => "Sample $tag", 'postcode' => '26-600' ];
};
$badge = static function ( $o ) {
	return ( new ReflectionMethod( OrderList::class, 'badge' ) )->invoke( null, History::summaries( [ $o ], null )[ $o->get_id() ], false );
};
$a = $group();
$b = $group();
$c = $group();
$first = crw_order( [ 'date' => time() - 1500, 'billing' => $a, 'status' => 'failed' ] );
$anchor = crw_order( [ 'date' => time() - 500, 'billing' => $b ] );
$green = crw_order( [ 'date' => time() - 500, 'billing' => $c ] );
$good = crw_order( [ 'date' => time() - 1000, 'billing' => $c, 'status' => 'completed' ] );
$cleanup = [ $first, $anchor, $green, $good ];
try {
	crw_drain();
	crw_same( 'positive', $badge( $green )['tone'], 'positive control' );
	crw_same( __( 'No history', 'customer-reliability-for-woocommerce' ), $badge( $anchor )['label'], 'empty control' );
	foreach ( [ [ $b, $anchor ], [ $c, $green ] ] as [ $contact, $target ] ) {
		$first->set_address( $contact, 'billing' );
		$first->save();
		$limited = $badge( $target );
		crw_assert( ! isset( $limited['counts'] ) && 'positive' !== $limited['tone'] && __( 'No history', 'customer-reliability-for-woocommerce' ) !== $limited['label'], 'no optimistic result on identity change' );
		crw_drain();
		crw_same( 'review', $badge( $target )['tone'], 'adverse history after processing' );
	}
	$depth = [];
	$work = 0;
	$seen = 0;
	$sample = wc_get_order( 10006000 );
	$baseline = $badge( $sample );
	for ( $round = 0; $round < 6; ++$round ) {
		for ( $i = 0; $i < 3; ++$i ) {
			$cleanup[] = crw_order( [ 'billing' => $group(), 'date' => time() ] );
			$changed = $cleanup[ $i ];
			$changed->set_address( $group(), 'billing' );
			$changed->save();
			$cleanup[ 3 ]->update_status( 0 === ( $round * 3 + $i ) % 2 ? 'processing' : 'completed' );
			$seen += (int) ( $baseline === $badge( $sample ) );
		}
		$before = count( Index::dirty( 100 ) );
		$t = microtime( true );
		do_action( 'custrefo_index_tick' );
		$work += microtime( true ) - $t;
		$depth[] = [ $before, count( Index::dirty( 100 ) ) ];
		crw_assert( Worker::status()['complete'], 'no backlog after a modeled minute' );
	}
	echo wp_json_encode( [ 'identity' => 'safe', 'intervals' => $depth, 'active' => $work, 'available' => $seen, 'total' => 18 ] ) . "\n";
} finally {
	foreach ( $cleanup as $order ) {
		$order->delete( true );
	}
	crw_drain();
}
