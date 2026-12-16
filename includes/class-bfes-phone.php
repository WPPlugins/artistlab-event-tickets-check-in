<?php
/**
 * Phone numbers in international form ("+4915112345678"), for checkout and the order screens. Numbers without a
 * country code get the default one (Settings; 49 for Germany unless changed).
 *
 * @package Event_Suite
 */

defined( 'ABSPATH' ) || exit;

final class BFES_Phone {

	public static function country_code() {
		$cc = preg_replace( '/\D/', '', (string) get_option( 'bfes_wa_country', '49' ) );
		return '' !== $cc ? $cc : '49';
	}

	/**
	 * "0151 1234 5678" → +49 (the default country), "0049…" → "+49…", "+44 (0)20 …" → "+4420…"; '' when it can't be
	 * a phone number.
	 */
	public static function normalize( $raw, $cc = null ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		$raw  = str_replace( '(0)', '', $raw );
		$plus = 0 === strpos( $raw, '+' );
		$d    = preg_replace( '/\D/', '', $raw );
		if ( ! $plus ) {
			if ( 0 === strpos( $d, '00' ) ) {
				$d = substr( $d, 2 );
			} elseif ( 0 === strpos( $d, '0' ) ) {
				$d = ( null === $cc ? self::country_code() : $cc ) . substr( $d, 1 );
			} else {
				$d = ( null === $cc ? self::country_code() : $cc ) . $d;
			}
		}
		return ( strlen( $d ) >= 8 && strlen( $d ) <= 15 && '0' !== $d[0] ) ? '+' . $d : '';
	}
}
