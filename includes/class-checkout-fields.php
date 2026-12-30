<?php
/**
 * Buyer GSTIN and legal-name fields at checkout (block and classic).
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Checkout fields.
 *
 * Block checkout: Additional Checkout Fields API (WooCommerce 8.9+), location "contact".
 * Classic checkout: billing fields filter; keys start with billing_ so WooCommerce persists
 * them to the order (_billing_gstlayer_gstin) and to the customer profile automatically.
 */
final class Checkout_Fields {

	const BLOCK_GSTIN        = 'gstlayer/gstin';
	const BLOCK_LEGAL_NAME   = 'gstlayer/legal_name';
	const CLASSIC_GSTIN      = 'billing_gstlayer_gstin';
	const CLASSIC_LEGAL_NAME = 'billing_gstlayer_legal_name';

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
	 * Hooks.
	 */
	public function init() {
		if ( ! $this->settings->is_on( 'show_gstin_field' ) && ! $this->settings->is_on( 'show_legal_name_field' ) ) {
			return;
		}

		add_action( 'woocommerce_init', array( $this, 'register_block_fields' ), 20 );

		// Classic checkout + My Account address form. The Checkout block ignores these filters, and
		// block compatibility is declared via FeaturesUtil, so hooking them never flags the plugin.
		add_filter( 'woocommerce_billing_fields', array( $this, 'add_classic_fields' ), 20 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic' ), 10, 2 );
		add_filter( 'woocommerce_process_checkout_field_' . self::CLASSIC_GSTIN, array( $this, 'normalize_gstin' ) );
		add_filter( 'woocommerce_admin_billing_fields', array( $this, 'admin_billing_fields' ) );
		add_filter( 'woocommerce_customer_meta_fields', array( $this, 'customer_profile_fields' ) );
	}

	/**
	 * Register block-checkout fields.
	 */
	public function register_block_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}

		if ( $this->settings->is_on( 'show_gstin_field' ) ) {
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => self::BLOCK_GSTIN,
					'label'                      => __( 'GSTIN (GST-registered businesses)', 'gstlayer' ),
					'optionalLabel'              => __( 'GSTIN (optional, for GST-registered businesses)', 'gstlayer' ),
					'location'                   => 'contact',
					'type'                       => 'text',
					'required'                   => false,
					'show_in_order_confirmation' => true,
					'attributes'                 => array(
						'autocomplete' => 'off',
						'maxLength'    => '15',
						'title'        => __( '15-character GSTIN, e.g. 27AAPFU0939F1ZV', 'gstlayer' ),
					),
					'sanitize_callback'          => array( $this, 'normalize_gstin' ),
					'validate_callback'          => array( $this, 'validate_gstin_value' ),
				)
			);
		}

		if ( $this->settings->is_on( 'show_legal_name_field' ) ) {
			woocommerce_register_additional_checkout_field(
				array(
					'id'                         => self::BLOCK_LEGAL_NAME,
					'label'                      => __( 'Business / legal name (for GST invoice)', 'gstlayer' ),
					'optionalLabel'              => __( 'Business / legal name (optional)', 'gstlayer' ),
					'location'                   => 'contact',
					'type'                       => 'text',
					'required'                   => false,
					'show_in_order_confirmation' => true,
					'sanitize_callback'          => 'sanitize_text_field',
				)
			);
		}
	}

	/**
	 * Upper-case and strip spaces.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function normalize_gstin( $value ) {
		return Gstin::normalize( sanitize_text_field( (string) $value ) );
	}

	/**
	 * Block API validation callback.
	 *
	 * @param string $value Value.
	 * @return true|\WP_Error
	 */
	public function validate_gstin_value( $value ) {
		$value = Gstin::normalize( $value );
		if ( '' === $value ) {
			return true;
		}
		$error = Gstin::error_message( $value );
		if ( '' !== $error ) {
			return new \WP_Error( 'gstlayer_invalid_gstin', $error );
		}
		return true;
	}

	/**
	 * Add fields to the classic checkout / My Account billing form.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public function add_classic_fields( $fields ) {
		if ( $this->settings->is_on( 'show_legal_name_field' ) ) {
			$fields[ self::CLASSIC_LEGAL_NAME ] = array(
				'label'    => __( 'Business / legal name (for GST invoice)', 'gstlayer' ),
				'required' => false,
				'class'    => array( 'form-row-wide' ),
				'priority' => 32,
			);
		}

		if ( $this->settings->is_on( 'show_gstin_field' ) ) {
			$fields[ self::CLASSIC_GSTIN ] = array(
				'label'             => __( 'GSTIN (GST-registered businesses)', 'gstlayer' ),
				'placeholder'       => '27AAPFU0939F1ZV',
				// A placeholder disappears on typing and is not reliably announced, so the format is also a description.
				'description'       => __( '15 characters, for example 27AAPFU0939F1ZV. Leave empty if you are not GST-registered.', 'gstlayer' ),
				'required'          => false,
				'class'             => array( 'form-row-wide' ),
				'priority'          => 34,
				'maxlength'         => 15,
				'custom_attributes' => array(
					'style'        => 'text-transform:uppercase',
					'autocomplete' => 'off',
				),
			);
		}

		return $fields;
	}

	/**
	 * Classic checkout validation.
	 *
	 * @param array     $data   Posted data.
	 * @param \WP_Error $errors Errors.
	 */
	public function validate_classic( $data, $errors ) {
		if ( empty( $data[ self::CLASSIC_GSTIN ] ) ) {
			return;
		}
		$error = Gstin::error_message( $data[ self::CLASSIC_GSTIN ] );
		if ( '' !== $error ) {
			$errors->add( 'gstlayer_invalid_gstin', $error );
		}
	}

	/**
	 * Show / edit GSTIN in the admin order billing panel (classic storage).
	 *
	 * @param array $fields Admin billing fields.
	 * @return array
	 */
	public function admin_billing_fields( $fields ) {
		$fields['gstlayer_legal_name'] = array(
			'label' => __( 'Legal name (GST)', 'gstlayer' ),
			'show'  => true,
		);
		$fields['gstlayer_gstin']      = array(
			'label' => __( 'GSTIN', 'gstlayer' ),
			'show'  => true,
		);
		return $fields;
	}

	/**
	 * Show GSTIN on the user profile screen.
	 *
	 * @param array $fields Customer meta fields.
	 * @return array
	 */
	public function customer_profile_fields( $fields ) {
		if ( isset( $fields['billing']['fields'] ) ) {
			$fields['billing']['fields'][ self::CLASSIC_LEGAL_NAME ] = array(
				'label'       => __( 'Legal name (GST)', 'gstlayer' ),
				'description' => '',
			);
			$fields['billing']['fields'][ self::CLASSIC_GSTIN ]      = array(
				'label'       => __( 'GSTIN', 'gstlayer' ),
				'description' => '',
			);
		}
		return $fields;
	}

	/**
	 * Read the buyer GSTIN from an order, whichever checkout saved it.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function order_gstin( \WC_Order $order ) {
		$value = self::read_block_field( $order, self::BLOCK_GSTIN );
		if ( '' === $value ) {
			$value = (string) $order->get_meta( '_' . self::CLASSIC_GSTIN, true );
		}
		if ( '' === $value ) {
			$value = (string) $order->get_meta( '_gstlayer_buyer_gstin', true );
		}
		return Gstin::normalize( $value );
	}

	/**
	 * Read the buyer legal name from an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function order_legal_name( \WC_Order $order ) {
		$value = self::read_block_field( $order, self::BLOCK_LEGAL_NAME );
		if ( '' === $value ) {
			$value = (string) $order->get_meta( '_' . self::CLASSIC_LEGAL_NAME, true );
		}
		if ( '' === $value ) {
			$value = (string) $order->get_meta( '_gstlayer_buyer_legal_name', true );
		}
		return sanitize_text_field( $value );
	}

	/**
	 * Read an Additional Checkout Fields value saved on an order.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $key   Field id.
	 * @return string
	 */
	private static function read_block_field( \WC_Order $order, $key ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields' ) || ! function_exists( 'wc_get_container' ) ) {
			return '';
		}
		try {
			$fields = wc_get_container()->get( \Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class );
			$value  = $fields->get_field_from_object( $key, $order, 'other' );
			return is_scalar( $value ) ? (string) $value : '';
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
