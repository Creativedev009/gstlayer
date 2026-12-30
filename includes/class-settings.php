<?php
/**
 * Settings: WooCommerce > Settings > GST tab.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the settings tab and exposes typed getters.
 */
final class Settings {

	const TAB = 'gstlayer';

	/**
	 * Hook everything.
	 */
	public function init() {
		add_filter( 'woocommerce_settings_tabs_array', array( $this, 'add_tab' ), 50 );
		add_action( 'woocommerce_sections_' . self::TAB, array( $this, 'output_sections' ) );
		add_action( 'woocommerce_settings_' . self::TAB, array( $this, 'output' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( $this, 'save' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_gstlayer_gstin', array( $this, 'sanitize_gstin' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_gstlayer_slabs', array( $this, 'sanitize_slabs' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_gstlayer_invoice_prefix', array( $this, 'sanitize_prefix' ), 10, 3 );
	}

	/**
	 * Add the "GST" tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function add_tab( $tabs ) {
		$tabs[ self::TAB ] = __( 'GST', 'gstlayer' );
		return $tabs;
	}

	/**
	 * Sections within the tab.
	 *
	 * @return array<string,string>
	 */
	public function sections() {
		$sections = array(
			''         => __( 'Supplier', 'gstlayer' ),
			'invoice'  => __( 'Invoice', 'gstlayer' ),
			'tax'      => __( 'Tax rates', 'gstlayer' ),
			'reports'  => __( 'Reports', 'gstlayer' ),
			'advanced' => __( 'Advanced', 'gstlayer' ),
		);
		/**
		 * Filter the sections of the GST settings tab (GSTLayer Pro adds its own).
		 *
		 * @since 0.2.0
		 * @param array<string,string> $sections Slug => label.
		 */
		return apply_filters( 'gstlayer_settings_sections', $sections );
	}

	/**
	 * Sections rendered by a custom screen (no WooCommerce fields / Save button).
	 *
	 * @return string[]
	 */
	public function custom_sections() {
		/**
		 * Filter the sections that render through `gstlayer_render_{section}_section`.
		 *
		 * @since 0.2.0
		 * @param string[] $sections Section slugs.
		 */
		return (array) apply_filters( 'gstlayer_custom_sections', array( 'tax', 'reports' ) );
	}

	/**
	 * Current section slug.
	 *
	 * @return string
	 */
	private function current_section() {
		// WooCommerce resolves the section of its settings screen into this global before any tab renders.
		global $current_section;
		$section = is_string( $current_section ) ? sanitize_key( $current_section ) : '';
		return array_key_exists( $section, $this->sections() ) ? $section : '';
	}

	/**
	 * Output the section sub-navigation.
	 */
	public function output_sections() {
		$sections = $this->sections();
		$current  = $this->current_section();
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $sections as $id => $label ) {
			$url     = admin_url( 'admin.php?page=wc-settings&tab=' . self::TAB . ( '' === $id ? '' : '&section=' . $id ) );
			$links[] = '<li><a href="' . esc_url( $url ) . '" class="' . ( $current === $id ? 'current' : '' ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo wp_kses_post( implode( ' | ', $links ) );
		echo '</ul><br class="clear" />';
	}

	/**
	 * Render the current section.
	 */
	public function output() {
		$section = $this->current_section();
		if ( in_array( $section, $this->custom_sections(), true ) ) {
			/**
			 * Lets the Admin / Reports classes render a custom section screen.
			 *
			 * @since 0.1.0
			 */
			do_action( 'gstlayer_render_' . $section . '_section' );
			return;
		}
		woocommerce_admin_fields( $this->fields( $section ) );
	}

	/**
	 * Save the current section.
	 */
	public function save() {
		$section = $this->current_section();
		if ( in_array( $section, $this->custom_sections(), true ) ) {
			return;
		}
		woocommerce_update_options( $this->fields( $section ) );
	}

	/**
	 * Field definitions per section (WooCommerce Settings API format).
	 *
	 * @param string $section Section slug.
	 * @return array
	 */
	public function fields( $section ) {
		switch ( $section ) {
			case 'invoice':
				$fields = $this->invoice_fields();
				break;
			case 'advanced':
				$fields = $this->advanced_fields();
				break;
			case '':
				$fields = $this->supplier_fields();
				break;
			default:
				$fields = array();
		}
		/**
		 * Filter the WooCommerce settings fields of a GST tab section.
		 *
		 * @since 0.2.0
		 * @param array  $fields  Fields.
		 * @param string $section Section slug.
		 */
		return apply_filters( 'gstlayer_settings_fields', $fields, $section );
	}

	/**
	 * Supplier section fields.
	 *
	 * @return array
	 */
	private function supplier_fields() {
		$states = array( '' => __( 'Select a state…', 'gstlayer' ) );
		if ( function_exists( 'WC' ) && WC()->countries ) {
			$states += (array) WC()->countries->get_states( 'IN' );
		}

		return array(
			array(
				'title' => __( 'Supplier (your business)', 'gstlayer' ),
				'type'  => 'title',
				'desc'  => __( 'These details print on every tax invoice. GSTIN is validated including its check digit.', 'gstlayer' ),
				'id'    => 'gstlayer_supplier_title',
			),
			array(
				'title' => __( 'Legal name', 'gstlayer' ),
				'desc'  => __( 'As registered on the GST portal.', 'gstlayer' ),
				'id'    => 'gstlayer_legal_name',
				'type'  => 'text',
				'css'   => 'min-width:400px;',
			),
			array(
				'title' => __( 'Trade name', 'gstlayer' ),
				'id'    => 'gstlayer_trade_name',
				'type'  => 'text',
				'css'   => 'min-width:400px;',
			),
			array(
				'title'             => __( 'GSTIN', 'gstlayer' ),
				'id'                => 'gstlayer_gstin',
				'type'              => 'text',
				'placeholder'       => '27AAPFU0939F1ZV',
				'css'               => 'min-width:260px;text-transform:uppercase;',
				'custom_attributes' => array( 'maxlength' => 15 ),
			),
			array(
				'title'   => __( 'Supplier type', 'gstlayer' ),
				'id'      => 'gstlayer_supplier_type',
				'type'    => 'select',
				'default' => 'regular',
				'options' => array(
					'regular'     => __( 'Regular (issues Tax Invoice)', 'gstlayer' ),
					'composition' => __( 'Composition scheme (issues Bill of Supply)', 'gstlayer' ),
				),
			),
			array(
				'title' => __( 'Address line 1', 'gstlayer' ),
				'id'    => 'gstlayer_address_1',
				'type'  => 'text',
				'css'   => 'min-width:400px;',
			),
			array(
				'title' => __( 'Address line 2', 'gstlayer' ),
				'id'    => 'gstlayer_address_2',
				'type'  => 'text',
				'css'   => 'min-width:400px;',
			),
			array(
				'title' => __( 'City', 'gstlayer' ),
				'id'    => 'gstlayer_city',
				'type'  => 'text',
			),
			array(
				'title'   => __( 'State / UT', 'gstlayer' ),
				'desc'    => __( 'Determines intra-state (CGST + SGST/UTGST) vs inter-state (IGST) supply.', 'gstlayer' ),
				'id'      => 'gstlayer_state',
				'type'    => 'select',
				'options' => $states,
			),
			array(
				'title'             => __( 'PIN code', 'gstlayer' ),
				'id'                => 'gstlayer_postcode',
				'type'              => 'text',
				'custom_attributes' => array( 'maxlength' => 6 ),
			),
			array(
				'title' => __( 'Phone', 'gstlayer' ),
				'id'    => 'gstlayer_phone',
				'type'  => 'text',
			),
			array(
				'title' => __( 'Email', 'gstlayer' ),
				'id'    => 'gstlayer_email',
				'type'  => 'email',
			),
			array(
				'title'   => __( 'Place of supply basis', 'gstlayer' ),
				'desc'    => __( 'For goods the place of supply is where delivery terminates (shipping address). Choose billing if you sell services only.', 'gstlayer' ),
				'id'      => 'gstlayer_pos_basis',
				'type'    => 'select',
				'default' => 'shipping',
				'options' => array(
					'shipping' => __( 'Shipping address, fall back to billing', 'gstlayer' ),
					'billing'  => __( 'Billing address', 'gstlayer' ),
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'gstlayer_supplier_title',
			),
		);
	}

	/**
	 * Invoice section fields.
	 *
	 * @return array
	 */
	private function invoice_fields() {
		$statuses = array();
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			foreach ( wc_get_order_statuses() as $key => $label ) {
				$statuses[ str_replace( 'wc-', '', $key ) ] = $label;
			}
		}

		return array(
			array(
				'title' => __( 'Tax invoice numbering', 'gstlayer' ),
				'type'  => 'title',
				'desc'  => __( 'Rule 46 requires a consecutive serial number, unique for a financial year, up to 16 characters (letters, digits, "-" and "/").', 'gstlayer' ),
				'id'    => 'gstlayer_invoice_title',
			),
			array(
				'title'   => __( 'Prefix', 'gstlayer' ),
				'desc'    => __( 'Placeholders: {FY} = 26-27, {YYYY} = 2026, {YY} = 26. Example: INV/{FY}/ → INV/26-27/0001', 'gstlayer' ),
				'id'      => 'gstlayer_invoice_prefix',
				'type'    => 'text',
				'default' => 'INV/',
			),
			array(
				'title'             => __( 'Number padding', 'gstlayer' ),
				'desc'              => __( 'Digits in the sequence part, e.g. 4 → 0001.', 'gstlayer' ),
				'id'                => 'gstlayer_invoice_padding',
				'type'              => 'number',
				'default'           => '4',
				'custom_attributes' => array(
					'min' => 1,
					'max' => 8,
				),
			),
			array(
				'title'   => __( 'Reset every financial year', 'gstlayer' ),
				'desc'    => __( 'Start again from 1 on 1 April (recommended; include {FY} in the prefix).', 'gstlayer' ),
				'id'      => 'gstlayer_invoice_fy_reset',
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			array(
				'title'   => __( 'Issue invoice when order reaches', 'gstlayer' ),
				'desc'    => __( 'The invoice number is assigned the first time the order enters one of these statuses and never changes afterwards.', 'gstlayer' ),
				'id'      => 'gstlayer_invoice_issue_statuses',
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'options' => $statuses,
				'default' => array( 'processing', 'completed' ),
			),
			array(
				'title' => __( 'Invoice logo', 'gstlayer' ),
				'desc'  => __( 'PNG or JPG, printed top-left of the invoice.', 'gstlayer' ),
				'id'    => 'gstlayer_invoice_logo_id',
				'type'  => 'gstlayer_image',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'gstlayer_invoice_title',
			),
		);
	}

	/**
	 * Advanced section fields.
	 *
	 * @return array
	 */
	private function advanced_fields() {
		return array(
			array(
				'title' => __( 'Advanced', 'gstlayer' ),
				'type'  => 'title',
				'id'    => 'gstlayer_advanced_title',
			),
			array(
				'title'   => __( 'GST slabs', 'gstlayer' ),
				'desc'    => __( 'Comma-separated percentages used by "Create GST tax rates". Default 0,5,12,18,28. Add 3 or 0.25 if you sell gold or precious stones.', 'gstlayer' ),
				'id'      => 'gstlayer_slabs',
				'type'    => 'text',
				'default' => '0,5,12,18,28',
			),
			array(
				'title' => __( 'Default HSN/SAC', 'gstlayer' ),
				'desc'  => __( 'Used when a product has no HSN/SAC and its category has none.', 'gstlayer' ),
				'id'    => 'gstlayer_default_hsn',
				'type'  => 'text',
			),
			array(
				'title'   => __( 'Shipping SAC', 'gstlayer' ),
				'desc'    => __( 'SAC printed against shipping charges. 996812 = courier services.', 'gstlayer' ),
				'id'      => 'gstlayer_shipping_sac',
				'type'    => 'text',
				'default' => '996812',
			),
			array(
				'title'         => __( 'Checkout fields', 'gstlayer' ),
				'desc'          => __( 'Show a GSTIN field at checkout (optional for the customer, validated when filled).', 'gstlayer' ),
				'id'            => 'gstlayer_show_gstin_field',
				'type'          => 'checkbox',
				'default'       => 'yes',
				'checkboxgroup' => 'start',
			),
			array(
				'desc'          => __( 'Show a "Business / legal name" field at checkout.', 'gstlayer' ),
				'id'            => 'gstlayer_show_legal_name_field',
				'type'          => 'checkbox',
				'default'       => 'yes',
				'checkboxgroup' => 'end',
			),
			array(
				'title'   => __( 'Uninstall', 'gstlayer' ),
				'desc'    => __( 'Remove all GSTLayer data (settings, HSN codes, order GST data, invoice register) when the plugin is deleted. Invoices are legal records — leave this off unless you are sure.', 'gstlayer' ),
				'id'      => 'gstlayer_remove_data_on_uninstall',
				'type'    => 'checkbox',
				'default' => 'no',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'gstlayer_advanced_title',
			),
		);
	}

	/**
	 * Validate the supplier GSTIN on save.
	 *
	 * @param mixed $value     Sanitised value.
	 * @param array $option    Field definition.
	 * @param mixed $raw_value Raw value.
	 * @return string
	 */
	public function sanitize_gstin( $value, $option, $raw_value ) {
		$gstin = Gstin::normalize( $raw_value );
		if ( '' === $gstin ) {
			return '';
		}
		$error = Gstin::error_message( $gstin );
		if ( '' !== $error ) {
			\WC_Admin_Settings::add_error( $error );
			return (string) get_option( 'gstlayer_gstin', '' );
		}
		return $gstin;
	}

	/**
	 * Keep slabs as a clean list of numbers.
	 *
	 * @param mixed $value     Sanitised value.
	 * @param array $option    Field definition.
	 * @param mixed $raw_value Raw value.
	 * @return string
	 */
	public function sanitize_slabs( $value, $option, $raw_value ) {
		$parts = array();
		foreach ( explode( ',', (string) $raw_value ) as $part ) {
			$part = trim( $part );
			if ( '' === $part || ! is_numeric( $part ) || (float) $part < 0 || (float) $part > 100 ) {
				continue;
			}
			$parts[] = rtrim( rtrim( number_format( (float) $part, 2, '.', '' ), '0' ), '.' );
		}
		$parts = array_values( array_unique( $parts ) );
		sort( $parts, SORT_NUMERIC );
		return $parts ? implode( ',', $parts ) : '0,5,12,18,28';
	}

	/**
	 * Allow only Rule 46 characters and placeholders in the prefix.
	 *
	 * @param mixed $value     Sanitised value.
	 * @param array $option    Field definition.
	 * @param mixed $raw_value Raw value.
	 * @return string
	 */
	public function sanitize_prefix( $value, $option, $raw_value ) {
		$prefix = preg_replace( '/[^A-Za-z0-9\-\/{}]/', '', (string) $raw_value );
		return substr( $prefix, 0, 12 );
	}

	/**
	 * Read an option by short key (without the gstlayer_ prefix).
	 *
	 * @param string $key     Key.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	public function get( $key, $fallback = '' ) {
		return get_option( 'gstlayer_' . $key, $fallback );
	}

	/**
	 * Whether a yes/no option is on.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public function is_on( $key ) {
		return 'yes' === $this->get( $key, 'no' );
	}

	/**
	 * Supplier WooCommerce state code.
	 *
	 * @return string
	 */
	public function supplier_wc_state() {
		return (string) $this->get( 'state', '' );
	}

	/**
	 * Supplier GST state code (two digits) or ''.
	 *
	 * @return string
	 */
	public function supplier_gst_code() {
		$from_state = States::gst_code_from_wc( $this->supplier_wc_state() );
		if ( '' !== $from_state ) {
			return $from_state;
		}
		$gstin = (string) $this->get( 'gstin', '' );
		return Gstin::is_valid( $gstin ) ? Gstin::state_code( $gstin ) : '';
	}

	/**
	 * Configured slabs as floats.
	 *
	 * @return float[]
	 */
	public function slabs() {
		$out = array();
		foreach ( explode( ',', (string) $this->get( 'slabs', '0,5,12,18,28' ) ) as $part ) {
			if ( is_numeric( trim( $part ) ) ) {
				$out[] = (float) trim( $part );
			}
		}
		return $out;
	}

	/**
	 * Statuses that trigger invoice issue (without wc- prefix).
	 *
	 * @return string[]
	 */
	public function issue_statuses() {
		$statuses = $this->get( 'invoice_issue_statuses', array( 'processing', 'completed' ) );
		return array_values( array_filter( array_map( 'sanitize_key', (array) $statuses ) ) );
	}

	/**
	 * Whether the supplier is configured enough to compute GST.
	 *
	 * @return bool
	 */
	public function is_configured() {
		return '' !== $this->supplier_gst_code();
	}
}
