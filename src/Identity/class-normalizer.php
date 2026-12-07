<?php
/**
 * Normalization of WooCommerce customer signals.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce\Identity;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

defined( 'ABSPATH' ) || exit;

/** Builds request-local profiles and keyed tokens. */
final class Normalizer {

	public const VERSION        = 1;
	public const ACCOUNT        = 1;
	public const EMAIL          = 2;
	public const PHONE          = 3;
	public const ADDRESS        = 4;
	public const PERSON_ADDRESS = 5;

	/**
	 * Read a profile without copying it into the database.
	 *
	 * @param \WC_Order $order Order snapshot.
	 * @return array
	 */
	public static function profile( \WC_Order $order ): array {
		return array(
			'account'  => (int) $order->get_customer_id( 'edit' ),
			'email'    => self::email( $order->get_billing_email( 'edit' ) ),
			'billing'  => self::address_side( self::stored_address( $order, 'billing' ) ),
			'shipping' => self::address_side( self::stored_address( $order, 'shipping' ) ),
		);
	}

	/**
	 * Use WooCommerce's edit context consistently between cron and admin requests.
	 *
	 * @param \WC_Order $order Order snapshot.
	 * @param string    $side Billing or shipping.
	 * @return array
	 */
	private static function stored_address( \WC_Order $order, string $side ): array {
		$address = array();
		foreach ( array( 'first_name', 'last_name', 'phone', 'address_1', 'address_2', 'city', 'state', 'country', 'postcode' ) as $field ) {
			$getter            = 'get_' . $side . '_' . $field;
			$address[ $field ] = $order->$getter( 'edit' );
		}
		return $address;
	}

	/**
	 * Compute exact lookup keys with separate HMAC domains by kind.
	 *
	 * @param array  $profile Normalized profile.
	 * @param string $key Site-specific secret.
	 * @return array
	 */
	public static function tokens( array $profile, string $key ): array {
		$groups = array(
			self::ACCOUNT        => array( $profile['account'] > 0 ? (string) $profile['account'] : '' ),
			self::EMAIL          => array( $profile['email'] ),
			self::PHONE          => array( $profile['billing']['phone'], $profile['shipping']['phone'] ),
			self::ADDRESS        => array( $profile['billing']['address'], $profile['shipping']['address'] ),
			self::PERSON_ADDRESS => array( $profile['billing']['person_address'], $profile['shipping']['person_address'] ),
		);

		$tokens = array();
		foreach ( $groups as $kind => $values ) {
			foreach ( array_unique( $values ) as $value ) {
				if ( '' !== $value ) {
					$tokens[ $kind ][] = hash_hmac( 'sha256', 'custrefo:v' . self::VERSION . ":$kind:$value", $key );
				}
			}
		}
		return $tokens;
	}

	/**
	 * Canonicalize a valid e-mail and keep mailbox aliases intact.
	 *
	 * @param string $value Billing e-mail.
	 * @return string
	 */
	public static function email( string $value ): string {
		$value = self::text( $value );
		$at    = strrpos( $value, '@' );
		if ( false === $at || 0 === $at || strlen( $value ) - 1 === $at || preg_match( '/\s/u', $value ) ) {
			return '';
		}
		$info = array();
		$host = idn_to_ascii( substr( $value, $at + 1 ), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info );
		if ( false === $host || ! empty( $info['errors'] ) ) {
			return '';
		}
		$email = substr( $value, 0, $at ) . '@' . $host;
		return filter_var( $email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE ) ? $email : '';
	}

	/**
	 * Normalize a valid international or region-qualified telephone number.
	 *
	 * @param string $value Phone.
	 * @param string $country ISO region from that same address.
	 * @return string
	 */
	public static function phone( string $value, string $country ): string {
		$value   = self::text( $value );
		$country = strtoupper( $country );
		if ( '' === $value || ! preg_match( '/^[+\p{Nd}(][\p{Nd} .()\/-]*$/uD', $value ) ) {
			return '';
		}
		if ( str_starts_with( $value, '00' ) ) {
			$value = '+' . substr( $value, 2 );
		}
		$phones = PhoneNumberUtil::getInstance();
		try {
			$number = $phones->parse( $value, preg_match( '/^[A-Z]{2}$/D', $country ) ? $country : null );
		} catch ( NumberParseException ) {
			return '';
		}
		if ( $number->hasExtension() || ! $phones->isValidNumber( $number ) ) {
			return '';
		}
		return $phones->format( $number, PhoneNumberFormat::E164 );
	}

	/**
	 * Normalize one independent address and its contact data.
	 *
	 * @param array $fields Billing or shipping fields.
	 * @return array
	 */
	public static function address_side( array $fields ): array {
		$country  = strtoupper( self::text( (string) ( $fields['country'] ?? '' ) ) );
		$line     = self::address_line( (string) ( $fields['address_1'] ?? '' ), $country );
		$unit     = self::address_line( (string) ( $fields['address_2'] ?? '' ), $country );
		$city     = self::text( (string) ( $fields['city'] ?? '' ) );
		$state    = self::text( (string) ( $fields['state'] ?? '' ) );
		$postcode = self::text( (string) ( $fields['postcode'] ?? '' ) );
		if ( in_array( $country, array( 'PL', 'GB', 'CA', 'US', 'NL', 'PT', 'BR', 'JP', 'SE', 'IE' ), true ) ) {
			$postcode = str_replace( array( ' ', '-' ), '', $postcode );
		}
		$valid_postcode = preg_match( '/^[a-z0-9][a-z0-9 -]{0,15}$/D', $postcode )
			&& ( 'PL' !== $country || preg_match( '/^[0-9]{5}$/D', $postcode ) );
		if ( 'PL' === $country ) {
			$unit = (string) preg_replace( '/^(mieszkanie|m|lokal|lok) +(?=[0-9])/u', '', $unit );
			if ( '' === $unit && preg_match( '/^(.*\s[0-9]+[a-z]?)\/([0-9]+[a-z]?)$/uD', $line, $parts ) ) {
				$line = $parts[1];
				$unit = $parts[2];
			}
		}

		$first   = self::text( (string) ( $fields['first_name'] ?? '' ) );
		$last    = self::text( (string) ( $fields['last_name'] ?? '' ) );
		$person  = '' !== $first && '' !== $last ? (string) wp_json_encode( array( $first, $last ) ) : '';
		$address = '';
		if ( preg_match( '/^[A-Z]{2}$/D', $country ) && '' !== $line && '' !== $city && $valid_postcode
			&& ( ! in_array( $country, array( 'US', 'CA', 'AU', 'BR' ), true ) || '' !== $state ) ) {
			$address = (string) wp_json_encode( array( $country, $postcode, $state, $city, $line, $unit ) );
		}

		return array(
			'phone'          => self::phone( (string) ( $fields['phone'] ?? '' ), $country ),
			'person'         => $person,
			'address'        => $address,
			'person_address' => '' !== $person && '' !== $address ? (string) wp_json_encode( array( $person, $address ) ) : '',
		);
	}

	/**
	 * Normalize address separators without discarding unit numbers.
	 *
	 * @param string $value Address line.
	 * @param string $country ISO country.
	 * @return string
	 */
	private static function address_line( string $value, string $country ): string {
		$value = self::text( $value );
		$value = (string) preg_replace( '/\s*\/\s*/u', '/', $value );
		$value = (string) preg_replace( '/(?<=\p{L})[.]($| )/u', '$1', $value );
		if ( 'PL' === $country ) {
			$value = (string) preg_replace( '/^(ulica|ul) +/u', '', $value );
			$value = (string) preg_replace( '/^(aleja|al) +/u', 'al ', $value );
		}
		return $value;
	}

	/**
	 * Canonicalize Unicode and whitespace without stripping letters or accents.
	 *
	 * @param string $value Input text.
	 * @return string
	 */
	private static function text( string $value ): string {
		if ( strlen( $value ) > 1024 || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}
		$value = \Normalizer::normalize( $value, \Normalizer::FORM_C );
		if ( false === $value ) {
			return '';
		}
		return mb_strtolower( trim( (string) preg_replace( '/[\p{Z}\s]+/u', ' ', $value ) ), 'UTF-8' );
	}
}
