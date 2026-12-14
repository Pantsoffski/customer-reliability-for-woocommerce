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

	/** Register supported order lifecycle hooks. */
	public static function register(): void {
		add_action( 'woocommerce_new_order', array( self::class, 'saved' ), 100, 2 );
		add_action( 'woocommerce_update_order', array( self::class, 'saved' ), 100, 2 );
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
		if ( $order instanceof \WC_Order && 'shop_order' !== $order->get_type() ) {
			return;
		}
		// WooCommerce can already have applied the changes. An empty change set proves nothing.
		if ( 'woocommerce_update_order' === current_action() && $order instanceof \WC_Order
			&& $id === $order->get_id() && self::unchanged( $order ) ) {
			return;
		}
		self::changed( $id );
	}

	/**
	 * Only a ready projection in the active generation can survive a save.
	 * Never suppress a new revision for an in-flight dirty snapshot.
	 *
	 * @param \WC_Order $order Native object at the update hook.
	 * @return bool
	 */
	private static function unchanged( \WC_Order $order ): bool {
		try {
			if ( ! Records::active( $order ) ) {
				return false;
			}
			$created = OrderSource::created( $order );
			$months  = Settings::get()['retention_months'];
			if ( $created < Settings::cutoff( $months ) ) {
				return false;
			}
			$state      = (array) get_option( Resources::STATE, array() );
			$generation = Worker::generation( $state, $months );
			return $generation && Index::matches(
				$order->get_id(),
				$created,
				$generation,
				static fn(): array => Normalizer::tokens( Normalizer::profile( $order ), Worker::key() )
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
