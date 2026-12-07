<?php
/**
 * Register the interface on native WooCommerce admin screens.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Admin wiring and the order panel shell. */
final class Admin {

	private const HANDLE = 'custrefo-admin';

	/**
	 * Root plugin file.
	 *
	 * @var string
	 */
	private static string $file;

	/**
	 * Bind WordPress and WooCommerce admin hooks.
	 *
	 * @param string $file Root plugin file.
	 */
	public static function register( string $file ): void {
		self::$file = $file;
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'add_meta_boxes_shop_order', array( self::class, 'add_cpt_box' ) );
		add_action( 'add_meta_boxes_woocommerce_page_wc-orders', array( self::class, 'add_hpos_box' ) );
		add_action( 'wp_ajax_' . AdminAjax::ACTION, array( AdminAjax::class, 'handle' ) );

		add_filter( 'manage_edit-shop_order_columns', array( OrderList::class, 'columns' ) );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( OrderList::class, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( OrderList::class, 'cpt_cell' ), 20, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( OrderList::class, 'hpos_cell' ), 20, 2 );
		add_action( 'admin_footer', array( OrderList::class, 'footer' ) );
		add_action( 'admin_notices', array( self::class, 'list_progress' ) );

		add_filter( 'woocommerce_settings_tabs_array', array( AdminSettings::class, 'tab' ), 45 );
		add_action( 'woocommerce_settings_tabs_' . AdminSettings::TAB, array( AdminSettings::class, 'render' ) );
		add_action( 'woocommerce_settings_save_' . AdminSettings::TAB, array( AdminSettings::class, 'save' ) );
		add_filter( 'woocommerce_save_settings_' . AdminSettings::TAB, array( AdminSettings::class, 'save_requested' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( $file ), array( AdminSettings::class, 'links' ) );
	}

	/** Enqueue the lightweight admin resources only on related screens. */
	public static function assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$orders   = in_array( $screen->id, array( 'edit-shop_order', 'shop_order', 'woocommerce_page_wc-orders' ), true );
		$settings = 'woocommerce_page_wc-settings' === $screen->id && AdminSettings::current();
		if ( ! $orders && ! $settings ) {
			return;
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/admin.css', self::$file ), array( 'dashicons' ), Plugin::VERSION );
		if ( $orders || $settings ) {
			if ( 'woocommerce_page_wc-orders' === $screen->id ) {
				OrderList::observe_native_access();
			}
			wp_enqueue_script(
				self::HANDLE,
				plugins_url( 'assets/admin.js', self::$file ),
				array(),
				Plugin::VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_localize_script(
				self::HANDLE,
				'custrefoAdmin',
				array(
					'ajax'              => admin_url( 'admin-ajax.php' ),
					'action'            => AdminAjax::ACTION,
					'busy'              => __( 'Loading…', 'customer-reliability-for-woocommerce' ),
					'error'             => __( 'History unavailable. Try again.', 'customer-reliability-for-woocommerce' ),
					'choose_event'      => __( 'Choose an event type.', 'customer-reliability-for-woocommerce' ),
					'description_limit' => __( 'Enter a plain-text description with up to 1,000 Unicode characters.', 'customer-reliability-for-woocommerce' ),
				)
			);
		}
	}

	/** Show one status region on either native orders list. */
	public static function list_progress(): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- The read-only screen selector is compared with exact literals.
		$action = $_GET['action'] ?? '';
		if ( $screen && ( 'edit-shop_order' === $screen->id || ( 'woocommerce_page_wc-orders' === $screen->id && ! in_array( $action, array( 'new', 'edit' ), true ) ) ) ) {
			AdminProgress::mount( true );
		}
	}

	/** Attach the list result data to the existing admin script. */
	public static function list_data(): void {
		if ( wp_script_is( self::HANDLE, 'enqueued' ) ) {
			$rows = OrderList::results();
			if ( $rows ) {
				wp_localize_script( self::HANDLE, 'custrefoList', $rows );
			}
		}
	}

	/**
	 * Register the classic order metabox.
	 *
	 * @param \WP_Post $post Native order post.
	 */
	public static function add_cpt_box( \WP_Post $post ): void {
		self::add_box( $post->ID, 'shop_order' );
	}

	/**
	 * Register the HPOS order metabox.
	 *
	 * @param \WC_Order $order Native WooCommerce order.
	 */
	public static function add_hpos_box( \WC_Order $order ): void {
		self::add_box( $order->get_id(), 'woocommerce_page_wc-orders' );
	}

	/**
	 * Register a separate metabox without changing native WooCommerce panels.
	 *
	 * @param int    $id Order ID.
	 * @param string $screen Native edit screen ID.
	 */
	private static function add_box( int $id, string $screen ): void {
		if ( History::operator() && current_user_can( 'edit_shop_order', $id ) ) {
			add_meta_box(
				Resources::ADMIN_BOX,
				__( 'Customer history', 'customer-reliability-for-woocommerce' ),
				array( self::class, 'box' ),
				$screen,
				'normal',
				'high',
				array( 'order' => $id )
			);
		}
	}

	/**
	 * Render an independent panel without introducing a nested form.
	 *
	 * @param mixed $native Native metabox argument.
	 * @param array $box Box configuration.
	 */
	public static function box( mixed $native, array $box ): void {
		$id = $box['args']['order'];
		?>
		<div class="custrefo-panel" data-custrefo-order="<?php echo esc_attr( (string) $id ); ?>"
			data-custrefo-read="<?php echo esc_attr( wp_create_nonce( AdminAjax::nonce_action( $id, 'read' ) ) ); ?>"
			data-custrefo-event="<?php echo esc_attr( wp_create_nonce( AdminAjax::nonce_action( $id, 'event' ) ) ); ?>"
			data-custrefo-pair="<?php echo esc_attr( wp_create_nonce( AdminAjax::nonce_action( $id, 'pair' ) ) ); ?>">
			<p class="custrefo-message" data-custrefo-message role="status" aria-live="polite"></p>
			<a href="#custrefo-current-events" class="custrefo-current-alert" data-custrefo-current-issue hidden>
				<span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<?php esc_html_e( 'Order issue', 'customer-reliability-for-woocommerce' ); ?>
			</a>
			<section class="custrefo-history">
				<div class="custrefo-section-head">
					<h3><?php esc_html_e( 'Earlier orders and private notes', 'customer-reliability-for-woocommerce' ); ?></h3>
					<button type="button" class="button" data-custrefo-page="refresh"><?php esc_html_e( 'Reload history', 'customer-reliability-for-woocommerce' ); ?></button>
				</div>
				<label class="custrefo-note-preference" data-custrefo-note-preference hidden>
					<input type="checkbox" data-custrefo-collapse-possible>
					<?php esc_html_e( 'Collapse possible system messages', 'customer-reliability-for-woocommerce' ); ?>
				</label>
				<div data-custrefo-history tabindex="-1"></div>
				<?php self::pager( 'order', __( 'Order pages', 'customer-reliability-for-woocommerce' ) ); ?>
				<?php self::pager( 'note', __( 'Note pages for these orders', 'customer-reliability-for-woocommerce' ) ); ?>
			</section>
			<details class="custrefo-subsequent" data-custrefo-later>
				<summary>
					<span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span>
					<?php esc_html_e( 'Subsequent orders', 'customer-reliability-for-woocommerce' ); ?>
				</summary>
				<div data-custrefo-subsequent tabindex="-1"></div>
				<?php self::pager( 'later_order', __( 'Subsequent order pages', 'customer-reliability-for-woocommerce' ) ); ?>
				<?php self::pager( 'later_note', __( 'Note pages for these orders', 'customer-reliability-for-woocommerce' ) ); ?>
			</details>
			<section class="custrefo-current" id="custrefo-current-events" tabindex="-1">
				<h3><?php esc_html_e( 'Events on this order', 'customer-reliability-for-woocommerce' ); ?></h3>
				<div data-custrefo-events tabindex="-1"></div>
			</section>
			<details class="custrefo-corrections" data-custrefo-exclusions hidden>
				<summary><?php esc_html_e( 'Excluded order pairs', 'customer-reliability-for-woocommerce' ); ?></summary>
				<div data-custrefo-excluded tabindex="-1"></div>
				<?php self::pager( 'excluded', __( 'Excluded pair pages', 'customer-reliability-for-woocommerce' ) ); ?>
			</details>
			<noscript><p><?php esc_html_e( 'Enable JavaScript to view and edit this history.', 'customer-reliability-for-woocommerce' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * Render native button pagination with accessible group labels.
	 *
	 * @param string $kind Internal pager ID.
	 * @param string $label Localized group name.
	 */
	private static function pager( string $kind, string $label ): void {
		?>
		<div class="custrefo-pager" role="group" aria-label="<?php echo esc_attr( $label ); ?>" data-custrefo-pager="<?php echo esc_attr( $kind ); ?>" hidden>
			<span><?php echo esc_html( $label ); ?></span>
			<button type="button" class="button" data-custrefo-page="<?php echo esc_attr( $kind . '-previous' ); ?>"><?php esc_html_e( 'Previous', 'customer-reliability-for-woocommerce' ); ?></button>
			<button type="button" class="button" data-custrefo-page="<?php echo esc_attr( $kind . '-next' ); ?>"><?php esc_html_e( 'Next', 'customer-reliability-for-woocommerce' ); ?></button>
		</div>
		<?php
	}
}
