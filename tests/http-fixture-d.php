<?php
/**
 * Synthetic-only capability fixture and opt-in instrumented HTTP measurements.
 */

if ( ! defined( 'DB_NAME' ) || 'crw_b' !== DB_NAME || '1' !== getenv( 'CRW_TEST_LOCAL' ) ) {
	return;
}

add_filter(
	'map_meta_cap',
	static function ( array $caps, string $cap, int $user, array $params ): array {
		if ( in_array( $cap, array( 'edit_post', 'edit_shop_order' ), true ) && 'synthetic_limited' === ( get_userdata( $user )->user_login ?? '' ) ) {
			$fixture = get_option( 'crw_d_fixture', array() );
			$denied = array_merge( $fixture['denied'] ?? array(), $fixture['denied_paging'] ?? array() );
			if ( in_array( (int) ( $params[0] ?? 0 ), $denied, true ) ) {
				return array( 'do_not_allow' );
			}
		}
		return $caps;
	},
	90,
	4
);

$bench = $_SERVER['HTTP_X_CRW_BENCH'] ?? '';
if ( in_array( $bench, array( 'on', 'off' ), true ) ) {
	$refund_trace = '1' === ( $_SERVER['HTTP_X_CRW_BENCH_REFUNDS'] ?? '' );
	$cap_trace = '1' === ( $_SERVER['HTTP_X_CRW_BENCH_CAPS'] ?? '' );
	if ( $refund_trace && ! defined( 'SAVEQUERIES' ) ) {
		define( 'SAVEQUERIES', true );
	}
	if ( 'off' === $bench ) {
		add_filter( 'option_active_plugins', static fn( array $plugins ): array => array_values( array_diff( $plugins, array( 'customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php' ) ) ) );
	}
	ob_start();
	$crw_started = hrtime( true );
	$crw_phase = array();
	$crw_auth = array( 'ms' => 0, 'queries' => 0, 'checks' => 0 );
	if ( $cap_trace ) {
		add_filter( 'map_meta_cap', static function ( array $caps, string $cap ) use ( &$crw_auth ): array {
			if ( ! in_array( $cap, array( 'edit_post', 'edit_shop_order' ), true ) ) {
				return $caps;
			}
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 16 ) as $frame ) {
				if ( str_starts_with( $frame['class'] ?? '', 'CustomerReliabilityForWooCommerce\\' ) ) {
					global $wpdb;
					$crw_auth['start'] = hrtime( true );
					$crw_auth['initial_queries'] = $wpdb->num_queries;
					break;
				}
			}
			return $caps;
		}, PHP_INT_MIN, 2 );
		add_filter( 'user_has_cap', static function ( array $caps, array $required, array $context ) use ( &$crw_auth ): array {
			if ( isset( $crw_auth['start'] ) && 'edit_shop_order' === ( $context[0] ?? '' ) ) {
				global $wpdb;
				$crw_auth['ms'] += ( hrtime( true ) - $crw_auth['start'] ) / 1e6;
				$crw_auth['queries'] += $wpdb->num_queries - $crw_auth['initial_queries'];
				++$crw_auth['checks'];
				unset( $crw_auth['start'] );
			}
			return $caps;
		}, PHP_INT_MAX, 3 );
	} else {
		foreach ( array( 'admin_footer', 'custrefo_list_scope_ready', 'custrefo_list_summaries_ready' ) as $point ) {
			add_action( $point, static function () use ( &$crw_phase, $point ): void { $crw_phase[$point] = hrtime( true ); }, -1000 );
		}
		add_action( 'custrefo_history_candidates_loaded', static function () use ( &$crw_auth ): void {
			global $wpdb;
			$crw_auth['start'] = hrtime( true );
			$crw_auth['initial_queries'] = $wpdb->num_queries;
		} );
		add_action( 'custrefo_history_candidates_authorized', static function () use ( &$crw_auth ): void {
			global $wpdb;
			$crw_auth['ms'] += ( hrtime( true ) - $crw_auth['start'] ) / 1e6;
			$crw_auth['queries'] += $wpdb->num_queries - $crw_auth['initial_queries'];
		} );
	}
	add_action(
		'shutdown',
		static function () use ( $crw_started, &$crw_phase, &$crw_auth, $refund_trace, $cap_trace ): void {
			global $wpdb;
			$dur = ( hrtime( true ) - $crw_started ) / 1e6;
			$metrics = array(
				'app;dur=' . round( $dur, 3 ),
				'queries;desc="' . $wpdb->num_queries . '"',
				'peak;desc="' . memory_get_peak_usage() . '"',
			);
			if ( isset( $crw_phase['custrefo_list_summaries_ready'], $crw_phase['custrefo_list_scope_ready'], $crw_phase['admin_footer'] ) ) {
				$metrics[] = 'scope;dur=' . round( ( $crw_phase['custrefo_list_scope_ready'] - $crw_phase['admin_footer'] ) / 1e6, 3 );
				$metrics[] = 'summaries;dur=' . round( ( $crw_phase['custrefo_list_summaries_ready'] - $crw_phase['custrefo_list_scope_ready'] ) / 1e6, 3 );
				$metrics[] = 'auth;dur=' . round( $crw_auth['ms'], 3 );
				$metrics[] = 'authq;desc="' . $crw_auth['queries'] . '"';
			}
			if ( $cap_trace ) {
				$metrics[] = 'auth;dur=' . round( $crw_auth['ms'], 3 );
				$metrics[] = 'authq;desc="' . $crw_auth['queries'] . '"';
				$metrics[] = 'authn;desc="' . $crw_auth['checks'] . '"';
			}
			if ( $refund_trace ) {
				$queries = array_filter( $wpdb->queries ?? array(), static fn( array $entry ): bool => str_contains( $entry[0], ' AS operations,' ) && str_contains( $entry[0], ' AS currency_min' ) );
				$metrics[] = 'refund;dur=' . round( 1000 * array_sum( array_column( $queries, 1 ) ), 3 );
				$metrics[] = 'refundq;desc="' . count( $queries ) . '"';
			}
			header( 'Server-Timing: ' . implode( ', ', $metrics ) );
		},
		-1000
	);
}
