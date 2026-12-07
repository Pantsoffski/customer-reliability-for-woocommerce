<?php
/**
 * Structured order events and reversible pair exclusions.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Stores explicit operator decisions without copying source order data. */
final class Records {

	public const PAIR              = 'excluded_pair';
	public const DESCRIPTION_LIMIT = 1000;

	/**
	 * Read active event records on an editable, living order.
	 *
	 * @param int $id Order ID.
	 * @return array|\WP_Error
	 */
	public static function events( int $id ): array|\WP_Error {
		if ( ! History::operator() || $id < 1 || ! current_user_can( 'edit_shop_order', $id ) ) {
			return History::denied();
		}
		try {
			if ( ! self::active( wc_get_order( $id ) ) || Index::excluded( array( $id ) ) ) {
				return History::denied();
			}
			return self::events_for( array( $id ), Settings::get() )[ $id ] ?? array();
		} catch ( \Throwable $exception ) {
			return History::unavailable();
		}
	}

	/**
	 * Add an event if that code is not already active.
	 *
	 * @param int    $id Order ID.
	 * @param string $kind Event code.
	 * @param mixed  $description Optional private description. Must be a string.
	 * @return bool|\WP_Error Whether this operation changed a record.
	 */
	public static function add_event( int $id, string $kind, mixed $description = '' ): bool|\WP_Error {
		return is_string( $description ) ? self::write_event( $id, $kind, 'add', '', $description ) : self::invalid_description();
	}

	/**
	 * Correct an active event's code while preserving its registration date.
	 *
	 * @param int    $id Order ID.
	 * @param string $kind Current event code.
	 * @param string $replacement New event code.
	 * @param mixed  $description New text, or null to preserve the existing one.
	 * @return bool|\WP_Error Whether this operation changed a record.
	 */
	public static function change_event( int $id, string $kind, string $replacement, mixed $description = null ): bool|\WP_Error {
		return null === $description || is_string( $description )
			? self::write_event( $id, $kind, 'change', $replacement, $description )
			: self::invalid_description();
	}

	/**
	 * Remove an event.
	 *
	 * @param int    $id Order ID.
	 * @param string $kind Event code.
	 * @return bool|\WP_Error Whether this operation changed a record.
	 */
	public static function remove_event( int $id, string $kind ): bool|\WP_Error {
		return self::write_event( $id, $kind, 'remove' );
	}

	/**
	 * Exclude or restore the standard evaluation of exactly one editable pair.
	 *
	 * @param int  $first First order ID.
	 * @param int  $second Second order ID.
	 * @param bool $exclude True to exclude, false to restore.
	 * @return bool|\WP_Error Whether this operation changed a record.
	 */
	public static function set_pair_excluded( int $first, int $second, bool $exclude ): bool|\WP_Error {
		if ( $first === $second ) {
			return self::invalid();
		}
		$id      = min( $first, $second );
		$related = max( $first, $second );
		return self::mutate(
			array( $id, $related ),
			static function () use ( $id, $related, $exclude ): bool {
				if ( ! $exclude ) {
					return self::delete( $id, $related, self::PAIR );
				}
				return self::insert( $id, $related, self::PAIR, gmdate( 'Y-m-d H:i:s' ), Settings::cutoff( Settings::get()['correction_months'] ) );
			}
		);
	}

	/**
	 * Batch active events for IDs vetted by the calling history service.
	 *
	 * @internal
	 * @param int[] $ids Visible order IDs.
	 * @param array $settings Current site settings.
	 * @return array
	 */
	public static function events_for( array $ids, array $settings ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN list contains only cast integers.
		$rows = Database::rows( $wpdb->prepare( "SELECT r.order_id,r.kind,r.created_gmt,HEX(r.description) AS description FROM %i r LEFT JOIN %i x ON x.order_id=r.order_id AND x.phase=%d WHERE r.order_id IN ($list) AND r.related_order_id=0 AND r.created_gmt>=%s AND x.order_id IS NULL ORDER BY r.order_id,r.created_gmt,r.record_id", $wpdb->prefix . Resources::RECORDS, $wpdb->prefix . Resources::ORDERS, Index::EXCLUDED, Settings::cutoff( $settings['event_months'] ) ) );
		$data = array();
		foreach ( $rows as $row ) {
			$id                                     = (int) $row['order_id'];
			$kind                                   = $row['kind'];
			$data[ $id ][ $kind ]['code']           = $kind;
			$data[ $id ][ $kind ]['registered_gmt'] = $row['created_gmt'];
			$data[ $id ][ $kind ]['dates'][ $row['created_gmt'] ] = $row['created_gmt'];
			$data[ $id ][ $kind ]['description']                  = (string) hex2bin( (string) $row['description'] );
		}
		return array_map( 'array_values', $data );
	}

	/**
	 * Find authorized candidates with active events for a bounded list summary.
	 *
	 * @internal
	 * @param int[] $ids Candidate IDs already authorized by the list controller.
	 * @param array $settings Current site settings.
	 * @return array Map of candidate IDs with a recorded event.
	 */
	public static function event_presence( array $ids, array $settings ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN list contains only cast integers.
		$rows = Database::rows( $wpdb->prepare( "SELECT DISTINCT r.order_id FROM %i r LEFT JOIN %i x ON x.order_id=r.order_id AND x.phase=%d WHERE r.order_id IN ($list) AND r.related_order_id=0 AND r.created_gmt>=%s AND x.order_id IS NULL", $wpdb->prefix . Resources::RECORDS, $wpdb->prefix . Resources::ORDERS, Index::EXCLUDED, Settings::cutoff( $settings['event_months'] ) ) );
		return array_fill_keys( array_column( $rows, 'order_id' ), true );
	}

	/**
	 * Resolve pair exclusions for a bounded set of index candidates.
	 *
	 * @internal
	 * @param array $rows Raw bounded index rows.
	 * @param array $settings Current site settings.
	 * @return array Map of normalized pair keys.
	 */
	public static function exclusions( array $rows, array $settings ): array {
		global $wpdb;
		$pairs = array();
		foreach ( $rows as $row ) {
			$first                                      = (int) $row['source_id'];
			$second                                     = (int) $row['order_id'];
			$pairs[ self::pair_key( $first, $second ) ] = '(' . min( $first, $second ) . ',' . max( $first, $second ) . ')';
		}
		if ( ! $pairs ) {
			return array();
		}
		$list = implode( ',', $pairs );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN tuples contain cast integers only.
		$excluded = Database::rows( $wpdb->prepare( "SELECT order_id,related_order_id FROM %i WHERE kind=%s AND created_gmt>=%s AND (order_id,related_order_id) IN ($list)", $wpdb->prefix . Resources::RECORDS, self::PAIR, Settings::cutoff( $settings['correction_months'] ) ) );
		$result   = array();
		foreach ( $excluded as $pair ) {
			$result[ self::pair_key( (int) $pair['order_id'], (int) $pair['related_order_id'] ) ] = true;
		}
		return $result;
	}

	/**
	 * Get a normalized in-memory key for two order IDs.
	 *
	 * @param int $first First order ID.
	 * @param int $second Second order ID.
	 * @return string
	 */
	public static function pair_key( int $first, int $second ): string {
		return min( $first, $second ) . ':' . max( $first, $second );
	}

	/**
	 * Remove a subject order's records on either side of the relation.
	 *
	 * @internal
	 * @param int $id Order ID.
	 * @return bool Whether a record was removed.
	 */
	public static function erase( int $id ): bool {
		global $wpdb;
		return Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE order_id=%d OR related_order_id=%d', $wpdb->prefix . Resources::RECORDS, $id, $id ) ) > 0;
	}

	/**
	 * Count active corrections without reading another order's identity for export.
	 *
	 * @internal
	 * @param int   $id Subject order ID.
	 * @param array $settings Current site settings.
	 * @return int
	 */
	public static function correction_count( int $id, array $settings ): int {
		global $wpdb;
		$rows = Database::rows( $wpdb->prepare( 'SELECT COUNT(*) AS total FROM %i WHERE (order_id=%d OR related_order_id=%d) AND kind=%s AND created_gmt>=%s', $wpdb->prefix . Resources::RECORDS, $id, $id, self::PAIR, Settings::cutoff( $settings['correction_months'] ) ) );
		return (int) $rows[0]['total'];
	}

	/**
	 * Read one page of pair exclusions, vetting both orders before disclosure.
	 *
	 * @param int      $id Anchor order ID.
	 * @param int|null $before Internal record ID boundary.
	 * @return array|\WP_Error
	 */
	public static function excluded_pairs( int $id, ?int $before = null ): array|\WP_Error {
		global $wpdb;
		if ( ! History::operator() || $id < 1 || ! current_user_can( 'edit_shop_order', $id ) ) {
			return History::denied();
		}
		try {
			if ( ! self::active( wc_get_order( $id ) ) || Index::excluded( array( $id ) ) ) {
				return History::denied();
			}
			$rows     = Database::rows(
				$wpdb->prepare(
					'SELECT record_id,IF(order_id=%d,related_order_id,order_id) AS other_id,created_gmt
					FROM %i WHERE (order_id=%d OR related_order_id=%d) AND kind=%s AND created_gmt>=%s AND (%d=0 OR record_id<%d)
					ORDER BY record_id DESC LIMIT 21',
					$id,
					$wpdb->prefix . Resources::RECORDS,
					$id,
					$id,
					self::PAIR,
					Settings::cutoff( Settings::get()['correction_months'] ),
					$before ?? 0,
					$before ?? 0
				)
			);
			$page     = array_slice( $rows, 0, 20 );
			$ids      = array_map( 'intval', array_column( $page, 'other_id' ) );
			$excluded = array_fill_keys( Index::excluded( $ids ), true );
			$orders   = OrderSource::load( $ids );
			$pairs    = array();
			foreach ( $page as $row ) {
				$other = (int) $row['other_id'];
				$order = $orders[ $other ] ?? null;
				if ( isset( $excluded[ $other ] ) || ! self::active( $order ) || ! current_user_can( 'edit_shop_order', $other ) ) {
					continue;
				}
				$pairs[] = array(
					'id'          => $other,
					'edit_url'    => $order->get_edit_order_url(),
					'created_gmt' => $row['created_gmt'],
				);
			}
			return array(
				'pairs' => $pairs,
				'next'  => count( $rows ) > 20 ? (int) end( $page )['record_id'] : null,
			);
		} catch ( \Throwable $exception ) {
			return History::unavailable();
		}
	}

	/**
	 * Check whether editable order data can participate in new records.
	 *
	 * @param mixed $order Loaded WooCommerce object.
	 * @return bool
	 */
	public static function active( mixed $order ): bool {
		return OrderSource::eligible( $order ) && 'yes' !== $order->get_meta( '_anonymized', true, 'edit' );
	}

	/**
	 * Apply an event edit under the source-order lock.
	 *
	 * @param int         $id Order ID.
	 * @param string      $kind Existing or new code.
	 * @param string      $operation Add, change or remove.
	 * @param string      $replacement Corrected code.
	 * @param string|null $description Requested description, or null to preserve it.
	 * @return bool|\WP_Error
	 */
	private static function write_event( int $id, string $kind, string $operation, string $replacement = '', ?string $description = null ): bool|\WP_Error {
		if ( ! preg_match( '/\A[a-z][a-z0-9_:-]{0,63}\z/D', $kind ) || self::PAIR === $kind
			|| ( 'add' === $operation && ! EventCategories::get( $kind )['active'] )
			|| ( 'change' === $operation && $kind !== $replacement && ! EventCategories::get( $replacement )['active'] ) ) {
			return self::invalid();
		}
		if ( null !== $description ) {
			if ( strlen( $description ) > 4 * self::DESCRIPTION_LIMIT || ! mb_check_encoding( $description, 'UTF-8' ) ) {
				return self::invalid_description();
			}
			$description = str_replace( array( "\r\n", "\r" ), "\n", $description );
			if ( mb_strlen( $description, 'UTF-8' ) > self::DESCRIPTION_LIMIT || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $description ) ) {
				return self::invalid_description();
			}
			$description = sanitize_textarea_field( $description );
			if ( mb_strlen( $description, 'UTF-8' ) > self::DESCRIPTION_LIMIT ) {
				return self::invalid_description();
			}
			// Keep the SQL ASCII for WordPress table encoding checks while storing validated UTF-8.
			$description = bin2hex( $description );
		}
		return self::mutate(
			array( $id ),
			static function () use ( $id, $kind, $operation, $replacement, $description ): bool|\WP_Error {
				global $wpdb;
				if ( 'remove' === $operation ) {
					return self::delete( $id, 0, $kind );
				}
				$cutoff = Settings::cutoff( Settings::get()['event_months'] );
				$table  = $wpdb->prefix . Resources::RECORDS;
				$rows   = Database::rows( $wpdb->prepare( 'SELECT 1 FROM %i WHERE order_id=%d AND kind=%s AND related_order_id=0 AND created_gmt>=%s LIMIT 1', $table, $id, $kind, $cutoff ) );
				if ( 'add' === $operation ) {
					if ( $rows ) {
						return false;
					}
					self::delete( $id, 0, $kind );
					return Database::execute( $wpdb->prepare( 'INSERT INTO %i (order_id,kind,created_gmt,description) VALUES (%d,%s,%s,CONVERT(UNHEX(%s) USING utf8mb4))', $table, $id, $kind, gmdate( 'Y-m-d H:i:s' ), $description ?? '' ) ) > 0;
				}
				if ( ! $rows || ( $kind === $replacement && null === $description ) ) {
					return false;
				}
				if ( $kind !== $replacement ) {
					if ( Database::rows( $wpdb->prepare( 'SELECT 1 FROM %i WHERE order_id=%d AND kind=%s AND related_order_id=0 AND created_gmt>=%s LIMIT 1', $table, $id, $replacement, $cutoff ) ) ) {
						return new \WP_Error( 'custrefo_event_conflict', __( 'That category is already recorded for this order. Edit the existing event or choose another category.', 'customer-reliability-for-woocommerce' ) );
					}
					self::delete( $id, 0, $replacement );
				}
				// Keep every active occurrence and its independent registration date.
				return Database::execute( $wpdb->prepare( 'UPDATE %i SET kind=%s,description=IF(%d, CONVERT(UNHEX(%s) USING utf8mb4), description) WHERE order_id=%d AND kind=%s AND related_order_id=0 AND created_gmt>=%s', $table, $replacement, (int) ( null !== $description ), $description ?? '', $id, $kind, $cutoff ) ) > 0;
			}
		);
	}

	/**
	 * Serialize an operator edit with index publication and privacy exclusion.
	 *
	 * @param int[]    $ids Distinct order IDs in increasing order.
	 * @param callable $operation Record mutation.
	 * @return bool|\WP_Error
	 */
	private static function mutate( array $ids, callable $operation ): bool|\WP_Error {
		if ( ! History::operator() ) {
			return History::denied();
		}
		foreach ( $ids as $id ) {
			if ( $id < 1 || ! current_user_can( 'edit_shop_order', $id ) ) {
				return History::denied();
			}
		}
		try {
			if ( (int) get_option( Resources::SCHEMA ) !== Schema::VERSION ) {
				return History::unavailable();
			}
			$revisions = array();
			foreach ( $ids as $id ) {
				$projection = Index::claim( $id );
				if ( ! self::active( wc_get_order( $id ) ) || Index::EXCLUDED === (int) $projection['phase'] ) {
					return History::denied();
				}
				$revisions[ $id ] = $projection['revision'];
			}
			return Database::transaction(
				static function () use ( $revisions, $operation ): bool|\WP_Error {
					foreach ( $revisions as $id => $revision ) {
						$current = Index::projection( $id, true );
						if ( ! $current || $revision !== $current['revision'] || Index::EXCLUDED === (int) $current['phase'] ) {
							return History::unavailable();
						}
					}
					return $operation();
				}
			);
		} catch ( \Throwable $exception ) {
			return History::unavailable();
		}
	}

	/**
	 * Insert a unique record, restarting the clock only for expired data.
	 *
	 * @param int    $id Order ID.
	 * @param int    $related Other order ID, or zero.
	 * @param string $kind Record code.
	 * @param string $date Registration time in UTC.
	 * @param string $cutoff Earliest active date.
	 * @return bool
	 */
	private static function insert( int $id, int $related, string $kind, string $date, string $cutoff ): bool {
		global $wpdb;
		return Database::execute( $wpdb->prepare( 'INSERT INTO %i (order_id,related_order_id,kind,created_gmt) VALUES (%d,%d,%s,%s) ON DUPLICATE KEY UPDATE created_gmt=IF(created_gmt<%s,VALUES(created_gmt),created_gmt)', $wpdb->prefix . Resources::RECORDS, $id, $related, $kind, $date, $cutoff ) ) > 0;
	}

	/**
	 * Delete an exact record.
	 *
	 * @param int    $id Order ID.
	 * @param int    $related Other order ID, or zero.
	 * @param string $kind Record code.
	 * @return bool
	 */
	private static function delete( int $id, int $related, string $kind ): bool {
		global $wpdb;
		return Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE order_id=%d AND kind=%s AND related_order_id=%d', $wpdb->prefix . Resources::RECORDS, $id, $kind, $related ) ) > 0;
	}

	/**
	 * Return an error for an invalid code or pair.
	 *
	 * @return \WP_Error
	 */
	private static function invalid(): \WP_Error {
		return new \WP_Error( 'custrefo_invalid_record', __( 'Choose a supported event or two distinct orders.', 'customer-reliability-for-woocommerce' ) );
	}

	/**
	 * Return the common validation error without echoing private text.
	 *
	 * @internal Used by the records writer and its AJAX transport.
	 * @return \WP_Error
	 */
	public static function invalid_description(): \WP_Error {
		return new \WP_Error( 'custrefo_invalid_record', __( 'Enter a plain-text description with up to 1,000 Unicode characters.', 'customer-reliability-for-woocommerce' ) );
	}
}
