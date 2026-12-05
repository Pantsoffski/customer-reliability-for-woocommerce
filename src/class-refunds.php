<?php
/**
 * Request-local totals from WooCommerce's authoritative refund store.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/** Classifies WooCommerce refund records without loading refund content. */
final class Refunds {

	public const NONE    = 'none';
	public const PARTIAL = 'partial';
	public const FULL    = 'full';
	public const UNKNOWN = 'unknown';

	/**
	 * Read one aggregate per order from the active WooCommerce store.
	 *
	 * @internal Call only with live snapshots that already passed object authorization.
	 * @param array $orders Order ID => status, total and currency.
	 * @return array Classification and optional totals indexed by order ID.
	 */
	public static function for_orders( array $orders ): array {
		if ( ! $orders ) {
			return array();
		}
		$failed = false;
		try {
			$rows = array_column( self::read( array_keys( $orders ) ), null, 'order_id' );
		} catch ( \Throwable $exception ) {
			$rows   = array();
			$failed = true;
		}
		$result = array();
		foreach ( $orders as $id => $order ) {
			$result[ $id ] = self::classify( $order, $rows[ $id ] ?? null, $failed );
		}
		return $result;
	}

	/**
	 * Read saved amounts before WooCommerce can apply the current display precision.
	 *
	 * @param int[] $ids Authorized order IDs.
	 * @return array Aggregated refund rows.
	 */
	private static function read( array $ids ): array {
		global $wpdb;
		$list       = implode( ',', array_map( 'intval', $ids ) );
		$projection = $wpdb->prefix . Resources::ORDERS;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IN list consists only of cast integer IDs.
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$orders_table = OrdersTableDataStore::get_orders_table_name();
			return Database::rows(
				$wpdb->prepare(
					"SELECT r.parent_order_id AS order_id,COUNT(*) AS operations,
					COUNT(CASE WHEN r.total_amount<=0 THEN 1 END) AS valid,
					SUM(-r.total_amount) AS amount,MIN(NULLIF(r.currency,'')) AS currency_min,MAX(NULLIF(r.currency,'')) AS currency_max,
					MIN(p.total_amount) AS original_total
					FROM %i r LEFT JOIN %i p ON p.id=r.parent_order_id AND p.type=%s
					LEFT JOIN %i x ON x.order_id=r.parent_order_id AND x.phase=%d
					WHERE r.parent_order_id IN ($list) AND r.type=%s AND r.status NOT IN (%s,%s,%s,%s)
					AND x.order_id IS NULL GROUP BY r.parent_order_id",
					$orders_table,
					$orders_table,
					'shop_order',
					$projection,
					Index::EXCLUDED,
					'shop_order_refund',
					'trash',
					'wc-trash',
					'auto-draft',
					'wc-checkout-draft'
				)
			);
		}
		return Database::rows(
			$wpdb->prepare(
				"SELECT r.post_parent AS order_id,COUNT(*) AS operations,
				LEAST(COUNT(DISTINCT r.ID),COUNT(CASE WHEN m.meta_value REGEXP %s THEN 1 END)) AS valid,
				SUM(CASE WHEN m.meta_value REGEXP %s THEN CAST(m.meta_value AS DECIMAL(32,8)) END) AS amount,
				MIN(NULLIF(c.meta_value,'')) AS currency_min,MAX(NULLIF(c.meta_value,'')) AS currency_max,
				CASE WHEN COUNT(DISTINCT p.meta_id)=1 THEN MIN(p.meta_value) END AS original_total
				FROM %i r LEFT JOIN %i m ON m.post_id=r.ID AND m.meta_key=%s
				LEFT JOIN %i c ON c.post_id=r.ID AND c.meta_key=%s
				LEFT JOIN %i p ON p.post_id=r.post_parent AND p.meta_key=%s
				LEFT JOIN %i x ON x.order_id=r.post_parent AND x.phase=%d
				WHERE r.post_parent IN ($list) AND r.post_type=%s AND r.post_status NOT IN (%s,%s,%s,%s)
				AND x.order_id IS NULL GROUP BY r.post_parent",
				'^[0-9]{1,24}([.][0-9]{1,8})?$',
				'^[0-9]{1,24}([.][0-9]{1,8})?$',
				$wpdb->posts,
				$wpdb->postmeta,
				'_refund_amount',
				$wpdb->postmeta,
				'_order_currency',
				$wpdb->postmeta,
				'_order_total',
				$projection,
				Index::EXCLUDED,
				'shop_order_refund',
				'trash',
				'wc-trash',
				'auto-draft',
				'wc-checkout-draft'
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Compare exact decimal strings and keep contradictory data separate.
	 *
	 * @param array      $order Authorized order snapshot.
	 * @param array|null $row Aggregate, or null when no refund row exists.
	 * @param bool       $failed Whether the amount lookup failed.
	 * @return array
	 */
	private static function classify( array $order, ?array $row, bool $failed ): array {
		$currency   = (string) $order['currency'];
		$consistent = ! $failed && ( ! $row || ( '' !== $currency && (int) $row['valid'] === (int) $row['operations'] ) );
		foreach ( array( 'currency_min', 'currency_max' ) as $key ) {
			$consistent = $consistent && ( ! isset( $row[ $key ] ) || $currency === $row[ $key ] );
		}
		$original = (string) ( $row ? ( $row['original_total'] ?? '' ) : $order['total'] );
		$total    = self::decimal( $original );
		$amount   = $consistent ? self::decimal( (string) ( $row['amount'] ?? '0' ) ) : '';
		$recorded = '' !== $amount && '0' !== $amount;
		$compare  = strlen( $amount ) <=> strlen( $total );
		if ( 0 === $compare ) {
			$compare = strcmp( $amount, $total );
		}
		$refunded = 'refunded' === $order['status'];
		$state    = match ( true ) {
			'' === $amount || '' === $total => self::UNKNOWN,
			! $recorded => $refunded ? self::UNKNOWN : self::NONE,
			0 === $compare => self::FULL,
			$compare < 0 && ! $refunded => self::PARTIAL,
			default => self::UNKNOWN,
		};
		return array(
			'state'      => $state,
			'recorded'   => $recorded,
			'amount'     => $recorded ? (string) $row['amount'] : '',
			'total'      => '' !== $total ? $original : '',
			'currency'   => $currency,
			'operations' => $consistent ? (int) ( $row['operations'] ?? 0 ) : 0,
		);
	}

	/**
	 * Return unsigned units at the native eight-place storage scale.
	 *
	 * @param string $value Decimal amount read from WooCommerce.
	 * @return string Digits without leading zeroes, or an empty string on invalid data.
	 */
	private static function decimal( string $value ): string {
		if ( ! preg_match( '/\A([0-9]{1,32})(?:\.([0-9]{1,8}))?\z/D', $value, $parts ) ) {
			return '';
		}
		$units = ltrim( $parts[1] . str_pad( $parts[2] ?? '', 8, '0' ), '0' );
		return '' === $units ? '0' : $units;
	}

	/**
	 * Count each checked order once within each applicable metric.
	 *
	 * @param array $statuses Checked order ID => native status.
	 * @param array $refunds Result of the same authorized refund batch.
	 * @return array
	 */
	public static function counts( array $statuses, array $refunds ): array {
		$result = array(
			'orders'    => count( $statuses ),
			'completed' => 0,
			'refunded'  => 0,
			'full'      => 0,
			'partial'   => 0,
			'unknown'   => 0,
		);
		foreach ( $statuses as $id => $status ) {
			$refund = $refunds[ $id ] ?? array();
			$state  = $refund['state'] ?? self::UNKNOWN;
			if ( self::NONE === $state ) {
				$result['completed'] += (int) ( 'completed' === $status );
			} else {
				++$result[ $state ];
				$result['refunded'] += (int) ( $refund['recorded'] ?? false );
			}
		}
		return $result;
	}
}
