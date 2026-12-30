<?php
/**
 * Per-order GST computation, storage, invoice issue and admin panel.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Order GST service.
 */
final class Order_GST {

	const META_BREAKDOWN   = '_gstlayer_breakdown';
	const META_POS         = '_gstlayer_pos_code';
	const META_SUPPLY      = '_gstlayer_supply_type';
	const META_BUYER_GSTIN = '_gstlayer_buyer_gstin';
	const META_INVOICE_ID  = '_gstlayer_invoice_id';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Tax rates.
	 *
	 * @var Tax_Rates
	 */
	private $tax_rates;

	/**
	 * Documents.
	 *
	 * @var Documents
	 */
	private $documents;

	/**
	 * Product fields (HSN resolver).
	 *
	 * @var Product_Fields
	 */
	private $product_fields;

	/**
	 * Constructor.
	 *
	 * @param Settings  $settings  Settings.
	 * @param Tax_Rates $tax_rates Tax rates.
	 * @param Documents $documents Documents.
	 */
	public function __construct( Settings $settings, Tax_Rates $tax_rates, Documents $documents ) {
		$this->settings       = $settings;
		$this->tax_rates      = $tax_rates;
		$this->documents      = $documents;
		$this->product_fields = new Product_Fields( $settings );
	}

	/**
	 * Hooks.
	 */
	public function init() {
		// Classic checkout: order object exists, billing meta already set, not yet saved.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'on_checkout_create_order' ), 20, 2 );
		// Block checkout (Store API): order saved with additional fields.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_order_processed' ), 20 );
		// Admin edits / recalculations.
		add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'on_after_calculate_totals' ), 20, 2 );

		foreach ( $this->settings->issue_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( $this, 'on_issue_status' ), 20, 2 );
		}

		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
	}

	/**
	 * Classic checkout.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function on_checkout_create_order( $order ) {
		if ( $order instanceof \WC_Order ) {
			$this->compute_and_store( $order );
		}
	}

	/**
	 * Block checkout.
	 *
	 * @param \WC_Order $order Order.
	 */
	public function on_store_api_order_processed( $order ) {
		if ( $order instanceof \WC_Order ) {
			$this->compute_and_store( $order );
			$order->save();
		}
	}

	/**
	 * Totals recalculated (admin edit, refunds). Caller saves the order.
	 *
	 * @param bool      $and_taxes Whether taxes were recalculated.
	 * @param \WC_Order $order     Order.
	 */
	public function on_after_calculate_totals( $and_taxes, $order ) {
		if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
			$this->compute_and_store( $order );
		}
	}

	/**
	 * Order entered a status that issues the invoice.
	 *
	 * @param int       $order_id Order ID.
	 * @param \WC_Order $order    Order.
	 */
	public function on_issue_status( $order_id, $order = null ) {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$this->issue_invoice( $order );
	}

	/**
	 * Place of supply (GST code) for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{code:string, country:string, basis:string}
	 */
	public function place_of_supply( \WC_Order $order ) {
		$basis        = (string) $this->settings->get( 'pos_basis', 'shipping' );
		$use_shipping = 'shipping' === $basis && $order->has_shipping_address() && '' !== $order->get_shipping_state();

		$country = $use_shipping ? $order->get_shipping_country() : $order->get_billing_country();
		$state   = $use_shipping ? $order->get_shipping_state() : $order->get_billing_state();

		return array(
			'code'    => 'IN' === $country ? States::gst_code_from_wc( $state ) : '',
			'country' => (string) $country,
			'basis'   => $use_shipping ? 'shipping' : 'billing',
		);
	}

	/**
	 * Compute the GST breakdown of an order from its WooCommerce tax lines.
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public function compute( \WC_Order $order ) {
		$supplier_code = $this->settings->supplier_gst_code();
		$pos           = $this->place_of_supply( $order );
		$warnings      = array();

		if ( '' === $supplier_code ) {
			$warnings[] = __( 'Supplier state is not set in WooCommerce → Settings → GST.', 'gstlayer' );
		}

		if ( 'IN' !== $pos['country'] && '' !== $pos['country'] ) {
			$supply_type = 'export';
			$warnings[]  = __( 'Customer address is outside India — treated as export (zero-rated); confirm with your CA.', 'gstlayer' );
		} elseif ( '' === $pos['code'] ) {
			$supply_type = '';
			$warnings[]  = __( 'Could not determine the place of supply (customer state missing).', 'gstlayer' );
		} else {
			$supply_type = ( $pos['code'] === $supplier_code ) ? 'intra' : 'inter';
		}

		$buyer_gstin = Checkout_Fields::order_gstin( $order );
		if ( '' !== $buyer_gstin && ! Gstin::is_valid( $buyer_gstin ) ) {
			$warnings[] = __( 'Buyer GSTIN fails validation.', 'gstlayer' );
		}
		if ( '' !== $buyer_gstin && Gstin::is_valid( $buyer_gstin ) && '' !== $pos['code'] && Gstin::state_code( $buyer_gstin ) !== $pos['code'] ) {
			$warnings[] = __( 'Buyer GSTIN state differs from the place of supply — check whether a bill-to/ship-to supply applies.', 'gstlayer' );
		}

		$computed = $this->lines_from_items( $order->get_items( array( 'line_item', 'shipping', 'fee' ) ), $supply_type, $order->get_items( 'tax' ) );
		$lines    = $computed['lines'];
		$totals   = $computed['totals'];
		$warnings = array_merge( $warnings, $computed['warnings'] );

		$order_total = (float) $order->get_total();
		if ( abs( $order_total - $totals['total'] ) > 0.05 ) {
			$warnings[] = sprintf(
				/* translators: 1: computed total 2: order total */
				__( 'Computed total %1$s differs from the order total %2$s (rounding or untaxed fees).', 'gstlayer' ),
				wc_format_decimal( $totals['total'], 2 ),
				wc_format_decimal( $order_total, 2 )
			);
		}

		return array(
			'version'          => 1,
			'supplier_code'    => $supplier_code,
			'pos_code'         => $pos['code'],
			'pos_basis'        => $pos['basis'],
			'supply_type'      => $supply_type,
			'sgst_label'       => States::is_utgst( $supplier_code ) ? 'UTGST' : 'SGST',
			'buyer_gstin'      => $buyer_gstin,
			'buyer_legal_name' => Checkout_Fields::order_legal_name( $order ),
			'is_b2b'           => '' !== $buyer_gstin && Gstin::is_valid( $buyer_gstin ),
			'lines'            => $lines,
			'totals'           => $totals,
			'warnings'         => array_values( array_unique( $warnings ) ),
			'computed_at'      => time(),
		);
	}

	/**
	 * Build GST lines and totals from order (or refund) items. Amounts are taken as absolute
	 * values so refund items (negative in WooCommerce) produce positive credit-note lines.
	 *
	 * @param iterable $items       Order items (line_item, shipping, fee).
	 * @param string   $supply_type intra|inter|export|''.
	 * @param iterable $tax_items   The order's (or refund's) tax items; their stored label and percentage keep
	 *                              historic orders readable after tax rates are rebuilt or deleted.
	 * @return array{lines:array,totals:array,warnings:array}
	 */
	public function lines_from_items( $items, $supply_type, $tax_items = array() ) {
		$lines     = array();
		$warnings  = array();
		$rate_meta = array();
		foreach ( $tax_items as $tax_item ) {
			if ( $tax_item instanceof \WC_Order_Item_Tax ) {
				$rate_meta[ (int) $tax_item->get_rate_id() ] = array(
					'label'   => (string) $tax_item->get_label(),
					'percent' => (float) $tax_item->get_rate_percent(),
				);
			}
		}
		$totals = array(
			'taxable' => 0.0,
			'cgst'    => 0.0,
			'sgst'    => 0.0,
			'igst'    => 0.0,
			'cess'    => 0.0,
			'other'   => 0.0,
			'tax'     => 0.0,
			'total'   => 0.0,
		);

		foreach ( $items as $item_id => $item ) {
			$type    = $item->get_type();
			$taxable = abs( (float) $item->get_total() );
			$qty     = 'line_item' === $type ? abs( (float) $item->get_quantity() ) : 1.0;

			if ( 'line_item' === $type ) {
				$product = $item->get_product();
				$hsn     = $this->product_fields->resolve( $product ? $product : null );
			} elseif ( 'shipping' === $type ) {
				$hsn = (string) $this->settings->get( 'shipping_sac', '996812' );
			} else {
				$hsn = (string) $this->settings->get( 'default_hsn', '' );
			}

			$cgst  = 0.0;
			$sgst  = 0.0;
			$igst  = 0.0;
			$cess  = 0.0;
			$other = 0.0;
			$rate  = 0.0;

			$taxes      = $item->get_taxes();
			$tax_totals = isset( $taxes['total'] ) && is_array( $taxes['total'] ) ? $taxes['total'] : array();

			foreach ( $tax_totals as $rate_id => $amount ) {
				$amount = abs( (float) $amount );
				if ( 0.0 === $amount ) {
					continue;
				}
				$known     = isset( $rate_meta[ (int) $rate_id ] ) ? $rate_meta[ (int) $rate_id ] : array(
					'label'   => '',
					'percent' => 0.0,
				);
				$component = $this->tax_rates->component_for_rate( (int) $rate_id, $known['label'] );
				$percent   = $known['percent'] > 0 ? $known['percent'] : $this->tax_rates->rate_percent( (int) $rate_id );
				switch ( $component ) {
					case 'cgst':
						$cgst += $amount;
						$rate += $percent;
						break;
					case 'sgst':
						$sgst += $amount;
						$rate += $percent;
						break;
					case 'igst':
						$igst += $amount;
						$rate += $percent;
						break;
					case 'cess':
						$cess += $amount;
						break;
					default:
						$other += $amount;
				}
			}

			if ( $other > 0 ) {
				/* translators: %s: line item name */
				$warnings[] = sprintf( __( '"%s" has tax from a rate that is not recognised as CGST/SGST/IGST/Cess.', 'gstlayer' ), $item->get_name() );
			}
			if ( 'intra' === $supply_type && $igst > 0 ) {
				/* translators: %s: line item name */
				$warnings[] = sprintf( __( '"%s" was charged IGST on an intra-state supply — rebuild GST tax rates.', 'gstlayer' ), $item->get_name() );
			}
			if ( 'inter' === $supply_type && ( $cgst + $sgst ) > 0 ) {
				/* translators: %s: line item name */
				$warnings[] = sprintf( __( '"%s" was charged CGST/SGST on an inter-state supply — rebuild GST tax rates.', 'gstlayer' ), $item->get_name() );
			}
			if ( 'line_item' === $type && '' === $hsn ) {
				/* translators: %s: line item name */
				$warnings[] = sprintf( __( '"%s" has no HSN/SAC code.', 'gstlayer' ), $item->get_name() );
			}

			$line_tax = $cgst + $sgst + $igst + $cess + $other;

			$lines[] = array(
				'item_id' => (int) $item_id,
				'type'    => $type,
				'name'    => $item->get_name(),
				'hsn'     => $hsn,
				'qty'     => $qty,
				'taxable' => round( $taxable, 2 ),
				'rate'    => round( $rate, 2 ),
				'cgst'    => round( $cgst, 2 ),
				'sgst'    => round( $sgst, 2 ),
				'igst'    => round( $igst, 2 ),
				'cess'    => round( $cess, 2 ),
				'other'   => round( $other, 2 ),
				'total'   => round( $taxable + $line_tax, 2 ),
			);

			$totals['taxable'] += $taxable;
			$totals['cgst']    += $cgst;
			$totals['sgst']    += $sgst;
			$totals['igst']    += $igst;
			$totals['cess']    += $cess;
			$totals['other']   += $other;
			$totals['tax']     += $line_tax;
		}

		foreach ( $totals as $key => $value ) {
			$totals[ $key ] = round( $value, 2 );
		}
		$totals['total'] = round( $totals['taxable'] + $totals['tax'], 2 );

		return array(
			'lines'    => $lines,
			'totals'   => $totals,
			'warnings' => $warnings,
		);
	}

	/**
	 * Compute and write the breakdown onto the order (does not save).
	 *
	 * @param \WC_Order $order Order.
	 * @return array
	 */
	public function compute_and_store( \WC_Order $order ) {
		$data = $this->compute( $order );
		$order->update_meta_data( self::META_BREAKDOWN, $data );
		$order->update_meta_data( self::META_POS, $data['pos_code'] );
		$order->update_meta_data( self::META_SUPPLY, $data['supply_type'] );
		$order->update_meta_data( self::META_BUYER_GSTIN, $data['buyer_gstin'] );
		return $data;
	}

	/**
	 * Stored breakdown, computing (and saving) it on demand for older orders.
	 *
	 * @param \WC_Order $order   Order.
	 * @param bool      $compute Compute when missing.
	 * @return array|null
	 */
	public function get_breakdown( \WC_Order $order, $compute = true ) {
		$data = $order->get_meta( self::META_BREAKDOWN, true );
		if ( is_array( $data ) && isset( $data['lines'] ) ) {
			return $data;
		}
		if ( ! $compute ) {
			return null;
		}
		$data = $this->compute_and_store( $order );
		$order->save();
		return $data;
	}

	/**
	 * Issue the tax invoice for an order (idempotent).
	 *
	 * @param \WC_Order $order Order.
	 * @return array|\WP_Error Document row.
	 */
	public function issue_invoice( \WC_Order $order ) {
		$existing = $this->documents->get_by_order( $order->get_id(), Documents::TYPE_INVOICE );
		if ( $existing ) {
			return $existing;
		}

		$data = $this->compute_and_store( $order );
		$doc  = $this->documents->issue_invoice( $order, $data, $this->settings );
		if ( is_wp_error( $doc ) ) {
			$order->add_order_note( sprintf( /* translators: %s: error message */ __( 'GSTLayer: could not issue tax invoice — %s', 'gstlayer' ), $doc->get_error_message() ) );
			$order->save();
			return $doc;
		}

		$order->update_meta_data( self::META_INVOICE_ID, (int) $doc['id'] );
		$order->save();
		$order->add_order_note( sprintf( /* translators: %s: invoice number */ __( 'GSTLayer: tax invoice %s issued.', 'gstlayer' ), $doc['number'] ) );

		/**
		 * Fires after a tax invoice number has been issued for an order.
		 *
		 * @since 0.1.0
		 * @param array     $doc   Document row.
		 * @param \WC_Order $order Order.
		 */
		do_action( 'gstlayer_invoice_issued', $doc, $order );

		return $doc;
	}

	/**
	 * Invoice document for an order, if issued.
	 *
	 * @param \WC_Order $order Order.
	 * @return array|null
	 */
	public function get_invoice( \WC_Order $order ) {
		return $this->documents->get_by_order( $order->get_id(), Documents::TYPE_INVOICE );
	}

	/**
	 * Register the order screen meta box (HPOS and legacy).
	 */
	public function add_meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'gstlayer_order_gst', __( 'GST', 'gstlayer' ), array( $this, 'render_meta_box' ), $screen, 'side', 'default' );
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post|\WC_Order $post_or_order Post or order.
	 */
	public function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$data    = $this->get_breakdown( $order, true );
		$invoice = $this->get_invoice( $order );
		$sgst    = isset( $data['sgst_label'] ) ? $data['sgst_label'] : 'SGST';

		$supply_labels = array(
			'intra'  => __( 'Intra-state (CGST + ', 'gstlayer' ) . $sgst . ')',
			'inter'  => __( 'Inter-state (IGST)', 'gstlayer' ),
			'export' => __( 'Export', 'gstlayer' ),
			''       => __( 'Unknown', 'gstlayer' ),
		);
		?>
		<div class="gstlayer-box">
			<p><strong><?php esc_html_e( 'Supply:', 'gstlayer' ); ?></strong> <?php echo esc_html( $supply_labels[ $data['supply_type'] ] ); ?></p>
			<p><strong><?php esc_html_e( 'Place of supply:', 'gstlayer' ); ?></strong>
				<?php echo '' !== $data['pos_code'] ? esc_html( $data['pos_code'] . ' – ' . States::name( $data['pos_code'] ) ) : '—'; ?>
			</p>
			<p><strong><?php esc_html_e( 'Buyer GSTIN:', 'gstlayer' ); ?></strong>
				<?php if ( '' !== $data['buyer_gstin'] ) : ?>
					<code><?php echo esc_html( $data['buyer_gstin'] ); ?></code>
					<?php echo $data['is_b2b'] ? '<span class="gstlayer-ok"><span aria-hidden="true">✓ </span>B2B</span>' : '<span class="gstlayer-bad"><span aria-hidden="true">✗ </span>' . esc_html__( 'invalid', 'gstlayer' ) . '</span>'; ?>
				<?php else : ?>
					<?php esc_html_e( 'None (B2C)', 'gstlayer' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( '' !== $data['buyer_legal_name'] ) : ?>
				<p><strong><?php esc_html_e( 'Legal name:', 'gstlayer' ); ?></strong> <?php echo esc_html( $data['buyer_legal_name'] ); ?></p>
			<?php endif; ?>

			<table class="gstlayer-lines widefat striped">
				<caption class="screen-reader-text"><?php esc_html_e( 'GST by line item', 'gstlayer' ); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'HSN', 'gstlayer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Taxable', 'gstlayer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Rate', 'gstlayer' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Tax', 'gstlayer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $data['lines'] as $line ) : ?>
					<tr title="<?php echo esc_attr( $line['name'] ); ?>">
						<td>
							<?php // The item name is a hover title for mouse users; screen readers and keyboards get it as text. ?>
							<span class="screen-reader-text"><?php echo esc_html( $line['name'] ); ?>: </span>
							<?php echo '' !== $line['hsn'] ? esc_html( $line['hsn'] ) : '<span class="gstlayer-bad"><span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'HSN missing', 'gstlayer' ) . '</span></span>'; ?>
						</td>
						<td><?php echo esc_html( wc_format_decimal( $line['taxable'], 2 ) ); ?></td>
						<td><?php echo esc_html( rtrim( rtrim( number_format( $line['rate'], 2, '.', '' ), '0' ), '.' ) ); ?>%</td>
						<td><?php echo esc_html( wc_format_decimal( $line['cgst'] + $line['sgst'] + $line['igst'] + $line['cess'] + $line['other'], 2 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<table class="gstlayer-totals">
				<caption class="screen-reader-text"><?php esc_html_e( 'GST totals', 'gstlayer' ); ?></caption>
				<tr><th scope="row"><?php esc_html_e( 'Taxable value', 'gstlayer' ); ?></th><td><?php echo esc_html( wc_format_decimal( $data['totals']['taxable'], 2 ) ); ?></td></tr>
				<?php if ( $data['totals']['cgst'] > 0 || $data['totals']['sgst'] > 0 ) : ?>
					<tr><th scope="row">CGST</th><td><?php echo esc_html( wc_format_decimal( $data['totals']['cgst'], 2 ) ); ?></td></tr>
					<tr><th scope="row"><?php echo esc_html( $sgst ); ?></th><td><?php echo esc_html( wc_format_decimal( $data['totals']['sgst'], 2 ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( $data['totals']['igst'] > 0 ) : ?>
					<tr><th scope="row">IGST</th><td><?php echo esc_html( wc_format_decimal( $data['totals']['igst'], 2 ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( $data['totals']['cess'] > 0 ) : ?>
					<tr><th scope="row"><?php esc_html_e( 'Cess', 'gstlayer' ); ?></th><td><?php echo esc_html( wc_format_decimal( $data['totals']['cess'], 2 ) ); ?></td></tr>
				<?php endif; ?>
				<tr class="gstlayer-grand"><th scope="row"><?php esc_html_e( 'Invoice total', 'gstlayer' ); ?></th><td><?php echo esc_html( wc_format_decimal( $data['totals']['total'], 2 ) ); ?></td></tr>
			</table>

			<?php if ( ! empty( $data['warnings'] ) ) : ?>
				<ul class="gstlayer-warnings" aria-label="<?php esc_attr_e( 'GST warnings', 'gstlayer' ); ?>">
					<?php foreach ( $data['warnings'] as $warning ) : ?>
						<li><?php echo esc_html( $warning ); ?></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<hr />
			<?php if ( $invoice ) : ?>
				<p><strong><?php esc_html_e( 'Tax invoice:', 'gstlayer' ); ?></strong> <code><?php echo esc_html( $invoice['number'] ); ?></code><br />
				<small><?php echo esc_html( Documents::format_date( $invoice['issued_at'] ) ); ?></small></p>
				<p>
					<?php
					// The visible labels repeat for credit notes (Pro), so each link also names its document for screen readers.
					/* translators: %s: invoice number */
					$download_sr = sprintf( __( ': tax invoice %s', 'gstlayer' ), $invoice['number'] );
					/* translators: %s: invoice number */
					$preview_sr = sprintf( __( ': tax invoice %s (opens in a new tab)', 'gstlayer' ), $invoice['number'] );
					?>
					<a class="button button-primary" href="<?php echo esc_url( Admin::download_url( $order->get_id(), false ) ); ?>"><?php esc_html_e( 'Download PDF', 'gstlayer' ); ?><span class="screen-reader-text"><?php echo esc_html( $download_sr ); ?></span></a>
					<a class="button" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( Admin::download_url( $order->get_id(), true ) ); ?>"><?php esc_html_e( 'Preview', 'gstlayer' ); ?><span class="screen-reader-text"><?php echo esc_html( $preview_sr ); ?></span></a>
				</p>
			<?php else : ?>
				<p><em><?php esc_html_e( 'Tax invoice not issued yet.', 'gstlayer' ); ?></em></p>
				<p><a class="button" href="<?php echo esc_url( Admin::action_url( 'gstlayer_issue_invoice', $order->get_id() ) ); ?>"><?php esc_html_e( 'Issue tax invoice now', 'gstlayer' ); ?></a></p>
			<?php endif; ?>
			<p class="gstlayer-inline"><a class="button-link" href="<?php echo esc_url( Admin::action_url( 'gstlayer_recompute', $order->get_id() ) ); ?>"><?php esc_html_e( 'Recalculate GST breakdown', 'gstlayer' ); ?></a></p>
			<?php
			/**
			 * Fires at the end of the GST order meta box (GSTLayer Pro lists credit notes here).
			 *
			 * @since 0.2.0
			 * @param \WC_Order  $order   Order.
			 * @param array      $data    Breakdown.
			 * @param array|null $invoice Invoice document row.
			 */
			do_action( 'gstlayer_order_meta_box_after', $order, $data, $invoice );
			?>
		</div>
		<?php
	}
}
