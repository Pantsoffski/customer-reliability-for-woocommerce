<?php
/**
 * Authoritative WooCommerce order reads and scoped cursor integration.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use CustomerReliabilityForWooCommerce\Identity\Normalizer;

defined( 'ABSPATH' ) || exit;

/** Uses the active WooCommerce store for discovery and data hydration. */
final class OrderSource {

	/**
	 * Statuses eligible for the index.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		$statuses = array_diff(
			array_keys( wc_get_order_statuses() ),
			array( 'wc-auto-draft', 'wc-checkout-draft', 'wc-draft', 'wc-new', 'wc-trash', 'auto-draft', 'draft', 'trash' )
		);
		sort( $statuses );
		return $statuses;
	}

	/**
	 * Determine whether a loaded object is an eligible real order.
	 *
	 * @param mixed $order WooCommerce order.
	 * @return bool
	 */
	public static function eligible( mixed $order ): bool {
		return $order instanceof \WC_Order && 'shop_order' === $order->get_type()
			&& in_array( 'wc-' . $order->get_status( 'edit' ), self::statuses(), true )
			&& $order->get_date_created( 'edit' );
	}

	/**
	 * Date used for chronology in both data stores.
	 *
	 * @param \WC_Order $order Real WooCommerce order.
	 * @return string
	 */
	public static function created( \WC_Order $order ): string {
		$date = $order->get_date_created( 'edit' );
		return $date ? gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) : '';
	}

	/**
	 * Get the highest eligible ID at the beginning of a pass.
	 *
	 * @param string $cutoff UTC retention cutoff.
	 * @return int
	 */
	public static function high_water( string $cutoff ): int {
		$ids = self::query_ids( 0, PHP_INT_MAX, 1, $cutoff, 'DESC' );
		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * Fetch IDs in a fixed range without offset pagination.
	 *
	 * @param int    $after Last scanned ID, exclusive.
	 * @param int    $last Maximum ID, inclusive.
	 * @param int    $limit Largest number of IDs returned.
	 * @param string $cutoff UTC retention cutoff.
	 * @param string $direction Order direction.
	 * @throws \RuntimeException When the WooCommerce query fails.
	 * @return int[]
	 */
	public static function query_ids( int $after, int $last, int $limit, string $cutoff, string $direction = 'ASC' ): array {
		return self::range( $after, $last, $limit, $cutoff, $direction, false );
	}

	/**
	 * Count the initial workset through the same native query as the keyset.
	 *
	 * @param int    $last Upper order ID.
	 * @param string $cutoff Retention boundary.
	 * @return int
	 */
	public static function count_range( int $last, string $cutoff ): int {
		return $last > 0 ? self::range( 0, $last, 1, $cutoff, 'ASC', true ) : 0;
	}

	/**
	 * Execute the bounded native order query.
	 *
	 * @param int    $after Last scanned ID.
	 * @param int    $last Upper ID.
	 * @param int    $limit Maximum returned IDs.
	 * @param string $cutoff UTC retention cutoff.
	 * @param string $direction Sort direction.
	 * @param bool   $count Enable the native total for the initial scope only.
	 * @throws \RuntimeException When the authoritative query fails.
	 * @return array|int
	 */
	private static function range( int $after, int $last, int $limit, string $cutoff, string $direction, bool $count ): array|int {
		global $wpdb;

		$marker     = new \stdClass();
		$cpt_args   = static function ( array $wp_args, array $woo_args ) use ( $marker ): array {
			if ( ( $woo_args['custrefo_range'] ?? null ) === $marker ) {
				$wp_args['custrefo_range'] = $marker;
			}
			return $wp_args;
		};
		$cpt_where  = static function ( string $where, \WP_Query $query ) use ( $wpdb, $marker, $after, $last ): string {
			if ( $query->get( 'custrefo_range' ) !== $marker ) {
				return $where;
			}
			return $where . $wpdb->prepare( ' AND %i.ID > %d AND %i.ID <= %d', $wpdb->posts, $after, $wpdb->posts, $last );
		};
		$hpos_where = static function ( array $clauses, object $query, array $args ) use ( $wpdb, $marker, $after, $last ): array {
			if ( ( $args['custrefo_range'] ?? null ) !== $marker ) {
				return $clauses;
			}
			$table             = $query->get_table_name( 'orders' );
			$clauses['where'] .= $wpdb->prepare( ' AND %i.id > %d AND %i.id <= %d', $table, $after, $table, $last );
			return $clauses;
		};

		$statuses = self::statuses();
		if ( ! $statuses || $after >= $last ) {
			return $count ? 0 : array();
		}
		$args = array(
			'type'           => 'shop_order',
			'status'         => $statuses,
			'limit'          => $limit,
			'return'         => 'ids',
			'orderby'        => 'ID',
			'order'          => $direction,
			'paginate'       => $count,
			'custrefo_range' => $marker,
		);
		if ( '1000-01-01 00:00:00' !== $cutoff ) {
			$args['date_created'] = '>=' . strtotime( $cutoff . ' UTC' );
		}

		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $cpt_args, 10, 2 );
		add_filter( 'posts_where', $cpt_where, 10, 2 );
		add_filter( 'woocommerce_orders_table_query_clauses', $hpos_where, 10, 3 );
		try {
			$ids = wc_get_orders( $args );
			if ( $count && is_object( $ids ) && isset( $ids->total ) && '' === $wpdb->last_error ) {
				return (int) $ids->total;
			}
			if ( ! is_array( $ids ) || '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'WooCommerce order discovery failed.' );
			}
			return array_map( 'intval', $ids );
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $cpt_args );
			remove_filter( 'posts_where', $cpt_where );
			remove_filter( 'woocommerce_orders_table_query_clauses', $hpos_where );
		}
	}

	/**
	 * Drop only pending IDs that could have been read before the captured
	 * revision. A different request cannot evict this process's runtime cache.
	 *
	 * @param int[] $ids Bounded IDs after the revision read.
	 */
	public static function refresh( array $ids ): void {
		if ( ! $ids ) {
			return;
		}
		if ( OrderUtil::orders_cache_usage_is_enabled() ) {
			$cache = wc_get_container()->get( OrderCache::class );
			foreach ( $ids as $id ) {
				$cache->remove( $id );
			}
		}
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			wc_get_container()->get( OrdersTableDataStore::class )->clear_cached_data( $ids );
		} else {
			wp_cache_delete_multiple( $ids, 'posts' );
			wp_cache_delete_multiple( $ids, 'post_meta' );
		}
	}

	/**
	 * Retrieve a bounded set of authoritative orders.
	 *
	 * @param int[] $ids Candidate IDs, already bounded.
	 * @throws \RuntimeException When WooCommerce cannot load the orders.
	 * @return array Orders keyed by ID.
	 */
	public static function load( array $ids ): array {
		global $wpdb;
		if ( ! $ids || ! self::statuses() ) {
			return array();
		}
		$orders = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'status'   => self::statuses(),
				'post__in' => $ids,
				// Callers rank by their own keyset. ID ordering avoids HPOS's date-list count probe.
				'orderby'  => 'ID',
				'limit'    => count( $ids ),
				'return'   => 'objects',
			)
		);
		if ( ! is_array( $orders ) || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'WooCommerce order hydration failed.' );
		}
		$result = array();
		foreach ( $orders as $order ) {
			if ( self::eligible( $order ) && in_array( $order->get_id(), $ids, true ) ) {
				$result[ $order->get_id() ] = $order;
			}
		}
		return $result;
	}

	/**
	 * Identifies changes that require an authoritative rebuild.
	 *
	 * @param int    $months Retention window.
	 * @param string $key HMAC key.
	 * @return string
	 */
	public static function signature( int $months, string $key ): string {
		return hash( 'sha256', (string) wp_json_encode( array( OrderUtil::custom_orders_table_usage_is_enabled(), self::statuses(), $months, Normalizer::VERSION, hash( 'sha256', $key ) ) ) );
	}
}
