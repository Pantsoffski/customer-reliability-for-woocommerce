<?php
/**
 * Synthetic HPOS and CPT integration suite.
 */

use CustomerReliabilityForWooCommerce\Database;
use CustomerReliabilityForWooCommerce\History;
use CustomerReliabilityForWooCommerce\Identity\Matcher;
use CustomerReliabilityForWooCommerce\Identity\Normalizer;
use CustomerReliabilityForWooCommerce\Index;
use CustomerReliabilityForWooCommerce\OrderSource;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;
use CustomerReliabilityForWooCommerce\Settings;
use CustomerReliabilityForWooCommerce\Worker;

require __DIR__ . '/bootstrap.php';

$mode = $args[0] ?? 'hpos';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'choose hpos or cpt' );
crw_storage( $mode );
crw_assert( ! is_wp_error( Settings::update( Settings::DEFAULTS ) ), 'reset history windows on the test database' );

$key = bin2hex( random_bytes( 4 ) );
$primary = "$key@example.invalid";
$changed = "new-$key@example.invalid";
$now = time() - HOUR_IN_SECONDS;
$phone = '512' . sprintf( '%06d', random_int( 0, 999999 ) );
$contact = array(
	'first_name' => 'Żaneta',
	'last_name'  => 'Łącka',
	'address_1'  => 'ul. Kwiatowa 19 / 4',
	'city'       => "Warszawa $key",
	'country'    => 'PL',
	'postcode'   => '01-234',
	'email'      => $primary,
	'phone'      => $phone,
);
$earlier = crw_order( array( 'date' => $now - 100, 'status' => 'completed', 'billing' => $contact ) );
$place = crw_order( array( 'date' => $now - 70, 'billing' => array_replace( $contact, array( 'email' => '', 'phone' => '', 'first_name' => 'Maja' ) ) ) );
$names = crw_order( array( 'date' => $now - 60, 'billing' => array_replace( $contact, array( 'email' => '', 'phone' => '' ) ) ) );
$different = crw_order( array( 'date' => $now - 50, 'billing' => array_replace( $contact, array( 'email' => '', 'phone' => '', 'address_1' => 'ul. Kwiatowa 19/7' ) ) ) );
$shipping = crw_order( array( 'date' => $now - 30, 'shipping' => array( 'country' => 'PL', 'phone' => '+48' . $phone ) ) );
$shared = crw_order( array( 'date' => $now - 20, 'billing' => array( 'country' => 'PL', 'phone' => '+48' . $phone, 'email' => "family-$key@example.invalid" ) ) );
$older = crw_order( array( 'date' => strtotime( '-30 months', $now ), 'billing' => $contact ) );
$anchor = crw_order( array( 'date' => $now, 'billing' => array_replace( $contact, array( 'phone' => '0048 ' . $phone ) ) ) );

function crw_matches( WC_Order $order, int $limit = 20, ?array $before = null ): array {
	$result = History::page( $order->get_id(), $limit, $before );
	crw_assert( ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_code() : 'history result' );
	return $result;
}

function crw_match_map( array $result ): array {
	return array_column( array_merge( $result['strong'], $result['possible'] ), null, 'id' );
}

crw_case( 'dependencies, HPOS declaration, schema and WP-Cron', function (): void {
	crw_same( Schema::VERSION, (int) get_option( Resources::SCHEMA ), 'schema installed' );
	crw_assert( wp_next_scheduled( Resources::TICK ), 'scheduled worker' );
	crw_assert( preg_match( '/^[a-f0-9]{64}$/D', Worker::key() ), 'separate HMAC key' );
} );

crw_case( 'normalization of international phones, Unicode, e-mail and addresses', function () use ( $contact ): void {
	crw_same( '+48512345678', Normalizer::phone( '0048 (512) 345-678', 'DE' ), 'international prefix beats locale' );
	crw_same( '+442079460958', Normalizer::phone( '020 7946 0958', 'GB' ), 'UK national phone' );
	crw_same( '+12025550123', Normalizer::phone( '(202) 555-0123', 'US' ), 'US national phone' );
	crw_same( '', Normalizer::phone( '512-345-678', '' ), 'no country guess' );
	crw_same( '', Normalizer::phone( '+48512345678 ext. 1', 'PL' ), 'office extension is not a shared identity signal' );
	crw_same( '', Normalizer::email( 'x@' ), 'invalid domain safely skipped' );
	crw_same( 'test+alias@xn--bcher-kva.example', Normalizer::email( "\u{00a0}TEST+Alias@BÜCHER.example " ), 'email with IDNA and no alias removal' );
	$other = array_replace( $contact, array( 'first_name' => "Z\u{0307}ANETA", 'address_1' => 'KWIATOWA 19/4', 'postcode' => '01234' ) );
	crw_same( Normalizer::address_side( $contact )['person_address'], Normalizer::address_side( $other )['person_address'], 'Unicode NFC and local address format' );
	$split = array_replace( $contact, array( 'address_1' => 'ulica Kwiatowa 19', 'address_2' => 'm. 4' ) );
	crw_same( Normalizer::address_side( $contact )['address'], Normalizer::address_side( $split )['address'], 'flat number in either address field' );
	crw_same( '', Normalizer::address_side( array_replace( $contact, array( 'postcode' => 'invalid' ) ) )['address'], 'invalid postal code not indexed' );
	$stored = new WC_Order();
	$stored->set_address( $contact, 'billing' );
	add_filter( 'woocommerce_get_order_address', '__return_empty_array' );
	try {
		crw_same( Normalizer::address_side( $contact ), Normalizer::profile( $stored )['billing'], 'display filter does not affect canonical identity' );
	} finally {
		remove_filter( 'woocommerce_get_order_address', '__return_empty_array' );
	}
	crw_same( '2023-02-28 12:00:00', Settings::cutoff( 12, strtotime( '2024-02-29 12:00:00 UTC' ) ), 'month cutoff clamps an unavailable day' );
} );

crw_case( 'bounded backfill, interruption, resume and creation after high-water mark', function () use ( $now, $contact ): void {
	Worker::rebuild();
	crw_assert( Worker::tick( 2 ), 'worker acquired the lock' );
	$state = Worker::status();
	crw_assert( ! $state['complete'] && $state['cursor'] > 0 && $state['cursor'] < $state['high_water'], 'partial progress persisted' );
	$new = crw_order( array( 'date' => $now + 10, 'billing' => $contact ) );
	crw_assert( $new->get_id() > $state['high_water'], 'created after the historical range was captured' );
	crw_drain( 7, 400 );
	crw_same( Index::READY, (int) Index::projection( $new->get_id() )['phase'], 'new order indexed through dirty queue' );
	crw_same( $state['generation'], Worker::status()['generation'], 'same generation resumed' );
} );

crw_case( 'guest history, status summary, address-only, shipping and conflicts', function () use ( $anchor, $earlier, $place, $names, $different, $shipping, $shared, $older ): void {
	$page = crw_matches( $anchor );
	$matches = crw_match_map( $page );
	crw_same( 'strong', $matches[ $earlier->get_id() ]['confidence'] ?? '', 'combined billing e-mail/phone' );
	crw_same( 'possible', $matches[ $place->get_id() ]['confidence'] ?? '', 'address alone is possible' );
	crw_same( 'probable', $matches[ $names->get_id() ]['confidence'] ?? '', 'name and complete address' );
	crw_assert( ! isset( $matches[ $anchor->get_id() ] ) && ! isset( $matches[ $different->get_id() ] ) && ! isset( $matches[ $older->get_id() ] ), 'different address and old records excluded' );
	crw_assert( in_array( 'shipping_phone', $matches[ $shipping->get_id() ]['basis'] ?? array(), true ), 'shipping phone is supported' );
	crw_assert( in_array( 'different_billing_email', $matches[ $shared->get_id() ]['conflicts'] ?? array(), true ), 'shared phone does not establish identity' );
	crw_same( array( 'completed' => 1 ), $page['statuses'], 'only strong statuses in this page summary' );
} );

crw_case( 'registration ID, conflicting accounts and no transitive joins', function () use ( $key, $now ): void {
	$user = wp_create_user( "fixture-$key", wp_generate_password(), "user-$key@example.invalid" );
	$other = wp_create_user( "other-$key", wp_generate_password(), "other-$key@example.invalid" );
	$contact = array( 'email' => "accounts-$key@example.invalid", 'phone' => '+44207946' . sprintf( '%04d', random_int( 0, 9999 ) ), 'country' => 'GB' );
	$a = crw_order( array( 'date' => $now - 100, 'user' => $user ) );
	$a2 = crw_order( array( 'date' => $now - 95, 'user' => $user ) );
	$b = crw_order( array( 'date' => $now - 90, 'user' => $user, 'billing' => $contact ) );
	$c = crw_order( array( 'date' => $now - 80, 'user' => $other, 'billing' => $contact ) );
	crw_drain();
	$links = crw_match_map( crw_matches( $c ) );
	crw_same( 'possible', $links[ $b->get_id() ]['confidence'] ?? '', 'conflicting registered IDs, earlier order ' . $b->get_id() . ', returned ' . wp_json_encode( array_keys( $links ) ) );
	crw_assert( ! isset( $links[ $a->get_id() ] ), 'A-B-C relationships are never chained' );
	crw_same( 'strong', crw_match_map( crw_matches( $a2 ) )[ $a->get_id() ]['confidence'] ?? '', 'equal registered ID without conflicting e-mails' );
	crw_same( 'probable', crw_match_map( crw_matches( $b ) )[ $a->get_id() ]['confidence'] ?? '', 'changed e-mail lowers confidence on the same account' );
} );

crw_case( 'strict pagination, chronology tie and weak vs strong separation', function () use ( $anchor, $contact, $now ): void {
	$later_same_second = crw_order( array( 'date' => $now, 'billing' => $contact ) );
	crw_drain();
	$page = crw_matches( $anchor, 2 );
	$seen = array();
	for ( $i = 0; $i < 20; ++$i ) {
		$ids = array_keys( crw_match_map( $page ) );
		crw_assert( ! array_intersect( $ids, $seen ), 'cursor yielded no duplicates' );
		$seen = array_merge( $seen, $ids );
		if ( ! $page['more'] ) {
			break;
		}
		$page = crw_matches( $anchor, 2, $page['next'] );
	}
	crw_assert( count( $seen ) >= 5 && ! in_array( $later_same_second->get_id(), $seen, true ), 'strict earlier order tie by ID, seen ' . wp_json_encode( $seen ) );
} );

crw_case( 'revision fencing, e-mail and phone updates', function () use ( $earlier, $anchor, $changed ): void {
	$id = $earlier->get_id();
	$claimed = Index::claim( $id );
	$earlier->set_billing_email( $changed );
	$earlier->set_billing_phone( '+442079460958' );
	$earlier->set_billing_country( 'GB' );
	$earlier->save();
	crw_assert( ! Index::publish( $id, $claimed['revision'], Worker::status()['generation'], OrderSource::created( $earlier ), array() ), 'late publication rejected' );
	crw_assert( ! Worker::status()['complete'], 'dirty order means history is partial' );
	crw_drain();
	crw_assert( ! isset( crw_match_map( crw_matches( $anchor ) )[ $id ] ), 'old contact/address tokens no longer link' );
} );

crw_case( 'worker lock across independent database connections', function (): void {
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$lock = Resources::lock_name();
	crw_same( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ), 'second connection owns lock' );
	try {
		crw_same( false, Worker::tick(), 'parallel tick skips' );
	} finally {
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
	crw_assert( Worker::tick(), 'work can resume after release' );
} );

crw_case( 'restore, permanent delete and native WooCommerce privacy eraser', function () use ( $mode, $anchor, $now, $contact ): void {
	$order = crw_order( array( 'date' => $now - 3, 'billing' => $contact ) );
	$id = $order->get_id();
	crw_drain();
	$order->delete( false );
	crw_drain();
	crw_assert( ! isset( crw_match_map( crw_matches( $anchor ) )[ $id ] ), 'trash hidden and projection removed' );
	if ( 'hpos' === $mode ) {
		$store = wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class );
		crw_assert( $store->untrash_order( wc_get_order( $id ) ), 'native HPOS restore' );
	} else {
		crw_assert( wp_untrash_post( $id ), 'native CPT restore' );
	}
	crw_drain();
	crw_assert( isset( crw_match_map( crw_matches( $anchor ) )[ $id ] ), 'restored order reappears' );
	WC_Privacy_Erasers::remove_order_personal_data( wc_get_order( $id ) );
	crw_same( Index::EXCLUDED, (int) Index::projection( $id )['phase'], 'native erasure suppresses projection' );
	Worker::rebuild();
	crw_drain();
	crw_assert( ! isset( crw_match_map( crw_matches( $anchor ) )[ $id ] ), 'full rebuild does not restore an erased subject' );
	wc_get_order( $id )->delete( true );
	crw_drain();
	crw_same( array(), Index::projection( $id ), 'permanent delete clears suppression marker' );
} );

crw_case( 'independent history and retention, widening and physical purge', function () use ( $older, $anchor ): void {
	crw_assert( ! is_wp_error( Settings::update( array( 'history_months' => 36 ) ) ), 'increase accepted' );
	crw_same( 36, Settings::get()['retention_months'], 'expanded history requests coverage unless retention independently supplied' );
	crw_drain();
	crw_assert( isset( crw_match_map( crw_matches( $anchor ) )[ $older->get_id() ] ), 'expanded history backfilled, projection ' . wp_json_encode( Index::projection( $older->get_id() ) ) );
	Settings::update( array( 'history_months' => 12 ) );
	crw_same( 36, Settings::get()['retention_months'], 'narrowing presentation preserves data until explicit retention change' );
	crw_assert( ! isset( crw_match_map( crw_matches( $anchor ) )[ $older->get_id() ] ), 'display cutoff applied' );
	Settings::update( array( 'retention_months' => 12 ) );
	crw_drain();
	for ( $i = 0; $i < 10 && Index::projection( $older->get_id() ); ++$i ) {
		Worker::tick();
	}
	crw_same( array(), Index::projection( $older->get_id() ), 'expired projection physically removed' );
	crw_assert( wc_get_order( $older->get_id() ), 'native order present' );
	Settings::update( array( 'history_months' => 60, 'retention_months' => 0 ) );
	crw_drain();
	crw_same( array( 'history_months' => 60, 'retention_months' => 0 ), array_intersect_key( Settings::get(), array_flip( array( 'history_months', 'retention_months' ) ) ), '60 months and unbounded retention are independent' );
	crw_assert( isset( crw_match_map( crw_matches( $anchor ) )[ $older->get_id() ] ), 'optional full retention backfills native data' );
	Settings::update( Settings::DEFAULTS );
	crw_drain();
} );

crw_case( 'authorization, SQL input validation and no public REST endpoint', function () use ( $anchor, $place, $crw_operator ): void {
	wp_set_current_user( 0 );
	crw_assert( is_wp_error( History::page( $anchor->get_id() ) ), 'anonymous denied' );
	crw_assert( is_wp_error( Settings::update( array( 'history_months' => 12 ) ) ), 'anonymous settings denied' );
	wp_set_current_user( $crw_operator->ID );
	$manager_id = wp_create_user( 'manager_' . wp_generate_password( 12, false ), wp_generate_password() );
	crw_assert( is_int( $manager_id ), 'role fixture created' );
	$manager = new WP_User( $manager_id );
	$manager->set_role( 'shop_manager' );
	wp_set_current_user( $manager_id );
	try {
		crw_assert( ! is_wp_error( History::page( $anchor->get_id() ) ), 'native shop manager can use the authorized order API' );
		$scope = History::summaries( array( $anchor ) );
		crw_assert( ! is_wp_error( $scope ) && ! $scope[ $anchor->get_id() ]['has_strong'], 'no badge without a preauthorized candidate scope' );
	} finally {
		wp_set_current_user( $crw_operator->ID );
	}
	$deny = static function ( array $caps, string $cap, int $user, array $args ) use ( $place ): array {
		return (int) ( $args[0] ?? 0 ) === $place->get_id() && in_array( $cap, array( 'edit_post', 'edit_shop_order' ), true ) ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny, 30, 4 );
	try {
		crw_assert( ! isset( crw_match_map( crw_matches( $anchor ) )[ $place->get_id() ] ), 'unauthorized candidate removed' );
		crw_assert( is_wp_error( History::page( $place->get_id() ) ), 'unauthorized anchor denied' );
	} finally {
		remove_filter( 'map_meta_cap', $deny, 30 );
	}
	crw_assert( is_wp_error( Settings::update( array( 'history_months' => '12 OR 1=1' ) ) ), 'invalid setting rejected' );
	crw_assert( is_wp_error( History::page( $anchor->get_id(), 20, array( 'date' => "2026-01-01' OR '1'='1", 'id' => 1, 'generation' => Worker::status()['generation'] ) ) ), 'malformed cursor rejected' );
	foreach ( array_keys( rest_get_server()->get_routes() ) as $route ) {
		crw_assert( ! str_contains( $route, 'customer-reliability' ), 'no exposed route' );
	}
} );

crw_case( 'manual rebuild, custom statuses, deduplication and data minimization', function () use ( $anchor, $contact, $now ): void {
	global $wpdb;
	$before = Worker::status()['generation'];
	Worker::rebuild();
	crw_same( false, Worker::status()['complete'], 'incomplete before rebuild' );
	crw_drain();
	crw_assert( Worker::status()['generation'] > $before, 'generation advanced' );
	$columns = Database::rows( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . Resources::TOKENS ) );
	crw_same( array( 'order_id', 'kind', 'digest', 'created_gmt' ), array_column( $columns, 'Field' ), 'only keyed tokens and order coordinates are stored' );
	$dupes = Database::rows( $wpdb->prepare( 'SELECT order_id FROM %i GROUP BY order_id,kind,digest HAVING COUNT(*) > 1 LIMIT 1', $wpdb->prefix . Resources::TOKENS ) );
	crw_same( array(), $dupes, 'unique exact tokens per order' );
	crw_assert( crw_matches( $anchor )['index']['complete'], 'history marks a finished rebuild' );
	register_post_status( 'wc-crw-review', array( 'label' => 'Synthetic review status', 'public' => true ) );
	$custom = static fn( array $statuses ): array => $statuses + array( 'wc-crw-review' => 'Synthetic review status' );
	add_filter( 'wc_order_statuses', $custom );
	try {
		$order = crw_order( array( 'date' => $now - 2, 'status' => 'crw-review', 'billing' => $contact ) );
		crw_drain();
		$matches = crw_match_map( crw_matches( $anchor ) );
		crw_same( 'crw-review', $matches[ $order->get_id() ]['status'] ?? '', 'registered custom status preserved' );
	} finally {
		remove_filter( 'wc_order_statuses', $custom );
	}
} );

crw_case( 'the initial schema can replay after table creation but before the version checkpoint', function (): void {
	global $wpdb;
	$orders = $wpdb->prefix . Resources::ORDERS;
	$sql = $wpdb->prepare( 'SELECT order_id,HEX(revision) AS revision,generation,phase,created_gmt FROM %i ORDER BY order_id', $orders );
	$before = Database::rows( $sql );
	crw_assert( $before, 'existing projections' );
	delete_option( Resources::SCHEMA );
	crw_assert( Schema::ensure(), 'interrupted install checkpoint can be retried' );
	crw_same( Schema::VERSION, (int) get_option( Resources::SCHEMA ), 'version published' );
	crw_same( hash( 'sha256', serialize( $before ) ), hash( 'sha256', serialize( Database::rows( $sql ) ) ), 'existing projections untouched by the retry' );
	crw_drain();
} );

crw_done();
