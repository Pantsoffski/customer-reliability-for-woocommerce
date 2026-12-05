<?php
/**
 * Listen to WooCommerce order lifecycle events without extending checkout.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

use Automattic\WooCommerce\Utilities\OrderUtil;
use CustomerReliabilityForWooCommerce\Identity\Normalizer;

defined( 'ABSPATH' ) || exit;

/** Invalidates derived data after native source changes. */
final class Hooks {

	/**
	 * Parent orders being saved as part of a native refund in this request.
	 *
	 * @var array<int,bool>
	 */
	private static array $refund_parents = array();

	/** Register supported order lifecycle hooks. */
	public static function register(): void {
		add_action( 'woocommerce_new_order', array( self::class, 'saved' ), 100, 2 );
		add_action( 'woocommerce_update_order', array( self::class, 'saved' ), 100, 2 );
		add_action( 'woocommerce_create_refund', array( self::class, 'refund_started' ) );
		add_action( 'woocommerce_order_refunded', array( self::class, 'refund_finished' ) );
		add_action( 'woocommerce_trash_order', array( self::class, 'changed' ) );
		add_action( 'woocommerce_untrash_order', array( self::class, 'changed' ) );
		add_action( 'woocommerce_delete_order', array( self::class, 'deleted' ) );
		add_action( 'trashed_post', array( self::class, 'post_status_changed' ) );
		add_action( 'untrashed_post', array( self::class, 'post_status_changed' ) );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 10, 2 );
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( self::class, 'anonymized' ) );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( self::class, 'anonymized' ) );
		add_filter( 'woocommerce_new_order_note_data', array( NoteOrigin::class, 'mark' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_order_note_added', array( NoteOrigin::class, 'after_insert' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_privacy_personal_data_exporters', array( Privacy::class, 'exporters' ), 100 );
		add_filter( 'wp_privacy_personal_data_erasers', array( Privacy::class, 'erasers' ), 100 );
		add_action( Resources::TICK, array( self::class, 'tick' ) );
	}

	/** Stop scheduled work while runtime dependencies are unavailable. */
	public static function register_inactive(): void {
		add_action(
			'init',
			static function (): void {
				try {
					if ( wp_next_scheduled( Resources::TICK ) || ( get_option( Resources::SCHEMA ) && ! get_option( Resources::PAUSED ) ) ) {
						Lifecycle::pause();
					}
				} catch ( \Throwable $exception ) {
					// Dependency or database failures must leave native requests available.
					return;
				}
			},
			30
		);
	}

	/**
	 * Queue normal order creation and updates through WooCommerce CRUD.
	 *
	 * @param int   $id Order ID.
	 * @param mixed $order WooCommerce order object.
	 */
	public static function saved( int $id, mixed $order = null ): void {
		if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
			if ( isset( self::$refund_parents[ $id ] ) && doing_action( 'woocommerce_update_order' ) && self::same_refund_identity( $id, $order ) ) {
				return;
			}
			self::changed( $id );
		}
	}

	/**
	 * Recognize the parent saves performed by WooCommerce's refund workflow.
	 *
	 * @param \WC_Order_Refund $refund Refund about to be written.
	 */
	public static function refund_started( \WC_Order_Refund $refund ): void {
		self::$refund_parents[ $refund->get_parent_id( 'edit' ) ] = true;
	}

	/**
	 * Stop checking identity after the native refund workflow completes.
	 *
	 * @param int $id Refunded parent order ID.
	 */
	public static function refund_finished( int $id ): void {
		unset( self::$refund_parents[ $id ] );
	}

	/**
	 * Leave a matching projection ready when only live refund data changed.
	 *
	 * @param int       $id Refunded parent order ID.
	 * @param \WC_Order $order Live parent after the native save.
	 * @return bool
	 */
	private static function same_refund_identity( int $id, \WC_Order $order ): bool {
		try {
			return Records::active( $order ) && Index::matches(
				$id,
				OrderSource::created( $order ),
				Normalizer::tokens( Normalizer::profile( $order ), Worker::key() )
			);
		} catch ( \Throwable $exception ) {
			return false;
		}
	}

	/**
	 * Queue an order after a native write or soft deletion.
	 *
	 * @param int $id Order ID.
	 */
	public static function changed( int $id ): void {
		self::apply( $id, static fn() => Index::mark( $id ) );
	}

	/**
	 * Purge the projection of a permanently deleted order on the next pass.
	 *
	 * @param int $id Order ID.
	 */
	public static function deleted( int $id ): void {
		self::apply(
			$id,
			static function () use ( $id ): void {
				Privacy::erase_order( $id );
				Index::mark( $id, true );
			}
		);
	}

	/**
	 * Handle native WordPress CPT trash and restore paths.
	 *
	 * @param int $id Post ID.
	 */
	public static function post_status_changed( int $id ): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() && 'shop_order' === get_post_type( $id ) ) {
			self::changed( $id );
		}
	}

	/**
	 * Handle deletions initiated outside WooCommerce's CPT datastore.
	 *
	 * @param int      $id Post ID.
	 * @param \WP_Post $post Deleted post.
	 */
	public static function post_deleted( int $id, \WP_Post $post ): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() && 'shop_order' === $post->post_type ) {
			self::deleted( $id );
		}
	}

	/**
	 * Strip derived signals before and after the native WooCommerce eraser.
	 *
	 * @param \WC_Order $order Order being anonymized.
	 */
	public static function anonymized( \WC_Order $order ): void {
		if ( 'shop_order' === $order->get_type() ) {
			$id = $order->get_id();
			self::apply( $id, static fn() => Privacy::erase_order( $id ) );
		}
	}

	/** Run the worker without interrupting other cron tasks. */
	public static function tick(): void {
		try {
			Worker::tick( Worker::MAX_BATCH, true );
		} catch ( \Throwable $exception ) {
			// A failed batch has not acknowledged its unfinished cursor or dirty revision.
			try {
				update_option( Resources::WORKER_ERROR, true, false );
			} catch ( \Throwable $write_error ) {
				// Retry on the next scheduled pass if the error flag could not be saved.
				return;
			}
		}
	}

	/**
	 * Make an index failure degrade history instead of failing a WooCommerce save.
	 *
	 * @param int      $id Order ID.
	 * @param callable $operation Operation targeting derived data only.
	 */
	private static function apply( int $id, callable $operation ): void {
		if ( $id <= 0 ) {
			return;
		}
		try {
			if ( get_option( Resources::SCHEMA ) ) {
				$operation();
				Worker::scope_changed( $id );
			}
		} catch ( \Throwable $exception ) {
			Worker::request_rebuild();
		}
	}
}
