<?php
/**
 * Built-in event types and local extension registration.
 *
 * @package CustomerReliabilityForWooCommerce
 */

namespace CustomerReliabilityForWooCommerce;

defined( 'ABSPATH' ) || exit;

/** Provides stable identifiers and safe presentation for order event categories. */
final class EventCategories {

	public const HOOK   = 'custrefo_register_event_categories_v1';
	private const TONES = array( 'red', 'amber', 'blue', 'neutral' );
	private const ICONS = array( 'warning', 'phone', 'dismiss', 'flag', 'info' );

	/**
	 * Definitions registered for the current site and request.
	 *
	 * @var array<int,array>
	 */
	private static array $extensions = array();

	/**
	 * Register a category from a trusted subscriber to the versioned PHP action.
	 *
	 * @param string $owner Stable extension namespace.
	 * @param string $code Full ID in the owner's namespace.
	 * @param string $meaning Stable identity of the business concept.
	 * @param array  $definition Text label, help, tone, icon and active flag.
	 * @return bool Whether registration succeeded.
	 */
	public static function register( string $owner, string $code, string $meaning, array $definition ): bool {
		global $wpdb;
		$site = get_current_blog_id();
		if ( ! doing_action( self::HOOK ) || ! isset( self::$extensions[ $site ] )
			|| (int) get_option( Resources::SCHEMA ) !== Schema::VERSION
			|| ! preg_match( '/\A[a-z][a-z0-9_-]{1,23}\z/D', $owner )
			|| ! preg_match( '/\A' . preg_quote( $owner, '/' ) . ':[a-z][a-z0-9_-]{0,38}\z/D', $code )
			|| ! preg_match( '/\A[a-z][a-z0-9_-]{0,63}\z/D', $meaning )
			|| isset( self::$extensions[ $site ][ $code ] )
			|| ! self::plain( $definition['label'] ?? null, 100 )
			|| ! self::plain( $definition['help'] ?? null, 350 )
			|| ! in_array( $definition['tone'] ?? null, self::TONES, true )
			|| ! in_array( $definition['icon'] ?? null, self::ICONS, true )
			|| ! is_bool( $definition['active'] ?? null ) ) {
			return false;
		}

		try {
			$table = $wpdb->prefix . Resources::EVENT_CATEGORIES;
			$rows  = Database::rows( $wpdb->prepare( 'SELECT owner,meaning FROM %i WHERE category_id=%s', $table, $code ) );
			if ( ! $rows ) {
				Database::execute( $wpdb->prepare( 'INSERT IGNORE INTO %i (category_id,owner,meaning) VALUES (%s,%s,%s)', $table, $code, $owner, $meaning ) );
				$rows = Database::rows( $wpdb->prepare( 'SELECT owner,meaning FROM %i WHERE category_id=%s', $table, $code ) );
			}
			if ( ( $rows[0]['owner'] ?? '' ) !== $owner || $rows[0]['meaning'] !== $meaning ) {
				return false;
			}
			self::$extensions[ $site ][ $code ] = array_intersect_key( $definition, array_flip( array( 'label', 'help', 'tone', 'icon', 'active' ) ) ) + array( 'origin' => 'extension' );
			return true;
		} catch ( \Throwable $exception ) {
			return false;
		}
	}

	/** Return the categories available for a new event or a category change. */
	public static function available(): array {
		return array_filter( self::all(), static fn( array $category ): bool => $category['active'] );
	}

	/**
	 * Resolve a category, including neutral presentation for an unavailable type.
	 *
	 * @param string $code Stored category ID.
	 * @return array
	 */
	public static function get( string $code ): array {
		return self::all()[ $code ] ?? array(
			'label'  => __( 'Unavailable event category', 'customer-reliability-for-woocommerce' ),
			'help'   => '',
			'tone'   => 'neutral',
			'icon'   => 'info',
			'origin' => 'extension',
			'active' => false,
		);
	}

	/** Load extension declarations once per site when event details need them. */
	private static function all(): array {
		$site = get_current_blog_id();
		if ( ! isset( self::$extensions[ $site ] ) ) {
			self::$extensions[ $site ] = array();
			do_action( self::HOOK );
		}
		$types = array(
			'failed_delivery'              => array(
				'label' => __( 'Failed delivery', 'customer-reliability-for-woocommerce' ),
				'help'  => __( 'The customer did not collect or accept the delivery for a reason attributable to them.', 'customer-reliability-for-woocommerce' ),
				'tone'  => 'red',
				'icon'  => 'warning',
			),
			'no_contact'                   => array(
				'label' => __( 'No response', 'customer-reliability-for-woocommerce' ),
				'help'  => __( 'The order could not proceed because the customer did not respond.', 'customer-reliability-for-woocommerce' ),
				'tone'  => 'amber',
				'icon'  => 'phone',
			),
			'cancelled_after_confirmation' => array(
				'label' => __( 'Cancellation after confirmation', 'customer-reliability-for-woocommerce' ),
				'help'  => __( 'The customer cancelled after confirming the order. The category describes what happened.', 'customer-reliability-for-woocommerce' ),
				'tone'  => 'red',
				'icon'  => 'dismiss',
			),
			'other_issue'                  => array(
				'label' => __( 'Other issue', 'customer-reliability-for-woocommerce' ),
				'help'  => __( 'An issue relevant to the order that does not fit the other categories.', 'customer-reliability-for-woocommerce' ),
				'tone'  => 'blue',
				'icon'  => 'flag',
			),
			'return_issue'                 => array(
				'label' => __( 'Return-related issue', 'customer-reliability-for-woocommerce' ),
				'help'  => __( 'Record a specific, observed problem with a return, such as a damaged item or missing parts. A regular return does not call for an issue report.', 'customer-reliability-for-woocommerce' ),
				'tone'  => 'red',
				'icon'  => 'flag',
			),
		);
		return array_map(
			static fn( array $type ): array => $type + array(
				'origin' => 'built_in',
				'active' => true,
			),
			$types
		) + self::$extensions[ $site ];
	}

	/**
	 * Validate unformatted display text supplied by an extension.
	 *
	 * @param mixed $value Supplied value.
	 * @param int   $limit Maximum Unicode code points.
	 */
	private static function plain( mixed $value, int $limit ): bool {
		return is_string( $value ) && '' !== trim( $value ) && mb_check_encoding( $value, 'UTF-8' )
			&& mb_strlen( $value, 'UTF-8' ) <= $limit && ! preg_match( '/[<>\p{Cc}]/u', $value );
	}
}
