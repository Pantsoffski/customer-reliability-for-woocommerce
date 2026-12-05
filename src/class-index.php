<?php
/**
 * CRW's per-site order and token projections.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Performs revision-fenced index writes and batched candidate reads. */
final class Index {

	public const READY        = 0;
	public const DIRTY        = 1;
	public const EXCLUDED     = 2;
	private const MATCH_LIMIT = 21;

	/**
	 * Check that a native refund save left an existing ready projection valid.
	 *
	 * @param int    $id Order ID.
	 * @param string $created Canonical UTC date.
	 * @param array  $tokens Canonical tokens grouped by kind.
	 * @return bool
	 */
	public static function matches( int $id, string $created, array $tokens ): bool {
		global $wpdb;
		$rows = Database::rows(
			$wpdb->prepare(
				'SELECT t.kind,LOWER(HEX(t.digest)) AS digest FROM %i o LEFT JOIN %i t USING (order_id) WHERE o.order_id=%d AND o.phase=%d AND o.created_gmt=%s',
				$wpdb->prefix . Resources::ORDERS,
				$wpdb->prefix . Resources::TOKENS,
				$id,
				self::READY,
				$created
			)
		);
		if ( ! $rows ) {
			return false;
		}
		$expected = array();
		foreach ( $tokens as $kind => $digests ) {
			foreach ( $digests as $digest ) {
				$expected[ $kind . ':' . $digest ] = true;
			}
		}
		$actual = array();
		foreach ( $rows as $row ) {
			if ( null !== $row['kind'] ) {
				$actual[ $row['kind'] . ':' . $row['digest'] ] = true;
			}
		}
		return count( $actual ) === count( $expected ) && ! array_diff_key( $actual, $expected );
	}

	/**
	 * Invalidate one order without opening a transaction in a WooCommerce callback.
	 *
	 * @param int  $id Order ID.
	 * @param bool $deleted A permanent deletion can clear an erasure marker.
	 */
	public static function mark( int $id, bool $deleted = false ): void {
		global $wpdb;

		Database::execute(
			$wpdb->prepare(
				'INSERT INTO %i (order_id,revision,phase) VALUES (%d,UNHEX(%s),%d)
				ON DUPLICATE KEY UPDATE phase=IF(phase=%d AND %d=0,phase,VALUES(phase)),revision=VALUES(revision)',
				$wpdb->prefix . Resources::ORDERS,
				$id,
				bin2hex( random_bytes( 16 ) ),
				self::DIRTY,
				self::EXCLUDED,
				(int) $deleted
			)
		);
	}

	/**
	 * Immediately remove an anonymized order's signals and prevent reindexing.
	 *
	 * @param int $id Order ID.
	 */
	public static function exclude( int $id ): void {
		global $wpdb;

		Database::execute(
			$wpdb->prepare(
				'INSERT INTO %i (order_id,revision,phase) VALUES (%d,UNHEX(%s),%d)
				ON DUPLICATE KEY UPDATE phase=VALUES(phase),revision=VALUES(revision),created_gmt=NULL,generation=0',
				$wpdb->prefix . Resources::ORDERS,
				$id,
				bin2hex( random_bytes( 16 ) ),
				self::EXCLUDED
			)
		);
		self::erase_excluded_tokens( $id );
	}

	/**
	 * Retry physical token erasure without changing an order's suppression state.
	 *
	 * @param int $id Suppressed order ID.
	 */
	public static function erase_excluded_tokens( int $id ): void {
		global $wpdb;

		Database::execute(
			$wpdb->prepare(
				'DELETE tokens FROM %i tokens JOIN %i orders USING (order_id) WHERE tokens.order_id=%d AND orders.phase=%d',
				$wpdb->prefix . Resources::TOKENS,
				$wpdb->prefix . Resources::ORDERS,
				$id,
				self::EXCLUDED
			)
		);
	}

	/**
	 * Obtain the revision before reading the native order.
	 *
	 * @param int $id Order ID.
	 * @return array
	 */
	public static function claim( int $id ): array {
		global $wpdb;

		Database::execute(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (order_id,revision,phase) VALUES (%d,UNHEX(%s),%d)',
				$wpdb->prefix . Resources::ORDERS,
				$id,
				bin2hex( random_bytes( 16 ) ),
				self::DIRTY
			)
		);
		return self::projection( $id );
	}

	/**
	 * Capture revisions for a small group before hydrating the native orders.
	 *
	 * @param int[] $ids Candidate order IDs.
	 * @return array
	 */
	public static function claim_batch( array $ids ): array {
		global $wpdb;
		$values = array();
		foreach ( $ids as $id ) {
			$values[] = $wpdb->prepare( '(%d,UNHEX(%s),%d)', $id, bin2hex( random_bytes( 16 ) ), self::DIRTY );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers and all tuples are individually prepared.
		Database::execute( $wpdb->prepare( 'INSERT IGNORE INTO %i (order_id,revision,phase) VALUES ', $wpdb->prefix . Resources::ORDERS ) . implode( ',', $values ) );
		$list = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The list contains only integers.
		$rows = Database::rows( $wpdb->prepare( "SELECT order_id,HEX(revision) AS revision,phase,generation,created_gmt FROM %i WHERE order_id IN ($list)", $wpdb->prefix . Resources::ORDERS ) );
		return array_column( $rows, null, 'order_id' );
	}

	/**
	 * Read a projection, optionally under its transactional row lock.
	 *
	 * @param int  $id Order ID.
	 * @param bool $lock Acquire a row lock.
	 * @return array
	 */
	public static function projection( int $id, bool $lock = false ): array {
		global $wpdb;

		$query = $lock
			? 'SELECT HEX(revision) AS revision,phase,generation,created_gmt FROM %i WHERE order_id=%d FOR UPDATE'
			: 'SELECT HEX(revision) AS revision,phase,generation,created_gmt FROM %i WHERE order_id=%d';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both selectable query templates are constant.
		$rows = Database::rows( $wpdb->prepare( $query, $wpdb->prefix . Resources::ORDERS, $id ) );
		return $rows[0] ?? array();
	}

	/**
	 * Find suppressed source orders in one query.
	 *
	 * @param int[] $ids Bounded source IDs.
	 * @return int[]
	 */
	public static function excluded( array $ids ): array {
		global $wpdb;

		if ( ! $ids ) {
			return array();
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Every item in the list is cast to an integer.
		$rows = Database::rows( $wpdb->prepare( "SELECT order_id FROM %i WHERE phase=%d AND order_id IN ($list)", $wpdb->prefix . Resources::ORDERS, self::EXCLUDED ) );
		return array_map( 'intval', array_column( $rows, 'order_id' ) );
	}

	/**
	 * Replace an order's tokens after checking that its revision is still current.
	 *
	 * @param int    $id Order ID.
	 * @param string $revision Captured revision.
	 * @param int    $generation Active index generation.
	 * @param string $created Date in UTC. Empty for an ineligible or deleted order.
	 * @param array  $tokens Tokens grouped by kind.
	 * @return bool False when a newer revision took precedence.
	 */
	public static function publish( int $id, string $revision, int $generation, string $created, array $tokens ): bool {
		global $wpdb;

		return Database::transaction(
			static function () use ( $wpdb, $id, $revision, $generation, $created, $tokens ): bool {
				$current = self::projection( $id, true );
				if ( ! $current || self::EXCLUDED === (int) $current['phase'] || $revision !== $current['revision'] ) {
					return false;
				}

				Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE order_id=%d', $wpdb->prefix . Resources::TOKENS, $id ) );
				if ( '' === $created ) {
					Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE order_id=%d', $wpdb->prefix . Resources::ORDERS, $id ) );
					return true;
				}

				$values = array();
				foreach ( $tokens as $kind => $digests ) {
					foreach ( $digests as $digest ) {
						$values[] = $wpdb->prepare( '(%d,%d,UNHEX(%s),%s)', $id, $kind, $digest, $created );
					}
				}
				if ( $values ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each VALUES tuple is prepared above.
					Database::execute( $wpdb->prepare( 'INSERT INTO %i (order_id,kind,digest,created_gmt) VALUES ', $wpdb->prefix . Resources::TOKENS ) . implode( ',', $values ) );
				}
				Database::execute(
					$wpdb->prepare(
						'UPDATE %i SET phase=%d,generation=%d,created_gmt=%s WHERE order_id=%d',
						$wpdb->prefix . Resources::ORDERS,
						self::READY,
						$generation,
						$created,
						$id
					)
				);
				return true;
			}
		);
	}

	/**
	 * Read the next limited set of dirty IDs.
	 *
	 * @param int $limit Maximum rows.
	 * @return array
	 */
	public static function dirty( int $limit ): array {
		global $wpdb;
		$rows = Database::rows(
			$wpdb->prepare( 'SELECT order_id FROM %i WHERE phase=%d ORDER BY order_id LIMIT %d', $wpdb->prefix . Resources::ORDERS, self::DIRTY, $limit )
		);
		return array_map( 'intval', array_column( $rows, 'order_id' ) );
	}

	/**
	 * Remove expired data and obsolete generations in bounded batches.
	 *
	 * @param int    $generation Current generation.
	 * @param string $cutoff Retention cutoff.
	 * @param float  $deadline Worker deadline in epoch seconds.
	 */
	public static function purge( int $generation, string $cutoff, float $deadline ): void {
		global $wpdb;

		$rows = Database::rows(
			$wpdb->prepare(
				'(SELECT order_id,HEX(revision) AS revision FROM %i WHERE created_gmt<%s AND phase=%d ORDER BY created_gmt,order_id LIMIT 50)
				UNION DISTINCT
				(SELECT order_id,HEX(revision) AS revision FROM %i WHERE generation<%d AND phase=%d ORDER BY generation,order_id LIMIT 50)',
				$wpdb->prefix . Resources::ORDERS,
				$cutoff,
				self::READY,
				$wpdb->prefix . Resources::ORDERS,
				$generation,
				self::READY
			)
		);
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			// A backfill can publish a row without changing its order revision. Purge runs with the same worker lock.
			self::publish( (int) $row['order_id'], $row['revision'], $generation, '', array() );
		}
	}

	/**
	 * Read bounded lookup branches in a single round trip for a page of seeds.
	 *
	 * @param array  $seeds Tuples with source ID, upper date/ID boundary and grouped tokens.
	 * @param string $cutoff Earliest eligible order date.
	 * @param int    $generation Current generation.
	 * @param bool   $subsequent Traverse in ascending date and ID order.
	 * @return array Raw bounded branches. Authorization is enforced by History before disclosure.
	 */
	public static function candidates( array $seeds, string $cutoff, int $generation, bool $subsequent = false ): array {
		global $wpdb;

		$comparison = $subsequent ? '>' : '<';
		$direction  = $subsequent ? 'ASC' : 'DESC';
		$queries    = array();
		$branch     = 0;
		foreach ( $seeds as $seed ) {
			foreach ( $seed['tokens'] as $kind => $digests ) {
				foreach ( $digests as $digest ) {
					++$branch;
					// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both interpolations are fixed SQL syntax selected by direction.
					$queries[] = $wpdb->prepare(
						"SELECT %d AS source_id,%d AS branch,t.order_id,t.kind,t.created_gmt,
						 IF(o.phase=%d AND o.generation=%d,1,0) AS eligible
						FROM (
							SELECT order_id,kind,created_gmt FROM %i
							WHERE kind=%d AND digest=UNHEX(%s) AND created_gmt>=%s
							AND (created_gmt{$comparison}%s OR (created_gmt=%s AND order_id{$comparison}%d))
							ORDER BY created_gmt {$direction},order_id {$direction} LIMIT %d
						) t LEFT JOIN %i o USING (order_id)",
						$seed['id'],
						$branch,
						self::READY,
						$generation,
						$wpdb->prefix . Resources::TOKENS,
						$kind,
						$digest,
						$cutoff,
						$seed['before']['date'],
						$seed['before']['date'],
						$seed['before']['id'],
						self::MATCH_LIMIT,
						$wpdb->prefix . Resources::ORDERS
					);
					// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Every branch is independently prepared.
		return $queries ? Database::rows( implode( ' UNION ALL ', $queries ) ) : array();
	}
}
