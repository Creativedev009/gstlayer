<?php
/**
 * HSN / SAC fields on products, variations and categories.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Product-side HSN handling.
 */
final class Product_Fields {

	const META      = '_gstlayer_hsn';
	const TERM_META = 'gstlayer_hsn';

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
		// Simple / parent products: General tab, after the tax fields.
		add_action( 'woocommerce_product_options_tax', array( $this, 'render_product_field' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_field' ) );

		// Variations.
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'render_variation_field' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation_field' ), 10, 2 );

		// Categories.
		add_action( 'product_cat_add_form_fields', array( $this, 'render_category_add_field' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'render_category_edit_field' ) );
		add_action( 'created_product_cat', array( $this, 'save_category_field' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category_field' ) );
	}

	/**
	 * Clean an HSN/SAC: digits only, 4–8 characters, else ''.
	 *
	 * @param mixed $raw Raw input.
	 * @return string
	 */
	public static function sanitize( $raw ) {
		$digits = preg_replace( '/\D/', '', (string) $raw );
		$len    = strlen( $digits );
		return ( $len >= 4 && $len <= 8 ) ? $digits : '';
	}

	/**
	 * Resolve the HSN/SAC to print for a product: own meta → parent → category → default.
	 *
	 * @param \WC_Product|null $product Product or variation.
	 * @return string
	 */
	public function resolve( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return (string) $this->settings->get( 'default_hsn', '' );
		}

		$own = (string) $product->get_meta( self::META, true );
		if ( '' !== $own ) {
			return $own;
		}

		$parent = $product;
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof \WC_Product ) {
				$parent_hsn = (string) $parent->get_meta( self::META, true );
				if ( '' !== $parent_hsn ) {
					return $parent_hsn;
				}
			}
		}

		if ( $parent instanceof \WC_Product ) {
			foreach ( (array) $parent->get_category_ids() as $term_id ) {
				$term_hsn = (string) get_term_meta( (int) $term_id, self::TERM_META, true );
				if ( '' !== $term_hsn ) {
					return $term_hsn;
				}
			}
		}

		return (string) $this->settings->get( 'default_hsn', '' );
	}

	/**
	 * Product-level field.
	 */
	public function render_product_field() {
		global $product_object;
		$value = $product_object instanceof \WC_Product ? (string) $product_object->get_meta( self::META, true ) : '';

		woocommerce_wp_text_input(
			array(
				'id'                => self::META,
				'value'             => $value,
				'label'             => __( 'HSN / SAC code', 'gstlayer' ),
				'placeholder'       => __( 'e.g. 6109 (goods) or 998314 (services)', 'gstlayer' ),
				'description'       => __( '4–8 digit HSN (goods) or SAC (services). Leave empty to inherit from the product category or the GST default.', 'gstlayer' ),
				'custom_attributes' => array(
					'maxlength' => 8,
					'inputmode' => 'numeric',
					'pattern'   => '[0-9]{4,8}',
				),
			)
		);
	}

	/**
	 * Save product-level field.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public function save_product_field( $product ) {
		// The classic product form carries WooCommerce's own save nonce; verify it here as well.
		$nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}
		$raw = isset( $_POST[ self::META ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::META ] ) ) : '';
		$product->update_meta_data( self::META, self::sanitize( $raw ) );
	}

	/**
	 * Variation-level field.
	 *
	 * @param int      $loop           Loop index.
	 * @param array    $variation_data Variation data.
	 * @param \WP_Post $variation      Variation post.
	 */
	public function render_variation_field( $loop, $variation_data, $variation ) {
		$value = (string) get_post_meta( $variation->ID, self::META, true );
		woocommerce_wp_text_input(
			array(
				'id'                => self::META . '_' . $loop,
				'name'              => self::META . '[' . $loop . ']',
				'value'             => $value,
				'label'             => __( 'HSN / SAC code', 'gstlayer' ),
				'placeholder'       => __( 'Inherit from parent', 'gstlayer' ),
				'description'       => __( 'Override the parent product HSN/SAC for this variation.', 'gstlayer' ),
				'wrapper_class'     => 'form-row form-row-full',
				'custom_attributes' => array(
					'maxlength' => 8,
					'inputmode' => 'numeric',
				),
			)
		);
	}

	/**
	 * Save variation field.
	 *
	 * @param \WC_Product_Variation $variation Variation.
	 * @param int                   $i         Loop index.
	 */
	public function save_variation_field( $variation, $i ) {
		// Variations are saved with the product form (WooCommerce's save nonce) or by AJAX (its save-variations nonce).
		$form_nonce = isset( $_POST['woocommerce_meta_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ) : '';
		$ajax_nonce = isset( $_POST['security'] ) ? sanitize_text_field( wp_unslash( $_POST['security'] ) ) : '';
		if ( ! wp_verify_nonce( $form_nonce, 'woocommerce_save_data' ) && ! wp_verify_nonce( $ajax_nonce, 'save-variations' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $variation->get_parent_id() ) ) {
			return;
		}
		$all = isset( $_POST[ self::META ] ) && is_array( $_POST[ self::META ] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST[ self::META ] ) ) : array();
		$raw = isset( $all[ $i ] ) ? $all[ $i ] : '';
		$variation->update_meta_data( self::META, self::sanitize( $raw ) );
	}

	/**
	 * Category "add" form field.
	 */
	public function render_category_add_field() {
		?>
		<div class="form-field term-gstlayer-hsn-wrap">
			<label for="gstlayer_hsn"><?php esc_html_e( 'Default HSN / SAC code', 'gstlayer' ); ?></label>
			<input type="text" name="gstlayer_hsn" id="gstlayer_hsn" value="" maxlength="8" inputmode="numeric" />
			<p class="description"><?php esc_html_e( 'Products in this category without their own HSN/SAC inherit this code.', 'gstlayer' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Category "edit" form field.
	 *
	 * @param \WP_Term $term Term.
	 */
	public function render_category_edit_field( $term ) {
		$value = (string) get_term_meta( $term->term_id, self::TERM_META, true );
		?>
		<tr class="form-field term-gstlayer-hsn-wrap">
			<th scope="row"><label for="gstlayer_hsn"><?php esc_html_e( 'Default HSN / SAC code', 'gstlayer' ); ?></label></th>
			<td>
				<input type="text" name="gstlayer_hsn" id="gstlayer_hsn" value="<?php echo esc_attr( $value ); ?>" maxlength="8" inputmode="numeric" />
				<p class="description"><?php esc_html_e( 'Products in this category without their own HSN/SAC inherit this code.', 'gstlayer' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save category field. Runs only for the category add and edit forms, which carry core's term nonces.
	 *
	 * @param int $term_id Term ID.
	 */
	public function save_category_field( $term_id ) {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}
		$add_nonce  = isset( $_POST['_wpnonce_add-tag'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce_add-tag'] ) ) : '';
		$edit_nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $add_nonce, 'add-tag' ) && ! wp_verify_nonce( $edit_nonce, 'update-tag_' . (int) $term_id ) ) {
			return;
		}
		if ( ! isset( $_POST['gstlayer_hsn'] ) ) {
			return;
		}
		$value = self::sanitize( sanitize_text_field( wp_unslash( $_POST['gstlayer_hsn'] ) ) );
		if ( '' === $value ) {
			delete_term_meta( $term_id, self::TERM_META );
		} else {
			update_term_meta( $term_id, self::TERM_META, $value );
		}
	}
}
