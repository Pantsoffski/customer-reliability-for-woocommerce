<?php
/** Local multi-currency formatting filters, shared by CLI and HTTP fixtures. */

if ( ! defined( 'DB_NAME' ) || 'crw_b' !== DB_NAME || '1' !== getenv( 'CRW_TEST_LOCAL' ) ) {
	return;
}

if ( 'on' === get_option( 'crw_g1_currency_fixture' ) ) {
	add_filter( 'woocommerce_currency_symbol', static fn( string $symbol, string $code ): string => 'CAD' === $code ? 'CA$' : $symbol, 10, 2 );
	add_filter( 'wc_price_args', static function ( array $format ): array {
		if ( 'CAD' === $format['currency'] ) {
			$format['decimals'] = 3;
			$format['price_format'] = '%2$s&nbsp;%1$s';
		}
		return $format;
	} );
}
