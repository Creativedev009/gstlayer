<?php
/**
 * GSTIN validation helpers.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Validate and parse a 15-character GSTIN.
 *
 * Format: SS PPPPPPPPPP E Z C
 *  SS = state code, PPPPPPPPPP = PAN, E = entity number (1-9, A-Z), Z = literal Z, C = checksum.
 */
final class Gstin {

	const PATTERN = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

	/**
	 * Strip whitespace and upper-case.
	 *
	 * @param string $gstin Raw input.
	 * @return string
	 */
	public static function normalize( $gstin ) {
		return strtoupper( preg_replace( '/\s+/', '', (string) $gstin ) );
	}

	/**
	 * Full validation: format, state code and checksum.
	 *
	 * @param string $gstin GSTIN (will be normalised).
	 * @return bool
	 */
	public static function is_valid( $gstin ) {
		$gstin = self::normalize( $gstin );
		if ( 15 !== strlen( $gstin ) || ! preg_match( self::PATTERN, $gstin ) ) {
			return false;
		}
		if ( ! States::is_valid_code( substr( $gstin, 0, 2 ) ) ) {
			return false;
		}
		return self::checksum( substr( $gstin, 0, 14 ) ) === $gstin[14];
	}

	/**
	 * Why a GSTIN is invalid, for user-facing messages.
	 *
	 * @param string $gstin GSTIN.
	 * @return string Empty when valid.
	 */
	public static function error_message( $gstin ) {
		$gstin = self::normalize( $gstin );
		if ( 15 !== strlen( $gstin ) ) {
			return __( 'GSTIN must be exactly 15 characters.', 'gstlayer' );
		}
		if ( ! preg_match( self::PATTERN, $gstin ) ) {
			return __( 'GSTIN format is invalid (expected e.g. 27AAPFU0939F1ZV).', 'gstlayer' );
		}
		if ( ! States::is_valid_code( substr( $gstin, 0, 2 ) ) ) {
			return __( 'GSTIN state code is not a valid Indian state code.', 'gstlayer' );
		}
		if ( self::checksum( substr( $gstin, 0, 14 ) ) !== $gstin[14] ) {
			return __( 'GSTIN check digit does not match. Please re-check the number.', 'gstlayer' );
		}
		return '';
	}

	/**
	 * GST state code of a GSTIN.
	 *
	 * @param string $gstin GSTIN.
	 * @return string
	 */
	public static function state_code( $gstin ) {
		return substr( self::normalize( $gstin ), 0, 2 );
	}

	/**
	 * PAN embedded in a GSTIN.
	 *
	 * @param string $gstin GSTIN.
	 * @return string
	 */
	public static function pan( $gstin ) {
		return substr( self::normalize( $gstin ), 2, 10 );
	}

	/**
	 * Compute the 15th (check) character for the first 14 characters.
	 *
	 * Algorithm published by GSTN: alternate weights 1 and 2 over base-36 code points,
	 * sum quotient and remainder of each product by 36, check = (36 - sum % 36) % 36.
	 *
	 * @param string $first14 First 14 characters.
	 * @return string Single check character.
	 */
	public static function checksum( $first14 ) {
		$chars  = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$factor = 1;
		$sum    = 0;
		$len    = strlen( $first14 );
		for ( $i = 0; $i < $len; $i++ ) {
			$code_point = strpos( $chars, $first14[ $i ] );
			if ( false === $code_point ) {
				return '';
			}
			$digit  = $factor * $code_point;
			$factor = ( 2 === $factor ) ? 1 : 2;
			$digit  = intdiv( $digit, 36 ) + ( $digit % 36 );
			$sum   += $digit;
		}
		$check = ( 36 - ( $sum % 36 ) ) % 36;
		return $chars[ $check ];
	}
}
