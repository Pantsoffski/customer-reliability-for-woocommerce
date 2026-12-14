<?php
/**
 * Resumable background indexing.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use CustomerReliabilityForWooCommerce\Identity\Normalizer;

defined( 'ABSPATH' ) || exit;

/** Bounded worker shared by WP-Cron and local maintenance callers. */
final class Worker {

	public const BATCH_SIZE = 100;
	public const MAX_BATCH  = 400;
	private const CHUNK     = 16;

	/**
	 * Return the site's key without using a shared or fallback key.
	 *
	 * @throws \RuntimeException When the site key is absent or invalid.
	 * @return string
	 */
	public static function key(): string {
		$key = get_option( Resources::KEY, '' );
		if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
			throw new \RuntimeException( 'CRW is missing its site key.' );
		}
		return $key;
	}

	/**
	 * Validate the generation independently of the size of the pending queue.
	 *
	 * @param array $state Persisted checkpoint.
	 * @param int   $months Current retention window.
	 * @return int Zero when no generation is usable.
	 */
	public static function generation( array $state, int $months ): int {
		return ! empty( $state['generation'] ) && ! get_option( Resources::PAUSED ) && ! get_option( Resources::REPAIR )
			&& ( $state['signature'] ?? '' ) === OrderSource::signature( $months, self::key() )
			? (int) $state['generation'] : 0;
	}

	/**
	 * Check progress and completeness for consumers of the index.
	 *
	 * @param bool $details Include site-wide progress for the admin screens.
	 * @return array
	 */
	public static function status( bool $details = false ): array {
		$state      = (array) get_option( Resources::STATE, array() );
		$months     = Settings::get()['retention_months'];
		$failure    = get_option( Resources::WORKER_ERROR );
		$failed     = (bool) $failure;
		$generation = self::generation( $state, $months );
		$usable     = $generation > 0;
		$finished   = $usable && ! empty( $state['finished'] );
		$updates    = $finished && (bool) Index::dirty( 1 );

		$result = array(
			'generation'       => $generation,
			'history_complete' => $finished,
			'updating'         => $updates,
			'rebuilding'       => ! $finished && ( $generation > 1 || ( ! $usable && ! empty( $state['generation'] ) ) ),
			'complete'         => $finished && ! $failed && ! $updates,
			'worker_error'     => $failed,
			'checked_orders'   => $usable ? (int) $state['checked'] : 0,
			'cursor'           => $usable ? (int) $state['cursor'] : 0,
			'high_water'       => $usable ? (int) $state['high_water'] : 0,
			'retention_months' => $months,
		);
		if ( ! $details ) {
			return $result;
		}

		$last    = (int) ( $state['activity'] ?? $state['finished'] ?? 0 );
		$next    = wp_next_scheduled( Resources::TICK );
		$due     = max( (int) $next, (int) ( $failure['retry_at'] ?? 0 ) );
		$checked = $result['checked_orders'];
		$total   = $usable && ( ! empty( $state['finished'] ) || (int) get_option( Resources::SCOPE_CHANGED ) !== $generation )
			? ( $state['total'] ?? null ) : null;
		$phase   = match ( true ) {
			$result['complete'] => 'complete',
			$failed && (int) ( $failure['attempts'] ?? 3 ) >= 3 => 'error',
			self::running() => $updates ? 'updating' : 'running',
			! $next || $due < time() - 3 * MINUTE_IN_SECONDS => 'delayed',
			$updates => 'updating',
			! $usable => 'preparing',
			default => 'waiting',
		};
		return $result + array(
			'total'    => null !== $total && $total >= $checked ? (int) $total : null,
			'indexed'  => $usable ? ( $state['indexed'] ?? null ) : null,
			'skipped'  => $usable ? ( $state['skipped'] ?? null ) : null,
			'retry'    => $usable ? (int) ( $state['retry'] ?? 0 ) : 0,
			'activity' => $last,
			'phase'    => $phase,
		);
	}

	/** Check whether a worker currently holds the site's lock. */
	private static function running(): bool {
		global $wpdb;
		$rows = Database::rows( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s) AS owner', Resources::lock_name() ) );
		return ! empty( $rows[0]['owner'] );
	}

	/**
	 * Discard the original total when a native write can change the active range.
	 *
	 * @param int $id Saved order ID.
	 */
	public static function scope_changed( int $id ): void {
		$state      = (array) get_option( Resources::STATE, array() );
		$generation = (int) ( $state['generation'] ?? 0 );
		if ( $generation && empty( $state['finished'] ) && $id <= ( $state['high_water'] ?? 0 )
			&& (int) get_option( Resources::SCOPE_CHANGED ) !== $generation ) {
			update_option( Resources::SCOPE_CHANGED, $generation, false );
		}
	}

	/**
	 * Request a complete rebuild without waiting for the worker.
	 *
	 * @return bool|\WP_Error
	 */
	public static function rebuild(): bool|\WP_Error {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new \WP_Error( 'custrefo_forbidden', __( 'You cannot rebuild the customer history index.', 'customer-reliability-for-woocommerce' ) );
		}
		return self::request_rebuild();
	}

	/**
	 * Persist a unique repair request. A concurrent worker consumes its own copy.
	 *
	 * @return bool
	 */
	public static function request_rebuild(): bool {
		try {
			return update_option( Resources::REPAIR, wp_generate_uuid4(), false );
		} catch ( \Throwable $exception ) {
			return false;
		}
	}

	/**
	 * Process one bounded batch.
	 *
	 * @param int  $limit Combined order budget in this invocation.
	 * @param bool $scheduled Use the adaptive time budget and retry backoff.
	 * @throws \Throwable When an immediate maintenance call fails.
	 * @return bool True if this worker acquired the lock and advanced or checked the index.
	 */
	public static function tick( int $limit = self::BATCH_SIZE, bool $scheduled = false ): bool {
		if ( (int) get_option( Resources::SCHEMA ) !== Schema::VERSION || get_option( Resources::PAUSED ) || ! Resources::acquire() ) {
			return false;
		}
		try {
			$failure = get_option( Resources::WORKER_ERROR );
			if ( $scheduled && ( $failure['retry_at'] ?? 0 ) > time() ) {
				return false;
			}
			try {
				self::run( max( 1, min( $scheduled ? self::MAX_BATCH : self::BATCH_SIZE, $limit ) ), $scheduled ? 2.5 : 1.5 );
			} catch ( \Throwable $exception ) {
				if ( ! $scheduled ) {
					throw $exception;
				}
				$attempts = min( 8, (int) ( $failure['attempts'] ?? 0 ) + 1 );
				update_option(
					Resources::WORKER_ERROR,
					array(
						'attempts' => $attempts,
						'retry_at' => time() + min( 15 * MINUTE_IN_SECONDS, MINUTE_IN_SECONDS * ( 2 ** ( $attempts - 1 ) ) ),
					),
					false
				);
				return false;
			}
			if ( $failure ) {
				delete_option( Resources::WORKER_ERROR );
			}
			return true;
		} finally {
			Resources::release();
		}
	}

	/**
	 * Advance historical and pending work with a wall time budget.
	 *
	 * @param int   $limit Combined order budget.
	 * @param float $budget Time budget in seconds.
	 */
	private static function run( int $limit, float $budget ): void {
		$deadline  = microtime( true ) + $budget;
		$key       = self::key();
		$settings  = Settings::get();
		$months    = $settings['retention_months'];
		$cutoff    = Settings::cutoff( $months );
		$signature = OrderSource::signature( $months, $key );
		$state     = (array) get_option( Resources::STATE, array() );
		$repair    = get_option( Resources::REPAIR );
		$reconcile = ( $state['finished'] ?? 0 ) && time() - (int) $state['finished'] >= 30 * DAY_IN_SECONDS;

		if ( $repair || ( $state['signature'] ?? '' ) !== $signature || $reconcile ) {
			$state = array(
				'generation' => (int) ( $state['generation'] ?? 0 ) + 1,
				'signature'  => $signature,
				'high_water' => OrderSource::high_water( $cutoff ),
				'cursor'     => 0,
				'checked'    => 0,
				'indexed'    => 0,
				'skipped'    => 0,
				'total'      => null,
				'activity'   => time(),
				'cutoff'     => $cutoff,
				'finished'   => 0,
				'repair'     => $repair,
			);
			self::save_state( $state );
			if ( $repair ) {
				self::acknowledge_repair( $repair );
			}
			// A count is useful only at the start. Processing can continue if the store cannot provide it.
			try {
				$state['total'] = OrderSource::count_range( $state['high_water'], $cutoff );
			} catch ( \Throwable $exception ) {
				$state['total'] = null;
			}
			self::save_state( $state );
		}

		// Reserve time for both maintenance paths. Give the historical cursor first
		// use of half the pass when writes compete with it, otherwise the full pass.
		$work_end = $deadline - 0.25;
		if ( ! $state['finished'] ) {
			$shared  = $limit > self::CHUNK && Index::dirty( 1 );
			$checked = $state['checked'];
			self::history( $state, $shared ? (int) ceil( $limit / 2 ) : $limit, $shared ? $work_end - $budget * 0.4 : $work_end, $cutoff, $key );
			$limit -= $state['checked'] - $checked;
		}
		if ( self::updates( $limit, $work_end, $state['generation'], $cutoff, $key ) ) {
			$state['activity'] = time();
			self::save_state( $state );
		}

		if ( microtime( true ) < $deadline - 0.1 ) {
			Maintenance::tick( $settings, $deadline - 0.1 );
		}
		if ( microtime( true ) < $deadline ) {
			Index::purge( $state['finished'] ? $state['generation'] : 0, $cutoff, $deadline );
		}
	}

	/**
	 * Consume multiple small batches without retrying a contested row in a loop.
	 *
	 * @param int    $limit Remaining order budget.
	 * @param float  $deadline Work deadline.
	 * @param int    $generation Active generation.
	 * @param string $cutoff Retention boundary.
	 * @param string $key HMAC key.
	 * @return bool Whether a row was attempted.
	 */
	private static function updates( int $limit, float $deadline, int $generation, string $cutoff, string $key ): bool {
		$after = 0;
		while ( $limit > 0 && microtime( true ) < $deadline ) {
			$size = min( $limit, self::CHUNK );
			$rows = Index::pending( $size, $after );
			if ( ! $rows ) {
				break;
			}
			OrderSource::refresh( array_keys( $rows ) );
			$orders = OrderSource::load( array_keys( $rows ) );
			foreach ( $rows as $id => $row ) {
				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
				self::publish( $id, $row, $orders[ $id ] ?? wc_get_order( $id ), $generation, $cutoff, $key );
				$after = $id;
				--$limit;
			}
			if ( count( $rows ) < $size ) {
				break;
			}
		}
		return $after > 0;
	}

	/**
	 * Checkpoint small hydrated batches against the actual remaining time.
	 *
	 * @param array  $state Current generation.
	 * @param int    $limit Remaining historical work budget.
	 * @param float  $deadline Work deadline.
	 * @param string $cutoff Current retention boundary.
	 * @param string $key HMAC key.
	 * @throws \Throwable When an order cannot be published.
	 */
	private static function history( array &$state, int $limit, float $deadline, string $cutoff, string $key ): void {
		$scope = $state['cutoff'] ?? $cutoff;
		while ( $limit > 0 && microtime( true ) < $deadline - 0.15 ) {
			$chunk          = min( $limit, self::CHUNK );
			$ids            = OrderSource::query_ids( $state['cursor'], $state['high_water'], $chunk, $scope );
			$state['retry'] = 0;
			if ( $ids ) {
				$rows = Index::claim_batch( $ids );
				OrderSource::refresh( array_keys( array_filter( $rows, static fn( array $row ): bool => Index::DIRTY === (int) $row['phase'] ) ) );
				$orders = OrderSource::load( $ids );
				foreach ( $ids as $id ) {
					if ( microtime( true ) >= $deadline - 0.15 ) {
						break;
					}
					try {
						$outcome = self::publish( $id, $rows[ $id ] ?? array(), $orders[ $id ] ?? null, $state['generation'], $cutoff, $key );
					} catch ( \Throwable $exception ) {
						$state['retry']    = 1;
						$state['activity'] = time();
						self::save_state( $state );
						throw $exception;
					}
					if ( 'retry' === $outcome ) {
						$state['retry'] = 1;
						break;
					}
					if ( isset( $state[ $outcome ] ) ) {
						++$state[ $outcome ];
					}
					$state['cursor'] = $id;
					++$state['checked'];
					--$limit;
				}
			}
			$state['activity'] = time();
			if ( ! $ids || ( end( $ids ) === $state['cursor'] && ( count( $ids ) < $chunk || $state['cursor'] >= $state['high_water'] ) ) ) {
				$state['finished'] = time();
				$state['total']    = $state['checked'];
			}
			self::save_state( $state );
			if ( $state['finished'] || $state['retry'] ) {
				return;
			}
		}
	}

	/**
	 * Publish one fenced order and classify the outcome for the historical cursor.
	 *
	 * @param int                  $id Order ID.
	 * @param array                $row Captured projection.
	 * @param \WC_Order|null|false $order Native snapshot.
	 * @param int                  $generation Current generation.
	 * @param string               $cutoff Retention boundary.
	 * @param string               $key Site key.
	 * @return string
	 */
	private static function publish( int $id, array $row, mixed $order, int $generation, string $cutoff, string $key ): string {
		if ( ! $row ) {
			return 'retry';
		}
		if ( Index::EXCLUDED === (int) $row['phase'] ) {
			Index::erase_excluded_tokens( $id );
			return 'skipped';
		}
		$created = OrderSource::eligible( $order ) && 'yes' !== $order->get_meta( '_anonymized', true, 'edit' ) ? OrderSource::created( $order ) : '';
		$created = $created >= $cutoff ? $created : '';
		$tokens  = '' !== $created ? Normalizer::tokens( Normalizer::profile( $order ), $key ) : array();
		if ( ! Index::publish( $id, $row['revision'], $generation, $created, $tokens ) ) {
			return 'retry';
		}
		return '' !== $created ? 'indexed' : 'skipped';
	}

	/**
	 * Checkpoint the progress independently of the order transactions.
	 *
	 * @param array $state Cursor and generation state.
	 * @throws \RuntimeException When the checkpoint cannot be saved.
	 */
	private static function save_state( array $state ): void {
		if ( ! update_option( Resources::STATE, $state, false ) && get_option( Resources::STATE ) !== $state ) {
			throw new \RuntimeException( 'CRW could not save its index checkpoint.' );
		}
	}

	/**
	 * Remove only the request consumed by this pass.
	 *
	 * @param mixed $repair The exact option value read when starting the pass.
	 */
	private static function acknowledge_repair( mixed $repair ): void {
		global $wpdb;
		Database::execute(
			$wpdb->prepare( 'DELETE FROM %i WHERE option_name=%s AND option_value=%s', $wpdb->options, Resources::REPAIR, maybe_serialize( $repair ) )
		);
		wp_cache_delete( Resources::REPAIR, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
