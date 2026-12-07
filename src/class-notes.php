<?php
/**
 * Request-local pages of historical private notes and structured events.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Extends the authorized order page with a bounded page of its notes. */
final class Notes {

	private const NOTE_LIMIT = 40;

	/**
	 * Load one page of orders and one page of their private notes.
	 *
	 * Keep the same order cursor when following note_next. Use the order next
	 * cursor with a fresh note cursor when moving to another order page.
	 *
	 * @param int        $id Anchor order ID.
	 * @param int        $limit Maximum candidate orders.
	 * @param array|null $before_order Internal order cursor.
	 * @param int        $note_limit Maximum native notes considered.
	 * @param int|null   $before_note Internal comment ID cursor.
	 * @param bool       $subsequent Search orders placed after the anchor.
	 * @return array|\WP_Error
	 */
	public static function history( int $id, int $limit = 20, ?array $before_order = null, int $note_limit = self::NOTE_LIMIT, ?int $before_note = null, bool $subsequent = false ): array|\WP_Error {
		$history = History::page( $id, $limit, $before_order, $subsequent );
		if ( is_wp_error( $history ) ) {
			return $history;
		}
		if ( null !== $before_note && $before_note < 1 ) {
			return new \WP_Error( 'custrefo_stale_cursor', __( 'Reload the first page of customer history.', 'customer-reliability-for-woocommerce' ) );
		}

		try {
			$settings   = Settings::get();
			$confidence = array_column( array_merge( $history['strong'], $history['possible'] ), 'confidence', 'id' );
			$excluded   = Index::excluded( array_merge( array( $id ), array_keys( $confidence ) ) );
			if ( $excluded ) {
				$history['source_excluded'] = $history['source_excluded'] || in_array( $id, $excluded, true );
				$keep                       = static fn( array $order ): bool => ! $history['source_excluded'] && ! in_array( $order['id'], $excluded, true );
				$history['strong']          = array_values( array_filter( $history['strong'], $keep ) );
				$history['possible']        = array_values( array_filter( $history['possible'], $keep ) );
				$history['statuses']        = array_count_values( array_column( $history['strong'], 'status' ) );
			}
			$order_ids                   = $history['source_excluded'] ? array() : array_diff( array_keys( $confidence ), $excluded );
			$history['events_by_order']  = Records::events_for( $order_ids, $settings );
			$visible                     = array_intersect_key( array_column( array_merge( $history['strong'], $history['possible'] ), null, 'id' ), array_fill_keys( $order_ids, true ) );
			$history['refunds_by_order'] = Refunds::for_orders( $visible );
			$history['event_scope']      = 'authorized_orders_on_page';
			$history['note_scope']       = 'private_notes_on_order_and_note_page';
			$history['notes']            = array(
				'strong'   => array(),
				'probable' => array(),
				'possible' => array(),
			);
			$page                        = self::page( $order_ids, max( 1, min( self::NOTE_LIMIT, $note_limit ) ), $before_note );
			$history['note_more']        = $page['more'];
			$history['note_next']        = $page['next'];
			$cutoff                      = Settings::cutoff( $settings['note_origin_months'] );
			$patterns                    = null;
			foreach ( $page['rows'] as $row ) {
				$note_id = (int) $row['comment_ID'];
				$order   = (int) $row['comment_post_ID'];
				$origin  = NoteClassifier::classify( $page['meta'][ $note_id ] ?? array(), $row['comment_content'], $row['comment_date_gmt'], $cutoff, $patterns );
				if ( NoteClassifier::PUBLIC === $origin ) {
					continue;
				}
				$history['notes'][ $confidence[ $order ] ][] = array(
					'id'                => $note_id,
					'order_id'          => $order,
					'created_gmt'       => $row['comment_date_gmt'],
					'content'           => wp_kses_post( $row['comment_content'] ),
					'origin'            => $origin,
					'default_collapsed' => NoteClassifier::ROUTINE === $origin,
				);
			}
			return $history;
		} catch ( \Throwable $exception ) {
			return History::unavailable();
		}
	}

	/**
	 * Read native WooCommerce comments and only the three required metadata keys.
	 *
	 * The source is shared by HPOS and CPT. A read-only native-table query gives
	 * keyset pagination without priming persistent WordPress comment caches or
	 * depending on filters that widen a query. IDs come from History::page().
	 *
	 * @param int[]    $ids Individually authorized order IDs.
	 * @param int      $limit Maximum native records to examine.
	 * @param int|null $before Upper comment ID boundary.
	 * @return array
	 */
	private static function page( array $ids, int $limit, ?int $before ): array {
		global $wpdb;
		$result = array(
			'rows' => array(),
			'meta' => array(),
			'more' => false,
			'next' => null,
		);
		if ( ! $ids ) {
			return $result;
		}
		$list = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN list contains only cast integers.
		$rows = Database::rows( $wpdb->prepare( "SELECT comment_ID,comment_post_ID,comment_date_gmt,comment_content FROM %i WHERE comment_post_ID IN ($list) AND comment_type=%s AND comment_approved=%s AND (%d=0 OR comment_ID<%d) ORDER BY comment_ID DESC LIMIT %d", $wpdb->comments, 'order_note', '1', $before ?? 0, $before ?? 0, $limit + 1 ) );
		if ( ! $rows ) {
			return $result;
		}
		$result['more'] = count( $rows ) > $limit;
		$result['rows'] = array_slice( $rows, 0, $limit );
		if ( $result['more'] ) {
			$last           = end( $result['rows'] );
			$result['next'] = (int) $last['comment_ID'];
		}

		$notes = implode( ',', array_map( 'intval', array_column( $result['rows'], 'comment_ID' ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IN list contains only cast integers.
		$meta = Database::rows( $wpdb->prepare( "SELECT comment_id,meta_key,meta_value FROM %i WHERE comment_id IN ($notes) AND meta_key IN (%s,%s,%s)", $wpdb->commentmeta, 'is_customer_note', 'note_group', Resources::NOTE_ORIGIN ) );
		foreach ( $meta as $row ) {
			$key = strtolower( $row['meta_key'] );
			// A non-canonical visibility flag must not expose a customer note.
			$value = $key === $row['meta_key'] ? $row['meta_value'] : '';
			$result['meta'][ (int) $row['comment_id'] ][ $key ][] = $value;
		}
		return $result;
	}
}
