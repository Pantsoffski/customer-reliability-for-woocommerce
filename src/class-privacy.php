<?php
/**
 * WordPress export and erasure for the site's derived order data.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use CustomerReliabilityForWooCommerce\Identity\Normalizer;

defined( 'ABSPATH' ) || exit;

/** Resolves data subjects using native orders and exact account or guest email. */
final class Privacy {

	private const SLUG = 'customer-reliability-for-woocommerce';
	private const SIZE = 10;

	/**
	 * Register the WordPress personal data exporter.
	 *
	 * @param array $exporters Registered exporter definitions.
	 * @return array
	 */
	public static function exporters( array $exporters ): array {
		$exporters[ self::SLUG ] = array(
			'exporter_friendly_name' => __( 'Customer Reliability for WooCommerce', 'customer-reliability-for-woocommerce' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register before WooCommerce's order eraser can remove the email or account.
	 *
	 * @param array $erasers Registered eraser definitions.
	 * @return array
	 */
	public static function erasers( array $erasers ): array {
		return array(
			self::SLUG => array(
				'eraser_friendly_name' => __( 'Customer Reliability for WooCommerce', 'customer-reliability-for-woocommerce' ),
				'callback'             => array( self::class, 'erase' ),
			),
		) + $erasers;
	}

	/**
	 * Export only the CRW data about orders owned by the requested subject.
	 *
	 * @param string $email Confirmed data subject email.
	 * @param int    $page Requested page.
	 * @return array|\WP_Error
	 */
	public static function export( string $email, int $page = 1 ): array|\WP_Error {
		if ( ! current_user_can( 'export_others_personal_data' ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		try {
			return self::export_orders( $email, $page );
		} catch ( \Throwable $exception ) {
			return History::unavailable();
		}
	}

	/**
	 * Build one authorized page for WordPress' export handler.
	 *
	 * @param string $email Confirmed data subject email.
	 * @param int    $page Requested page.
	 * @return array
	 */
	private static function export_orders( string $email, int $page ): array {
		$selection = self::orders( $email, $page );
		$orders    = $selection['ids'];
		$settings  = Settings::get();
		$excluded  = Index::excluded( $orders );
		$events    = Records::events_for( array_diff( $orders, $excluded ), $settings );
		$data      = array();

		foreach ( $orders as $id ) {
			$fields = array();
			if ( in_array( $id, $excluded, true ) ) {
				$fields[] = self::field( __( 'Privacy exclusion', 'customer-reliability-for-woocommerce' ), __( 'Active', 'customer-reliability-for-woocommerce' ) );
			} else {
				foreach ( $events[ $id ] ?? array() as $event ) {
					foreach ( $event['dates'] as $date ) {
						$fields[] = self::field( __( 'Recorded order event', 'customer-reliability-for-woocommerce' ), $event['code'] . ' · ' . $date . ' UTC' );
					}
					if ( '' !== $event['description'] ) {
						$fields[] = self::field( __( 'Event description', 'customer-reliability-for-woocommerce' ), nl2br( esc_html( $event['description'] ) ) );
					}
				}
				$pairs   = Records::correction_count( $id, $settings );
				$markers = Maintenance::marker_count( $id, Settings::cutoff( $settings['note_origin_months'] ) );
				if ( $pairs ) {
					$fields[] = self::field( __( 'Manual pair exclusions involving this order', 'customer-reliability-for-woocommerce' ), (string) $pairs );
				}
				if ( $markers ) {
					$fields[] = self::field( __( 'Private order notes with recorded provenance', 'customer-reliability-for-woocommerce' ), (string) $markers );
				}
				$projection = Index::projection( $id );
				if ( $projection && Index::READY === (int) $projection['phase'] && $projection['created_gmt'] >= Settings::cutoff( $settings['retention_months'] ) ) {
					$fields[] = self::field( __( 'Order included in the customer reliability index', 'customer-reliability-for-woocommerce' ), __( 'Yes', 'customer-reliability-for-woocommerce' ) );
				}
			}
			if ( $fields ) {
				array_unshift( $fields, self::field( __( 'Order ID', 'customer-reliability-for-woocommerce' ), (string) $id ) );
				$data[] = array(
					'group_id'    => self::SLUG,
					'group_label' => __( 'Customer Reliability for WooCommerce', 'customer-reliability-for-woocommerce' ),
					'item_id'     => 'custrefo-order-' . $id,
					'data'        => $fields,
				);
			}
		}
		return array(
			'data' => $data,
			'done' => $selection['done'],
		);
	}

	/**
	 * Erase derived data while leaving native order retention to WooCommerce.
	 *
	 * @param string $email Confirmed data subject email.
	 * @param int    $page Requested page.
	 * @return array|\WP_Error
	 */
	public static function erase( string $email, int $page = 1 ): array|\WP_Error {
		$result = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! current_user_can( 'erase_others_personal_data' ) || ! current_user_can( 'delete_users' ) ) {
			return $result;
		}
		try {
			$selection      = self::orders( $email, $page );
			$result['done'] = $selection['done'];
			foreach ( $selection['ids'] as $id ) {
				$removed                  = self::erase_order( $id, true );
				$result['items_removed']  = $removed || $result['items_removed'];
				$result['items_retained'] = true;
			}
		} catch ( \Throwable $exception ) {
			return History::unavailable();
		}
		if ( $result['items_retained'] ) {
			$result['messages'][] = __( 'A minimal order ID exclusion is retained to keep erased order data from being indexed again.', 'customer-reliability-for-woocommerce' );
		}
		return $result;
	}

	/**
	 * Set the erasure fence before purging records and comment provenance.
	 *
	 * @internal
	 * @param int  $id Order ID given by a trusted WooCommerce or privacy callback.
	 * @param bool $all Finish all metadata batches synchronously.
	 * @return bool Whether derived data was removed.
	 */
	public static function erase_order( int $id, bool $all = false ): bool {
		$projection = Index::projection( $id );
		$removed    = $projection && Index::EXCLUDED !== (int) $projection['phase'];
		Index::exclude( $id );
		if ( (int) get_option( Resources::SCHEMA ) === Schema::VERSION ) {
			$records = Records::erase( $id );
			$markers = Maintenance::erase_markers( $id, $all );
			$removed = $removed || $records || $markers;
		}
		return $removed;
	}

	/**
	 * Use WooCommerce's native customer selector, then verify every source owner.
	 *
	 * Erasure does not change order ownership. The stable native page therefore
	 * works even when the previous page's CRW records have already disappeared.
	 *
	 * @param string $email Request email.
	 * @param int    $page Native API page.
	 * @return array
	 */
	private static function orders( string $email, int $page ): array {
		$email = Normalizer::email( $email );
		if ( '' === $email || (int) get_option( Resources::SCHEMA ) !== Schema::VERSION ) {
			return array(
				'ids'  => array(),
				'done' => true,
			);
		}
		$user     = get_user_by( 'email', $email );
		$account  = $user ? (int) $user->ID : 0;
		$customer = $account ? array( $email, $account ) : array( $email );
		$orders   = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'status'   => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash', 'wc-checkout-draft', 'checkout-draft', 'draft', 'pending', 'auto-draft' ) ),
				'customer' => $customer,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'page'     => max( 1, $page ),
				'limit'    => self::SIZE,
			)
		);
		$ids      = array();
		foreach ( $orders as $order ) {
			$owner = $order->get_customer_id( 'edit' );
			if ( $owner ? $owner === $account : Normalizer::email( $order->get_billing_email( 'edit' ) ) === $email ) {
				$ids[] = $order->get_id();
			}
		}
		return array(
			'ids'  => $ids,
			'done' => count( $orders ) < self::SIZE,
		);
	}

	/**
	 * Format a field for the WordPress export.
	 *
	 * @param string $name Field label.
	 * @param string $value Redacted scalar value.
	 * @return array
	 */
	private static function field( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
