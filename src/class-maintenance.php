<?php
/**
 * Retention and orphan cleanup for CRW-owned records and markers.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Reconciles bounded pages under the existing per-site worker lock. */
final class Maintenance {

	private const BATCH = 40;

	/**
	 * Run one bounded pass through both resources.
	 *
	 * @param array $settings Current retention settings.
	 * @param float $deadline Existing worker time budget.
	 */
	public static function tick( array $settings, float $deadline ): void {
		global $wpdb;
		$table = $wpdb->prefix . Resources::RECORDS;
		$state = (array) get_option( Resources::MAINTENANCE, array() );

		if ( $settings['event_months'] && microtime( true ) < $deadline ) {
			Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE related_order_id=0 AND created_gmt<%s ORDER BY created_gmt,record_id LIMIT %d', $table, Settings::cutoff( $settings['event_months'] ), self::BATCH ) );
		}
		if ( $settings['correction_months'] && microtime( true ) < $deadline ) {
			Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE kind=%s AND created_gmt<%s ORDER BY created_gmt,record_id LIMIT %d', $table, Records::PAIR, Settings::cutoff( $settings['correction_months'] ), self::BATCH ) );
		}

		if ( microtime( true ) < $deadline ) {
			$records = Database::rows( $wpdb->prepare( 'SELECT record_id,order_id,related_order_id FROM %i WHERE record_id>%d ORDER BY record_id LIMIT %d', $table, (int) ( $state['record'] ?? 0 ), self::BATCH ) );
			$ids     = array_merge( array_column( $records, 'order_id' ), array_column( $records, 'related_order_id' ) );
			$stale   = self::stale_orders( $ids );
			foreach ( $records as $record ) {
				if ( isset( $stale[ $record['order_id'] ] ) || isset( $stale[ $record['related_order_id'] ] ) ) {
					Database::execute( $wpdb->prepare( 'DELETE FROM %i WHERE record_id=%d', $table, (int) $record['record_id'] ) );
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$state['record'] = (int) $record['record_id'];
			}
			if ( ! $records ) {
				$state['record'] = 0;
			}
		}
		if ( microtime( true ) < $deadline ) {
			$markers = self::markers( (int) ( $state['marker'] ?? 0 ) );
			$stale   = self::stale_orders( array_column( $markers, 'comment_post_ID' ) );
			$cutoff  = Settings::cutoff( $settings['note_origin_months'] );
			foreach ( $markers as $marker ) {
				if ( isset( $stale[ $marker['comment_post_ID'] ] ) || ( $settings['note_origin_months'] && $marker['comment_date_gmt'] < $cutoff ) ) {
					self::remove_marker( (int) $marker['meta_id'] );
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$state['marker'] = (int) $marker['meta_id'];
			}
			if ( ! $markers ) {
				$state['marker'] = 0;
			}
		}
		if ( $state ) {
			update_option( Resources::MAINTENANCE, $state, false );
		}
	}

	/**
	 * Remove only the CRW marker from owned order notes, via WordPress meta APIs.
	 *
	 * @param int  $id Order ID.
	 * @param bool $all Finish all batches for an explicit privacy request.
	 * @return bool Whether a marker was removed.
	 */
	public static function erase_markers( int $id, bool $all = false ): bool {
		$removed = false;
		do {
			$markers = self::markers( 0, $id );
			foreach ( $markers as $marker ) {
				self::remove_marker( (int) $marker['meta_id'] );
				$removed = true;
			}
			$length = count( $markers );
		} while ( $all && self::BATCH === $length );
		return $removed;
	}

	/**
	 * Count retained markers on this one subject's native order notes.
	 *
	 * @param int    $id Order ID.
	 * @param string $cutoff Earliest retained note date.
	 * @return int
	 */
	public static function marker_count( int $id, string $cutoff ): int {
		global $wpdb;
		$rows = Database::rows( $wpdb->prepare( 'SELECT COUNT(DISTINCT c.comment_ID) AS total FROM %i c JOIN %i m ON m.comment_id=c.comment_ID WHERE c.comment_post_ID=%d AND c.comment_type=%s AND c.comment_date_gmt>=%s AND m.meta_key=%s AND BINARY m.meta_key=%s AND m.meta_value=%s', $wpdb->comments, $wpdb->commentmeta, $id, 'order_note', $cutoff, Resources::NOTE_ORIGIN, Resources::NOTE_ORIGIN, NoteOrigin::NATIVE ) );
		return (int) $rows[0]['total'];
	}

	/**
	 * Identify missing, anonymized or explicitly erased native orders.
	 *
	 * @param array $ids Order ID values from bounded record pages.
	 * @return array Map of stale order IDs.
	 */
	private static function stale_orders( array $ids ): array {
		$ids    = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$stale  = array_fill_keys( Index::excluded( $ids ), true );
		$orders = OrderSource::load( $ids );
		foreach ( $ids as $id ) {
			if ( isset( $stale[ $id ] ) ) {
				continue;
			}
			// A trashed or technically staged order may still exist and can be restored.
			$order = $orders[ $id ] ?? wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() || 'yes' === $order->get_meta( '_anonymized', true, 'edit' ) ) {
				$stale[ $id ] = true;
			}
		}
		return $stale;
	}

	/**
	 * Read a bounded set of exact CRW metadata IDs.
	 *
	 * @param int $after Lower metadata ID boundary.
	 * @param int $order Optional single order restriction.
	 * @return array
	 */
	private static function markers( int $after, int $order = 0 ): array {
		global $wpdb;
		return Database::rows( $wpdb->prepare( 'SELECT m.meta_id,c.comment_post_ID,c.comment_date_gmt FROM %i m JOIN %i c ON c.comment_ID=m.comment_id WHERE m.meta_key=%s AND BINARY m.meta_key=%s AND m.meta_id>%d AND c.comment_type=%s AND (%d=0 OR c.comment_post_ID=%d) ORDER BY m.meta_id LIMIT %d', $wpdb->commentmeta, $wpdb->comments, Resources::NOTE_ORIGIN, Resources::NOTE_ORIGIN, $after, 'order_note', $order, $order, self::BATCH ) );
	}

	/**
	 * Remove one marker and invalidate its native cache entry.
	 *
	 * @param int $id Comment metadata ID.
	 * @throws \RuntimeException When a still-present marker could not be removed.
	 */
	private static function remove_marker( int $id ): void {
		$meta = get_metadata_by_mid( 'comment', $id );
		if ( $meta && Resources::NOTE_ORIGIN === $meta->meta_key && ! delete_metadata_by_mid( 'comment', $id ) && get_metadata_by_mid( 'comment', $id ) ) {
			throw new \RuntimeException( 'CRW comment metadata cleanup failed.' );
		}
	}
}
