<?php
/**
 * Internal, authorization-aware customer order history API.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use CustomerReliabilityForWooCommerce\Identity\Matcher;
use CustomerReliabilityForWooCommerce\Identity\Normalizer;

defined( 'ABSPATH' ) || exit;

/** Evaluates indexed candidates against live WooCommerce order snapshots. */
final class History {

	private const PAGE_SIZE       = 20;
	private const LIST_SIZE       = 25;
	private const LIST_CANDIDATES = 60;

	/**
	 * Return one chronological page, grouping results by confidence.
	 *
	 * The cursor is an internal value. A future endpoint must issue its own opaque cursor.
	 *
	 * @param int        $id Authorized anchor order ID.
	 * @param int        $limit Maximum rows considered for the page.
	 * @param array|null $before Cursor from the preceding page.
	 * @param bool       $subsequent Search forward from the anchor when true.
	 * @return array|\WP_Error
	 */
	public static function page( int $id, int $limit = self::PAGE_SIZE, ?array $before = null, bool $subsequent = false ): array|\WP_Error {
		if ( ! self::operator() || $id < 1 || ! current_user_can( 'edit_shop_order', $id ) ) {
			return self::denied();
		}
		$order = wc_get_order( $id );
		if ( ! OrderSource::eligible( $order ) ) {
			return self::denied();
		}

		try {
			$state                     = Worker::status();
			$settings                  = Settings::get();
			$result                    = array(
				'strong'            => array(),
				'possible'          => array(),
				'statuses'          => array(),
				'status_scope'      => 'strong_on_page',
				'index'             => $state,
				'history_months'    => $settings['history_months'],
				'retention_limited' => Settings::cutoff( $settings['history_months'] ) < Settings::cutoff( $settings['retention_months'] ),
				'subsequent'        => $subsequent,
				'more'              => false,
				'next'              => null,
			);
			$generation                = $state['generation'];
			$result['source_excluded'] = 'yes' === $order->get_meta( '_anonymized', true, 'edit' ) || (bool) Index::excluded( array( $id ) );
			if ( ! $generation || $result['source_excluded'] ) {
				return $result;
			}

			$limit    = min( self::PAGE_SIZE, max( 1, $limit ) );
			$key      = Worker::key();
			$seed     = self::seed( $order, $key );
			$cutoff   = self::cutoff( $settings );
			$frequent = array();
			$anchor   = $seed;
			$first    = array();

			if ( null !== $before ) {
				if ( ! self::valid_cursor( $before, $seed['before'], $generation, $subsequent ) ) {
					return new \WP_Error( 'custrefo_stale_cursor', __( 'Reload the first page of customer history.', 'customer-reliability-for-woocommerce' ) );
				}
				$first          = Index::candidates( array( $seed ), $cutoff, $generation, $subsequent );
				$frequent       = self::frequent( $first );
				$seed['before'] = $before;
			}
			$rows = Index::candidates( array( $seed ), $cutoff, $generation, $subsequent );
			if ( null === $before ) {
				$frequent = self::frequent( $rows );
			}
			$candidates     = self::ranked( $rows, $subsequent );
			$chunk          = array_slice( $candidates, 0, $limit, true );
			$result['more'] = count( $candidates ) > $limit;
			if ( $result['more'] ) {
				$last           = end( $chunk );
				$result['next'] = array(
					'date'       => $last['created_gmt'],
					'id'         => (int) $last['order_id'],
					'generation' => $generation,
					'subsequent' => $subsequent,
				);
			}

			$eligible = array_filter( $chunk, static fn( array $row ): bool => 1 === (int) $row['eligible'] );
			$excluded = Records::exclusions( $eligible, $settings );
			$loaded   = OrderSource::load( array_keys( $eligible ) );
			$staff    = self::is_staff( $seed['profile']['account'] );
			$profiles = array();
			foreach ( $eligible as $candidate_id => $row ) {
				$candidate = $loaded[ $candidate_id ] ?? null;
				if ( isset( $excluded[ Records::pair_key( $id, $candidate_id ) ] ) || ! $candidate || ! current_user_can( 'edit_shop_order', $candidate_id ) || OrderSource::created( $candidate ) !== $row['created_gmt']
					|| 'yes' === $candidate->get_meta( '_anonymized', true, 'edit' ) ) {
					continue;
				}
				$profiles[ $candidate_id ] = array(
					'date'    => $row['created_gmt'],
					'profile' => Normalizer::profile( $candidate ),
				);
				$matched                   = Matcher::compare( $seed['profile'], $profiles[ $candidate_id ]['profile'], $frequent, $staff );
				if ( ! $matched ) {
					continue;
				}

				$status = $candidate->get_status( 'edit' );
				$item   = array(
					'id'          => $candidate_id,
					'created_gmt' => $row['created_gmt'],
					'status'      => $status,
					'edit_url'    => $candidate->get_edit_order_url(),
					'total'       => $candidate->get_total( 'edit' ),
					'currency'    => $candidate->get_currency( 'edit' ),
				) + $matched;

				if ( 'strong' === $matched['confidence'] ) {
					$result['strong'][]            = $item;
					$result['statuses'][ $status ] = ( $result['statuses'][ $status ] ?? 0 ) + 1;
				} else {
					$result['possible'][] = $item;
				}
			}
			$limited = HistoryGuard::verify( array( $id => $anchor ), $state, $rows, $profiles, $cutoff, $subsequent, $before, $first );
			if ( ! empty( $limited[ $id ] ) ) {
				$result['strong']   = array();
				$result['possible'] = array();
				$result['statuses'] = array();
				$result['more']     = false;
				$result['next']     = null;
			}
			$result['index']['complete'] = ! isset( $limited[ $id ] ) && ! in_array( 0, array_map( 'intval', array_column( $rows, 'eligible' ) ), true );
			return $result;
		} catch ( \Throwable $exception ) {
			return self::unavailable();
		}
	}

	/**
	 * Batch summary for a trusted admin controller that already resolved object permissions.
	 *
	 * Supply live, individually authorized source orders from the current site.
	 * A null scope searches the index and checks each sampled historical order.
	 * An explicit scope uses only the supplied, individually authorized snapshots.
	 *
	 * @param \WC_Order[]      $sources Authorized screen rows, up to 25.
	 * @param \WC_Order[]|null $authorized_scope Authorized snapshots, or null to search the index.
	 * @return array|\WP_Error
	 */
	public static function summaries( array $sources, ?array $authorized_scope = array() ): array|\WP_Error {
		if ( ! self::operator() ) {
			return self::denied();
		}
		if ( count( $sources ) > self::LIST_SIZE || count( $authorized_scope ?? array() ) > 500 ) {
			return new \WP_Error( 'custrefo_batch_limit', __( 'The customer history batch exceeds its allowed size.', 'customer-reliability-for-woocommerce' ) );
		}
		if ( ! $sources ) {
			return array();
		}

		try {
			$state      = Worker::status();
			$result     = array();
			$seeds      = array();
			$profiles   = array();
			$key        = Worker::key();
			$source_ids = array();
			$snapshots  = array();
			foreach ( $sources as $order ) {
				if ( ! OrderSource::eligible( $order ) ) {
					continue;
				}
				$id               = $order->get_id();
				$source_ids[]     = $id;
				$snapshots[ $id ] = $order;
				$result[ $id ]    = array(
					'has_strong'            => false,
					'has_strong_with_event' => false,
					'has_strong_adverse'    => false,
					'has_weak'              => false,
					'has_probable'          => false,
					'source_excluded'       => 'yes' === $order->get_meta( '_anonymized', true, 'edit' ),
					'scope_limited'         => true,
					'index_complete'        => $state['complete'],
				);
				if ( ! $result[ $id ]['source_excluded'] ) {
					$seeds[ $id ]                   = self::seed( $order, $key );
					$result[ $id ]['scope_limited'] = null !== $authorized_scope || ! $seeds[ $id ]['tokens'];
				}
			}
			foreach ( $authorized_scope ?? array() as $order ) {
				if ( OrderSource::eligible( $order ) && 'yes' !== $order->get_meta( '_anonymized', true, 'edit' ) ) {
					$id              = $order->get_id();
					$seed            = ( $snapshots[ $id ] ?? null ) === $order ? ( $seeds[ $id ] ?? self::seed( $order, $key ) ) : self::seed( $order, $key );
					$profiles[ $id ] = array(
						'profile'  => $seed['profile'],
						'tokens'   => $seed['tokens'],
						'date'     => $seed['before']['date'],
						'status'   => $order->get_status( 'edit' ),
						'total'    => $order->get_total( 'edit' ),
						'currency' => $order->get_currency( 'edit' ),
					);
				}
			}
			if ( ( null !== $authorized_scope && ! $profiles ) || ! $state['generation'] || ! $seeds ) {
				return $result;
			}
			foreach ( Index::excluded( $source_ids ) as $id ) {
				unset( $seeds[ $id ] );
				$result[ $id ]['source_excluded'] = true;
			}
			if ( null !== $authorized_scope ) {
				$seeds = self::seeds_in_scope( $seeds, $profiles );
			}

			$settings = Settings::get();
			$groups   = array();
			$cutoff   = self::cutoff( $settings );
			$rows     = Index::candidates( $seeds, $cutoff, $state['generation'] );
			$excluded = Records::exclusions( $rows, $settings );
			foreach ( $rows as $row ) {
				$groups[ (int) $row['source_id'] ][] = $row;
			}
			$ranked = array_map( array( self::class, 'ranked' ), $groups );
			if ( null === $authorized_scope ) {
				foreach ( $ranked as $id => $group ) {
					$result[ $id ]['scope_limited'] = $result[ $id ]['scope_limited'] || count( $group ) > self::PAGE_SIZE || (bool) self::frequent( $groups[ $id ] );
					$ranked[ $id ]                  = array_slice( $group, 0, self::PAGE_SIZE, true );
				}
				$profiles = self::indexed_profiles( $ranked, $excluded );
			}
			$strong_pairs     = array();
			$strong_by_source = array();
			$accounts         = array_unique( array_filter( array_map( static fn( array $seed ): int => $seed['profile']['account'], $seeds ) ) );
			$staff            = array();
			if ( $accounts ) {
				$users = get_users(
					array(
						'include' => $accounts,
						'blog_id' => 0,
						'fields'  => 'all_with_meta',
					)
				);
				foreach ( $users as $user ) {
					$staff[ $user->ID ] = user_can( $user, 'manage_woocommerce' );
				}
			}
			foreach ( $groups as $id => $group ) {
				$profile  = $seeds[ $id ]['profile'];
				$frequent = self::frequent( $group );
				$account  = $profile['account'];
				foreach ( $ranked[ $id ] as $candidate_id => $row ) {
					$candidate = $profiles[ $candidate_id ] ?? null;
					if ( isset( $excluded[ Records::pair_key( $id, $candidate_id ) ] ) ) {
						continue;
					}
					if ( ! $candidate || 1 !== (int) $row['eligible'] || $candidate['date'] !== $row['created_gmt'] ) {
						$result[ $id ]['scope_limited'] = true;
						continue;
					}
					$match = Matcher::compare( $profile, $candidate['profile'], $frequent, $staff[ $account ] ?? false );
					if ( 'strong' === ( $match['confidence'] ?? null ) ) {
						$result[ $id ]['has_strong']              = true;
						$strong_pairs[ $candidate_id ][ $id ]     = true;
						$strong_by_source[ $id ][ $candidate_id ] = $candidate['status'];
						if ( in_array( $candidate['status'], array( 'cancelled', 'failed' ), true ) ) {
							$result[ $id ]['has_strong_adverse'] = true;
						}
					} elseif ( $match ) {
						$result[ $id ]['has_weak']     = true;
						$result[ $id ]['has_probable'] = $result[ $id ]['has_probable'] || 'probable' === $match['confidence'];
					}
				}
			}
			foreach ( Records::event_presence( array_keys( $strong_pairs ), $settings ) as $candidate_id => $present ) {
				foreach ( $strong_pairs[ $candidate_id ] as $source_id => $paired ) {
					$result[ $source_id ]['has_strong_with_event'] = true;
				}
			}
			if ( $strong_by_source && $state['history_complete'] && ! $state['worker_error'] ) {
				$refunds = Refunds::for_orders( array_intersect_key( $profiles, $strong_pairs ) );
				foreach ( $strong_by_source as $id => $statuses ) {
					$result[ $id ]['counts'] = Refunds::counts( $statuses, $refunds );
				}
			}
			$limited = HistoryGuard::verify( $seeds, $state, $rows, array_intersect_key( $profiles, array_flip( array_column( $rows, 'order_id' ) ) ), $cutoff );
			foreach ( $seeds as $id => $seed ) {
				if ( ! empty( $limited[ $id ] ) ) {
					$result[ $id ]['has_strong_with_event'] = false;
					$result[ $id ]['has_strong_adverse']    = false;
					$result[ $id ]['has_strong']            = false;
					$result[ $id ]['has_weak']              = false;
					$result[ $id ]['has_probable']          = false;
				}
				$result[ $id ]['index_complete'] = ! isset( $limited[ $id ] );
				if ( isset( $limited[ $id ] ) || $result[ $id ]['scope_limited'] ) {
					unset( $result[ $id ]['counts'] );
				}
			}
			return $result;
		} catch ( \Throwable $exception ) {
			return self::unavailable();
		}
	}

	/**
	 * Sample the first detail page in rank order, sharing the budget across source rows.
	 * Only surviving, individually authorized WooCommerce objects enter the result.
	 *
	 * @param array $groups Ranked detail page candidates by source order.
	 * @param array $excluded Excluded source and candidate pairs.
	 * @return array
	 */
	private static function indexed_profiles( array $groups, array $excluded ): array {
		$by_rank = array();
		foreach ( $groups as $source_id => $group ) {
			$position = 0;
			foreach ( $group as $id => $row ) {
				if ( 1 === (int) $row['eligible'] && ! isset( $excluded[ Records::pair_key( $source_id, $id ) ] ) ) {
					$by_rank[ $position++ ][] = $id;
				}
			}
		}
		$ids = array();
		foreach ( $by_rank as $rank ) {
			foreach ( $rank as $id ) {
				$ids[ $id ] = $id;
			}
			if ( count( $ids ) >= self::LIST_CANDIDATES ) {
				break;
			}
		}
		$orders   = OrderSource::load( array_slice( $ids, 0, self::LIST_CANDIDATES ) );
		$allowed  = array_filter( $orders, static fn( \WC_Order $order ): bool => current_user_can( 'edit_shop_order', $order->get_id() ) );
		$profiles = array();
		foreach ( $allowed as $id => $order ) {
			if ( 'yes' !== $order->get_meta( '_anonymized', true, 'edit' ) ) {
				$profiles[ $id ] = array(
					'profile'  => Normalizer::profile( $order ),
					'date'     => OrderSource::created( $order ),
					'status'   => $order->get_status( 'edit' ),
					'total'    => $order->get_total( 'edit' ),
					'currency' => $order->get_currency( 'edit' ),
				);
			}
		}
		return $profiles;
	}

	/**
	 * Skip lookups that cannot yield an earlier authorized order on this list.
	 *
	 * Keep all digests of a shared signal kind so native fan-out limits and
	 * confidence decisions remain identical for results in the visible scope.
	 *
	 * @param array $seeds Source orders with their signal digests.
	 * @param array $profiles Live candidate profiles.
	 * @return array
	 */
	private static function seeds_in_scope( array $seeds, array $profiles ): array {
		$earliest = array();
		foreach ( $profiles as $id => $candidate ) {
			$position = array( $candidate['date'], $id );
			foreach ( $candidate['tokens'] as $kind => $digests ) {
				foreach ( $digests as $digest ) {
					$earliest[ $kind ][ $digest ] = min( $position, $earliest[ $kind ][ $digest ] ?? $position );
				}
			}
		}
		foreach ( $seeds as $id => $seed ) {
			$before = array( $seed['before']['date'], $seed['before']['id'] );
			foreach ( $seed['tokens'] as $kind => $digests ) {
				$shared = array_intersect_key( $earliest[ $kind ] ?? array(), array_fill_keys( $digests, true ) );
				if ( ! $shared || min( $shared ) >= $before ) {
					unset( $seeds[ $id ]['tokens'][ $kind ] );
				}
			}
			if ( ! $seeds[ $id ]['tokens'] ) {
				unset( $seeds[ $id ] );
			}
		}
		return $seeds;
	}

	/**
	 * Report progress from the internal admin API.
	 *
	 * @return array|\WP_Error
	 */
	public static function progress(): array|\WP_Error {
		if ( ! self::operator() ) {
			return self::denied();
		}
		try {
			return Worker::status();
		} catch ( \Throwable $exception ) {
			return self::unavailable();
		}
	}

	/**
	 * Prepare a search boundary and keys for a loaded order.
	 *
	 * @param \WC_Order $order Source order.
	 * @param string    $key Site-specific key.
	 * @return array
	 */
	private static function seed( \WC_Order $order, string $key ): array {
		$profile = Normalizer::profile( $order );
		return array(
			'id'      => $order->get_id(),
			'profile' => $profile,
			'tokens'  => Normalizer::tokens( $profile, $key ),
			'before'  => array(
				'date' => OrderSource::created( $order ),
				'id'   => $order->get_id(),
			),
		);
	}

	/**
	 * Deduplicate bounded candidates and compare their UTC timestamps and IDs.
	 *
	 * @param array $rows Raw indexed rows.
	 * @param bool  $subsequent Sort chronologically when true.
	 * @return array
	 */
	private static function ranked( array $rows, bool $subsequent = false ): array {
		$unique = array_column( $rows, null, 'order_id' );
		uasort(
			$unique,
			static fn( array $a, array $b ): int => ( $subsequent ? 1 : -1 ) * ( array( $a['created_gmt'], (int) $a['order_id'] ) <=> array( $b['created_gmt'], (int) $b['order_id'] ) )
		);
		return $unique;
	}

	/**
	 * Mark signal kinds whose exact token ran into the fan-out cap.
	 *
	 * @param array $rows Raw indexed rows.
	 * @return int[]
	 */
	private static function frequent( array $rows ): array {
		$counts = array_count_values( array_column( $rows, 'branch' ) );
		$kinds  = array();
		foreach ( $rows as $row ) {
			if ( $counts[ $row['branch'] ] > self::PAGE_SIZE ) {
				$kinds[ (int) $row['kind'] ] = (int) $row['kind'];
			}
		}
		return array_values( $kinds );
	}

	/**
	 * Validate an internal cursor and reject reuse after a rebuild.
	 *
	 * @param array $before Proposed boundary.
	 * @param array $source Source order boundary.
	 * @param int   $generation Current index generation.
	 * @param bool  $subsequent Expected direction of traversal.
	 * @return bool
	 */
	private static function valid_cursor( array $before, array $source, int $generation, bool $subsequent ): bool {
		$date = $before['date'] ?? null;
		$id   = $before['id'] ?? null;
		$side = array( $date, $id ) <=> array( $source['date'], $source['id'] );
		return ( $before['generation'] ?? null ) === $generation && is_int( $id ) && $id > 0
			&& ( $before['subsequent'] ?? false ) === $subsequent
			&& is_string( $date ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $date )
			&& strtotime( $date . ' UTC' ) !== false && ( $subsequent ? $side > 0 : $side < 0 );
	}

	/**
	 * Apply the more restrictive of the requested and retained history windows.
	 *
	 * @param array $settings Site settings.
	 * @return string
	 */
	private static function cutoff( array $settings ): string {
		return max( Settings::cutoff( $settings['history_months'] ), Settings::cutoff( $settings['retention_months'] ) );
	}

	/**
	 * Check whether this identity is a store operator.
	 *
	 * @param int $account WordPress user ID in the order.
	 * @return bool
	 */
	private static function is_staff( int $account ): bool {
		return $account > 0 && user_can( $account, 'manage_woocommerce' );
	}

	/**
	 * Require store permissions even for internal accessors.
	 *
	 * @return bool
	 */
	public static function operator(): bool {
		return is_user_logged_in() && current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_orders' );
	}

	/**
	 * Return a generic response that does not reveal order existence.
	 *
	 * @return \WP_Error
	 */
	public static function denied(): \WP_Error {
		return new \WP_Error( 'custrefo_forbidden', __( 'You cannot view this customer history.', 'customer-reliability-for-woocommerce' ) );
	}

	/**
	 * Return an error without exposing SQL or customer identifiers.
	 *
	 * @return \WP_Error
	 */
	public static function unavailable(): \WP_Error {
		return new \WP_Error( 'custrefo_index_unavailable', __( 'Customer history is temporarily unavailable.', 'customer-reliability-for-woocommerce' ) );
	}
}
