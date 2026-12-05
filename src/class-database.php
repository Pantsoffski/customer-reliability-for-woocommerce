<?php
/**
 * Database operations for CRW-owned data.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Keeps query failures out of HTML responses and propagates them to the caller. */
final class Database {

	/**
	 * Execute an already prepared statement.
	 *
	 * @param string $sql Prepared SQL.
	 * @throws \RuntimeException When the write fails.
	 * @return int Affected rows.
	 */
	public static function execute( string $sql ): int {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Caller prepares all values and identifiers.
			$result = $wpdb->query( $sql );
			if ( false === $result ) {
				throw new \RuntimeException( 'CRW database write failed.' );
			}
			return (int) $result;
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Read a prepared query.
	 *
	 * @param string $sql Prepared SQL.
	 * @throws \RuntimeException When the read fails.
	 * @return array
	 */
	public static function rows( string $sql ): array {
		global $wpdb;

		$previous = $wpdb->suppress_errors( true );
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Index reads use the current transactional state. Caller prepares SQL.
			$result = $wpdb->get_results( $sql, ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				throw new \RuntimeException( 'CRW database read failed.' );
			}
			return is_array( $result ) ? $result : array();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	/**
	 * Run a short transaction outside order-save callbacks.
	 *
	 * @param callable $operation Operation to run.
	 * @throws \Throwable When an operation in the transaction fails.
	 * @return mixed
	 */
	public static function transaction( callable $operation ): mixed {
		self::execute( 'START TRANSACTION' );
		try {
			$result = $operation();
			self::execute( 'COMMIT' );
			return $result;
		} catch ( \Throwable $exception ) {
			self::execute( 'ROLLBACK' );
			throw $exception;
		}
	}
}
