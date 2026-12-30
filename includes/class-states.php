<?php
/**
 * Indian state / UT code mapping between WooCommerce and GST.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce IN state codes <-> GST state codes.
 */
final class States {

	/**
	 * GST code => array( name, WooCommerce code, is UT without legislature (UTGST) ).
	 *
	 * @var array<string, array{0:string,1:string,2:bool}>
	 */
	private static $gst = array(
		'01' => array( 'Jammu and Kashmir', 'JK', false ),
		'02' => array( 'Himachal Pradesh', 'HP', false ),
		'03' => array( 'Punjab', 'PB', false ),
		'04' => array( 'Chandigarh', 'CH', true ),
		'05' => array( 'Uttarakhand', 'UK', false ),
		'06' => array( 'Haryana', 'HR', false ),
		'07' => array( 'Delhi', 'DL', false ),
		'08' => array( 'Rajasthan', 'RJ', false ),
		'09' => array( 'Uttar Pradesh', 'UP', false ),
		'10' => array( 'Bihar', 'BR', false ),
		'11' => array( 'Sikkim', 'SK', false ),
		'12' => array( 'Arunachal Pradesh', 'AR', false ),
		'13' => array( 'Nagaland', 'NL', false ),
		'14' => array( 'Manipur', 'MN', false ),
		'15' => array( 'Mizoram', 'MZ', false ),
		'16' => array( 'Tripura', 'TR', false ),
		'17' => array( 'Meghalaya', 'ML', false ),
		'18' => array( 'Assam', 'AS', false ),
		'19' => array( 'West Bengal', 'WB', false ),
		'20' => array( 'Jharkhand', 'JH', false ),
		'21' => array( 'Odisha', 'OR', false ),
		'22' => array( 'Chhattisgarh', 'CT', false ),
		'23' => array( 'Madhya Pradesh', 'MP', false ),
		'24' => array( 'Gujarat', 'GJ', false ),
		'26' => array( 'Dadra and Nagar Haveli and Daman and Diu', 'DH', true ),
		'27' => array( 'Maharashtra', 'MH', false ),
		'29' => array( 'Karnataka', 'KA', false ),
		'30' => array( 'Goa', 'GA', false ),
		'31' => array( 'Lakshadweep', 'LD', true ),
		'32' => array( 'Kerala', 'KL', false ),
		'33' => array( 'Tamil Nadu', 'TN', false ),
		'34' => array( 'Puducherry', 'PY', false ),
		'35' => array( 'Andaman and Nicobar Islands', 'AN', true ),
		'36' => array( 'Telangana', 'TS', false ),
		'37' => array( 'Andhra Pradesh', 'AP', false ),
		'38' => array( 'Ladakh', 'LA', true ),
		'97' => array( 'Other Territory', '', false ),
	);

	/**
	 * Extra WooCommerce codes that map onto a GST code (legacy / merged UTs).
	 *
	 * @var array<string,string>
	 */
	private static $wc_aliases = array(
		'DN' => '26', // Dadra and Nagar Haveli (pre-2020 WooCommerce code).
		'DD' => '26', // Daman and Diu (merged 26 Jan 2020).
		'OD' => '21', // Odisha alias.
	);

	/**
	 * Get the GST state code for a WooCommerce IN state code.
	 *
	 * @param string $wc_state WooCommerce state code, e.g. "MH".
	 * @return string Two-digit GST code or '' when unknown.
	 */
	public static function gst_code_from_wc( $wc_state ) {
		$wc_state = strtoupper( trim( (string) $wc_state ) );
		if ( '' === $wc_state ) {
			return '';
		}
		if ( isset( self::$wc_aliases[ $wc_state ] ) ) {
			return self::$wc_aliases[ $wc_state ];
		}
		foreach ( self::$gst as $code => $row ) {
			if ( $row[1] === $wc_state ) {
				return self::pad( $code );
			}
		}
		return '';
	}

	/**
	 * Get the WooCommerce state code for a GST code.
	 *
	 * @param string $gst_code Two-digit GST code.
	 * @return string
	 */
	public static function wc_code_from_gst( $gst_code ) {
		$gst_code = self::pad( $gst_code );
		return isset( self::$gst[ $gst_code ] ) ? self::$gst[ $gst_code ][1] : '';
	}

	/**
	 * Human-readable state name for a GST code.
	 *
	 * @param string $gst_code Two-digit GST code.
	 * @return string
	 */
	public static function name( $gst_code ) {
		$gst_code = self::pad( $gst_code );
		return isset( self::$gst[ $gst_code ] ) ? self::$gst[ $gst_code ][0] : '';
	}

	/**
	 * Whether the GST code is a Union Territory that levies UTGST instead of SGST.
	 *
	 * @param string $gst_code Two-digit GST code.
	 * @return bool
	 */
	public static function is_utgst( $gst_code ) {
		$gst_code = self::pad( $gst_code );
		return isset( self::$gst[ $gst_code ] ) && self::$gst[ $gst_code ][2];
	}

	/**
	 * Whether a GST state code exists (for GSTIN validation).
	 *
	 * @param string $gst_code Two-digit code.
	 * @return bool
	 */
	public static function is_valid_code( $gst_code ) {
		$gst_code = self::pad( $gst_code );
		// 25 (Daman and Diu) and 28 (old Andhra Pradesh) still appear on older GSTINs.
		return isset( self::$gst[ $gst_code ] ) || in_array( $gst_code, array( '25', '28', '99' ), true );
	}

	/**
	 * All GST codes => "code - Name" for select fields.
	 *
	 * @return array<string,string>
	 */
	public static function options() {
		$out = array();
		foreach ( self::$gst as $code => $row ) {
			$out[ self::pad( $code ) ] = self::pad( $code ) . ' - ' . $row[0];
		}
		return $out;
	}

	/**
	 * Normalise a code to two digits.
	 *
	 * @param string|int $code Code.
	 * @return string
	 */
	private static function pad( $code ) {
		return str_pad( (string) $code, 2, '0', STR_PAD_LEFT );
	}
}
