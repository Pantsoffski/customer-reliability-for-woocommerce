<?php
/**
 * Provenance of manually submitted WooCommerce order notes.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Marks private notes when their native creation path establishes their provenance. */
final class NoteOrigin {

	public const NATIVE = 'native_manual_private_v1';
	public const STOCK  = 'native_stock_success_v1';

	/**
	 * Add metadata before WordPress inserts the comment. The original write remains native.
	 *
	 * @param array $data WordPress comment data.
	 * @param array $context WooCommerce order note context.
	 * @return array
	 */
	public static function mark( array $data, array $context ): array {
		$id = $context['order_id'] ?? 0;
		// WooCommerce has already checked the same nonce in this native handler.
		if ( ! wp_doing_ajax() || ! doing_action( 'wp_ajax_woocommerce_add_order_note' )
			|| 'order_note' !== ( $data['comment_type'] ?? null ) || ! is_int( $id ) || $id < 1
			|| ( $data['comment_post_ID'] ?? null ) !== $id || ! in_array( $context['is_customer_note'] ?? null, array( 0, false ), true )
			|| ! self::native_caller() ) {
			return $data;
		}

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- Strict literal checks for action, note type and canonical positive ID.
		$nonce = $_POST['security'] ?? '';
		if ( ! is_string( $nonce ) || ! preg_match( '/\A[a-zA-Z0-9]{10}\z/D', $nonce )
			|| ! wp_verify_nonce( $nonce, 'add-order-note' ) || 'woocommerce_add_order_note' !== ( $_POST['action'] ?? null )
			|| '' !== ( $_POST['note_type'] ?? null ) || ( $_POST['post_id'] ?? null ) !== (string) $id
			|| ! current_user_can( 'edit_shop_orders' ) || ! current_user_can( 'edit_shop_order', $id ) ) {
			return $data;
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput

		try {
			if ( (int) get_option( Resources::SCHEMA ) === Schema::VERSION && self::source_allows_marker( $id ) && is_array( $data['comment_meta'] ?? array() ) ) {
				$data['comment_meta'][ Resources::NOTE_ORIGIN ] = self::NATIVE;
			}
		} catch ( \Throwable $exception ) {
			// A provenance error must never stop WooCommerce from creating the note.
			return $data;
		}
		return $data;
	}

	/**
	 * Look for the nearest add_order_note frame, with its immediate native caller.
	 *
	 * @return bool
	 */
	private static function native_caller(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Check a bounded call chain without arguments or logging.
		$stack = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 );
		foreach ( $stack as $index => $frame ) {
			if ( 'add_order_note' !== ( $frame['function'] ?? null ) || ! is_a( $frame['class'] ?? '', \WC_Order::class, true ) ) {
				continue;
			}
			$caller = $stack[ $index + 1 ] ?? array();
			return \WC_Order::class === $frame['class'] && \WC_AJAX::class === ( $caller['class'] ?? null )
				&& 'add_order_note' === ( $caller['function'] ?? null );
		}
		return false;
	}

	/**
	 * Recheck an inserted marker against simultaneous privacy erasure.
	 *
	 * @param int       $id Inserted comment ID.
	 * @param \WC_Order $order Parent order.
	 */
	public static function after_insert( int $id, \WC_Order $order ): void {
		if ( ! $id ) {
			return;
		}
		try {
			if ( self::stock_caller() && array( 'product_stock' ) === get_comment_meta( $id, 'note_group', false )
				&& ! get_comment_meta( $id, 'is_customer_note', false )
				&& (int) get_option( Resources::SCHEMA ) === Schema::VERSION && self::source_allows_marker( $order->get_id() ) ) {
				add_comment_meta( $id, Resources::NOTE_ORIGIN, self::STOCK, true );
				if ( ! self::source_allows_marker( $order->get_id() ) ) {
					delete_comment_meta( $id, Resources::NOTE_ORIGIN, self::STOCK );
				}
			} elseif ( doing_action( 'wp_ajax_woocommerce_add_order_note' )
				&& self::NATIVE === get_comment_meta( $id, Resources::NOTE_ORIGIN, true ) && ! self::source_allows_marker( $order->get_id() ) ) {
				delete_comment_meta( $id, Resources::NOTE_ORIGIN, self::NATIVE );
			}
		} catch ( \Throwable $exception ) {
			// The maintenance pass retries stale markers if this request could not verify them.
			return;
		}
	}

	/** Verify the direct WooCommerce stock success call site without inspecting the note text. */
	private static function stock_caller(): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Bounded provenance check without capturing arguments or writing logs.
		$stack = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 );
		foreach ( $stack as $index => $frame ) {
			if ( 'add_order_note' !== ( $frame['function'] ?? null ) || ! is_a( $frame['class'] ?? '', \WC_Order::class, true ) ) {
				continue;
			}
			$caller = $stack[ $index + 1 ] ?? array();
			return \WC_Order::class === $frame['class'] && defined( 'WC_ABSPATH' )
				&& ( $frame['file'] ?? '' ) === WC_ABSPATH . 'includes/wc-stock-functions.php'
				&& ! isset( $caller['class'] )
				&& in_array( $caller['function'] ?? '', array( 'wc_trigger_stock_change_notifications', 'wc_increase_stock_levels' ), true );
		}
		return false;
	}

	/**
	 * Use WooCommerce and the erasure fence to determine if provenance is permitted.
	 *
	 * @param int $id Order ID.
	 * @return bool
	 */
	private static function source_allows_marker( int $id ): bool {
		$order = wc_get_order( $id );
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type()
			&& 'yes' !== $order->get_meta( '_anonymized', true, 'edit' ) && ! Index::excluded( array( $id ) );
	}
}
