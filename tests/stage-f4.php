<?php
/** Native refund workflows, authorized history and exact ZIP upgrade. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\EventCategories;
use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Notes;
use CustomerReliabilityForWooCommerce\OrderList;
use CustomerReliabilityForWooCommerce\Privacy;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Refunds;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$phase = $args[0] ?? '';
$mode = $args[1] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic store mode' );
crw_storage( $mode );

function crw_f4_purchase( array $contact = array(), string $amount = '100', string $currency = 'PLN', int $offset = 0, string $status = 'completed' ): WC_Order {
	$order = crw_order( array( 'date' => time() - HOUR_IN_SECONDS + $offset, 'billing' => $contact, 'status' => $status ) );
	$order->set_currency( $currency );
	$order->set_total( $amount );
	$order->save();
	return $order;
}

function crw_f4_refund( WC_Order $order, string $amount, array $items = array(), bool $automatic = false ): WC_Order_Refund {
	$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => $amount, 'reason' => 'Private synthetic refund reason.', 'line_items' => $items, 'refund_payment' => $automatic, 'restock_items' => false ) );
	crw_assert( $refund instanceof WC_Order_Refund, is_wp_error( $refund ) ? $refund->get_error_message() : 'native refund created' );
	return $refund;
}

function crw_f4_state( WC_Order $order ): array {
	$order = wc_get_order( $order->get_id() );
	return Refunds::for_orders( array( $order->get_id() => array( 'total' => $order->get_total( 'edit' ), 'currency' => $order->get_currency( 'edit' ), 'status' => $order->get_status( 'edit' ) ) ) )[ $order->get_id() ];
}

function crw_f4_badge( WC_Order $anchor, bool $current = false ): array {
	$row = History::summaries( array( $anchor ), null )[ $anchor->get_id() ];
	return ( new ReflectionMethod( OrderList::class, 'badge' ) )->invoke( null, $row, $current );
}

function crw_f4_contact(): array {
	return array( 'email' => 'f4-' . wp_generate_password( 12, false ) . '@example.invalid', 'phone' => '557' . random_int( 100000, 999999 ), 'country' => 'PL', 'first_name' => 'Iga', 'last_name' => 'Próbna', 'address_1' => 'Testowa ' . random_int( 10000, 99999 ), 'postcode' => '01-234', 'city' => 'Warszawa' );
}

if ( in_array( $phase, array( 'before', 'after', 'before-g1', 'after-g1', 'before-g4a', 'after-g4a' ), true ) ) {
	global $wpdb;
	$g1 = str_ends_with( $phase, '-g1' );
	$g4a = str_ends_with( $phase, '-g4a' );
	$file = ( $g4a ? '/tmp/crw-g4a-upgrade-' : ( $g1 ? '/tmp/crw-g1-upgrade-' : '/tmp/crw-f4-upgrade-' ) ) . $mode . '.json';
	$hash = static function () use ( $wpdb ): string {
		$data = array_map( 'get_option', Resources::OPTIONS );
		foreach ( Resources::TABLES as $table ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . $table ), ARRAY_N );
			$sorted = array_map( 'serialize', $rows );
			sort( $sorted, SORT_STRING );
			$data[] = $sorted;
		}
		return hash( 'sha256', serialize( $data ) );
	};
	if ( str_starts_with( $phase, 'before' ) ) {
		crw_case( 'The active baseline ZIP prepares retained records, descriptions, refund and a partial generation', static function () use ( $file, $hash, $g1, $g4a ): void {
			$baseline = get_file_data( WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php', array( 'version' => 'Version' ) );
			crw_same( $g4a ? '1.0.0' : ( $g1 ? '0.4.3' : '0.4.2' ), $baseline['version'], 'exact baseline version' );
			$contact = crw_f4_contact();
			$older = crw_f4_purchase( $contact, '100', 'PLN', -200 );
			$anchor = crw_f4_purchase( $contact );
			$refund = crw_f4_refund( $older, '20' );
			$others = array();
			for ( $i = 0; $i < 9; ++$i ) {
				$others[] = crw_f4_purchase()->get_id();
			}
			crw_assert( Records::set_pair_excluded( $anchor->get_id(), $others[8], true ), 'pair correction retained across release' );
			Privacy::erase_order( $others[7], true );
			$description = $g4a ? "Legacy <b>literal</b> 😀\n[crw_fixture]" : 'Existing private context.';
			crw_same( true, Records::add_event( $older->get_id(), 'other_issue', $description ), 'existing private description' );
			if ( $g1 || $g4a ) {
				crw_assert( Records::add_event( $anchor->get_id(), 'return_issue', 'Existing return description.' ), 'existing manual return category' );
				crw_assert( ! is_wp_error( Settings::update( array( 'event_months' => 36, 'note_origin_months' => 24 ) ) ), 'preserve explicit retention configuration' );
			}
			update_option( 'crw_f3_extension', 'on', false );
			crw_assert( Records::add_event( $older->get_id(), 'f3-lab:handover', 'Existing extension event.' ), 'persistent extension assignment' );
			$note = crw_native_ajax( $older->get_id(), 'Synthetic upgrade note.' );
			crw_drain();
			crw_assert( Worker::request_rebuild() && Worker::tick( 3 ), 'partial generation published' );
			crw_assert( ! Worker::status()['complete'], 'migration snapshot is incomplete' );
			file_put_contents( $file, wp_json_encode( array( 'hash' => $hash(), 'refund' => $refund->get_id(), 'note' => $note, 'order' => $older->get_id(), 'email' => $contact['email'], 'marker' => get_comment_meta( $note, Resources::NOTE_ORIGIN, true ) ) ) );
		} );
	} else {
		crw_case( 'Exact update keeps all CRW resources and original WooCommerce refund data', static function () use ( $file, $hash, $g1, $g4a ): void {
			$old = json_decode( file_get_contents( $file ), true, 16, JSON_THROW_ON_ERROR );
			$release = get_file_data( WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php', array( 'version' => 'Version' ) );
			crw_same( $g4a ? '1.0.1' : ( $g1 ? '1.0.0' : '0.4.3' ), $release['version'], 'exact release version' );
			crw_same( 5, Schema::VERSION, 'no refund schema or migration required' );
			crw_same( $old['hash'], $hash(), 'all tables and configuration unchanged' );
			crw_same( $old['marker'], get_comment_meta( $old['note'], Resources::NOTE_ORIGIN, true ), 'provenance marker retained' );
			crw_same( 20.0, (float) wc_get_order( $old['refund'] )->get_amount(), 'original refund retained' );
			crw_assert( isset( EventCategories::available()['return_issue'] ), 'fifth built-in category' );
			if ( $g4a ) {
				$events = array_column( Records::events( $old['order'] ), null, 'code' );
				$event  = $events['other_issue'];
				crw_same( "Legacy <b>literal</b> 😀\n[crw_fixture]", $event['description'], 'historical text kept byte-for-byte' );
				$request = array( 'action' => AdminAjax::ACTION, 'order' => $old['order'], 'operation' => 'events' );
				$reply = json_decode( crw_ajax( $request, AdminAjax::nonce_action( $old['order'], 'read' ), 200, 'nonce' ), true, 16, JSON_THROW_ON_ERROR );
				crw_assert( str_contains( $reply['data']['html'], '&lt;b&gt;literal&lt;/b&gt;' ), 'historical HTML is escaped in the admin' );
				$export = Privacy::export( $old['email'] );
				$fields = array_merge( ...array_column( $export['data'], 'data' ) );
				crw_assert( str_contains( implode( "\n", array_column( $fields, 'value' ) ), '&lt;b&gt;literal&lt;/b&gt;' ), 'historical HTML is escaped in the privacy export' );
				crw_same( true, Records::change_event( $old['order'], 'other_issue', 'other_issue', $event['description'] ), 'explicit edit applies the new sanitizer' );
				$edited = array_column( Records::events( $old['order'] ), null, 'code' )['other_issue'];
				crw_same( "Legacy literal 😀\n[crw_fixture]", $edited['description'], 'edited text is sanitized' );
				crw_same( $event['registered_gmt'], $edited['registered_gmt'], 'editing keeps the original retention clock' );
			}
		} );
	}
	crw_done();
	return;
}

crw_case( 'A live refund evolves from none to partial to full, and can be changed or deleted', static function (): void {
	$contact = crw_f4_contact();
	$purchase = crw_f4_purchase( $contact, '100', 'PLN', -120 );
	$anchor = crw_f4_purchase( $contact );
	crw_drain();
	crw_same( Refunds::NONE, crw_f4_state( $purchase )['state'], 'no refund record' );
	crw_same( 'positive', crw_f4_badge( $anchor )['tone'], 'completed purchase starts green' );
	$first = crw_f4_refund( $purchase, '20.01' );
	crw_assert( Worker::status()['complete'], 'refund-only save keeps its accepted projection ready' );
	crw_same( Refunds::PARTIAL, crw_f4_state( $purchase )['state'], 'partial amount' );
	$badge = crw_f4_badge( $anchor );
	crw_same( 'returning', $badge['tone'], 'partial refund alone is blue' );
	crw_same( array( '0', '1' ), array_column( $badge['counts'], 'value' ), 'checked orders, not refund operations' );
	$second = crw_f4_refund( $purchase, '19.99' );
	crw_same( 2, crw_f4_state( $purchase )['operations'], 'multiple partial operations' );
	$last = crw_f4_refund( $purchase, '60' );
	crw_same( Refunds::FULL, crw_f4_state( $purchase )['state'], 'decimal sum makes a full refund' );
	crw_same( 'review', crw_f4_badge( $anchor )['tone'], 'all previous purchases refunded' );
	crw_same( array(), Records::events( $purchase->get_id() ), 'WooCommerce event did not create an issue' );
	$last->delete( true );
	crw_same( Refunds::UNKNOWN, crw_f4_state( $purchase )['state'], 'refunded status contradicts the remaining partial total' );
	$reloaded = wc_get_order( $purchase->get_id() );
	$reloaded->update_status( 'completed' );
	crw_drain();
	$second->set_amount( '9.99' );
	$second->set_total( '-9.99' );
	$second->save();
	crw_same( 30.0, (float) crw_f4_state( $purchase )['amount'], 'edited refund is read directly from the store' );
	$first->delete( true );
	$second->delete( true );
	crw_same( 'positive', crw_f4_badge( $anchor )['tone'], 'deleted refunds disappear without a reconstruction' );
} );

crw_case( 'Zero and multiple currencies have exact monetary classification', static function (): void {
	$zero = crw_f4_purchase( array(), '0' );
	crw_same( Refunds::NONE, crw_f4_state( $zero )['state'], 'free order is not a full refund' );
	crw_f4_refund( $zero, '0' );
	crw_same( Refunds::UNKNOWN, crw_f4_state( $zero )['state'], 'a zero operation with refunded status gives no monetary range' );
	$foreign = crw_f4_purchase( array(), '350', 'JPY' );
	crw_f4_refund( $foreign, '350' );
	crw_same( Refunds::FULL, crw_f4_state( $foreign )['state'], 'currency without fractional units' );
	crw_same( 'JPY', crw_f4_state( $foreign )['currency'], 'parent currency retained' );
	$precision = get_option( 'woocommerce_price_num_decimals' );
	update_option( 'woocommerce_price_num_decimals', 3 );
	try {
		$fraction = crw_f4_purchase( array(), '5.009', 'KWD' );
		crw_f4_refund( $fraction, '5.008' );
		crw_same( Refunds::PARTIAL, crw_f4_state( $fraction )['state'], 'three-decimal currency remains partial by one unit' );
		crw_f4_refund( $fraction, '0.001' );
		crw_same( Refunds::FULL, crw_f4_state( $fraction )['state'], 'decimal units add exactly' );
	} finally {
		update_option( 'woocommerce_price_num_decimals', $precision );
	}
	$mismatch = crw_f4_purchase();
	$mismatched_refund = crw_f4_refund( $mismatch, '20' );
	$mismatched_refund->set_currency( 'EUR' );
	$mismatched_refund->save();
	crw_same( Refunds::UNKNOWN, crw_f4_state( $mismatch )['state'], 'different currencies are not aggregated' );
	$unsupported = crw_f4_purchase( array(), '100', 'PLN', 0, 'refunded' );
	crw_same( Refunds::UNKNOWN, crw_f4_state( $unsupported )['state'], 'status without native refund records' );
} );

crw_case( 'WooCommerce gateway refunds use the same local monetary facts', static function (): void {
	$gateway = new class() extends WC_Payment_Gateway {
		public array $calls = array();

		public function __construct() {
			$this->id = 'crw-f4-synthetic';
			$this->supports = array( 'refunds' );
		}

		public function process_refund( $order_id, $amount = null, $reason = '' ) {
			$this->calls[] = array( $order_id, (float) $amount );
			return true;
		}
	};
	$controller = WC_Payment_Gateways::instance();
	$original = $controller->payment_gateways;
	try {
		$controller->payment_gateways[] = $gateway;
		$order = crw_f4_purchase();
		$order->set_payment_method( $gateway );
		$order->save();
		$refund = crw_f4_refund( $order, '30.25', array(), true );
		crw_same( array( array( $order->get_id(), 30.25 ) ), $gateway->calls, 'native automatic refund invoked the local gateway' );
		crw_same( true, $refund->get_refunded_payment(), 'WooCommerce recorded successful gateway operation' );
		crw_same( Refunds::PARTIAL, crw_f4_state( $order )['state'], 'same classification as a manual refund' );
	} finally {
		$controller->payment_gateways = $original;
	}
} );

crw_case( 'Shipping and tax amounts use the recorded total, including manual amount-only refunds', static function (): void {
	$order = crw_f4_purchase();
	$rate = WC_Tax::_insert_tax_rate( array( 'tax_rate_country' => 'PL', 'tax_rate' => '23.0000', 'tax_rate_name' => 'Synthetic VAT', 'tax_rate_shipping' => 1 ) );
	$shipping = new WC_Order_Item_Shipping();
	$shipping->set_method_title( 'Synthetic shipping' );
	$shipping->set_total( '12' );
	$shipping->set_taxes( array( 'total' => array( $rate => '2.76' ) ) );
	$order->add_item( $shipping );
	$order->save();
	$refund = crw_f4_refund( $order, '14.76', array( $shipping->get_id() => array( 'qty' => 0, 'refund_total' => '12', 'refund_tax' => array( $rate => '2.76' ) ) ) );
	crw_same( -12.0, (float) $refund->get_shipping_total(), 'native refunded shipping line' );
	crw_same( -2.76, (float) $refund->get_shipping_tax(), 'native shipping tax refund' );
	$amount = crw_f4_refund( $order, '10' );
	crw_same( array(), $amount->get_items(), 'amount-only refund has no product lines' );
	crw_same( 24.76, (float) crw_f4_state( $order )['amount'], 'only the native aggregated totals count' );
} );

crw_case( 'Mixed history, unknown scope and explicit problems have distinct priorities', static function (): void {
	$contact = crw_f4_contact();
	$plain = crw_f4_purchase( $contact, '100', 'PLN', -300 );
	$partial = crw_f4_purchase( $contact, '100', 'PLN', -200 );
	$full = crw_f4_purchase( $contact, '100', 'PLN', -100 );
	$anchor = crw_f4_purchase( $contact );
	crw_f4_refund( $partial, '25' );
	crw_f4_refund( $full, '100' );
	crw_drain();
	$badge = crw_f4_badge( $anchor );
	crw_same( 'returning', $badge['tone'], 'mixed history' );
	crw_same( array( '1', '2' ), array_column( $badge['counts'], 'value' ), 'completed without refund, orders with refund' );
	$later = Notes::history( $plain->get_id(), 20, null, 40, null, true );
	crw_same( Refunds::FULL, $later['refunds_by_order'][ $full->get_id() ]['state'], 'subsequent detail reads the same facts' );
	crw_same( 'neutral', crw_f4_badge( $plain )['tone'], 'later refunds never affect the earlier order list' );
	crw_same( true, Records::add_event( $partial->get_id(), 'return_issue', 'Documented missing synthetic part.' ), 'manual return issue accepts a description' );
	crw_same( true, Records::change_event( $partial->get_id(), 'return_issue', 'return_issue', 'Corrected synthetic description.' ), 'description can be edited' );
	crw_same( __( 'Issue in history', 'customer-reliability-for-woocommerce' ), crw_f4_badge( $anchor )['label'], 'manual historical issue' );
	crw_same( __( 'Order issue', 'customer-reliability-for-woocommerce' ), crw_f4_badge( $anchor, true )['label'], 'manual current issue wins' );
	crw_assert( str_contains( crw_f4_badge( $anchor, true )['hint'], __( 'An earlier matching order also has a recorded issue.', 'customer-reliability-for-woocommerce' ) ), 'hint mentions both' );
	crw_same( true, Records::set_pair_excluded( $anchor->get_id(), $partial->get_id(), true ), 'exclusion affects refund counts and issues' );
	crw_same( array( '1', '1' ), array_column( crw_f4_badge( $anchor )['counts'], 'value' ), 'only eligible history counted' );
	Records::set_pair_excluded( $partial->get_id(), $anchor->get_id(), false );
	crw_assert( Worker::request_rebuild(), 'mark real incomplete generation' );
	crw_same( __( 'Indexing…', 'customer-reliability-for-woocommerce' ), crw_f4_badge( $anchor )['label'], 'incomplete history has no green badge' );
	crw_same( __( 'Order issue', 'customer-reliability-for-woocommerce' ), crw_f4_badge( $anchor, true )['label'], 'current issue remains during rebuild' );
	crw_drain();
} );

crw_case( 'Authorization, omitted candidates and pending or failed orders cannot produce green', static function (): void {
	$contact = crw_f4_contact();
	$order = crw_f4_purchase( $contact, '100', 'PLN', -120, 'processing' );
	$anchor = crw_f4_purchase( $contact );
	crw_drain();
	crw_same( 'returning', crw_f4_badge( $anchor )['tone'], 'processing history is blue' );
	$order->update_status( 'failed' );
	crw_drain();
	crw_same( 'review', crw_f4_badge( $anchor )['tone'], 'failed status is amber' );
	crw_f4_refund( $order, '5' );
	$deny = static function ( array $caps, string $cap, int $user, array $arguments ) use ( $order ): array {
		return in_array( $cap, array( 'edit_post', 'edit_shop_order' ), true ) && (int) ( $arguments[0] ?? 0 ) === $order->get_id() ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny, PHP_INT_MAX, 4 );
	try {
		crw_same( array(), Notes::history( $anchor->get_id() )['refunds_by_order'], 'denied amounts never returned' );
		$badge = crw_f4_badge( $anchor );
		crw_same( __( 'Check details', 'customer-reliability-for-woocommerce' ), $badge['label'], 'restricted history is neutral' );
		crw_assert( ! isset( $badge['counts'] ), 'restricted history exposes no counters' );
	} finally {
		remove_filter( 'map_meta_cap', $deny, PHP_INT_MAX );
	}
	for ( $i = 1; $i <= 24; ++$i ) {
		crw_f4_purchase( $contact, '100', 'PLN', -300 - $i );
	}
	crw_drain();
	$badge = crw_f4_badge( $anchor );
	crw_assert( 'positive' !== $badge['tone'] && ! isset( $badge['counts'] ), 'bounded history never claims complete counts' );
} );

crw_case( 'Updates and erasure keep refunds live and leave native records intact', static function (): void {
	$contact = crw_f4_contact();
	$order = crw_f4_purchase( $contact, '100', 'PLN', -200 );
	$anchor = crw_f4_purchase( $contact );
	crw_drain();
	Worker::request_rebuild();
	Worker::tick( 1 );
	$refund = crw_f4_refund( $order, '18' );
	crw_drain();
	crw_same( Refunds::PARTIAL, Notes::history( $anchor->get_id() )['refunds_by_order'][ $order->get_id() ]['state'], 'refund created during indexing is visible after the cursor advances' );
	$live = wc_get_order( $order->get_id() );
	$live->set_address( crw_f4_contact(), 'billing' );
	$live->save();
	crw_drain();
	crw_same( array(), Notes::history( $anchor->get_id() )['refunds_by_order'], 'live contact edit breaks unrelated association' );
	$live->set_address( $contact, 'billing' );
	$live->save();
	crw_drain();
	Privacy::erase_order( $order->get_id(), true );
	crw_same( array(), Notes::history( $anchor->get_id() )['refunds_by_order'], 'erasure fence excludes refunds from matching' );
	crw_same( 18.0, (float) wc_get_order( $refund->get_id() )->get_amount(), 'original WooCommerce refund survives CRW erasure' );
} );
crw_done();
