<?php
/** Review-specific tests on the isolated WordPress and WooCommerce installations. */

use CustomerReliabilityForWooCommerce\AdminAjax;
use CustomerReliabilityForWooCommerce\Records;
use CustomerReliabilityForWooCommerce\Resources;
use CustomerReliabilityForWooCommerce\Schema;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$phase = $args[0] ?? '';

if ( 'fresh' === $phase ) {
	crw_case( 'Fresh activation uses the site collation and keeps the binary and Unicode column contracts', static function (): void {
		global $wpdb;
		crw_same( Schema::VERSION, (int) get_option( Resources::SCHEMA ), 'schema checkpoint established at activation' );
		crw_assert( (bool) wp_next_scheduled( Resources::TICK ), 'worker scheduled' );
		$collation = $wpdb->get_charset_collate();
		crw_assert( 1 === preg_match( '/\bCOLLATE (\w+)/', $collation, $matches ), 'explicit site collation' );
		foreach ( Resources::TABLES as $suffix ) {
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name=%s', $wpdb->prefix . $suffix ), ARRAY_A );
			crw_same( $matches[1], $status['Collation'] ?? null, 'WordPress default for ' . $suffix );
			crw_same( 'InnoDB', $status['Engine'] ?? null, 'transactional engine' );
		}
		$records = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $wpdb->prefix . Resources::RECORDS ), ARRAY_A );
		$columns = array_column( $records, 'Collation', 'Field' );
		crw_same( 'ascii_bin', $columns['kind'], 'event code comparison stays binary' );
		crw_assert( str_starts_with( $columns['description'], 'utf8mb4_' ), 'description stays UTF-8 with emoji support' );
		$token = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field=%s', $wpdb->prefix . Resources::TOKENS, 'digest' ), ARRAY_A );
		crw_same( 'binary(32)', $token['Type'], 'digest storage unchanged' );
	} );
} elseif ( 'description' === $phase ) {
	crw_case( 'Optional descriptions distinguish missing, empty and invalid types through AJAX and PHP', static function (): void {
		$id = crw_order( array() )->get_id();
		$nonce = AdminAjax::nonce_action( $id, 'event' );
		$add = array( 'action' => AdminAjax::ACTION, 'order' => $id, 'operation' => 'add_event', 'code' => 'other_issue' );
		$edit = array_replace( $add, array( 'operation' => 'change_event', 'replacement' => 'other_issue' ) );
		$description = "<b>Żółć</b> 😀\r\n100% ready %2F [crw_fixture] O'Brien \\ end";
		$expected = "Żółć 😀\n100% ready [crw_fixture] O'Brien \\ end";
		crw_ajax( $add + array( 'description' => $description ), $nonce, 200, 'nonce' );
		$original = Records::events( $id )[0];
		crw_same( $expected, $original['description'], 'markup and encoded octet removed, apostrophe and slash unslashed exactly once' );
		crw_ajax( $edit, $nonce, 200, 'nonce' );
		crw_same( $original, Records::events( $id )[0], 'omitted description preserves the text and date' );
		crw_ajax( $edit + array( 'description' => array( 'bad' => 'nested' ) ), $nonce, 400, 'nonce' );
		crw_ajax( array_replace( $edit, array( 'order' => array( $id ) ) ), $nonce, 403, 'nonce' );
		crw_ajax( array_replace( $edit, array( 'operation' => array( 'change_event' ) ) ), $nonce, 403, 'nonce' );
		foreach ( array( new stdClass(), array( 'bad' ), 123, false ) as $invalid ) {
			$result = Records::change_event( $id, 'other_issue', 'other_issue', $invalid );
			crw_assert( is_wp_error( $result ) && 'custrefo_invalid_record' === $result->get_error_code(), 'PHP writer rejects non-text' );
		}
		crw_same( $original, Records::events( $id )[0], 'malformed writes preserve the event' );
		crw_ajax( $edit + array( 'description' => '' ), $nonce, 200, 'nonce' );
		$cleared = Records::events( $id )[0];
		crw_same( '', $cleared['description'], 'empty description clears only its text' );
		crw_same( $original['registered_gmt'], $cleared['registered_gmt'], 'date retained' );
	} );
} elseif ( in_array( $phase, array( 'restricted', 'missing-lock' ), true ) ) {
	crw_case( 'Activation reports an unavailable database and leaves the plugin inactive', static function () use ( $phase ): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugin = 'customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php';
		$control = $wpdb;
		crw_same( false, is_plugin_active( $plugin ), 'plugin must be installed and inactive' );
		require_once WP_PLUGIN_DIR . '/' . $plugin;
		crw_same( false, get_option( Resources::SCHEMA ), 'clean schema baseline' );
		$user = 'crw_g4a_check_' . strtolower( wp_generate_password( 8, false ) );
		$password = wp_generate_password( 32, true, true );
		$account = $control->prepare( '%s@%s', $user, '127.0.0.1' );
		$fail = static fn() => static function ( $message ): never {
			throw new RuntimeException( wp_strip_all_tags( $message ) );
		};
		$without_lock = static fn( string $query ): string => str_starts_with( $query, 'SELECT GET_LOCK(' ) ? 'SELECT NULL AS acquired' : $query;
		add_filter( 'wp_die_handler', $fail, PHP_INT_MAX );
		try {
			if ( 'restricted' === $phase ) {
				crw_assert( false !== $control->query( $control->prepare( "CREATE USER $account IDENTIFIED BY %s", $password ) ), 'dedicated low-privilege account created' );
				crw_assert( false !== $control->query( $control->prepare( "GRANT SELECT, INSERT, UPDATE, DELETE ON %i.* TO $account", DB_NAME ) ), 'grant ordinary data access only' );
				$wpdb = new wpdb( $user, $password, DB_NAME, DB_HOST );
				$wpdb->set_prefix( $control->prefix );
				crw_same( $user . '@127.0.0.1', $wpdb->get_var( 'SELECT CURRENT_USER()' ), 'activation uses the restricted connection' );
			} else {
				add_filter( 'query', $without_lock );
			}
			try {
				activate_plugin( $plugin );
				throw new RuntimeException( 'Activation unexpectedly completed' );
			} catch ( RuntimeException $error ) {
				crw_assert( str_contains( $error->getMessage(), 'GET_LOCK' ), 'operator gets the database requirements message' );
			}
			crw_same( false, is_plugin_active( $plugin ), 'activation refused without a fatal' );
			crw_same( false, get_option( Resources::SCHEMA ), 'failed setup does not advance schema' );
		} finally {
			$wpdb = $control;
			remove_filter( 'wp_die_handler', $fail, PHP_INT_MAX );
			remove_filter( 'query', $without_lock );
			if ( 'restricted' === $phase ) {
				$control->query( "DROP USER IF EXISTS $account" );
			}
		}
	} );
} else {
	throw new RuntimeException( 'Unknown review test phase.' );
}
crw_done();
