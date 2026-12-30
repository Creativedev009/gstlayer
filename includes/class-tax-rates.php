<?php
/**
 * One-click WooCommerce tax class and rate setup for GST slabs.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Creates CGST/SGST(UTGST)/IGST rates per slab and classifies rates on orders.
 *
 * Matching logic relies on WooCommerce's "first match per priority" rule:
 *  - CGST r/2  (IN, supplier state, priority 1, order 0)
 *  - SGST r/2  (IN, supplier state, priority 2, order 1)
 *  - IGST r    (IN, any state,      priority 1, order 2)
 * In the supplier state priority 1 resolves to CGST and priority 2 to SGST; elsewhere only IGST matches.
 */
final class Tax_Rates {

	const OPTION_RATE_MAP = 'gstlayer_tax_rate_ids';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Slug of the tax class for a slab, e.g. gst-18, gst-0-25.
	 *
	 * @param float $rate Percentage.
	 * @return string
	 */
	public function class_slug( $rate ) {
		return 'gst-' . str_replace( '.', '-', $this->format_rate( $rate ) );
	}

	/**
	 * Display name of the tax class for a slab, e.g. "GST 18%".
	 *
	 * @param float $rate Percentage.
	 * @return string
	 */
	public function class_name( $rate ) {
		/* translators: %s: percentage */
		return sprintf( __( 'GST %s%%', 'gstlayer' ), $this->format_rate( $rate ) );
	}

	/**
	 * Trim a float to a short string (18, 0.25).
	 *
	 * @param float $rate Percentage.
	 * @return string
	 */
	public function format_rate( $rate ) {
		$str = number_format( (float) $rate, 2, '.', '' );
		return rtrim( rtrim( $str, '0' ), '.' );
	}

	/**
	 * Label for the state component depending on the supplier's territory.
	 *
	 * @return string SGST or UTGST.
	 */
	public function state_component_label() {
		return States::is_utgst( $this->settings->supplier_gst_code() ) ? 'UTGST' : 'SGST';
	}

	/**
	 * Create (or rebuild) the tax classes and rates for every configured slab.
	 *
	 * @return array|\WP_Error Summary: array( 'classes' => int, 'rates' => int ).
	 */
	public function create_or_refresh() {
		$wc_state = $this->settings->supplier_wc_state();
		$gst_code = $this->settings->supplier_gst_code();
		if ( '' === $wc_state || '' === $gst_code ) {
			return new \WP_Error( 'gstlayer_no_state', __( 'Set your supplier State / UT in the Supplier section first.', 'gstlayer' ) );
		}

		if ( 'yes' !== get_option( 'woocommerce_calc_taxes' ) ) {
			update_option( 'woocommerce_calc_taxes', 'yes' );
		}

		$existing_slugs = \WC_Tax::get_tax_class_slugs();
		$state_label    = $this->state_component_label();
		$map            = array();
		$classes        = 0;
		$rates          = 0;

		foreach ( $this->settings->slabs() as $slab ) {
			$slug = $this->class_slug( $slab );
			$name = $this->class_name( $slab );

			if ( ! in_array( $slug, $existing_slugs, true ) ) {
				$created = \WC_Tax::create_tax_class( $name, $slug );
				if ( is_wp_error( $created ) ) {
					return $created;
				}
				$existing_slugs[] = $slug;
			}
			++$classes;

			// Remove whatever is currently in our class so the rebuild is idempotent.
			foreach ( \WC_Tax::get_rates_for_tax_class( $slug ) as $rate ) {
				\WC_Tax::_delete_tax_rate( (int) $rate->tax_rate_id );
			}

			if ( (float) $slab <= 0 ) {
				continue; // Nil-rated / exempt class carries no rates.
			}

			$half = $this->format_rate( (float) $slab / 2 );
			$full = $this->format_rate( (float) $slab );

			$rows = array(
				array( 'CGST', $half, $wc_state, 1, 0, 'cgst' ),
				array( $state_label, $half, $wc_state, 2, 1, 'sgst' ),
				array( 'IGST', $full, '', 1, 2, 'igst' ),
			);

			foreach ( $rows as $row ) {
				$rate_id                  = \WC_Tax::_insert_tax_rate(
					array(
						'tax_rate_country'  => 'IN',
						'tax_rate_state'    => $row[2],
						'tax_rate'          => $row[1],
						'tax_rate_name'     => $row[0],
						'tax_rate_priority' => $row[3],
						'tax_rate_compound' => 0,
						'tax_rate_shipping' => 1,
						'tax_rate_order'    => $row[4],
						'tax_rate_class'    => $slug,
					)
				);
				$map[ (string) $rate_id ] = array(
					'class'     => $slug,
					'component' => $row[5],
					'rate'      => (float) $row[1],
					'slab'      => (float) $slab,
				);
				++$rates;
			}
		}

		update_option( self::OPTION_RATE_MAP, $map, false );
		update_option( 'gstlayer_tax_rates_built_at', time(), false );

		return array(
			'classes' => $classes,
			'rates'   => $rates,
		);
	}

	/**
	 * Status of the GST tax classes for the settings screen.
	 *
	 * @return array<int, array{slab:float, slug:string, class_exists:bool, rate_count:int}>
	 */
	public function status() {
		$slugs = \WC_Tax::get_tax_class_slugs();
		$out   = array();
		foreach ( $this->settings->slabs() as $slab ) {
			$slug  = $this->class_slug( $slab );
			$out[] = array(
				'slab'         => (float) $slab,
				'slug'         => $slug,
				'class_exists' => in_array( $slug, $slugs, true ),
				'rate_count'   => in_array( $slug, $slugs, true ) ? count( \WC_Tax::get_rates_for_tax_class( $slug ) ) : 0,
			);
		}
		return $out;
	}

	/**
	 * Which GST component a WooCommerce tax rate represents.
	 *
	 * Uses the map written by create_or_refresh(), then falls back to the rate label
	 * so merchants with hand-made rates named CGST/SGST/UTGST/IGST/CESS still work.
	 *
	 * @param int    $rate_id    WooCommerce tax rate ID.
	 * @param string $rate_label Label (optional, saves a lookup).
	 * @return string cgst|sgst|igst|cess|'' (unknown).
	 */
	public function component_for_rate( $rate_id, $rate_label = '' ) {
		$map = (array) get_option( self::OPTION_RATE_MAP, array() );
		if ( isset( $map[ (string) $rate_id ]['component'] ) ) {
			return $map[ (string) $rate_id ]['component'];
		}
		if ( '' === $rate_label && $rate_id ) {
			$rate_label = (string) \WC_Tax::get_rate_label( $rate_id );
		}
		$label = strtoupper( preg_replace( '/[^A-Z]/i', '', (string) $rate_label ) );
		if ( false !== strpos( $label, 'IGST' ) ) {
			return 'igst';
		}
		if ( false !== strpos( $label, 'CGST' ) ) {
			return 'cgst';
		}
		if ( false !== strpos( $label, 'SGST' ) || false !== strpos( $label, 'UTGST' ) ) {
			return 'sgst';
		}
		if ( false !== strpos( $label, 'CESS' ) ) {
			return 'cess';
		}
		return '';
	}

	/**
	 * Percentage of a WooCommerce tax rate.
	 *
	 * @param int $rate_id Rate ID.
	 * @return float
	 */
	public function rate_percent( $rate_id ) {
		$percent = \WC_Tax::get_rate_percent_value( $rate_id );
		return is_numeric( $percent ) ? (float) $percent : 0.0;
	}
}
