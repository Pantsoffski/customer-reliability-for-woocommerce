<?php
/**
 * Pairwise matching of normalized order profiles.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce\Identity;

defined( 'ABSPATH' ) || exit;

/** Produces explainable identification evidence for a single pair. */
final class Matcher {

	/**
	 * Compare only the two supplied orders.
	 *
	 * @param array $subject Source profile.
	 * @param array $candidate Earlier profile.
	 * @param array $frequent Token kinds whose candidate lookup overflowed.
	 * @param bool  $staff_account Whether the source is associated with shop staff.
	 * @return array|null
	 */
	public static function compare( array $subject, array $candidate, array $frequent = array(), bool $staff_account = false ): ?array {
		$same_account   = $subject['account'] > 0 && $subject['account'] === $candidate['account'];
		$email          = self::same( $subject['email'], $candidate['email'] );
		$billing_phone  = self::same( $subject['billing']['phone'], $candidate['billing']['phone'] );
		$phone          = self::common( $subject, $candidate, 'phone' );
		$person_address = self::common( $subject, $candidate, 'person_address' );
		$address        = self::common( $subject, $candidate, 'address' );
		$basis          = array_keys(
			array_filter(
				array(
					'account_id'       => $same_account,
					'billing_email'    => $email,
					'billing_phone'    => $billing_phone,
					'shipping_phone'   => $phone && ! $billing_phone,
					'name_and_address' => $person_address,
					'address'          => $address && ! $person_address,
				)
			)
		);
		if ( ! $basis ) {
			return null;
		}

		$shared_account    = $same_account && $staff_account;
		$shared_email      = $email && in_array( Normalizer::EMAIL, $frequent, true );
		$shared_phone      = $phone && in_array( Normalizer::PHONE, $frequent, true );
		$shared_address    = $address && in_array( Normalizer::ADDRESS, $frequent, true );
		$conflicts         = array_keys(
			array_filter(
				array(
					'different_accounts'      => $subject['account'] > 0 && $candidate['account'] > 0 && ! $same_account,
					'different_billing_email' => self::different( $subject['email'], $candidate['email'] ),
					'different_billing_phone' => self::different( $subject['billing']['phone'], $candidate['billing']['phone'] ),
					'different_billing_name'  => self::different( $subject['billing']['person'], $candidate['billing']['person'] ),
					'shared_staff_account'    => $shared_account,
					'frequent_email'          => $shared_email,
					'frequent_phone'          => $shared_phone,
					'frequent_address'        => $shared_address,
				)
			)
		);
		$strong_account    = $same_account && ! $shared_account;
		$strong_contacts   = $email && ! $shared_email && ( ( $billing_phone && ! $shared_phone )
			|| ( self::same( $subject['billing']['person_address'], $candidate['billing']['person_address'] ) && ! $shared_address ) );
		$identity_conflict = (bool) array_intersect( $conflicts, array( 'different_accounts', 'different_billing_email', 'different_billing_phone', 'different_billing_name', 'shared_staff_account' ) );

		$confidence = 'possible';
		if ( ! $identity_conflict && ( $strong_account || $strong_contacts ) ) {
			$confidence = 'strong';
		} elseif ( ! in_array( 'different_accounts', $conflicts, true ) && ( $strong_account || ( $person_address && ! $identity_conflict ) ) ) {
			$confidence = 'probable';
		}
		return array(
			'basis'      => $basis,
			'confidence' => $confidence,
			'conflicts'  => $conflicts,
		);
	}

	/**
	 * Compare a field across the known billing and shipping values.
	 *
	 * @param array  $a First profile.
	 * @param array  $b Second profile.
	 * @param string $field Normalized field name.
	 * @return bool
	 */
	private static function common( array $a, array $b, string $field ): bool {
		$left  = array( $a['billing'][ $field ], $a['shipping'][ $field ] );
		$right = array( $b['billing'][ $field ], $b['shipping'][ $field ] );
		return (bool) array_filter( array_intersect( $left, $right ), 'strlen' );
	}

	/**
	 * Compare two populated signals.
	 *
	 * @param string $a First value.
	 * @param string $b Second value.
	 * @return bool
	 */
	private static function same( string $a, string $b ): bool {
		return '' !== $a && $a === $b;
	}

	/**
	 * Recognize conflicting populated signals.
	 *
	 * @param string $a First value.
	 * @param string $b Second value.
	 * @return bool
	 */
	private static function different( string $a, string $b ): bool {
		return '' !== $a && '' !== $b && $a !== $b;
	}
}
