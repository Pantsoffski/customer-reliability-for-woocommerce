<?php
/**
 * Private administration transport.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Routes only authenticated POST operations to the existing order APIs. */
final class AdminAjax {

	public const ACTION = 'custrefo_panel';

	/**
	 * Nonce action for a group of operations on one order.
	 *
	 * @param int    $id Anchor order.
	 * @param string $group Operation group.
	 * @return string
	 */
	public static function nonce_action( int $id, string $group ): string {
		return self::ACTION . ':' . $group . ':' . $id;
	}

	/** Validate the HTTP request and reply with escaped view fragments. */
	public static function handle(): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compare against the exact HTTP method.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::fail( History::denied(), 405 );
		}

		$raw       = self::field( 'order' );
		$id        = (int) $raw;
		$operation = self::field( 'operation' );
		$nonce     = AdminNonce::post( 'nonce' );
		if ( 'progress' === $operation ) {
			if ( ! History::operator() || '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( 0, 'progress' ) ) ) {
				self::fail( History::denied(), 403 );
			}
			$state   = AdminProgress::snapshot();
			$compact = '1' === self::field( 'compact' );
			wp_send_json_success(
				array(
					'html'     => self::html( static fn() => AdminProgress::render( $state, $compact ) ),
					'complete' => $state['complete'],
				)
			);
		}
		$group = match ( $operation ) {
			'history', 'subsequent', 'events', 'excluded' => 'read',
			'add_event', 'change_event', 'remove_event' => 'event',
			'exclude', 'restore' => 'pair',
			default => '',
		};
		if ( $id < 1 || (string) $id !== $raw || '' === $group || ! History::operator()
			|| '' === $nonce || ! wp_verify_nonce( $nonce, self::nonce_action( $id, $group ) )
			|| ! current_user_can( 'edit_shop_order', $id ) ) {
			self::fail( History::denied(), 403 );
		}

		try {
			$response = self::route( $id, $operation, $group );
		} catch ( \Throwable $exception ) {
			$response = History::unavailable();
		}
		if ( is_wp_error( $response ) ) {
			$status = match ( $response->get_error_code() ) {
				'custrefo_forbidden' => 403,
				'custrefo_stale_cursor', 'custrefo_event_conflict' => 409,
				'custrefo_invalid_record' => 400,
				default => 503,
			};
			self::fail( $response, $status );
		}
		wp_send_json_success( $response );
	}

	/**
	 * Dispatch a validated request.
	 *
	 * @param int    $id Anchor order.
	 * @param string $operation Allowed operation.
	 * @param string $group Operation group.
	 * @return array|\WP_Error
	 */
	private static function route( int $id, string $operation, string $group ): array|\WP_Error {
		if ( 'event' === $group ) {
			$code        = self::field( 'code' );
			$description = 'remove_event' === $operation ? null : self::description();
			if ( is_wp_error( $description ) ) {
				return $description;
			}
			$result = match ( $operation ) {
				'add_event' => Records::add_event( $id, $code, $description ?? '' ),
				'change_event' => Records::change_event( $id, $code, self::field( 'replacement' ), $description ),
				'remove_event' => Records::remove_event( $id, $code ),
			};
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return self::events( $id, $result ? __( 'Events updated.', 'customer-reliability-for-woocommerce' ) : __( 'No event changes were needed.', 'customer-reliability-for-woocommerce' ) );
		}
		if ( 'events' === $operation ) {
			return self::events( $id );
		}

		if ( ! AdminCursor::available() ) {
			return History::unavailable();
		}
		$state  = Worker::status();
		$cursor = new AdminCursor( $id, $state['generation'], Settings::get() );
		$token  = self::field( 'cursor' );
		$before = '' === $token && 'read' === $group ? array() : $cursor->open( $operation, $token );
		if ( null === $before ) {
			return self::stale();
		}
		if ( 'pair' === $group ) {
			$result = Records::set_pair_excluded( $id, $before['other'], 'exclude' === $operation );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return array(
				'message' => 'exclude' === $operation
					? __( 'This order pair is now excluded.', 'customer-reliability-for-woocommerce' )
					: __( 'Standard matching was restored for this pair.', 'customer-reliability-for-woocommerce' ),
			);
		}
		if ( 'excluded' === $operation ) {
			$result = Records::excluded_pairs( $id, $before['record'] ?? null );
			return is_wp_error( $result ) ? $result : array(
				'html' => self::html( static fn() => AdminView::excluded( $result['pairs'], $cursor ) ),
				'next' => $result['next'] ? $cursor->issue( 'excluded', array( 'record' => $result['next'] ) ) : null,
			);
		}

		$order = $before['order'] ?? null;
		$page  = Notes::history( $id, 20, $order, 40, $before['note'] ?? null, 'subsequent' === $operation );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		if ( $page['index']['generation'] !== $state['generation'] ) {
			return self::stale();
		}
		$members = hash( 'sha256', wp_json_encode( array( array_column( $page['strong'], 'id' ), array_column( $page['possible'], 'id' ) ) ) );
		if ( isset( $before['members'] ) && $members !== $before['members'] ) {
			return self::stale();
		}
		$response = array(
			'html'       => self::html( static fn() => AdminView::history( $page, $cursor ) ),
			'next_order' => $page['next'] ? $cursor->issue( $operation, array( 'order' => $page['next'] ) ) : null,
			'next_note'  => $page['note_next'] ? $cursor->issue(
				$operation,
				array(
					'order'   => $order,
					'note'    => $page['note_next'],
					'members' => $members,
				)
			) : null,
		);
		if ( ! $before && 'history' === $operation ) {
			$events                     = self::events( $id );
			$response['events_html']    = is_wp_error( $events ) ? '<p>' . esc_html( $events->get_error_message() ) . '</p>' : $events['html'];
			$response['current_issue']  = ! is_wp_error( $events ) && $events['current_issue'];
			$excluded                   = Records::excluded_pairs( $id );
			$response['has_exclusions'] = ! is_wp_error( $excluded ) && ( $excluded['pairs'] || $excluded['next'] );
		}
		return $response;
	}

	/**
	 * Render events on the current order.
	 *
	 * @param int    $id Anchor order.
	 * @param string $message Optional mutation status.
	 * @return array|\WP_Error
	 */
	private static function events( int $id, string $message = '' ): array|\WP_Error {
		$events = Records::events( $id );
		return is_wp_error( $events ) ? $events : array(
			'html'          => self::html( static fn() => AdminView::events( $events ) ),
			'message'       => $message,
			'current_issue' => (bool) $events,
		);
	}

	/**
	 * Capture an escaped fragment without emitting a partial HTTP response.
	 *
	 * @param callable $render View function.
	 * @return string
	 */
	private static function html( callable $render ): string {
		ob_start();
		try {
			$render();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/**
	 * Read a bounded token, ID, or enum without coercing malformed input.
	 *
	 * @param string $name Expected POST key.
	 * @return string
	 */
	private static function field( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Both grammars reject all escaped characters.
		$value   = $_POST[ $name ] ?? '';
		$pattern = in_array( $name, array( 'code', 'replacement' ), true ) ? '/\A[a-z0-9_:-]{0,64}\z/D' : '/\A[a-zA-Z0-9._-]{0,450}\z/D';
		// No character accepted by either grammar is escaped by WordPress's request slashing.
		return is_string( $value ) && preg_match( $pattern, $value ) ? $value : '!';
	}

	/** Preserve the distinction between an omitted description and an empty one. */
	private static function description(): string|\WP_Error|null {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The authorized event route calls this reader after verifying the nonce.
		if ( ! array_key_exists( 'description', $_POST ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Read the type first, then unslash and pass text to the shared Records sanitizer.
		$value = $_POST['description'];
		return is_string( $value ) ? wp_unslash( $value ) : Records::invalid_description();
	}

	/**
	 * Produce the same error for expired, stale or invalid tokens.
	 *
	 * @return \WP_Error
	 */
	private static function stale(): \WP_Error {
		return new \WP_Error( 'custrefo_stale_cursor', __( 'The history view changed or expired. Reload the first page.', 'customer-reliability-for-woocommerce' ) );
	}

	/**
	 * Return a public-safe error to the authenticated admin UI.
	 *
	 * @param \WP_Error $error Expected application error.
	 * @param int       $status HTTP status code.
	 */
	private static function fail( \WP_Error $error, int $status ): never {
		wp_send_json_error(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
			),
			$status
		);
		exit;
	}
}
