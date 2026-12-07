<?php
/**
 * Cleanup of reserved Action Scheduler jobs, with WooCommerce inactive or absent.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Targets actions only when both the exact group and hook belong to CRW. */
final class SchedulerCleanup {

	/**
	 * Test for the presence of a physical scheduler table.
	 *
	 * @param string $table Prefixed table name.
	 * @return bool
	 */
	private static function exists( string $table ): bool {
		global $wpdb;
		return (bool) Database::rows( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Cancel pending jobs on deactivation, or erase all statuses on uninstall.
	 *
	 * @param bool  $uninstall Delete actions and logs.
	 * @param float $deadline Time budget for uninstall, in epoch seconds.
	 */
	public static function clean( bool $uninstall, float $deadline = PHP_FLOAT_MAX ): void {
		global $wpdb;

		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		if ( self::exists( $actions ) && self::exists( $groups ) ) {
			$logs     = $wpdb->prefix . 'actionscheduler_logs';
			$has_logs = $uninstall && self::exists( $logs );
			foreach ( Resources::AS_HOOKS as $hook ) {
				self::clean_tables( $actions, $groups, $has_logs ? $logs : '', $hook, $uninstall, $deadline );
			}
			if ( $uninstall ) {
				Database::execute(
					$wpdb->prepare( 'DELETE g FROM %i g LEFT JOIN %i a ON a.group_id=g.group_id WHERE BINARY g.slug=%s AND a.action_id IS NULL', $groups, $actions, Resources::AS_GROUP )
				);
			}
		}
	}

	/**
	 * Clean the current Action Scheduler datastore in short transactions.
	 *
	 * @param string $actions Actions table.
	 * @param string $groups Groups table.
	 * @param string $logs Logs table if it exists.
	 * @param string $hook Owned hook.
	 * @param bool   $uninstall Whether to remove every status.
	 * @param float  $deadline Budget for this uninstall attempt.
	 * @throws \RuntimeException When the cleanup must be resumed.
	 */
	private static function clean_tables( string $actions, string $groups, string $logs, string $hook, bool $uninstall, float $deadline ): void {
		global $wpdb;

		if ( ! $uninstall ) {
			Database::execute(
				$wpdb->prepare(
					'UPDATE %i a JOIN %i g ON a.group_id=g.group_id SET a.status=%s WHERE g.slug=%s AND BINARY g.slug=%s AND a.hook=%s AND BINARY a.hook=%s AND a.status=%s',
					$actions,
					$groups,
					'canceled',
					Resources::AS_GROUP,
					Resources::AS_GROUP,
					$hook,
					$hook,
					'pending'
				)
			);
			return;
		}

		do {
			if ( microtime( true ) >= $deadline ) {
				throw new \RuntimeException( 'CRW scheduler cleanup ran out of time.' );
			}
			$count = Database::transaction(
				static function () use ( $wpdb, $actions, $groups, $logs, $hook ): int {
					$rows = Database::rows(
						$wpdb->prepare(
							'SELECT a.action_id FROM %i a JOIN %i g ON a.group_id=g.group_id WHERE g.slug=%s AND BINARY g.slug=%s AND a.hook=%s AND BINARY a.hook=%s ORDER BY a.action_id LIMIT 200 FOR UPDATE',
							$actions,
							$groups,
							Resources::AS_GROUP,
							Resources::AS_GROUP,
							$hook,
							$hook
						)
					);
					$ids  = array_map( 'intval', array_column( $rows, 'action_id' ) );
					if ( ! $ids ) {
						return 0;
					}

					// IDs come from the locked, ownership-filtered rows above and are cast to integers.
					$id_list = implode( ',', $ids );
					if ( '' !== $logs ) {
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated integer list.
						Database::execute( $wpdb->prepare( "DELETE FROM %i WHERE action_id IN ($id_list)", $logs ) );
					}
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated integer list.
					Database::execute( $wpdb->prepare( "DELETE FROM %i WHERE action_id IN ($id_list)", $actions ) );
					return count( $ids );
				}
			);
		} while ( $count );
	}
}
