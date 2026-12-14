<?php
/**
 * Validate an authorized, bounded search immediately before returning its results.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use CustomerReliabilityForWooCommerce\Identity\Normalizer;

defined( 'ABSPATH' ) || exit;

/** No locks are held while reading WooCommerce orders. */
final class HistoryGuard {

	private const LIMIT = 8;

	/**
	 * Check the final search against the rows actually used by the caller.
	 *
	 * @param array      $seeds Original anchors keyed by ID.
	 * @param array      $state Worker status when the search began.
	 * @param array      $rows First search result.
	 * @param array      $profiles Authorized candidate profiles.
	 * @param string     $cutoff History boundary.
	 * @param bool       $subsequent Forward search.
	 * @param array|null $cursor Optional page boundary.
	 * @param array      $first First-page rows used for frequency on subsequent pages.
	 * @return array Limited source IDs. True means discard stale details too.
	 */
	public static function verify( array $seeds, array $state, array $rows, array $profiles, string $cutoff, bool $subsequent = false, ?array $cursor = null, array $first = array() ): array {
		$limited = array_fill_keys( array_keys( $seeds ), false );
		if ( ! $seeds || ! $state['history_complete'] || $state['worker_error'] ) {
			return $limited;
		}

		$key      = Worker::key();
		$expected = array();
		foreach ( $profiles as $id => $profile ) {
			$expected[ $id ] = array(
				'date'   => $profile['date'],
				'tokens' => Normalizer::tokens( $profile['profile'], $key ),
			);
		}
		$changed = array();
		foreach ( $seeds as $id => $seed ) {
			if ( isset( $profiles[ $id ] ) && $profiles[ $id ]['profile'] !== $seed['profile'] ) {
				$changed[ $id ] = true;
			}
			$expected[ $id ] = array(
				'date'   => $seed['before']['date'],
				'tokens' => Normalizer::tokens( $seed['profile'], $key ),
			);
		}

		$search = $seeds;
		if ( null !== $cursor ) {
			$search[ array_key_first( $search ) ]['before'] = $cursor;
		}

		$queue = array_column( Index::pending( self::LIMIT + 1 ), 'revision', 'order_id' );
		$seen  = array();
		$live  = array();
		// At most one retry. Reuse only snapshots with exactly the same revision.
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$seen += $queue;
			$known = count( $seen ) <= self::LIMIT && self::read_pending( $queue, $live, $key );
			$guard = array(
				'ids'   => array_keys( $expected ),
				'limit' => self::LIMIT + 1,
			);
			// A dirty order can be published between two identical queue reads.
			// Recheck the bounded token branches and queue in ONE database snapshot.
			$final = Index::candidates( $search, $cutoff, $state['generation'], $subsequent, $guard );
			if ( ! $known || $queue === $guard['queue'] || 1 === $attempt ) {
				break;
			}
			$queue = $guard['queue'];
		}
		if ( ( null !== $cursor && self::group( Index::candidates( $seeds, $cutoff, $state['generation'], $subsequent ) ) !== self::group( $first ) )
			|| ! self::current( $state ) ) {
			return array_fill_keys( array_keys( $seeds ), true );
		}
		$stable = $known && $queue === $guard['queue'];
		if ( $stable ) {
			$limited = array();
		}
		foreach ( $expected as $id => $snapshot ) {
			$actual = $guard['ready'][ $id ] ?? null;
			if ( isset( $guard['queue'][ $id ] ) ) {
				$actual = $stable ? $live[ $id ] : null;
			}
			if ( ! $actual || $actual['date'] !== $snapshot['date'] || ! self::same_tokens( $snapshot['tokens'], $actual['tokens'] ?? array() ) ) {
				$changed[ $id ] = true;
			}
		}
		$before = self::group( $rows );
		$after  = self::group( $final );
		foreach ( $seeds as $source => $seed ) {
			if ( isset( $changed[ $source ] ) || ( $before[ $source ] ?? array() ) !== ( $after[ $source ] ?? array() )
				|| array_intersect_key( $changed, $before[ $source ] ?? array() ) ) {
				$limited[ $source ] = true;
			} elseif ( $stable && self::overlap( $seed, $live, $cutoff, $subsequent ) ) {
				$limited[ $source ] = false;
			}
		}
		return $limited;
	}

	/**
	 * Read only the bounded pending set after object-level authorization.
	 *
	 * @param array  $queue Revisions by order ID.
	 * @param array  $live Previously verified pending signals.
	 * @param string $key Site key.
	 * @return bool Whether all pending orders are verifiable.
	 */
	private static function read_pending( array $queue, array &$live, string $key ): bool {
		$live = array_intersect_key( $live, $queue );
		foreach ( $queue as $id => $revision ) {
			if ( ( $live[ $id ]['revision'] ?? null ) === $revision ) {
				continue;
			}
			if ( ! current_user_can( 'edit_shop_order', $id ) ) {
				return false;
			}
			OrderSource::refresh( array( $id ) );
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || $order->get_id() !== $id || ! $order->get_date_created( 'edit' ) ) {
				return false;
			}
			$active      = Records::active( $order );
			$live[ $id ] = array(
				'revision' => $revision,
				'date'     => $active ? OrderSource::created( $order ) : '',
				'tokens'   => $active ? Normalizer::tokens( Normalizer::profile( $order ), $key ) : array(),
			);
		}
		return true;
	}

	/**
	 * Check only potential effects within the requested date and direction.
	 *
	 * @param array  $seed Source snapshot.
	 * @param array  $live Authorized pending snapshots.
	 * @param string $cutoff Earliest retained date.
	 * @param bool   $subsequent Forward direction.
	 * @return bool
	 */
	private static function overlap( array $seed, array $live, string $cutoff, bool $subsequent ): bool {
		$boundary = array( $seed['before']['date'], $seed['id'] );
		foreach ( $live as $id => $order ) {
			$position = array( $order['date'], $id );
			if ( $seed['id'] === $id || $order['date'] < $cutoff || ( $subsequent ? $position <= $boundary : $position >= $boundary ) ) {
				continue;
			}
			foreach ( $order['tokens'] as $kind => $tokens ) {
				if ( array_intersect( $tokens, $seed['tokens'][ $kind ] ?? array() ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Group by anchor, candidate and branch independently of UNION output order.
	 *
	 * @param array $rows Candidate rows.
	 * @return array
	 */
	private static function group( array $rows ): array {
		$result = array();
		foreach ( $rows as $row ) {
			$result[ $row['source_id'] ][ $row['order_id'] ][ $row['branch'] ] = $row;
		}
		foreach ( $result as &$group ) {
			ksort( $group );
			foreach ( $group as &$branches ) {
				ksort( $branches );
			}
			unset( $branches );
		}
		unset( $group );
		return $result;
	}

	/**
	 * Compare typed digests without assuming a billing/shipping order.
	 *
	 * @param array $expected Live order tokens.
	 * @param array $actual Projection tokens.
	 * @return bool
	 */
	private static function same_tokens( array $expected, array $actual ): bool {
		if ( count( $expected ) !== count( $actual ) ) {
			return false;
		}
		foreach ( $expected as $kind => $values ) {
			if ( ! isset( $actual[ $kind ] ) || count( $values ) !== count( $actual[ $kind ] ) || array_diff( $values, $actual[ $kind ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Bypass the request's options cache after a concurrent rebuild or pause.
	 *
	 * @param array $state Original status.
	 * @return bool
	 */
	private static function current( array $state ): bool {
		global $wpdb;
		$rows    = Database::rows(
			$wpdb->prepare(
				'SELECT option_name,option_value FROM %i WHERE option_name IN (%s,%s,%s,%s)',
				$wpdb->options,
				Resources::STATE,
				Resources::REPAIR,
				Resources::PAUSED,
				Resources::WORKER_ERROR
			)
		);
		$options = array_column( $rows, 'option_value', 'option_name' );
		$latest  = maybe_unserialize( $options[ Resources::STATE ] ?? '' );
		return ! empty( $latest['finished'] ) && $state['generation'] === (int) $latest['generation']
			&& empty( $options[ Resources::REPAIR ] ) && empty( $options[ Resources::PAUSED ] ) && empty( $options[ Resources::WORKER_ERROR ] );
	}
}
