<?php
/** Populate and check an isolated MariaDB benchmark with equivalent native WooCommerce stores. */

use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Identity\Normalizer;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\OrderSource;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

global $wpdb;
crw_assert( 'bench_' === $wpdb->prefix && in_array( wp_parse_url( home_url(), PHP_URL_PORT ), array( 8089, 8093 ), true ), 'dedicated synthetic benchmark tables' );
const CRW_BULK_START = 10000000;

function crw_bulk_query( string $sql ): int {
	global $wpdb;
	$count = $wpdb->query( $sql );
	crw_assert( false !== $count, $wpdb->last_error );
	return $count;
}

$action = $args[0] ?? '';
$quantity = (int) ( $args[1] ?? 1000 );
crw_assert( in_array( $quantity, array( 349, 1000, 10000, 100000, 1000000 ), true ), 'known synthetic size' );
$orders_table = $wpdb->prefix . Resources::ORDERS;
$tokens_table = $wpdb->prefix . Resources::TOKENS;
$current_namespace = 'custrefo_orders' === Resources::ORDERS;

if ( 'reindex-existing' === $action ) {
	crw_assert( $current_namespace && 100000 === $quantity, 'new index on the existing 100k native benchmark' );
	crw_storage( 'hpos' );
	$fixture = get_option( 'crw_e_benchmark_fixture' );
	crw_same( $quantity, $fixture['count'], 'existing WooCommerce fixture' );
	$started = microtime( true );
	crw_assert( Worker::request_rebuild(), 'start a real generation in the current namespace' );
	$passes = 0;
	do {
		wp_cache_flush_runtime();
		Worker::tick( Worker::MAX_BATCH, true );
		$progress = Worker::status();
		++$passes;
		crw_assert( $passes < 1000, 'benchmark indexing can continue' );
		if ( 0 === $passes % 25 ) {
			echo 'INDEX ', $progress['checked_orders'], ' / ', $quantity, "\n";
		}
	} while ( ! $progress['complete'] );
	crw_same( $quantity, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE phase=0', $orders_table ) ), 'a fresh projection for each WooCommerce order' );
	crw_assert( true === Records::add_event( $fixture['standard']['earlier'], 'failed_delivery' ) || ! empty( Records::events( $fixture['standard']['earlier'] ) ), 'standard synthetic event' );
	$anchor = wc_get_order( $fixture['anchor'] );
	$order_ids = wc_get_orders( array( 'type' => 'shop_order', 'customer_id' => $anchor->get_customer_id(), 'status' => 'on-hold', 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'return' => 'ids' ) );
	crw_same( 136, count( $order_ids ), 'same native long-history set' );
	foreach ( $order_ids as $offset => $id ) {
		if ( $offset < 10 || $offset >= 120 ) {
			Records::add_event( $id, 'no_contact' );
		}
	}
	echo wp_json_encode( array( 'orders' => $quantity, 'scope' => 'fresh namespace', 'batches' => $passes, 'seconds' => round( microtime( true ) - $started, 3 ) ) ) . "\n";
	return;
}

if ( 'grow' === $action ) {
	$fixture = get_option( 'crw_e_benchmark_fixture' );
	if ( ! $fixture ) {
		crw_storage( 'hpos' );
		$base = time() - HOUR_IN_SECONDS;
		$standard = array();
		for ( $i = 1; $i <= 24; ++$i ) {
			$billing = array( 'email' => "standard-$i@example.invalid", 'first_name' => 'Ewa', 'last_name' => "Standard $i", 'address_1' => "Wzorowa $i", 'city' => 'Radom', 'country' => 'PL', 'postcode' => '26-600' );
			$past = crw_order( array( 'billing' => $billing, 'date' => $base - 200 * DAY_IN_SECONDS + $i, 'status' => 'completed' ) );
			if ( 24 === $i ) {
				Records::add_event( $past->get_id(), $current_namespace || \CustomerReliabilityForWooCommerce\Schema::VERSION >= 4 ? 'failed_delivery' : 'uncollected' );
			}
			$recent = crw_order( array( 'billing' => $billing, 'date' => $base + $i ) );
			$standard = array( 'current' => $recent->get_id(), 'earlier' => $past->get_id() );
		}
		$account = wp_create_user( 'benchmark_e_customer', 'synthetic-only', 'hot-e@example.invalid' );
		crw_assert( is_int( $account ), 'benchmark customer' );
		for ( $i = 0; $i < 136; ++$i ) {
			$hot = crw_order(
				array(
					'user' => $account,
					'billing' => array( 'email' => 'hot-e@example.invalid', 'country' => 'PL', 'phone' => '501222333' ),
					'date' => $base - 350 * DAY_IN_SECONDS + $i,
					'status' => 'on-hold',
				)
			);
			$hot->add_order_note( 'Synthetic private delivery information.' );
			$hot->add_order_note( 'Synthetic private follow-up.' );
			$hot->add_order_note( 'Synthetic public status message.', 1 );
			if ( 0 === $i ) {
				$first_hot = $hot->get_id();
			}
			if ( $i >= 120 || $i < 10 ) {
				Records::add_event( $hot->get_id(), 'no_contact' );
			}
		}
		$fixture = array( 'anchor' => $hot->get_id(), 'hot_first' => $first_hot, 'standard' => $standard, 'native_count' => 184, 'date' => gmdate( 'Y-m-d H:i:s', $base ) );
		update_option( 'crw_e_benchmark_fixture', $fixture, false );
		crw_drain();
		crw_storage( 'cpt' );
		crw_drain();
		crw_storage( 'hpos' );
		crw_drain();
	}

	$started = microtime( true );
	$generation = Worker::status()['generation'];
	crw_assert( $generation > 0, 'native fixtures indexed' );
	$key = str_pad( Worker::key(), 64, "\0" );
	$inner = bin2hex( $key ^ str_repeat( "\x36", 64 ) );
	$outer = bin2hex( $key ^ str_repeat( "\x5c", 64 ) );
	$domain = $current_namespace ? 'custrefo:v1:' : 'crw:v1:';
	$max_id = (int) $wpdb->get_var( "SELECT MAX(id) FROM bench_wc_orders WHERE type='shop_order'" );
	$done = max( 0, $max_id - CRW_BULK_START );
	$bulk = $quantity - $fixture['native_count'];
	crw_assert( $done <= $bulk, 'generator only grows the fixture' );
	$date = $fixture['date'];
	crw_bulk_query( 'CREATE TEMPORARY TABLE crw_e_slice (id BIGINT UNSIGNED PRIMARY KEY, created DATETIME, family INT, email VARCHAR(100), street VARCHAR(50)) ENGINE=InnoDB' );

	for ( $from = $done + 1; $from <= $bulk; $from += 10000 ) {
		$to = min( $bulk, $from + 9999 );
		crw_bulk_query( 'TRUNCATE TABLE crw_e_slice' );
		crw_bulk_query( 'INSERT INTO crw_e_slice SELECT ' . CRW_BULK_START . "+seq, DATE_SUB('$date', INTERVAL (45+seq%320) DAY),
			FLOOR(seq/3), CONCAT('bulk-',FLOOR(seq/3),'@example.invalid'), CONCAT('Bulkowa ',FLOOR(seq/3))
			FROM seq_{$from}_to_{$to}" );
		crw_bulk_query( 'START TRANSACTION' );
		try {
			crw_bulk_query( "INSERT INTO bench_wc_orders (id,status,currency,type,total_amount,customer_id,billing_email,date_created_gmt,date_updated_gmt)
				SELECT id,'wc-completed','PLN','shop_order',49,0,email,created,created FROM crw_e_slice" );
			crw_bulk_query( "INSERT INTO bench_wc_order_addresses (order_id,address_type,first_name,last_name,address_1,city,postcode,country,email)
				SELECT id,'billing','Ewa','Syntetyczna',street,'Radom','26-600','PL',email FROM crw_e_slice" );
			crw_bulk_query( "INSERT INTO bench_wc_order_operational_data (order_id,created_via,woocommerce_version,order_key,date_paid_gmt,date_completed_gmt)
				SELECT id,'admin','11.3.1',CONCAT('wc_order_bulk_',id),created,created FROM crw_e_slice" );
			crw_bulk_query( "INSERT INTO bench_posts (ID,post_date,post_date_gmt,post_modified,post_modified_gmt,post_status,post_type,post_content,post_title,post_excerpt,post_content_filtered,to_ping,pinged)
				SELECT id,created,created,created,created,'wc-completed','shop_order','',CONCAT('Order ',id),'','','','' FROM crw_e_slice" );
			crw_bulk_query( "INSERT INTO bench_postmeta (post_id,meta_key,meta_value)
				SELECT id,ELT(f.seq, '_billing_email','_billing_first_name','_billing_last_name','_billing_address_1','_billing_city','_billing_postcode',
				'_billing_country','_order_total','_order_currency','_customer_user','_created_via','_order_key','_date_paid','_date_completed'),
				ELT(f.seq,email,'Ewa','Syntetyczna',street,'Radom','26-600','PL','49','PLN','0','admin',CONCAT('wc_order_bulk_',id),UNIX_TIMESTAMP(created),UNIX_TIMESTAMP(created))
				FROM crw_e_slice s CROSS JOIN seq_1_to_14 f ORDER BY id,f.seq" );
			crw_bulk_query( "INSERT INTO bench_woocommerce_order_items (order_item_id,order_item_name,order_item_type,order_id)
				SELECT id,'Produkt syntetyczny','line_item',id FROM crw_e_slice" );
			crw_bulk_query( "INSERT INTO bench_woocommerce_order_itemmeta (order_item_id,meta_key,meta_value)
				SELECT id,ELT(f.seq,'_qty','_product_id','_line_subtotal','_line_total'),ELT(f.seq,'1','0','49','49')
				FROM crw_e_slice s CROSS JOIN seq_1_to_4 f ORDER BY id,f.seq" );
			crw_bulk_query( $wpdb->prepare( "INSERT INTO %i (order_id,revision,phase,generation,created_gmt)
				SELECT id,UNHEX(MD5(CONCAT('synthetic-',id))),0,$generation,created FROM crw_e_slice", $orders_table ) );
			$address = "CONCAT('[\"PL\",\"26600\",\"\",\"radom\",\"bulkowa ',family,'\",\"\"]')";
			$person = "CONCAT('[',JSON_QUOTE('[\"ewa\",\"syntetyczna\"]'),',',JSON_QUOTE($address),']')";
			$value = "CASE k.seq WHEN 2 THEN email WHEN 4 THEN $address ELSE $person END";
			crw_bulk_query( $wpdb->prepare( "INSERT INTO %i (order_id,kind,digest,created_gmt)
				SELECT id,k.seq,UNHEX(SHA2(CONCAT(UNHEX('$outer'),UNHEX(SHA2(CONCAT(UNHEX('$inner'),
					%s,k.seq,':',$value),256))),256)),created
				FROM crw_e_slice s CROSS JOIN seq_2_to_5 k WHERE k.seq<>3 ORDER BY id,k.seq", $tokens_table, $domain ) );
			crw_bulk_query( 'COMMIT' );
		} catch ( Throwable $error ) {
			crw_bulk_query( 'ROLLBACK' );
			throw $error;
		}
		if ( $to === $bulk || 0 === $to % 100000 ) {
			echo "GROW " . ( $to + $fixture['native_count'] ) . " / $quantity\n";
		}
	}
	$fixture['count'] = $quantity;
	update_option( 'crw_e_benchmark_fixture', $fixture, false );
	echo wp_json_encode( array( 'orders' => $quantity, 'new_bulk_orders' => $bulk - $done, 'generation_seconds' => round( microtime( true ) - $started, 3 ) ) ) . "\n";
	return;
}

crw_assert( in_array( $action, array( 'hpos', 'cpt' ), true ), 'benchmark mode' );
$fixture = get_option( 'crw_e_benchmark_fixture' );
crw_same( $quantity, $fixture['count'], 'generated count' );
update_option( 'woocommerce_custom_orders_table_enabled', 'hpos' === $action ? 'yes' : 'no' );
update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
crw_storage( $action );
crw_same( $quantity, (int) wc_get_orders( array( 'type' => 'shop_order', 'limit' => 1, 'paginate' => true, 'return' => 'ids' ) )->total, 'exact order count, excluding refund objects, confirmed by WooCommerce API' );

$last = $quantity - $fixture['native_count'];
for ( $i = 1; $i <= 12; ++$i ) {
	$id = CRW_BULK_START + $i * intdiv( $last, 12 );
	$order = wc_get_order( $id );
	crw_assert( OrderSource::eligible( $order ) && 'completed' === $order->get_status(), 'native type/status' );
	crw_same( 'bulk-' . intdiv( $id - CRW_BULK_START, 3 ) . '@example.invalid', $order->get_billing_email(), 'native billing data' );
	crw_same( 'PLN', $order->get_currency(), 'native currency' );
	crw_same( 49.0, (float) $order->get_total(), 'native total' );
	crw_same( 'Produkt syntetyczny', array_values( $order->get_items() )[0]->get_name(), 'native line item' );
	$expected = array();
	foreach ( Normalizer::tokens( Normalizer::profile( $order ), Worker::key() ) as $kind => $tokens ) {
		$expected[] = $kind . ':' . $tokens[0];
	}
	$actual = $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT(kind,':',LOWER(HEX(digest))) FROM %i WHERE order_id=%d ORDER BY kind", $tokens_table, $id ) );
	crw_same( $expected, $actual, 'identical tokens from WooCommerce CRUD' );
}

$state = get_option( Resources::STATE );
$state['signature'] = OrderSource::signature( Settings::get()['retention_months'], Worker::key() );
$state['cursor'] = CRW_BULK_START + $last - min( $last, 600 );
$state['high_water'] = CRW_BULK_START + $last;
$state['finished'] = 0;
$state['checked'] = $state['cursor'] - CRW_BULK_START + $fixture['native_count'];
update_option( Resources::STATE, $state, false );
$started = microtime( true );
$passes = 0;
do {
	wp_cache_flush_runtime();
	Worker::tick();
	++$passes;
	crw_assert( $passes < 20, 'real worker completed sampled tail' );
} while ( ! Worker::status()['complete'] );
$elapsed = microtime( true ) - $started;
crw_same( $last + CRW_BULK_START, (int) get_option( Resources::STATE )['cursor'], 'worker traversed tail via WooCommerce' );
$summary = History::summaries( array( wc_get_order( $fixture['standard']['current'] ) ), null );
crw_assert( $summary[ $fixture['standard']['current'] ]['has_strong_with_event'], 'off-page historical event in this datastore' );
echo wp_json_encode( array(
	'orders' => $quantity, 'mode' => $action, 'worker_rows' => min( 600, $last ), 'worker_batches' => $passes,
	'worker_seconds' => round( $elapsed, 3 ), 'rows_per_second' => round( min( 600, $last ) / $elapsed ),
	'tables' => $wpdb->get_results( $wpdb->prepare( "SELECT TABLE_NAME,DATA_LENGTH,INDEX_LENGTH FROM information_schema.TABLES
		WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('bench_posts','bench_postmeta','bench_wc_orders','bench_wc_order_addresses',
		'bench_wc_order_operational_data',%s,%s,%s,'bench_woocommerce_order_items','bench_woocommerce_order_itemmeta')", $orders_table, $tokens_table, $wpdb->prefix . Resources::RECORDS ), ARRAY_A ),
) ) . "\n";
