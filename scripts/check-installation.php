<?php
/**
 * Read-only resource inventory for switching from a prerelease to 1.0.2.
 *
 * Run with wp eval-file scripts/check-installation.php --skip-plugins --skip-themes.
 */

namespace CustomerReliabilityForWooCommerce\Diagnostics;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

final class InstallationCheck {

	private const TABLES = array( 'orders', 'tokens', 'records', 'event_categories' );
	private const OPTIONS = array( 'schema_version', 'settings', 'hmac_key', 'index_state', 'paused', 'repair_required', 'worker_error', 'records_maintenance', 'scope_changed' );
	private const SCREEN_OPTIONS = array(
		'manageedit-shop_ordercolumnshidden',
		'managewoocommerce_page_wc-orderscolumnshidden',
		'closedpostboxes_shop_order',
		'closedpostboxes_woocommerce_page_wc-orders',
		'metaboxhidden_shop_order',
		'metaboxhidden_woocommerce_page_wc-orders',
		'meta-box-order_shop_order',
		'meta-box-order_woocommerce_page_wc-orders',
	);

	public static function run(): array {
		global $wpdb;
		$file = WP_PLUGIN_DIR . '/customer-reliability-for-woocommerce/customer-reliability-for-woocommerce.php';
		$header = is_readable( $file ) ? get_file_data( $file, array( 'version' => 'Version' ) ) : array();
		$result = array( 'installed_version' => $header['version'] ?? null, 'legacy' => array(), 'current' => array() );
		$namespaces = array( 'legacy' => 'crw_wc', 'current' => 'custrefo' );
		foreach ( $namespaces as $kind => $prefix ) {
			$network_cursor = is_multisite() && self::present(
				$wpdb->prepare( 'SELECT 1 FROM %i WHERE site_id=%d AND BINARY meta_key=%s LIMIT 1', $wpdb->sitemeta, get_current_network_id(), $prefix . '_uninstall_cursor' )
			);
			$result[ $kind ] = array( 'network_checkpoint' => $network_cursor, 'sites' => array() );
		}

		$offset = 0;
		do {
			$sites = is_multisite()
				? get_sites( array( 'network_id' => get_current_network_id(), 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC', 'number' => 100, 'offset' => $offset ) )
				: array( get_current_blog_id() );
			foreach ( $sites as $site ) {
				if ( is_multisite() ) {
					switch_to_blog( (int) $site );
				}
				try {
					foreach ( $namespaces as $kind => $prefix ) {
						$found = self::site( $prefix );
						if ( $found ) {
							$result[ $kind ]['sites'][ (int) $site ] = $found;
						}
					}
				} finally {
					if ( is_multisite() ) {
						restore_current_blog();
					}
				}
			}
			$offset += count( $sites );
		} while ( 100 === count( $sites ) );
		return $result;
	}

	private static function present( string $query ): bool {
		global $wpdb;
		$value = $wpdb->get_var( $query );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not verify the resource inventory.' );
		}
		return null !== $value;
	}

	private static function table( string $table ): bool {
		global $wpdb;
		return self::present( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	private static function site( string $prefix ): array {
		global $wpdb;
		$found = array();
		foreach ( self::TABLES as $suffix ) {
			if ( self::table( $wpdb->prefix . $prefix . '_' . $suffix ) ) {
				$found['tables'][] = $suffix;
			}
		}
		foreach ( self::OPTIONS as $suffix ) {
			if ( self::present( $wpdb->prepare( 'SELECT 1 FROM %i WHERE option_name=%s AND BINARY option_name=%s LIMIT 1', $wpdb->options, $prefix . '_' . $suffix, $prefix . '_' . $suffix ) ) ) {
				$found['options'][] = $suffix;
			}
		}

		$tick = $prefix . '_index_tick';
		foreach ( (array) get_option( 'cron', array() ) as $hooks ) {
			if ( is_array( $hooks ) && isset( $hooks[ $tick ] ) ) {
				$found['cron'] = true;
				break;
			}
		}
		$group = $prefix . '_index';
		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		if ( self::table( $actions ) && self::table( $groups ) && self::present(
			$wpdb->prepare(
				'SELECT 1 FROM %i g LEFT JOIN %i a ON a.group_id=g.group_id WHERE BINARY g.slug=%s AND (BINARY a.hook=%s OR a.action_id IS NULL) LIMIT 1',
				$groups, $actions, $group, $tick
			)
		) ) {
			$found['action_scheduler'] = true;
		}
		if ( 'crw_wc' === $prefix && self::present(
			$wpdb->prepare(
				'SELECT 1 FROM %i t JOIN %i tax USING(term_id) LEFT JOIN %i r USING(term_taxonomy_id) LEFT JOIN %i p ON p.ID=r.object_id
				WHERE tax.taxonomy=%s AND BINARY t.name=%s AND (r.object_id IS NULL OR (p.post_type=%s AND BINARY p.post_title=%s)) LIMIT 1',
				$wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->posts, 'action-group', $group, 'scheduled-action', $tick
			)
		) ) {
			$found['action_scheduler_posts'] = true;
		}

		$marker = '_' . $prefix . '_note_origin';
		if ( self::present(
			$wpdb->prepare(
				'SELECT 1 FROM %i m LEFT JOIN %i c ON c.comment_ID=m.comment_id
				WHERE m.meta_key=%s AND BINARY m.meta_key=%s AND (c.comment_ID IS NULL OR c.comment_type=%s) LIMIT 1',
				$wpdb->commentmeta, $wpdb->comments, $marker, $marker, 'order_note'
			)
		) ) {
			$found['note_metadata'] = true;
		}
		if ( self::screen_preferences( $prefix . '_history' ) ) {
			$found['screen_preferences'] = true;
		}
		$lock = $prefix . '_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 48 );
		if ( self::present( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ) ) {
			$found['worker_lock'] = true;
		}
		return $found;
	}

	private static function screen_preferences( string $id ): bool {
		global $wpdb;
		$contains = '%' . $wpdb->esc_like( $id ) . '%';
		foreach ( self::SCREEN_OPTIONS as $option ) {
			$last = 0;
			do {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT umeta_id,meta_value FROM %i WHERE (BINARY meta_key=%s OR BINARY meta_key=%s)
						AND meta_value LIKE %s AND umeta_id>%d ORDER BY umeta_id LIMIT 100',
						$wpdb->usermeta, $option, $wpdb->prefix . $option, $contains, $last
					),
					ARRAY_A
				);
				if ( '' !== $wpdb->last_error ) {
					throw new \RuntimeException( 'Could not verify screen preferences.' );
				}
				foreach ( $rows as $row ) {
					$last = (int) $row['umeta_id'];
					$stored = is_serialized( $row['meta_value'] ) ? unserialize( trim( $row['meta_value'] ), array( 'allowed_classes' => false ) ) : null;
					if ( ! is_array( $stored ) ) {
						continue;
					}
					foreach ( $stored as $value ) {
						if ( $id === $value || ( str_starts_with( $option, 'meta-box-order_' ) && is_string( $value ) && in_array( $id, explode( ',', $value ), true ) ) ) {
							return true;
						}
					}
				}
			} while ( 100 === count( $rows ) );
		}
		return false;
	}
}

global $wpdb;
$previous = $wpdb->suppress_errors( true );
try {
	$result = InstallationCheck::run();
} catch ( \Throwable $exception ) {
	$result = null;
} finally {
	$wpdb->suppress_errors( $previous );
}
if ( null === $result ) {
	\WP_CLI::error( 'Could not verify plugin resources. Check database access before proceeding.' );
}
\WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT ) );
