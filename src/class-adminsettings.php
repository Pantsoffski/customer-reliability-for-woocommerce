<?php
/**
 * Customer history settings within the native WooCommerce Settings page.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Reuses WooCommerce's form, messages and settings access. */
final class AdminSettings {

	public const TAB          = 'custrefo_history';
	private const NONCE       = 'custrefo_save_settings';
	private const NONCE_FIELD = 'custrefo_settings_nonce';

	/**
	 * Add an accessible WooCommerce settings tab.
	 *
	 * @param array $tabs Available settings tabs.
	 * @return array
	 */
	public static function tab( array $tabs ): array {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			$tabs[ self::TAB ] = __( 'Customer history', 'customer-reliability-for-woocommerce' );
		}
		return $tabs;
	}

	/**
	 * Add a link next to the plugin's native actions.
	 *
	 * @param array $links Existing plugin links.
	 * @return array
	 */
	public static function links( array $links ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return $links;
		}
		$url = admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB );
		return array( 'custrefo_settings' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'customer-reliability-for-woocommerce' ) . '</a>' ) + $links;
	}

	/**
	 * Determine whether this tab is being rendered.
	 *
	 * @return bool
	 */
	public static function current(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Compare the read-only tab selector with its exact identifier.
		return self::TAB === ( $_GET['tab'] ?? '' );
	}

	/**
	 * Let WooCommerce verify the native settings nonce for the rebuild submitter.
	 *
	 * @param bool $save Whether the primary save button was submitted.
	 * @return bool
	 */
	public static function save_requested( bool $save ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Compare the literal submitter; WooCommerce validates the request before calling save().
		return $save || '1' === ( $_POST['custrefo_rebuild'] ?? '' );
	}

	/** Apply settings or queue an explicitly confirmed rebuild on native POST. */
	public static function save(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compare against the exact HTTP method.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = AdminNonce::post( self::NONCE_FIELD );
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_nonce_ays( self::NONCE );
			return;
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- The submitter and each structured setting use exact comparisons with unescaped constants.
		if ( isset( $_POST['custrefo_rebuild'] ) ) {
			if ( ! current_user_can( 'manage_options' ) || '1' !== $_POST['custrefo_rebuild'] || '1' !== ( $_POST['custrefo_confirm_rebuild'] ?? '' ) ) {
				\WC_Admin_Settings::add_error( __( 'Confirm the rebuild using an administrator account.', 'customer-reliability-for-woocommerce' ) );
				return;
			}
			$result = Worker::rebuild();
			if ( true === $result ) {
				\WC_Admin_Settings::add_message( __( 'The index rebuild was queued.', 'customer-reliability-for-woocommerce' ) );
			} else {
				\WC_Admin_Settings::add_error( __( 'The rebuild could not be queued.', 'customer-reliability-for-woocommerce' ) );
			}
			return;
		}
		$input   = isset( $_POST['custrefo_windows'] ) && is_array( $_POST['custrefo_windows'] ) ? $_POST['custrefo_windows'] : array();
		$changes = array();
		foreach ( array_keys( Settings::DEFAULTS ) as $key ) {
			$value = $input[ $key ] ?? null;
			if ( ! in_array( $value, array_map( 'strval', Settings::WINDOWS ), true ) ) {
				\WC_Admin_Settings::add_error( __( 'Choose a supported interval for every setting.', 'customer-reliability-for-woocommerce' ) );
				return;
			}
			$changes[ $key ] = (int) $value;
		}
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput
		$result = Settings::update( $changes );
		if ( is_wp_error( $result ) ) {
			\WC_Admin_Settings::add_error( $result->get_error_message() );
		}
	}

	/** Render the WooCommerce tab content. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings = Settings::get();
		?>
		<div class="custrefo-settings">
			<?php wp_nonce_field( self::NONCE, self::NONCE_FIELD, false ); ?>
			<section class="custrefo-settings-index">
				<h2><?php esc_html_e( 'Order indexing', 'customer-reliability-for-woocommerce' ); ?></h2>
				<?php AdminProgress::mount(); ?>
				<?php if ( get_option( Resources::REPAIR ) ) { ?>
					<p><?php esc_html_e( 'An index rebuild is queued.', 'customer-reliability-for-woocommerce' ); ?></p>
				<?php } ?>
				<?php if ( current_user_can( 'manage_options' ) ) { ?>
					<p class="description"><?php esc_html_e( 'A rebuild runs in the background and can temporarily limit the available history. It preserves events, exclusions and note provenance.', 'customer-reliability-for-woocommerce' ); ?></p>
					<p class="custrefo-rebuild">
						<label><input type="checkbox" name="custrefo_confirm_rebuild" value="1"> <?php esc_html_e( 'Confirm index rebuild', 'customer-reliability-for-woocommerce' ); ?></label>
						<button type="submit" class="button" name="custrefo_rebuild" value="1"><?php esc_html_e( 'Rebuild index', 'customer-reliability-for-woocommerce' ); ?></button>
					</p>
				<?php } ?>
			</section>
			<h2><?php esc_html_e( 'History display', 'customer-reliability-for-woocommerce' ); ?></h2>
			<table class="form-table custrefo-settings-table" role="presentation">
				<?php self::row( 'history_months', __( 'History period', 'customer-reliability-for-woocommerce' ), __( 'How far back the order panel searches. The index retention period can limit the results.', 'customer-reliability-for-woocommerce' ), $settings ); ?>
			</table>
			<details class="custrefo-settings-retention">
				<summary><?php esc_html_e( 'Advanced retention settings', 'customer-reliability-for-woocommerce' ); ?></summary>
				<p><?php esc_html_e( 'Shortening retention can permanently remove expired CRW events, exclusions and provenance. Increasing it later can include older orders in the index, but cannot recover CRW records already removed.', 'customer-reliability-for-woocommerce' ); ?></p>
				<table class="form-table custrefo-settings-table" role="presentation">
					<?php
					self::row( 'retention_months', __( 'Index retention', 'customer-reliability-for-woocommerce' ), __( 'How long CRW keeps derived order signals, measured from the date of the order.', 'customer-reliability-for-woocommerce' ), $settings );
					self::row( 'event_months', __( 'Event retention', 'customer-reliability-for-woocommerce' ), __( 'Measured from the date an issue was recorded.', 'customer-reliability-for-woocommerce' ), $settings );
					self::row( 'correction_months', __( 'Pair exclusion retention', 'customer-reliability-for-woocommerce' ), __( 'Measured from when the pair was excluded. Removing or anonymizing either order also removes the exclusion.', 'customer-reliability-for-woocommerce' ), $settings );
					self::row( 'note_origin_months', __( 'Note provenance retention', 'customer-reliability-for-woocommerce' ), __( 'Measured from the note date. The original WooCommerce note is preserved when its CRW marker expires.', 'customer-reliability-for-woocommerce' ), $settings );
					?>
				</table>
			</details>
			<section>
				<h2><?php esc_html_e( 'Privacy and uninstall', 'customer-reliability-for-woocommerce' ); ?></h2>
				<p><?php esc_html_e( 'CRW processes order data on this site without telemetry. Use the WordPress personal data tools to export or erase CRW data.', 'customer-reliability-for-woocommerce' ); ?></p>
				<p><?php esc_html_e( 'Deactivation preserves the plugin data. Uninstall removes CRW data and keeps the original WooCommerce orders and notes.', 'customer-reliability-for-woocommerce' ); ?></p>
			</section>
		</div>
		<?php
	}

	/**
	 * Render one native settings field with its retention explanation.
	 *
	 * @param string $key Setting identifier.
	 * @param string $label Localized field label.
	 * @param string $help Localized explanation.
	 * @param array  $settings Current values.
	 */
	private static function row( string $key, string $label, string $help, array $settings ): void {
		$id = 'custrefo-' . $key;
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label></th>
			<td>
				<select id="<?php echo esc_attr( $id ); ?>" name="custrefo_windows[<?php echo esc_attr( $key ); ?>]" aria-describedby="<?php echo esc_attr( $id . '-help' ); ?>">
					<?php
					$unlimited = 'note_origin_months' === $key
						? __( 'While the original note exists', 'customer-reliability-for-woocommerce' )
						: __( 'No time limit', 'customer-reliability-for-woocommerce' );
					?>
					<?php foreach ( Settings::WINDOWS as $months ) { ?>
						<option value="<?php echo esc_attr( (string) $months ); ?>" <?php selected( $settings[ $key ], $months ); ?>>
						<?php
							echo esc_html( $months ? AdminView::months( $months ) : $unlimited );
						?>
						</option>
					<?php } ?>
				</select>
				<p class="description" id="<?php echo esc_attr( $id . '-help' ); ?>"><?php echo esc_html( $help ); ?></p>
			</td>
		</tr>
		<?php
	}
}
