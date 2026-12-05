<?php
/** Generate native WooCommerce stock and status notes using seven installed locales. */

use CustomerReliabilityForWooCommerce\NoteClassifier;
use CustomerReliabilityForWooCommerce\NoteOrigin;
use CustomerReliabilityForWooCommerce\Resources;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/http-c.php';

$mode = $args[0] ?? '';
crw_assert( in_array( $mode, array( 'hpos', 'cpt' ), true ), 'known synthetic store mode' );
crw_storage( $mode );
update_option( 'woocommerce_manage_stock', 'yes' );

function crw_f3_native_stock(): array {
	$product = new WC_Product_Simple();
	$product->set_name( 'Produkt (rodzaj) — Wariant (SKU_TEST)' );
	$product->set_regular_price( '10' );
	$product->set_manage_stock( true );
	$product->set_stock_quantity( -6 );
	$product->set_backorders( 'yes' );
	$product->save();
	$order = crw_order( array( 'status' => 'pending' ) );
	$order->add_product( $product, 20 );
	$order->save();
	wc_reduce_stock_levels( $order );
	wc_increase_stock_levels( $order );
	$stock = array_values(
		array_filter(
			wc_get_order_notes( array( 'order_id' => $order->get_id(), 'orderby' => 'id', 'order' => 'ASC' ) ),
			static fn( object $note ): bool => 'product_stock' === get_comment_meta( $note->id, 'note_group', true )
		)
	);
	crw_same( 2, count( $stock ), 'native successful decrease and restore' );
	return array( $order, $stock );
}

function crw_f3_note_class( array $meta, string $text ): string {
	return NoteClassifier::classify( $meta, $text, gmdate( 'Y-m-d H:i:s' ), '2000-01-01 00:00:00' );
}

echo wp_json_encode( array( 'wordpress' => get_bloginfo( 'version' ), 'woo' => WC_VERSION, 'mode' => $mode ) ) . "\n";
foreach ( array( 'en_US', 'pl_PL', 'de_DE', 'fr_FR', 'es_ES', 'ar', 'ja' ) as $locale ) {
	crw_case( "$locale WooCommerce generates localized stock notes with native metadata and CRW provenance", static function () use ( $locale ): void {
		$before = get_option( 'WPLANG' );
		update_option( 'WPLANG', $locale );
		$switched = switch_to_locale( $locale );
		try {
			$prefix = __( 'Stock levels reduced:', 'woocommerce' );
			if ( 'en_US' !== $locale ) {
				crw_assert( 'Stock levels reduced:' !== $prefix, 'real local WooCommerce catalog loaded' );
			}
			list( $order, $stock ) = crw_f3_native_stock();
			crw_assert( str_starts_with( $stock[0]->content, $prefix ), 'native decrease uses the locale catalog' );
			foreach ( $stock as $note ) {
				crw_same( array( NoteOrigin::STOCK ), get_comment_meta( $note->id, Resources::NOTE_ORIGIN, false ), 'real provenance marker' );
			}
			crw_assert( str_contains( html_entity_decode( $stock[0]->content, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), '-6→-26' ), 'real negative stock transition' );
			$manual_id = crw_native_ajax( $order->get_id(), $stock[0]->content );
			crw_same( array( NoteOrigin::NATIVE ), get_comment_meta( $manual_id, Resources::NOTE_ORIGIN, false ), 'identical content came from a private administrator action' );
		} finally {
			update_option( 'WPLANG', $before );
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		$admin_id = get_current_user_id();
		$original = get_user_meta( $admin_id, 'locale', true );
		update_user_meta( $admin_id, 'locale', 'ja' === $locale ? 'pl_PL' : 'ja' );
		try {
			foreach ( $stock as $note ) {
				$meta = array( 'note_group' => array( 'product_stock' ), Resources::NOTE_ORIGIN => get_comment_meta( $note->id, Resources::NOTE_ORIGIN, false ) );
				crw_same( NoteClassifier::ROUTINE, crw_f3_note_class( $meta, 'Unknown content with no matching translation.' ), 'metadata-only classification survives catalog and admin locale changes' );
				crw_same( NoteClassifier::POSSIBLE, crw_f3_note_class( array(), $note->content ), 'text-only historical match stays visible' );
			}
			crw_same( NoteClassifier::MANUAL, crw_f3_note_class( array( Resources::NOTE_ORIGIN => array( NoteOrigin::NATIVE ) ), $stock[0]->content ), 'administrator provenance overrides stock text' );
		} finally {
			update_user_meta( $admin_id, 'locale', $original );
		}
	} );
}

crw_case( 'A former custom stock translation disappears without hiding a historical note', static function (): void {
	$custom = static fn( string $translated, string $original ): string => 'Stock levels reduced:' === $original ? 'Synthetic catalog adjustment:' : $translated;
	add_filter( 'gettext_woocommerce', $custom, 10, 2 );
	try {
		list( $unused, $stock ) = crw_f3_native_stock();
		$text = $stock[0]->content;
		crw_assert( str_starts_with( $text, 'Synthetic catalog adjustment:' ), 'custom renderer exercised' );
		crw_same( NoteClassifier::POSSIBLE, crw_f3_note_class( array(), $text ), 'loaded custom template is searchable' );
	} finally {
		remove_filter( 'gettext_woocommerce', $custom, 10 );
	}
	crw_same( NoteClassifier::UNKNOWN, crw_f3_note_class( array(), $text ), 'unavailable translation leaves history visible' );
	crw_same( NoteClassifier::ROUTINE, crw_f3_note_class( array( 'note_group' => array( 'product_stock' ), Resources::NOTE_ORIGIN => get_comment_meta( $stock[0]->id, Resources::NOTE_ORIGIN, false ) ), $text ), 'confirmed new note is independent of the old text' );
} );

crw_case( 'Genuine error notes and ambiguous group-only notes remain visible', static function (): void {
	$order = crw_order( array( 'status' => 'pending' ) );
	$failure = static function (): void {
		throw new RuntimeException( 'Synthetic WooCommerce transition error.' );
	};
	add_action( 'woocommerce_order_status_completed', $failure, PHP_INT_MAX );
	try {
		$order->update_status( 'completed' );
	} finally {
		remove_action( 'woocommerce_order_status_completed', $failure, PHP_INT_MAX );
	}
	$errors = array_filter( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), static fn( object $note ): bool => 'error' === get_comment_meta( $note->id, 'note_group', true ) );
	crw_assert( $errors, 'real native error metadata' );
	foreach ( $errors as $note ) {
		crw_same( array(), get_comment_meta( $note->id, Resources::NOTE_ORIGIN, false ), 'error has no success marker' );
		crw_same( NoteClassifier::UNKNOWN, crw_f3_note_class( array( 'note_group' => array( 'error' ) ), $note->content ), 'native error stays visible' );
	}
	crw_same( NoteClassifier::UNKNOWN, crw_f3_note_class( array( 'note_group' => array( 'product_stock' ) ), 'Synthetic inventory exception with useful context.' ), 'group by itself does not establish a routine entry' );
} );
crw_done();
