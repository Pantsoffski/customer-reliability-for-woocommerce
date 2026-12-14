<?php
/**
 * Site-wide index progress for authorized WooCommerce operators.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Renders the persisted worker checkpoint. */
final class AdminProgress {

	/**
	 * Mount the progress region and its read-only poll.
	 *
	 * @param bool $compact Show a summary on the orders list.
	 */
	public static function mount( bool $compact = false ): void {
		if ( ! History::operator() ) {
			return;
		}
		$state = self::snapshot();
		if ( $compact && ( $state['complete'] || 'updating' === $state['phase'] ) ) {
			return;
		}
		?>
		<div class="custrefo-progress" role="status" aria-live="polite"
			data-custrefo-progress="<?php echo esc_attr( wp_create_nonce( AdminAjax::nonce_action( 0, 'progress' ) ) ); ?>"
			data-custrefo-complete="<?php echo $state['complete'] ? '1' : '0'; ?>"
			data-custrefo-compact="<?php echo $compact ? '1' : '0'; ?>">
			<?php self::render( $state, $compact ); ?>
		</div>
		<?php
	}

	/**
	 * Return the current state without counting native WooCommerce orders.
	 *
	 * @return array
	 */
	public static function snapshot(): array {
		try {
			return Worker::status( true );
		} catch ( \Throwable $exception ) {
			return array(
				'complete'       => false,
				'phase'          => 'error',
				'checked_orders' => 0,
				'total'          => null,
				'indexed'        => null,
				'skipped'        => null,
				'retry'          => 0,
				'activity'       => 0,
			);
		}
	}

	/**
	 * Render a compact progress label and optional detailed counts.
	 *
	 * @param array $state Worker snapshot.
	 * @param bool  $compact Whether the region is on the orders list.
	 */
	public static function render( array $state, bool $compact ): void {
		$label = match ( $state['phase'] ) {
			'complete' => __( 'History ready', 'customer-reliability-for-woocommerce' ),
			'updating' => __( 'Updating recent changes', 'customer-reliability-for-woocommerce' ),
			'running' => __( 'Indexing orders', 'customer-reliability-for-woocommerce' ),
			'waiting' => __( 'Waiting for the next indexing task', 'customer-reliability-for-woocommerce' ),
			'delayed' => __( 'Indexing is delayed. Check scheduled tasks.', 'customer-reliability-for-woocommerce' ),
			'error' => __( 'Indexing needs attention. Automatic retries are scheduled.', 'customer-reliability-for-woocommerce' ),
			default => __( 'Preparing order history', 'customer-reliability-for-woocommerce' ),
		};
		$done  = $state['checked_orders'];
		$total = $state['total'];
		$tone  = match ( $state['phase'] ) {
			'complete' => 'green',
			'error' => 'red',
			'delayed' => 'amber',
			default => 'blue',
		};
		?>
		<div class="custrefo-progress-body custrefo-tone-<?php echo esc_attr( $tone ); ?>">
		<strong class="custrefo-progress-title"><span class="dashicons dashicons-<?php echo $state['complete'] ? 'yes-alt' : 'clock'; ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?></strong>
		<?php if ( ! empty( $state['rebuilding'] ) ) { ?>
			<span><?php esc_html_e( 'Rebuilding order history', 'customer-reliability-for-woocommerce' ); ?></span>
		<?php } ?>
		<?php if ( empty( $state['updating'] ) && null !== $total ) { ?>
			<span class="custrefo-progress-number">
				<?php
				/* translators: 1: processed orders, 2: total orders, 3: completion percentage. */
				echo esc_html( sprintf( __( '%1$s / %2$s · %3$s%%', 'customer-reliability-for-woocommerce' ), number_format_i18n( $done ), number_format_i18n( $total ), number_format_i18n( $total ? 100 * $done / $total : 100, 1 ) ) );
				?>
			</span>
			<progress aria-label="<?php esc_attr_e( 'Order indexing progress', 'customer-reliability-for-woocommerce' ); ?>" max="<?php echo esc_attr( (string) max( 1, $total ) ); ?>" value="<?php echo esc_attr( (string) ( $total ? $done : 1 ) ); ?>"></progress>
		<?php } elseif ( empty( $state['updating'] ) ) { ?>
			<span>
				<?php
				/* translators: %s: processed order count. */
				echo esc_html( sprintf( __( '%s processed', 'customer-reliability-for-woocommerce' ), number_format_i18n( $done ) ) );
				?>
				<?php if ( ! $state['complete'] ) { ?>
					<?php esc_html_e( 'Total pending verification.', 'customer-reliability-for-woocommerce' ); ?>
				<?php } ?>
			</span>
		<?php } ?>
		<?php if ( ! $compact && empty( $state['updating'] ) && null !== $state['indexed'] ) { ?>
			<p>
				<?php
				/* translators: 1: indexed orders, 2: skipped orders, 3: orders awaiting a retry. */
				echo esc_html( sprintf( __( '%1$s indexed · %2$s skipped · %3$s to retry', 'customer-reliability-for-woocommerce' ), number_format_i18n( $state['indexed'] ), number_format_i18n( $state['skipped'] ), number_format_i18n( $state['retry'] ) ) );
				?>
			</p>
		<?php } ?>
		<?php if ( ! $compact && $state['activity'] ) { ?>
			<p>
				<?php
				/* translators: %s: last worker date and time. */
				echo esc_html( sprintf( __( 'Last indexing activity: %s', 'customer-reliability-for-woocommerce' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $state['activity'] ) ) );
				?>
			</p>
		<?php } ?>
		</div>
		<?php
	}
}
