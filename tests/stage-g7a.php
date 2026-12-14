<?php
/** Before/after assertions on native saves, bounded uncertainty and adaptive work. */
use CustomerReliabilityForWooCommerce\{AdminProgress,History,Index,OrderList,OrderSource,Records,Resources,Settings,Worker};

require __DIR__ . '/bootstrap.php';
$mode = $args[0];
crw_storage( $mode );
Settings::update( Settings::DEFAULTS );
crw_drain();
function g7_contact(): array {
	$tag = wp_generate_password( 12, false );
	return [ 'email' => "$tag@example.invalid", 'first_name' => 'Ewa', 'last_name' => 'Test', 'country' => 'PL', 'city' => 'Radom', 'address_1' => "Sample $tag", 'postcode' => '26-600' ];
}
function g7_badge( WC_Order $order ): array {
	$row = History::summaries( [ $order ], null )[ $order->get_id() ];
	return ( new ReflectionMethod( OrderList::class, 'badge' ) )->invoke( null, $row, false );
}
function g7_limited( WC_Order $order ): void {
	$badge = g7_badge( $order );
	crw_assert( ! isset( $badge['counts'] ) && 'positive' !== $badge['tone'] && __( 'No history', 'customer-reliability-for-woocommerce' ) !== $badge['label'], 'no optimistic badge or counters' );
	crw_assert( ! History::page( $order->get_id() )['index']['complete'], 'panel warns about incomplete search' );
}
function g7_ready( WC_Order $order ): void {
	crw_assert( History::page( $order->get_id() )['index']['complete'], 'complete panel' );
	crw_same( 'positive', g7_badge( $order )['tone'], 'positive complete history' );
}

$t = time() - 1800;
$a = g7_contact();
$b = g7_contact();
$c = g7_contact();
$first = crw_order( [ 'billing' => $a, 'date' => $t - 60 ] );
$current = crw_order( [ 'billing' => $a, 'date' => $t ] );
$other = crw_order( [ 'billing' => $b, 'date' => $t ] );
$unrelated = crw_order( [ 'billing' => $c, 'date' => $t ] );
crw_order( [ 'billing' => $c, 'date' => $t - 300, 'status' => 'completed' ] );
crw_drain();
crw_case( 'Operational transitions preserve the revision and reflect live status immediately', function () use ( $first, $current, $unrelated ) {
	$before = Index::projection( $first->get_id() );
	foreach ( [ 'completed' => 'positive', 'cancelled' => 'review', 'failed' => 'review', 'processing' => 'returning' ] as $status => $tone ) {
		$first->update_status( $status );
		crw_same( $before, Index::projection( $first->get_id() ), 'same revision' );
		crw_same( $tone, g7_badge( $current )['tone'], 'immediate badge' );
		g7_ready( $unrelated );
	}
	$first->update_status( 'completed' );
	$first->set_payment_method( 'cod' );
	$first->set_total( '250' );
	$first->set_currency( 'EUR' );
	$first->update_meta_data( 'fixture_tracking', 'synthetic' );
	$first->save();
	$first->save();
	$first->set_billing_email( strtoupper( $first->get_billing_email() ) );
	$first->save();
	crw_same( $before, Index::projection( $first->get_id() ), 'operational writes and equivalent normalization' );
	crw_same( [], Index::dirty( 1 ), 'no dirty rows' );
	$item = History::page( $current->get_id() )['strong'][0];
	crw_same( 'EUR', $item['currency'], 'live currency' );
	crw_same( 250.0, (float) $item['total'], 'live amount' );
} );
crw_case( 'New orders use the timestamp and ID boundary in both directions', function () use ( $current, $a, $t ) {
	$new = crw_order( [ 'billing' => $a, 'date' => $t ] );
	crw_assert( Worker::status()['history_complete'] && Worker::status()['updating'] && ! Worker::status()['complete'], 'pending after full scan' );
	g7_ready( $current );
	crw_assert( ! History::page( $current->get_id(), 20, null, true )['index']['complete'], 'subsequent pending' );
	crw_assert( History::page( $new->get_id() )['index']['complete'], 'self is excluded' );
	crw_drain();
	crw_same( $new->get_id(), History::page( $current->get_id(), 20, null, true )['strong'][0]['id'], 'subsequent visible' );
} );
crw_case( 'Backdated insert, denial, date edit, deletion and recovery', function () use ( $current, $a, $t, $unrelated ) {
	$pending = crw_order( [ 'billing' => $a, 'date' => $t - 5, 'status' => 'failed' ] );
	g7_limited( $current );
	g7_ready( $unrelated );
	$deny = static fn( $caps, $cap, $user, $args ) => in_array( $cap, [ 'edit_post', 'edit_shop_order' ], true ) && (int) ( $args[0] ?? 0 ) === $pending->get_id() ? [ 'do_not_allow' ] : $caps;
	add_filter( 'map_meta_cap', $deny, PHP_INT_MAX, 4 );
	try {
		g7_limited( $unrelated );
		crw_assert( is_wp_error( History::page( $pending->get_id() ) ), 'denied pending order' );
	} finally {
		remove_filter( 'map_meta_cap', $deny, PHP_INT_MAX );
	}
	crw_drain();
	crw_same( 'review', g7_badge( $current )['tone'], 'earlier failed order appears' );
	$pending->set_date_created( $t + 20 );
	$pending->save();
	g7_limited( $current );
	crw_drain();
	g7_ready( $current );
	$pending->set_date_created( $t - 200 );
	$pending->save();
	g7_limited( $current );
	$pending->delete( true );
	crw_drain();
	g7_ready( $current );
} );
crw_case( 'Historical A to B cannot give B a false empty search or revive A', function () use ( $first, $current, $other, $b, $a, $unrelated ) {
	$first->set_address( $b, 'billing' );
	$first->save();
	g7_limited( $current );
	g7_limited( $other );
	g7_ready( $unrelated );
	$stale = Index::projection( $first->get_id() );
	$first->set_billing_phone( '+442079460958' );
	$first->save();
	crw_assert( ! Index::publish( $first->get_id(), $stale['revision'], Worker::status()['generation'], OrderSource::created( $first ), [] ), 'stale publication rejected' );
	crw_same( 1, count( Index::dirty( 10 ) ), 'one latest revision' );
	crw_drain();
	g7_ready( $other );
	crw_same( __( 'No history', 'customer-reliability-for-woocommerce' ), g7_badge( $current )['label'], 'A cleared' );
	$first->set_billing_phone( '' );
	$first->set_address( $a, 'billing' );
	$first->save();
	crw_drain();
	g7_ready( $current );
} );
crw_case( 'Checkout draft, eligible order, trash and restore', function () use ( $mode, $a, $current, $t ) {
	$order = crw_order( [ 'billing' => $a, 'date' => $t - 200, 'status' => 'checkout-draft' ] );
	$id = $order->get_id();
	crw_drain();
	crw_assert( ! OrderSource::eligible( wc_get_order( $id ) ) && ! Index::projection( $id ), 'draft outside the index' );
	$order->update_status( 'processing' );
	g7_limited( $current );
	crw_drain();
	crw_same( 'returning', g7_badge( $current )['tone'], 'converted draft' );
	$order->delete( false );
	g7_limited( $current );
	crw_drain();
	g7_ready( $current );
	if ( 'hpos' === $mode ) {
		wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class )->untrash_order( wc_get_order( $id ) );
	} else {
		wp_untrash_post( $id );
	}
	g7_limited( $current );
	crw_drain();
	crw_assert( in_array( $id, array_column( History::page( $current->get_id() )['strong'], 'id' ), true ), 'restored order' );
	wc_get_order( $id )->delete( true );
	crw_drain();
} );
crw_case( 'Confirmed event and refunds remain readable while a search is limited', function () use ( $current, $first, $t, $a ) {
	crw_drain();
	Records::add_event( $first->get_id(), 'failed_delivery' );
	$refund = wc_create_refund( [ 'order_id' => $first->get_id(), 'amount' => 5 ] );
	crw_assert( $refund instanceof WC_Order_Refund && Worker::status()['complete'], 'live partial refund' );
	crw_order( [ 'date' => $t - 50, 'billing' => $a ] );
	g7_limited( $current );
	crw_same( 'issue', g7_badge( $current )['tone'], 'confirmed history issue' );
	$page = CustomerReliabilityForWooCommerce\Notes::history( $current->get_id() );
	crw_same( 'partial', $page['refunds_by_order'][ $first->get_id() ]['state'], 'confirmed refund' );
	crw_drain();
} );
crw_case( 'Queue overflow, multiple chunks, interruption and contention', function () use ( $unrelated, $current ) {
	$batch = [];
	for ( $i = 0; $i < 45; ++$i ) {
		$batch[] = crw_order( [ 'billing' => g7_contact() ] );
	}
	g7_limited( $unrelated );
	crw_same( 'issue', g7_badge( $current )['tone'], 'known issue during overflow' );
	crw_assert( Worker::tick( 32, true ), 'bounded cron' );
	crw_same( 13, count( Index::dirty( 100 ) ), '32 in two chunks' );
	crw_assert( Worker::request_rebuild() && Worker::tick( 20, true ), 'rebuild while queue is active' );
	crw_assert( Worker::status()['rebuilding'] && Worker::status()['checked_orders'] >= 10, 'cursor has a fair share' );
	crw_drain();
	foreach ( $batch as $order ) {
		$order->update_status( 'completed' );
	}
	crw_same( [], Index::dirty( 1 ), 'bulk operational edits' );
	g7_ready( $unrelated );
} );
crw_case( 'Monthly reconciliation and worker failure do not claim readiness', function () use ( $unrelated ) {
	$state = get_option( Resources::STATE );
	$state['finished'] = time() - 31 * DAY_IN_SECONDS;
	update_option( Resources::STATE, $state, false );
	Worker::tick( 3, true );
	crw_same( $state['generation'] + 1, Worker::status()['generation'], 'periodic reconciliation' );
	g7_limited( $unrelated );
	crw_drain();
	update_option( Resources::WORKER_ERROR, [ 'attempts' => 3, 'retry_at' => time() + 180 ], false );
	try {
		crw_same( 'error', AdminProgress::snapshot()['phase'], 'visible error' );
		g7_limited( $unrelated );
	} finally {
		delete_option( Resources::WORKER_ERROR );
	}
	g7_ready( $unrelated );
} );
crw_done();
