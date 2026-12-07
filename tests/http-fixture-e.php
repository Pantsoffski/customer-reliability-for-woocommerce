<?php
/** Synthetic HTTP failure injection and local mail observation for stage E. */

if ( ! defined( 'DB_NAME' ) || 'crw_b' !== DB_NAME || '1' !== getenv( 'CRW_TEST_LOCAL' ) ) {
	return;
}

$crw_fault = $_SERVER['HTTP_X_CRW_SYNTHETIC_FAILURE'] ?? '';
if ( in_array( $crw_fault, array( 'write', 'both' ), true ) ) {
	add_filter(
		'query',
		static function ( string $sql ): string {
			global $wpdb;
			if ( str_starts_with( $sql, 'INSERT INTO `' . $wpdb->prefix . 'custrefo_orders`' ) ) {
				$count = (int) get_option( 'crw_e_fault_count', 0 );
				update_option( 'crw_e_fault_count', $count + 1, false );
				throw new RuntimeException( 'Synthetic CRW index write failure.' );
			}
			return $sql;
		}
	);
	if ( 'both' === $crw_fault ) {
		add_filter( 'pre_update_option_custrefo_repair_required', static function (): never {
			$count = (int) get_option( 'crw_e_repair_fault_count', 0 );
			update_option( 'crw_e_repair_fault_count', $count + 1, false );
			throw new RuntimeException( 'Synthetic CRW repair option write failure.' );
		} );
	}
}

add_filter(
	'pre_wp_mail',
	static function ( mixed $result, array $mail ): bool {
		foreach ( (array) $mail['to'] as $address ) {
			if ( is_string( $address ) && str_starts_with( $address, 'crw-e-checkout-' ) && str_ends_with( $address, '@example.invalid' ) ) {
				$sent = get_option( 'crw_e_mail_receipts', array() );
				$sent[] = $address;
				update_option( 'crw_e_mail_receipts', array_values( array_unique( $sent ) ), false );
			}
		}
		return true;
	},
	20,
	2
);
