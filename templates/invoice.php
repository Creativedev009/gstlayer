<?php
/**
 * Tax invoice template (rendered to PDF by dompdf).
 *
 * Override by copying to yourtheme/gstlayer/invoice.php.
 * The styles live in assets/css/invoice.css and are loaded into the PDF engine by GSTLayer\Pdf
 * (replace the file with the 'gstlayer_invoice_stylesheet' filter).
 *
 * Variables: $order (WC_Order), $doc (array), $breakdown (array), $supplier (array), $pdf (GSTLayer\Pdf), $title (string).
 *
 * @package GSTLayer
 */

defined( 'ABSPATH' ) || exit;

use GSTLayer\Pdf;
use GSTLayer\States;

$gstlayer_totals     = $breakdown['totals'];
$gstlayer_intra      = ( $gstlayer_totals['cgst'] + $gstlayer_totals['sgst'] ) > 0 || ( 'intra' === $breakdown['supply_type'] && $gstlayer_totals['igst'] <= 0 );
$gstlayer_sgst_label = isset( $breakdown['sgst_label'] ) ? $breakdown['sgst_label'] : 'SGST';
$gstlayer_is_b2b     = ! empty( $breakdown['is_b2b'] );
$gstlayer_currency   = $order->get_currency();
$gstlayer_sym        = 'INR' === $gstlayer_currency ? '₹' : $gstlayer_currency . ' ';

$gstlayer_bill_lines = array_filter(
	array(
		trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
		trim( $order->get_billing_city() . ' ' . $order->get_billing_postcode() ),
		trim( States::name( States::gst_code_from_wc( $order->get_billing_state() ) ) ),
	)
);
$gstlayer_ship_lines = array();
if ( $order->has_shipping_address() && $order->get_formatted_shipping_address() !== $order->get_formatted_billing_address() ) {
	$gstlayer_ship_lines = array_filter(
		array(
			trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
			trim( $order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2() ),
			trim( $order->get_shipping_city() . ' ' . $order->get_shipping_postcode() ),
			trim( States::name( States::gst_code_from_wc( $order->get_shipping_state() ) ) ),
		)
	);
}
$gstlayer_items       = $order->get_items( array( 'line_item', 'shipping', 'fee' ) );
$gstlayer_composition = 'composition' === $supplier['type'];
if ( $gstlayer_composition ) {
	$gstlayer_intra = false;
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8" />
</head>
<body>

<table class="head">
	<tr>
		<td style="width:58%">
			<?php if ( '' !== $supplier['logo'] ) : ?>
				<img class="logo" src="<?php echo esc_attr( $supplier['logo'] ); ?>" alt="" /><br />
			<?php endif; ?>
			<strong style="font-size:11.5pt"><?php echo esc_html( $supplier['legal_name'] ); ?></strong><br />
			<?php if ( '' !== $supplier['trade_name'] && $supplier['trade_name'] !== $supplier['legal_name'] ) : ?>
				<span class="muted"><?php echo esc_html( $supplier['trade_name'] ); ?></span><br />
			<?php endif; ?>
			<?php echo esc_html( trim( $supplier['address_1'] . ' ' . $supplier['address_2'] ) ); ?><br />
			<?php echo esc_html( trim( $supplier['city'] . ' ' . $supplier['postcode'] ) ); ?>, <?php echo esc_html( $supplier['state_name'] ); ?> (<?php echo esc_html( $supplier['state_code'] ); ?>)<br />
			<strong>GSTIN:</strong> <?php echo esc_html( $supplier['gstin'] ); ?>
			<?php if ( '' !== $supplier['email'] || '' !== $supplier['phone'] ) : ?>
				<br /><span class="small muted"><?php echo esc_html( trim( $supplier['email'] . '  ' . $supplier['phone'] ) ); ?></span>
			<?php endif; ?>
		</td>
		<td style="width:42%">
			<h1><?php echo esc_html( $title ); ?></h1>
			<table class="meta" style="margin-top:8px">
				<tr><td class="muted"><?php esc_html_e( 'Invoice No.', 'gstlayer' ); ?></td><td class="r"><strong><?php echo esc_html( $doc['number'] ); ?></strong></td></tr>
				<tr><td class="muted"><?php esc_html_e( 'Invoice Date', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( GSTLayer\Documents::format_date( $doc['issued_at'], 'd M Y' ) ); ?></td></tr>
				<tr><td class="muted"><?php esc_html_e( 'Order No.', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( $order->get_order_number() ); ?></td></tr>
				<tr><td class="muted"><?php esc_html_e( 'Order Date', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( $order->get_date_created() ? $order->get_date_created()->date_i18n( 'd M Y' ) : '' ); ?></td></tr>
				<tr><td class="muted"><?php esc_html_e( 'Place of Supply', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( '' !== $breakdown['pos_code'] ? States::name( $breakdown['pos_code'] ) . ' (' . $breakdown['pos_code'] . ')' : '—' ); ?></td></tr>
				<tr><td class="muted"><?php esc_html_e( 'Reverse Charge', 'gstlayer' ); ?></td><td class="r"><?php esc_html_e( 'No', 'gstlayer' ); ?></td></tr>
			</table>
		</td>
	</tr>
</table>

<table class="parties">
	<tr>
		<td style="padding-right:5px">
			<div class="box">
				<div class="label"><?php esc_html_e( 'Billed to', 'gstlayer' ); ?> <?php echo $gstlayer_is_b2b ? '<span class="badge">B2B</span>' : ''; ?></div>
				<strong><?php echo esc_html( '' !== $breakdown['buyer_legal_name'] ? $breakdown['buyer_legal_name'] : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ); ?></strong><br />
				<?php if ( '' !== $breakdown['buyer_legal_name'] ) : ?>
					<span class="muted"><?php echo esc_html( trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ); ?></span><br />
				<?php endif; ?>
				<?php echo wp_kses_post( implode( '<br />', array_map( 'esc_html', $gstlayer_bill_lines ) ) ); ?>
				<?php if ( $gstlayer_is_b2b ) : ?>
					<br /><strong>GSTIN:</strong> <?php echo esc_html( $breakdown['buyer_gstin'] ); ?>
				<?php endif; ?>
				<?php if ( $order->get_billing_email() ) : ?>
					<br /><span class="small muted"><?php echo esc_html( $order->get_billing_email() ); ?></span>
				<?php endif; ?>
			</div>
		</td>
		<td style="padding-left:5px">
			<div class="box">
				<div class="label"><?php esc_html_e( 'Shipped to', 'gstlayer' ); ?></div>
				<?php if ( $gstlayer_ship_lines ) : ?>
					<?php echo wp_kses_post( implode( '<br />', array_map( 'esc_html', $gstlayer_ship_lines ) ) ); ?>
				<?php else : ?>
					<span class="muted"><?php esc_html_e( 'Same as billing address', 'gstlayer' ); ?></span>
				<?php endif; ?>
				<br /><br /><span class="small muted">
					<?php
					if ( 'intra' === $breakdown['supply_type'] ) {
						esc_html_e( 'Intra-state supply', 'gstlayer' );
					} elseif ( 'inter' === $breakdown['supply_type'] ) {
						esc_html_e( 'Inter-state supply', 'gstlayer' );
					} elseif ( 'export' === $breakdown['supply_type'] ) {
						esc_html_e( 'Export', 'gstlayer' );
					}
					?>
				</span>
			</div>
		</td>
	</tr>
</table>

<table class="lines">
	<thead>
		<tr>
			<th class="c" style="width:4%">#</th>
			<th style="width:30%"><?php esc_html_e( 'Description', 'gstlayer' ); ?></th>
			<th class="c" style="width:9%"><?php esc_html_e( 'HSN/SAC', 'gstlayer' ); ?></th>
			<th class="r" style="width:6%"><?php esc_html_e( 'Qty', 'gstlayer' ); ?></th>
			<th class="r" style="width:11%"><?php esc_html_e( 'Rate', 'gstlayer' ); ?></th>
			<th class="r" style="width:12%"><?php esc_html_e( 'Taxable', 'gstlayer' ); ?></th>
			<?php if ( ! $gstlayer_composition ) : ?>
			<th class="c" style="width:6%"><?php esc_html_e( 'GST %', 'gstlayer' ); ?></th>
			<?php endif; ?>
			<?php if ( $gstlayer_composition ) : ?>
			<?php elseif ( $gstlayer_intra ) : ?>
				<th class="r" style="width:9%">CGST</th>
				<th class="r" style="width:9%"><?php echo esc_html( $gstlayer_sgst_label ); ?></th>
			<?php else : ?>
				<th class="r" style="width:18%">IGST</th>
			<?php endif; ?>
			<th class="r" style="width:12%"><?php esc_html_e( 'Total', 'gstlayer' ); ?></th>
		</tr>
	</thead>
	<tbody>
	<?php
	$gstlayer_i = 0;
	foreach ( $breakdown['lines'] as $gstlayer_line ) :
		++$gstlayer_i;
		$gstlayer_item = isset( $gstlayer_items[ $gstlayer_line['item_id'] ] ) ? $gstlayer_items[ $gstlayer_line['item_id'] ] : null;
		$gstlayer_qty  = (float) $gstlayer_line['qty'];
		$gstlayer_unit = $gstlayer_qty > 0 ? $gstlayer_line['taxable'] / $gstlayer_qty : $gstlayer_line['taxable'];
		$gstlayer_disc = 0.0;
		if ( $gstlayer_item instanceof \WC_Order_Item_Product ) {
			$gstlayer_disc = (float) $gstlayer_item->get_subtotal() - (float) $gstlayer_item->get_total();
			if ( $gstlayer_qty > 0 ) {
				$gstlayer_unit = (float) $gstlayer_item->get_subtotal() / $gstlayer_qty;
			}
		}
		?>
		<tr>
			<td class="c"><?php echo esc_html( $gstlayer_i ); ?></td>
			<td>
				<?php echo esc_html( $gstlayer_line['name'] ); ?>
				<?php if ( 'shipping' === $gstlayer_line['type'] ) : ?>
					<span class="small muted">(<?php esc_html_e( 'Shipping', 'gstlayer' ); ?>)</span>
				<?php endif; ?>
				<?php if ( $gstlayer_disc > 0.004 ) : ?>
					<br /><span class="small muted"><?php esc_html_e( 'Discount', 'gstlayer' ); ?>: -<?php echo esc_html( Pdf::money( $gstlayer_disc ) ); ?></span>
				<?php endif; ?>
			</td>
			<td class="c"><?php echo esc_html( $gstlayer_line['hsn'] ); ?></td>
			<td class="r"><?php echo esc_html( 'line_item' === $gstlayer_line['type'] ? rtrim( rtrim( number_format( $gstlayer_qty, 2, '.', '' ), '0' ), '.' ) : '' ); ?></td>
			<td class="r"><?php echo esc_html( Pdf::money( $gstlayer_unit ) ); ?></td>
			<td class="r"><?php echo esc_html( Pdf::money( $gstlayer_line['taxable'] ) ); ?></td>
			<?php if ( ! $gstlayer_composition ) : ?>
			<td class="c"><?php echo esc_html( rtrim( rtrim( number_format( (float) $gstlayer_line['rate'], 2, '.', '' ), '0' ), '.' ) ); ?>%</td>
			<?php endif; ?>
			<?php if ( $gstlayer_composition ) : ?>
			<?php elseif ( $gstlayer_intra ) : ?>
				<td class="r"><?php echo esc_html( Pdf::money( $gstlayer_line['cgst'] ) ); ?></td>
				<td class="r"><?php echo esc_html( Pdf::money( $gstlayer_line['sgst'] ) ); ?></td>
			<?php else : ?>
				<td class="r"><?php echo esc_html( Pdf::money( $gstlayer_line['igst'] ) ); ?></td>
			<?php endif; ?>
			<td class="r"><?php echo esc_html( Pdf::money( $gstlayer_line['total'] ) ); ?></td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>

<table class="totals">
	<tr>
		<td style="width:58%; vertical-align:top">
			<div class="words">
				<div class="label"><?php esc_html_e( 'Amount in words', 'gstlayer' ); ?></div>
				<?php echo esc_html( Pdf::amount_in_words( (float) $order->get_total() ) ); ?>
			</div>
			<?php if ( $gstlayer_totals['cess'] > 0 || $gstlayer_totals['other'] > 0 ) : ?>
				<p class="small muted"><?php esc_html_e( 'Includes cess / other taxes as listed.', 'gstlayer' ); ?></p>
			<?php endif; ?>
		</td>
		<td style="width:42%">
			<table>
				<tr><td class="muted"><?php esc_html_e( 'Taxable Value', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( $gstlayer_totals['taxable'] ) ); ?></td></tr>
				<?php if ( ! $gstlayer_composition && ( $gstlayer_totals['cgst'] > 0 || $gstlayer_totals['sgst'] > 0 ) ) : ?>
					<tr><td class="muted">CGST</td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( $gstlayer_totals['cgst'] ) ); ?></td></tr>
					<tr><td class="muted"><?php echo esc_html( $gstlayer_sgst_label ); ?></td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( $gstlayer_totals['sgst'] ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( ! $gstlayer_composition && $gstlayer_totals['igst'] > 0 ) : ?>
					<tr><td class="muted">IGST</td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( $gstlayer_totals['igst'] ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( $gstlayer_totals['cess'] > 0 ) : ?>
					<tr><td class="muted"><?php esc_html_e( 'Cess', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( $gstlayer_totals['cess'] ) ); ?></td></tr>
				<?php endif; ?>
				<?php if ( $gstlayer_totals['other'] > 0 ) : ?>
					<tr><td class="muted"><?php esc_html_e( 'Other tax', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( $gstlayer_totals['other'] ) ); ?></td></tr>
				<?php endif; ?>
				<tr class="grand"><td><?php esc_html_e( 'Invoice Total', 'gstlayer' ); ?></td><td class="r"><?php echo esc_html( $gstlayer_sym . Pdf::money( (float) $order->get_total() ) ); ?></td></tr>
				<?php if ( $order->get_payment_method_title() ) : ?>
					<tr><td class="muted small" colspan="2"><?php esc_html_e( 'Payment:', 'gstlayer' ); ?> <?php echo esc_html( $order->get_payment_method_title() ); ?></td></tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<table class="sign">
	<tr>
		<td style="width:60%" class="small muted">
			<?php esc_html_e( 'Declaration: We declare that this invoice shows the actual price of the goods/services described and that all particulars are true and correct.', 'gstlayer' ); ?>
		</td>
		<td style="width:40%">
			<div class="line">
				<?php
				/* translators: %s: supplier legal name */
				printf( esc_html__( 'For %s', 'gstlayer' ), esc_html( $supplier['legal_name'] ) );
				?>
				<br /><span class="small muted"><?php esc_html_e( 'Authorised Signatory', 'gstlayer' ); ?></span>
			</div>
		</td>
	</tr>
</table>

<?php if ( $gstlayer_composition ) : ?>
<p class="small"><strong><?php esc_html_e( 'Composition taxable person, not eligible to collect tax on supplies.', 'gstlayer' ); ?></strong></p>
<?php endif; ?>

<div class="foot"><?php esc_html_e( 'This is a computer-generated invoice and does not require a physical signature.', 'gstlayer' ); ?></div>

</body>
</html>
