<?php
/**
 * Accessible native WordPress views for order history.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Renders authorized values. All notes are rendered as text. */
final class AdminView {

	/**
	 * Render one authorized page.
	 *
	 * @param array       $page Notes API response.
	 * @param AdminCursor $cursor Context for correction buttons.
	 */
	public static function history( array $page, AdminCursor $cursor ): void {
		if ( $page['source_excluded'] ) {
			echo '<p>' . esc_html__( 'History is unavailable for this order.', 'customer-reliability-for-woocommerce' ) . '</p>';
			return;
		}
		$range = $page['history_months'] ? self::months( $page['history_months'] ) : __( 'No time limit', 'customer-reliability-for-woocommerce' );
		?>
		<?php if ( ! $page['subsequent'] ) { ?>
		<div class="custrefo-context">
			<strong><?php echo esc_html( self::index_label( $page['index'] ) ); ?></strong>
			<span>
			<?php
				/* translators: %s: history period. */
				echo esc_html( sprintf( __( 'History period: %s', 'customer-reliability-for-woocommerce' ), $range ) );
			?>
			</span>
			<?php if ( $page['retention_limited'] ) { ?>
				<span><?php esc_html_e( 'The index retention period limits this history.', 'customer-reliability-for-woocommerce' ); ?></span>
			<?php } ?>
		</div>
		<?php } elseif ( ! $page['index']['complete'] ) { ?>
			<p class="custrefo-context"><?php echo esc_html( self::index_label( $page['index'] ) ); ?></p>
		<?php } ?>
		<?php
		if ( $page['strong'] && ! $page['subsequent'] && $page['index']['complete'] ) {
			self::metrics( $page );
		}
		if ( ! $page['strong'] && ! $page['possible'] ) {
			$message = match ( true ) {
				! $page['index']['complete'] => __( 'More orders may appear when indexing finishes.', 'customer-reliability-for-woocommerce' ),
				$page['more'] => __( 'There are more results to check on the next page.', 'customer-reliability-for-woocommerce' ),
				$page['subsequent'] => __( 'No subsequent orders found here.', 'customer-reliability-for-woocommerce' ),
				default => __( 'No earlier orders to show on this page.', 'customer-reliability-for-woocommerce' ),
			};
			echo '<p class="custrefo-empty">' . esc_html( $message ) . '</p>';
			return;
		}

		$groups = array(
			'strong'   => array( __( 'Strong matches', 'customer-reliability-for-woocommerce' ), $page['strong'] ),
			'probable' => array( __( 'Probable matches', 'customer-reliability-for-woocommerce' ), array_values( array_filter( $page['possible'], static fn( array $item ): bool => 'probable' === $item['confidence'] ) ) ),
			'possible' => array( __( 'Possible matches', 'customer-reliability-for-woocommerce' ), array_values( array_filter( $page['possible'], static fn( array $item ): bool => 'possible' === $item['confidence'] ) ) ),
		);
		foreach ( $groups as $confidence => list( $label, $items ) ) {
			if ( ! $items ) {
				continue;
			}
			$notes = array();
			foreach ( $page['notes'][ $confidence ] as $note ) {
				$notes[ $note['order_id'] ][] = $note;
			}
			?>
			<section class="custrefo-matches custrefo-<?php echo esc_attr( $confidence ); ?>">
				<h4><?php echo esc_html( $label ); ?></h4>
				<?php if ( 'strong' !== $confidence ) { ?>
					<p class="description"><?php esc_html_e( 'Review this connection before using information from these orders.', 'customer-reliability-for-woocommerce' ); ?></p>
				<?php } ?>
				<?php
				foreach ( $items as $item ) {
					$order = $item['id'];
					self::order( $item, $page['events_by_order'][ $order ] ?? array(), $notes[ $order ] ?? array(), $page['refunds_by_order'][ $order ] ?? array(), $cursor );
				}
				?>
			</section>
			<?php
		}
	}

	/**
	 * Show counts for strong earlier matches on the current page.
	 *
	 * @param array $page Authorized history response.
	 */
	private static function metrics( array $page ): void {
		$issues = count( array_filter( $page['strong'], static fn( array $order ): bool => ! empty( $page['events_by_order'][ $order['id'] ] ) ) );
		$counts = Refunds::counts( array_column( $page['strong'], 'status', 'id' ), $page['refunds_by_order'] );
		/* translators: 1: number of orders with a full refund, 2: number with a partial refund. */
		$breakdown = sprintf( __( '%1$s full · %2$s partial', 'customer-reliability-for-woocommerce' ), number_format_i18n( $counts['full'] ), number_format_i18n( $counts['partial'] ) );
		$stats     = array(
			array( __( 'Earlier orders', 'customer-reliability-for-woocommerce' ), $counts['orders'], 'blue', 'cart', '' ),
			array( __( 'Completed without a refund', 'customer-reliability-for-woocommerce' ), $counts['completed'], 'green', 'yes-alt', '' ),
			array( __( 'Orders with a refund', 'customer-reliability-for-woocommerce' ), $counts['refunded'], $counts['refunded'] ? 'orange' : 'neutral', 'undo', $breakdown ),
			array( __( 'With a recorded issue', 'customer-reliability-for-woocommerce' ), $issues, $issues ? 'red' : 'neutral', 'warning', '' ),
		);
		?>
		<div class="custrefo-summary-heading">
			<h4><?php esc_html_e( 'Summary of displayed orders', 'customer-reliability-for-woocommerce' ); ?></h4>
			<span><?php esc_html_e( 'Strong matches on this page', 'customer-reliability-for-woocommerce' ); ?></span>
		</div>
		<dl class="custrefo-metrics">
			<?php foreach ( $stats as list( $label, $total, $tone, $icon, $detail ) ) { ?>
				<div class="custrefo-metric custrefo-tone-<?php echo esc_attr( $tone ); ?>">
					<dt><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( $total ) ); ?></dd>
					<?php if ( '' !== $detail ) { ?>
						<dd class="custrefo-metric-detail"><bdi><?php echo esc_html( $detail ); ?></bdi></dd>
					<?php } ?>
				</div>
			<?php } ?>
		</dl>
		<?php if ( $counts['unknown'] ) { ?>
			<p class="custrefo-refund-scope">
			<?php
				/* translators: %s: number of orders with unknown refund scope. */
				echo esc_html( sprintf( _n( '%s order with unknown refund scope', '%s orders with unknown refund scope', $counts['unknown'], 'customer-reliability-for-woocommerce' ), number_format_i18n( $counts['unknown'] ) ) );
			?>
			</p>
		<?php } ?>
		<?php
	}

	/**
	 * Render the current order's event editor within the native form.
	 *
	 * @param array $events Active event rows.
	 */
	public static function events( array $events ): void {
		foreach ( $events as $event ) {
			?>
			<article class="custrefo-current-event" data-custrefo-code="<?php echo esc_attr( $event['code'] ); ?>">
				<?php self::event_details( $event ); ?>
				<details class="custrefo-edit-event">
					<summary><?php esc_html_e( 'Edit event', 'customer-reliability-for-woocommerce' ); ?></summary>
					<?php self::event_form( $event['code'], $event['description'] ); ?>
				</details>
			</article>
			<?php
		}
		?>
		<details class="custrefo-add-event">
			<summary><?php esc_html_e( 'Record an issue', 'customer-reliability-for-woocommerce' ); ?></summary>
			<?php self::event_form( '', '' ); ?>
		</details>
		<?php
	}

	/**
	 * Render an independent event editor inside the native WooCommerce form.
	 *
	 * @param string $code Existing category or empty for a new event.
	 * @param string $description Stored private text.
	 */
	private static function event_form( string $code, string $description ): void {
		$id   = wp_unique_id( 'custrefo-description-' );
		$help = '' !== $code ? EventCategories::get( $code )['help'] : '';
		?>
		<div class="custrefo-event-row">
			<label class="custrefo-event-label">
				<?php esc_html_e( 'Event type', 'customer-reliability-for-woocommerce' ); ?>
				<?php self::event_select( $code, $id . '-category' ); ?>
			</label>
			<p class="custrefo-event-help" id="<?php echo esc_attr( $id . '-category' ); ?>" data-custrefo-event-help <?php echo '' === $help ? 'hidden' : ''; ?>><?php echo esc_html( $help ); ?></p>
			<label class="custrefo-event-label" for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Event description (optional)', 'customer-reliability-for-woocommerce' ); ?></label>
			<textarea id="<?php echo esc_attr( $id ); ?>" data-custrefo-description="<?php echo esc_attr( (string) Records::DESCRIPTION_LIMIT ); ?>" rows="3"
				aria-describedby="<?php echo esc_attr( $id . '-count ' . $id . '-privacy' ); ?>"
				placeholder="<?php esc_attr_e( 'Briefly describe what happened…', 'customer-reliability-for-woocommerce' ); ?>"><?php echo esc_textarea( $description ); ?></textarea>
			<div class="custrefo-editor-meta">
				<p id="<?php echo esc_attr( $id . '-privacy' ); ?>" class="description"><?php esc_html_e( 'Only authorized staff can see this description in the store admin. Record only what you need to handle this order.', 'customer-reliability-for-woocommerce' ); ?></p>
				<span id="<?php echo esc_attr( $id . '-count' ); ?>" data-custrefo-character-count><?php echo esc_html( mb_strlen( $description, 'UTF-8' ) . ' / ' . Records::DESCRIPTION_LIMIT ); ?></span>
			</div>
			<div class="custrefo-editor-actions">
				<?php if ( '' === $code ) { ?>
					<button type="button" class="button button-primary" data-custrefo-operation="add_event"><?php esc_html_e( 'Add event', 'customer-reliability-for-woocommerce' ); ?></button>
				<?php } else { ?>
					<button type="button" class="button button-primary" data-custrefo-operation="change_event"><?php esc_html_e( 'Save change', 'customer-reliability-for-woocommerce' ); ?></button>
					<button type="button" class="button-link-delete" data-custrefo-operation="remove_event"><?php esc_html_e( 'Remove event', 'customer-reliability-for-woocommerce' ); ?></button>
				<?php } ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one event with its original registration dates and literal text.
	 *
	 * @param array $event Authorized event.
	 */
	private static function event_details( array $event ): void {
		$category = EventCategories::get( $event['code'] );
		?>
		<div class="custrefo-event-details custrefo-tone-<?php echo esc_attr( $category['tone'] ); ?>">
			<div class="custrefo-event-title">
				<strong><span class="dashicons dashicons-<?php echo esc_attr( $category['icon'] ); ?>" aria-hidden="true"></span><?php echo esc_html( $category['label'] ); ?></strong>
				<span class="custrefo-date">
				<?php
					/* translators: %s: original event registration dates. */
					echo esc_html( sprintf( __( 'Recorded %s', 'customer-reliability-for-woocommerce' ), self::event_dates( $event ) ) );
				?>
				</span>
			</div>
			<?php if ( '' !== $event['description'] ) { ?>
				<p class="custrefo-event-description"><?php echo esc_html( $event['description'] ); ?></p>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Render active pair corrections.
	 *
	 * @param array       $pairs Authorized exclusion rows.
	 * @param AdminCursor $cursor Context for restoration buttons.
	 */
	public static function excluded( array $pairs, AdminCursor $cursor ): void {
		if ( ! $pairs ) {
			echo '<p>' . esc_html__( 'No excluded pairs were found on this page.', 'customer-reliability-for-woocommerce' ) . '</p>';
			return;
		}
		?>
		<ul class="custrefo-excluded">
			<?php foreach ( $pairs as $pair ) { ?>
				<li>
					<?php self::order_link( $pair ); ?>
					<span><?php echo esc_html( self::date( $pair['created_gmt'] ) ); ?></span>
					<button type="button" class="button" data-custrefo-operation="restore" data-custrefo-cursor="<?php echo esc_attr( $cursor->issue( 'restore', array( 'other' => $pair['id'] ) ) ); ?>"><?php esc_html_e( 'Restore matching', 'customer-reliability-for-woocommerce' ); ?></button>
				</li>
			<?php } ?>
		</ul>
		<?php
	}

	/**
	 * Get an accurate summary of index readiness.
	 *
	 * @param array $state Worker status.
	 * @return string
	 */
	public static function index_label( array $state ): string {
		if ( $state['worker_error'] ) {
			return __( 'Indexing needs attention. History may be incomplete.', 'customer-reliability-for-woocommerce' );
		}
		return $state['complete'] ? __( 'History ready', 'customer-reliability-for-woocommerce' ) : __( 'Indexing in progress. History may be incomplete.', 'customer-reliability-for-woocommerce' );
	}

	/**
	 * Localized time window.
	 *
	 * @param int $months Time window in months.
	 * @return string
	 */
	public static function months( int $months ): string {
		/* translators: %s: number of months. */
		return sprintf( _n( '%s month', '%s months', $months, 'customer-reliability-for-woocommerce' ), number_format_i18n( $months ) );
	}

	/**
	 * Render one earlier order, matching evidence, and its notes.
	 *
	 * @param array       $order Authorized order summary.
	 * @param array       $events Active events on this order.
	 * @param array       $notes Visible notes on this page.
	 * @param array       $refund Authorized WooCommerce refund summary.
	 * @param AdminCursor $cursor Context for the exclusion button.
	 */
	private static function order( array $order, array $events, array $notes, array $refund, AdminCursor $cursor ): void {
		?>
		<article class="custrefo-order">
			<header class="custrefo-order-head">
				<h5><?php self::order_link( $order ); ?></h5>
				<span class="custrefo-status custrefo-tone-<?php echo esc_attr( self::status_tone( $order['status'] ) ); ?>"><?php echo esc_html( wc_get_order_status_name( $order['status'] ) ); ?></span>
				<span class="custrefo-date"><span class="screen-reader-text"><?php esc_html_e( 'Order placed', 'customer-reliability-for-woocommerce' ); ?> </span><?php echo esc_html( self::date( $order['created_gmt'] ) ); ?></span>
			</header>
			<?php
			if ( $refund && Refunds::NONE !== $refund['state'] ) {
				self::refund( $refund );
			}
			$evidence = self::evidence( $order['basis'] );
			if ( $evidence ) {
				?>
				<p class="custrefo-evidence description">
				<?php
					/* translators: %s: list of matching signals. */
					echo esc_html( sprintf( __( 'Matching signals: %s', 'customer-reliability-for-woocommerce' ), implode( ', ', $evidence ) ) );
				?>
				</p>
				<?php
			}
			$conflicts = self::conflicts( $order['conflicts'] );
			if ( $conflicts ) {
				?>
				<p class="description">
				<?php
					/* translators: %s: list of conflicts or commonly shared signals. */
					echo esc_html( sprintf( __( 'Signals to review: %s', 'customer-reliability-for-woocommerce' ), implode( ', ', $conflicts ) ) );
				?>
				</p>
				<?php
			}
			if ( $events ) {
				?>
				<ul class="custrefo-order-events">
					<?php foreach ( $events as $event ) { ?>
						<li><?php self::event_details( $event ); ?></li>
					<?php } ?>
				</ul>
				<?php
			}
			$routine  = array();
			$possible = array();
			foreach ( $notes as $note ) {
				if ( NoteClassifier::ROUTINE === $note['origin'] && $note['default_collapsed'] ) {
					$routine[] = $note;
				} elseif ( NoteClassifier::POSSIBLE === $note['origin'] ) {
					$possible[] = $note;
				} else {
					self::note( $note );
				}
			}
			if ( $possible ) {
				$total = count( $possible );
				/* translators: %s: number of possible system messages for this order on the current notes page. */
				$label = _n( '%s possible system message on this page', '%s possible system messages on this page', $total, 'customer-reliability-for-woocommerce' );
				?>
				<details class="custrefo-possible-notes" open>
					<summary><?php echo esc_html( sprintf( $label, number_format_i18n( $total ) ) ); ?></summary>
					<?php
					foreach ( $possible as $note ) {
						self::note( $note );
					}
					?>
				</details>
				<?php
			}
			if ( $routine ) {
				$total = count( $routine );
				?>
				<details class="custrefo-routine">
					<summary>
					<?php
						/* translators: %s: number of recognized routine notes on this page. */
						echo esc_html( sprintf( _n( '%s routine message on this page', '%s routine messages on this page', $total, 'customer-reliability-for-woocommerce' ), number_format_i18n( $total ) ) );
					?>
					</summary>
					<?php
					foreach ( $routine as $note ) {
						self::note( $note ); }
					?>
				</details>
				<?php
			}
			?>
			<button type="button" class="button-link custrefo-pair-button" data-custrefo-operation="exclude" data-custrefo-cursor="<?php echo esc_attr( $cursor->issue( 'exclude', array( 'other' => $order['id'] ) ) ); ?>"><?php esc_html_e( 'Exclude match', 'customer-reliability-for-woocommerce' ); ?></button>
		</article>
		<?php
	}

	/**
	 * Show refund facts separately from operator-recorded events.
	 *
	 * @param array $refund Authorized refund summary.
	 */
	private static function refund( array $refund ): void {
		$label = match ( $refund['state'] ) {
			Refunds::FULL => __( 'Full refund', 'customer-reliability-for-woocommerce' ),
			Refunds::PARTIAL => __( 'Partial refund', 'customer-reliability-for-woocommerce' ),
			default => __( 'Refund scope unknown', 'customer-reliability-for-woocommerce' ),
		};
		?>
		<div class="custrefo-refund custrefo-tone-<?php echo Refunds::UNKNOWN === $refund['state'] ? 'neutral' : 'orange'; ?>">
			<strong><span class="dashicons dashicons-undo" aria-hidden="true"></span><bdi><?php echo esc_html( $label ); ?></bdi></strong>
			<?php if ( $refund['amount'] && $refund['currency'] ) { ?>
				<span class="custrefo-refund-values"><bdi>
				<?php
				$args = array( 'currency' => $refund['currency'] );
				if ( '' !== $refund['total'] ) {
					/* translators: 1: refunded amount, 2: original order total. */
					echo wp_kses_post( sprintf( __( '%1$s refunded of %2$s', 'customer-reliability-for-woocommerce' ), wc_price( $refund['amount'], $args ), wc_price( $refund['total'], $args ) ) );
				} else {
					echo wp_kses_post( wc_price( $refund['amount'], $args ) );
				}
				?>
				</bdi><?php if ( self::currency_needs_code( $refund['currency'] ) ) { ?>
					<bdi class="custrefo-refund-currency" dir="ltr"><?php echo esc_html( $refund['currency'] ); ?></bdi>
				<?php } ?>
				</span>
				<bdi>
				<?php
				/* translators: %s: number of WooCommerce refund operations. */
				echo esc_html( sprintf( _n( '%s refund operation', '%s refund operations', $refund['operations'], 'customer-reliability-for-woocommerce' ), number_format_i18n( $refund['operations'] ) ) );
				?>
				</bdi>
			<?php } ?>
		</div>
		<?php
	}

	/**
	 * Identify an absent symbol or one shared by several WooCommerce currencies.
	 *
	 * @param string $currency Currency of the authorized order.
	 * @return bool Whether a currency code clarifies the amount.
	 */
	private static function currency_needs_code( string $currency ): bool {
		$visible = static fn( string $symbol ): string => trim( html_entity_decode( wp_strip_all_tags( $symbol ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$symbol  = $visible( get_woocommerce_currency_symbol( $currency ) );
		if ( '' === $symbol ) {
			return true;
		}
		if ( $currency === $symbol ) {
			return false;
		}
		foreach ( get_woocommerce_currency_symbols() as $code => $candidate ) {
			if ( $currency !== $code && $symbol === $visible( $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render an allowed private note as literal text.
	 *
	 * @param array $note Authorized note row.
	 */
	private static function note( array $note ): void {
		$label = match ( $note['origin'] ) {
			NoteClassifier::MANUAL => __( 'Private note', 'customer-reliability-for-woocommerce' ),
			NoteClassifier::ROUTINE => __( 'Routine system message', 'customer-reliability-for-woocommerce' ),
			NoteClassifier::POSSIBLE => __( 'Possible system message', 'customer-reliability-for-woocommerce' ),
			NoteClassifier::UNKNOWN => __( 'Internal note', 'customer-reliability-for-woocommerce' ),
			default => '',
		};
		if ( '' === $label ) {
			return;
		}
		$text = preg_replace( '~<br\s*/?>|</(?:p|div|li|blockquote)>~i', "\n", $note['content'] );
		$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		?>
		<div class="custrefo-note <?php echo NoteClassifier::MANUAL === $note['origin'] ? 'custrefo-note-manual' : ''; ?>">
			<p class="custrefo-note-meta"><strong><?php echo esc_html( $label ); ?></strong> <span><?php echo esc_html( self::date( $note['created_gmt'] ) ); ?></span></p>
			<p class="custrefo-note-content"><?php echo esc_html( $text ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the native link for an authorized order.
	 *
	 * @param array $order Authorized order.
	 */
	private static function order_link( array $order ): void {
		?>
		<a href="<?php echo esc_url( $order['edit_url'] ); ?>">
		<?php
			/* translators: %s: WooCommerce order ID. */
			echo esc_html( sprintf( __( 'Order #%s', 'customer-reliability-for-woocommerce' ), (string) $order['id'] ) );
		?>
		</a>
		<?php
	}

	/**
	 * Format a stored UTC timestamp in the shop's timezone.
	 *
	 * @param string $gmt UTC timestamp.
	 * @return string
	 */
	private static function date( string $gmt ): string {
		$timestamp = strtotime( $gmt . ' UTC' );
		return false === $timestamp ? '' : wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Render a select without a name or required attribute inside the native form.
	 *
	 * @param string $code Active selection.
	 * @param string $help_id ID of the associated category guidance.
	 */
	private static function event_select( string $code, string $help_id ): void {
		$choices = EventCategories::available();
		if ( '' !== $code && ! isset( $choices[ $code ] ) ) {
			$choices = array( $code => EventCategories::get( $code ) ) + $choices;
		}
		?>
		<select data-custrefo-event-type aria-describedby="<?php echo esc_attr( $help_id ); ?>">
			<?php if ( '' === $code ) { ?>
				<option value=""><?php esc_html_e( 'Select an event', 'customer-reliability-for-woocommerce' ); ?></option>
			<?php } ?>
			<?php foreach ( $choices as $item => $category ) { ?>
				<option value="<?php echo esc_attr( $item ); ?>" data-help="<?php echo esc_attr( $category['help'] ); ?>" <?php selected( $code, $item ); ?>><?php echo esc_html( $category['label'] ); ?></option>
			<?php } ?>
		</select>
		<?php
	}

	/**
	 * Choose a native-order status palette independent of event categories.
	 *
	 * @param string $status WooCommerce order status.
	 * @return string
	 */
	private static function status_tone( string $status ): string {
		return match ( $status ) {
			'completed' => 'green',
			'processing' => 'blue',
			'on-hold', 'pending' => 'amber',
			default => 'neutral',
		};
	}

	/**
	 * Format all retained occurrences of a grouped event.
	 *
	 * @param array $event Active event.
	 * @return string
	 */
	private static function event_dates( array $event ): string {
		return implode( ' · ', array_map( array( self::class, 'date' ), $event['dates'] ) );
	}

	/**
	 * Translate matching evidence.
	 *
	 * @param array $keys Evidence codes.
	 * @return string[]
	 */
	private static function evidence( array $keys ): array {
		$labels = array(
			'account_id'       => __( 'account', 'customer-reliability-for-woocommerce' ),
			'billing_email'    => __( 'billing email', 'customer-reliability-for-woocommerce' ),
			'billing_phone'    => __( 'billing phone', 'customer-reliability-for-woocommerce' ),
			'shipping_phone'   => __( 'shipping phone', 'customer-reliability-for-woocommerce' ),
			'name_and_address' => __( 'name and address', 'customer-reliability-for-woocommerce' ),
			'address'          => __( 'address', 'customer-reliability-for-woocommerce' ),
		);
		return array_values( array_intersect_key( $labels, array_fill_keys( $keys, true ) ) );
	}

	/**
	 * Translate conflicting or shared signals.
	 *
	 * @param array $keys Conflict codes.
	 * @return string[]
	 */
	private static function conflicts( array $keys ): array {
		$labels = array(
			'different_accounts'      => __( 'different accounts', 'customer-reliability-for-woocommerce' ),
			'different_billing_email' => __( 'different billing emails', 'customer-reliability-for-woocommerce' ),
			'different_billing_phone' => __( 'different billing phones', 'customer-reliability-for-woocommerce' ),
			'different_billing_name'  => __( 'different billing names', 'customer-reliability-for-woocommerce' ),
			'shared_staff_account'    => __( 'shared staff account', 'customer-reliability-for-woocommerce' ),
			'frequent_email'          => __( 'frequently used email', 'customer-reliability-for-woocommerce' ),
			'frequent_phone'          => __( 'frequently used phone', 'customer-reliability-for-woocommerce' ),
			'frequent_address'        => __( 'frequently used address', 'customer-reliability-for-woocommerce' ),
		);
		return array_values( array_intersect_key( $labels, array_fill_keys( $keys, true ) ) );
	}
}
