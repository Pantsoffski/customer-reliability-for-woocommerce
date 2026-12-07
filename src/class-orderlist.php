<?php
/**
 * Compact summaries for orders already present in native list table rows.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Captures the native rows and renders a bounded, authorized summary in the footer. */
final class OrderList {

	/**
	 * Orders supplied by WooCommerce in this request.
	 *
	 * @var array<int,\WC_Order|null>
	 */
	private static array $rows = array();

	/**
	 * Edit decisions already made by native HPOS row rendering.
	 *
	 * @var array<int,bool>
	 */
	private static array $native_access = array();

	/**
	 * Whether this request has attached the native HPOS observer.
	 *
	 * @var bool
	 */
	private static bool $hpos = false;

	/** Observe WooCommerce's native per-row checkbox capability checks. */
	public static function observe_native_access(): void {
		self::$hpos = true;
		if ( is_multisite() && is_super_admin() ) {
			add_filter( 'map_meta_cap', array( self::class, 'observe_super_admin' ), PHP_INT_MAX, 4 );
		} else {
			add_filter( 'user_has_cap', array( self::class, 'observe_operator' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Record the same decision WordPress makes after its final capability filter.
	 *
	 * @param array $available Final primitive capability map.
	 * @param array $required Mapped primitive capabilities.
	 * @param array $arguments Original meta capability, user and order ID.
	 * @return array Unchanged options.
	 */
	public static function observe_operator( array $available, array $required, array $arguments ): array {
		if ( 'edit_shop_order' === ( $arguments[0] ?? null ) && get_current_user_id() === (int) ( $arguments[1] ?? 0 )
			&& self::last_filter( 'user_has_cap', 'observe_operator' ) ) {
			$id = (int) ( $arguments[2] ?? 0 );
			if ( $id > 0 ) {
				$present = array_filter( $available );
				unset( $present['do_not_allow'] );
				$present['exist']           = true;
				self::$native_access[ $id ] = ( self::$native_access[ $id ] ?? true ) && ! array_diff_key( array_fill_keys( $required, true ), $present );
			}
		}
		return $available;
	}

	/**
	 * Observe super admin decisions, which WordPress makes before user_has_cap.
	 *
	 * @param array  $required Mapped capabilities.
	 * @param string $capability Capability passed through WordPress' order mapping.
	 * @param int    $user User ID.
	 * @param array  $arguments Object arguments.
	 * @return array Unchanged requirements.
	 */
	public static function observe_super_admin( array $required, string $capability, int $user, array $arguments ): array {
		if ( in_array( $capability, array( 'edit_post', 'edit_shop_order' ), true ) && get_current_user_id() === $user
			&& self::last_filter( 'map_meta_cap', 'observe_super_admin' ) ) {
			$id = (int) ( $arguments[0] ?? 0 );
			if ( $id > 0 ) {
				self::$native_access[ $id ] = ( self::$native_access[ $id ] ?? true ) && ! in_array( 'do_not_allow', $required, true );
			}
		}
		return $required;
	}

	/**
	 * Decline to record a decision if another callback can still change it.
	 *
	 * @param string $tag Capability filter name.
	 * @param string $method Observer callback.
	 * @return bool
	 */
	private static function last_filter( string $tag, string $method ): bool {
		global $wp_filter;
		$callbacks = $wp_filter[ $tag ]->callbacks[ PHP_INT_MAX ] ?? array();
		$last      = end( $callbacks );
		return ( $last['function'] ?? null ) === array( self::class, $method );
	}

	/**
	 * Make the new column discoverable in Screen Options.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function columns( array $columns ): array {
		if ( History::operator() ) {
			$columns[ Resources::ADMIN_COLUMN ] = __( 'Customer history', 'customer-reliability-for-woocommerce' );
		}
		return $columns;
	}

	/**
	 * Collect the classic row already hydrated by the WooCommerce list table.
	 *
	 * @param string $column Column key.
	 * @param int    $id Order ID.
	 */
	public static function cpt_cell( string $column, int $id ): void {
		global $the_order;
		if ( Resources::ADMIN_COLUMN === $column ) {
			$order = $the_order instanceof \WC_Order && $id === $the_order->get_id() ? $the_order : null;
			self::cell( $id, $order );
		}
	}

	/**
	 * Collect the HPOS row directly from WooCommerce.
	 *
	 * @param string    $column Column key.
	 * @param \WC_Order $order WooCommerce order.
	 */
	public static function hpos_cell( string $column, \WC_Order $order ): void {
		if ( Resources::ADMIN_COLUMN === $column ) {
			self::cell( $order->get_id(), $order );
		}
	}

	/** Emit the batch after WooCommerce has rendered all its rows. */
	public static function footer(): void {
		if ( self::$rows ) {
			Admin::list_data();
		}
	}

	/**
	 * Use the list table's authorized rows as anchors for indexed history.
	 *
	 * @return array Footer labels keyed by native row ID.
	 */
	public static function results(): array {
		$orders  = array_filter( self::$rows ) + OrderSource::load( array_keys( array_filter( self::$rows, 'is_null' ) ) );
		$allowed = array();
		if ( ! self::$hpos ) {
			_prime_post_caches( array_keys( $orders ), false, false );
		}
		foreach ( $orders as $id => $order ) {
			if ( self::$hpos ? ( self::$native_access[ $id ] ?? false ) : current_user_can( 'edit_shop_order', $id ) ) {
				$allowed[ $id ] = $order;
			}
		}
		$results = array();
		$current = array();
		try {
			$current = Records::event_presence( array_keys( array_filter( $allowed, array( Records::class, 'active' ) ) ), Settings::get() );
		} catch ( \Throwable $exception ) {
			// A temporary records read error must not disrupt native order rendering.
			$current = array();
		}
		foreach ( array_chunk( $allowed, 25, true ) as $chunk ) {
			$summary = History::summaries( $chunk, null );
			foreach ( $chunk as $id => $order ) {
				$results[ $id ]        = self::badge( is_wp_error( $summary ) ? null : ( $summary[ $id ] ?? null ), isset( $current[ $id ] ) );
				$results[ $id ]['url'] = esc_url_raw( $order->get_edit_order_url() . '#' . Resources::ADMIN_BOX );
			}
		}
		return $results;
	}

	/**
	 * Place a lightweight slot in the native column.
	 *
	 * @param int            $id Order ID.
	 * @param \WC_Order|null $order Current row snapshot.
	 */
	private static function cell( int $id, ?\WC_Order $order ): void {
		self::$rows[ $id ] = $order;
		echo '<span data-custrefo-list-order="' . esc_attr( (string) $id ) . '">—</span>';
	}

	/**
	 * Report verified findings from the bounded list lookup.
	 *
	 * @param array|null $row Scoped summary.
	 * @param bool       $current Active event on the authorized source order.
	 * @return array
	 */
	private static function badge( ?array $row, bool $current ): array {
		if ( ( ! $row && ! $current ) || ( $row['source_excluded'] ?? false ) ) {
			return array(
				'label' => __( 'History unavailable', 'customer-reliability-for-woocommerce' ),
				'tone'  => 'neutral',
			);
		}
		$counts               = $row['counts'] ?? null;
		$complete             = ( $row['index_complete'] ?? false ) && ! ( $row['scope_limited'] ?? true );
		$unknown              = ! empty( $counts['unknown'] );
		$all_full             = $complete && $counts && $counts['orders'] === $counts['full'];
		$positive             = $complete && $counts && $counts['orders'] === $counts['completed'] && ! $row['has_weak'];
		list( $label, $tone ) = match ( true ) {
			$current => array( __( 'Order issue', 'customer-reliability-for-woocommerce' ), 'issue' ),
			$row['has_strong_with_event'] => array( __( 'Issue in history', 'customer-reliability-for-woocommerce' ), 'issue' ),
			$row['has_strong_adverse'] || $unknown || $all_full => array( __( 'Review history', 'customer-reliability-for-woocommerce' ), 'review' ),
			! $row['index_complete'] => array( __( 'Indexing…', 'customer-reliability-for-woocommerce' ), 'neutral' ),
			$row['scope_limited'] => array( __( 'Check details', 'customer-reliability-for-woocommerce' ), 'neutral' ),
			$positive => array( __( 'Returning', 'customer-reliability-for-woocommerce' ), 'positive' ),
			$row['has_strong'] => array( __( 'Returning', 'customer-reliability-for-woocommerce' ), 'returning' ),
			$row['has_probable'] => array( __( 'Probable match', 'customer-reliability-for-woocommerce' ), 'review' ),
			$row['has_weak'] => array( __( 'Possible match', 'customer-reliability-for-woocommerce' ), 'review' ),
			default => array( __( 'No history', 'customer-reliability-for-woocommerce' ), 'neutral' ),
		};
		$hint  = $current && ( $row['has_strong_with_event'] ?? false )
			? __( 'An earlier matching order also has a recorded issue.', 'customer-reliability-for-woocommerce' ) . ' ' : '';
		$hint .= match ( true ) {
			! $complete => __( 'This search is limited. Open the order to view the available history.', 'customer-reliability-for-woocommerce' ),
			$unknown => __( 'Some refund details could not be verified.', 'customer-reliability-for-woocommerce' ),
			$all_full => __( 'All checked earlier orders have a full refund.', 'customer-reliability-for-woocommerce' ),
			'positive' === $tone => __( 'The checked earlier orders were completed with no recorded refunds or issues. This view does not guarantee that no issues occurred.', 'customer-reliability-for-woocommerce' ),
			default => __( 'Based on the history period and the order information available to you.', 'customer-reliability-for-woocommerce' ),
		};
		$badge = array(
			'label' => $label,
			'tone'  => $tone,
			'hint'  => $hint,
		);
		if ( $complete && $counts && ! $unknown && in_array( $tone, array( 'positive', 'returning', 'review' ), true ) ) {
			$badge['counts'] = array(
				array(
					'value' => number_format_i18n( $counts['completed'] ),
					'label' => __( 'Completed without a refund', 'customer-reliability-for-woocommerce' ),
					'style' => 'completed',
					'icon'  => 'yes-alt',
				),
				array(
					'value' => number_format_i18n( $counts['refunded'] ),
					'label' => __( 'Orders with a refund', 'customer-reliability-for-woocommerce' ),
					'style' => $counts['refunded'] ? 'refunded' : 'zero',
					'icon'  => 'undo',
				),
			);
		}
		return $badge;
	}
}
