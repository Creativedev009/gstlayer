<?php
/**
 * Reports: HSN summary (free).
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * HSN-wise summary of outward supplies, built from issued invoices.
 */
final class Reports {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Documents.
	 *
	 * @var Documents
	 */
	private $documents;

	/**
	 * Order GST.
	 *
	 * @var Order_GST
	 */
	private $order_gst;

	/**
	 * Constructor.
	 *
	 * @param Settings  $settings  Settings.
	 * @param Documents $documents Documents.
	 * @param Order_GST $order_gst Order GST.
	 */
	public function __construct( Settings $settings, Documents $documents, Order_GST $order_gst ) {
		$this->settings  = $settings;
		$this->documents = $documents;
		$this->order_gst = $order_gst;
	}

	/**
	 * Hooks.
	 */
	public function init() {
		add_action( 'gstlayer_render_reports_section', array( $this, 'render' ) );
		add_action( 'admin_post_gstlayer_export_hsn', array( $this, 'export_csv' ) );
	}

	/**
	 * Resolve the requested date range (defaults to the current month).
	 *
	 * @return array{from:string,to:string} Y-m-d strings.
	 */
	private function range() {
		$from = '';
		$to   = '';
		// Requested dates are honoured only with the filter form's nonce or the export link's nonce.
		$filter_nonce = isset( $_GET['gstlayer_range_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['gstlayer_range_nonce'] ) ) : '';
		$export_nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( wp_verify_nonce( $filter_nonce, 'gstlayer_report_range' ) || wp_verify_nonce( $export_nonce, 'gstlayer_export_hsn' ) ) {
			$from = isset( $_GET['gstlayer_from'] ) ? sanitize_text_field( wp_unslash( $_GET['gstlayer_from'] ) ) : '';
			$to   = isset( $_GET['gstlayer_to'] ) ? sanitize_text_field( wp_unslash( $_GET['gstlayer_to'] ) ) : '';
		}
		$valid = '/^\d{4}-\d{2}-\d{2}$/';
		if ( ! preg_match( $valid, $from ) ) {
			$from = current_datetime()->format( 'Y-m-01' );
		}
		if ( ! preg_match( $valid, $to ) ) {
			$to = current_datetime()->format( 'Y-m-t' );
		}
		if ( $from > $to ) {
			list( $from, $to ) = array( $to, $from );
		}
		return array(
			'from' => $from,
			'to'   => $to,
		);
	}

	/**
	 * Aggregate invoice lines by HSN and rate.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return array{rows:array,invoices:int,skipped:int,totals:array}
	 */
	public function hsn_summary( $from, $to ) {
		$docs    = $this->documents->list_between( $from . ' 00:00:00', $to . ' 23:59:59', Documents::TYPE_INVOICE, 5000 );
		$rows    = array();
		$skipped = 0;
		$totals  = array(
			'qty'     => 0.0,
			'value'   => 0.0,
			'taxable' => 0.0,
			'igst'    => 0.0,
			'cgst'    => 0.0,
			'sgst'    => 0.0,
			'cess'    => 0.0,
		);

		foreach ( $docs as $doc ) {
			$order = wc_get_order( (int) $doc['order_id'] );
			if ( ! $order instanceof \WC_Order ) {
				++$skipped;
				continue;
			}
			$breakdown = $this->order_gst->get_breakdown( $order, true );
			foreach ( $breakdown['lines'] as $line ) {
				$hsn = '' !== $line['hsn'] ? $line['hsn'] : '—';
				$key = $hsn . '|' . $line['rate'];
				if ( ! isset( $rows[ $key ] ) ) {
					$rows[ $key ] = array(
						'hsn'         => $hsn,
						'description' => $line['name'],
						'uqc'         => ( 'line_item' === $line['type'] && 0 !== strpos( $hsn, '99' ) ) ? 'NOS' : 'OTH',
						'rate'        => (float) $line['rate'],
						'qty'         => 0.0,
						'value'       => 0.0,
						'taxable'     => 0.0,
						'igst'        => 0.0,
						'cgst'        => 0.0,
						'sgst'        => 0.0,
						'cess'        => 0.0,
					);
				}
				$qty                      = 'line_item' === $line['type'] ? (float) $line['qty'] : 0.0;
				$rows[ $key ]['qty']     += $qty;
				$rows[ $key ]['value']   += (float) $line['total'];
				$rows[ $key ]['taxable'] += (float) $line['taxable'];
				$rows[ $key ]['igst']    += (float) $line['igst'];
				$rows[ $key ]['cgst']    += (float) $line['cgst'];
				$rows[ $key ]['sgst']    += (float) $line['sgst'];
				$rows[ $key ]['cess']    += (float) $line['cess'];

				$totals['qty']     += $qty;
				$totals['value']   += (float) $line['total'];
				$totals['taxable'] += (float) $line['taxable'];
				$totals['igst']    += (float) $line['igst'];
				$totals['cgst']    += (float) $line['cgst'];
				$totals['sgst']    += (float) $line['sgst'];
				$totals['cess']    += (float) $line['cess'];
			}
		}

		uksort(
			$rows,
			function ( $a, $b ) {
				return strcmp( $a, $b );
			}
		);

		return array(
			'rows'     => array_values( $rows ),
			'invoices' => count( $docs ),
			'skipped'  => $skipped,
			'totals'   => $totals,
		);
	}

	/**
	 * Render the Reports section.
	 */
	public function render() {
		$GLOBALS['hide_save_button'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce settings API flag.
		$range                       = $this->range();
		$summary                     = $this->hsn_summary( $range['from'], $range['to'] );
		$base                        = admin_url( 'admin.php?page=wc-settings&tab=' . Settings::TAB . '&section=reports' );
		?>
		<h2><?php esc_html_e( 'HSN summary', 'gstlayer' ); ?></h2>
		<p><?php esc_html_e( 'Outward supplies grouped by HSN/SAC and rate, from the tax invoices issued in the period. Matches the HSN sheet of GSTR-1. Credit notes are not deducted (Pro).', 'gstlayer' ); ?></p>

		<div class="gstlayer-report-filter">
			<?php // Inside WooCommerce's settings <form>; the Show button re-targets it as a GET to this screen. ?>
			<input type="hidden" name="page" value="wc-settings" />
			<input type="hidden" name="tab" value="<?php echo esc_attr( Settings::TAB ); ?>" />
			<input type="hidden" name="section" value="reports" />
			<?php wp_nonce_field( 'gstlayer_report_range', 'gstlayer_range_nonce', false ); ?>
			<label><?php esc_html_e( 'From', 'gstlayer' ); ?> <input type="date" name="gstlayer_from" value="<?php echo esc_attr( $range['from'] ); ?>" /></label>
			<label><?php esc_html_e( 'To', 'gstlayer' ); ?> <input type="date" name="gstlayer_to" value="<?php echo esc_attr( $range['to'] ); ?>" /></label>
			<button type="submit" class="button" formmethod="get" formaction="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>"><?php esc_html_e( 'Show', 'gstlayer' ); ?></button>
			<a class="button button-primary" href="
			<?php
			echo esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action'        => 'gstlayer_export_hsn',
							'gstlayer_from' => $range['from'],
							'gstlayer_to'   => $range['to'],
						),
						admin_url( 'admin-post.php' )
					),
					'gstlayer_export_hsn'
				)
			);
			?>
													"><?php esc_html_e( 'Export CSV (GSTR-1 HSN format)', 'gstlayer' ); ?></a>
		</div>

		<p class="description">
			<?php
			printf(
				/* translators: 1: invoice count 2: from date 3: to date */
				esc_html__( '%1$d tax invoices between %2$s and %3$s.', 'gstlayer' ),
				(int) $summary['invoices'],
				esc_html( $range['from'] ),
				esc_html( $range['to'] )
			);
			if ( $summary['skipped'] ) {
				echo ' ';
				/* translators: %d: skipped count */
				printf( esc_html__( '%d invoices skipped because their order no longer exists.', 'gstlayer' ), (int) $summary['skipped'] );
			}
			?>
		</p>

		<table class="widefat striped gstlayer-report">
			<caption class="screen-reader-text"><?php esc_html_e( 'HSN summary of outward supplies', 'gstlayer' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'HSN/SAC', 'gstlayer' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Description', 'gstlayer' ); ?></th>
					<th scope="col"><abbr title="<?php esc_attr_e( 'Unit Quantity Code', 'gstlayer' ); ?>"><?php esc_html_e( 'UQC', 'gstlayer' ); ?></abbr></th>
					<th scope="col" class="r"><?php esc_html_e( 'Rate %', 'gstlayer' ); ?></th>
					<th scope="col" class="r"><?php esc_html_e( 'Qty', 'gstlayer' ); ?></th>
					<th scope="col" class="r"><?php esc_html_e( 'Total value', 'gstlayer' ); ?></th>
					<th scope="col" class="r"><?php esc_html_e( 'Taxable', 'gstlayer' ); ?></th>
					<th scope="col" class="r">IGST</th>
					<th scope="col" class="r">CGST</th>
					<th scope="col" class="r"><?php esc_html_e( 'SGST/UTGST', 'gstlayer' ); ?></th>
					<th scope="col" class="r"><?php esc_html_e( 'Cess', 'gstlayer' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $summary['rows'] ) ) : ?>
				<tr><td colspan="11"><?php esc_html_e( 'No invoices in this period.', 'gstlayer' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $summary['rows'] as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( $row['hsn'] ); ?></code></td>
					<td><?php echo esc_html( $row['description'] ); ?></td>
					<td><?php echo esc_html( $row['uqc'] ); ?></td>
					<td class="r"><?php echo esc_html( rtrim( rtrim( number_format( $row['rate'], 2, '.', '' ), '0' ), '.' ) ); ?></td>
					<td class="r"><?php echo esc_html( rtrim( rtrim( number_format( $row['qty'], 2, '.', '' ), '0' ), '.' ) ); ?></td>
					<td class="r"><?php echo esc_html( wc_format_decimal( $row['value'], 2 ) ); ?></td>
					<td class="r"><?php echo esc_html( wc_format_decimal( $row['taxable'], 2 ) ); ?></td>
					<td class="r"><?php echo esc_html( wc_format_decimal( $row['igst'], 2 ) ); ?></td>
					<td class="r"><?php echo esc_html( wc_format_decimal( $row['cgst'], 2 ) ); ?></td>
					<td class="r"><?php echo esc_html( wc_format_decimal( $row['sgst'], 2 ) ); ?></td>
					<td class="r"><?php echo esc_html( wc_format_decimal( $row['cess'], 2 ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
			<?php if ( ! empty( $summary['rows'] ) ) : ?>
				<tfoot>
					<tr>
						<?php // Totals are data, not headers: only the "Total" cell is a (row) header. ?>
						<th scope="row" colspan="4"><?php esc_html_e( 'Total', 'gstlayer' ); ?></th>
						<td class="r"><?php echo esc_html( rtrim( rtrim( number_format( $summary['totals']['qty'], 2, '.', '' ), '0' ), '.' ) ); ?></td>
						<td class="r"><?php echo esc_html( wc_format_decimal( $summary['totals']['value'], 2 ) ); ?></td>
						<td class="r"><?php echo esc_html( wc_format_decimal( $summary['totals']['taxable'], 2 ) ); ?></td>
						<td class="r"><?php echo esc_html( wc_format_decimal( $summary['totals']['igst'], 2 ) ); ?></td>
						<td class="r"><?php echo esc_html( wc_format_decimal( $summary['totals']['cgst'], 2 ) ); ?></td>
						<td class="r"><?php echo esc_html( wc_format_decimal( $summary['totals']['sgst'], 2 ) ); ?></td>
						<td class="r"><?php echo esc_html( wc_format_decimal( $summary['totals']['cess'], 2 ) ); ?></td>
					</tr>
				</tfoot>
			<?php endif; ?>
		</table>
		<p class="description"><?php esc_html_e( 'UQC: NOS for goods, OTH for services and shipping. Per-product units arrive in Pro.', 'gstlayer' ); ?></p>
		<?php
	}

	/**
	 * CSV export in the GSTR-1 offline tool "hsn" sheet layout.
	 */
	public function export_csv() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'gstlayer' ), 403 );
		}
		check_admin_referer( 'gstlayer_export_hsn' );

		$range   = $this->range();
		$summary = $this->hsn_summary( $range['from'], $range['to'] );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="gstlayer-hsn-summary-' . $range['from'] . '-to-' . $range['to'] . '.csv"' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming CSV to the browser.
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'HSN', 'Description', 'UQC', 'Total Quantity', 'Total Value', 'Taxable Value', 'Integrated Tax Amount', 'Central Tax Amount', 'State/UT Tax Amount', 'Cess Amount', 'Rate' ) );
		foreach ( $summary['rows'] as $row ) {
			fputcsv(
				$out,
				array(
					'—' === $row['hsn'] ? '' : $row['hsn'],
					$row['description'],
					$row['uqc'],
					rtrim( rtrim( number_format( $row['qty'], 2, '.', '' ), '0' ), '.' ),
					number_format( $row['value'], 2, '.', '' ),
					number_format( $row['taxable'], 2, '.', '' ),
					number_format( $row['igst'], 2, '.', '' ),
					number_format( $row['cgst'], 2, '.', '' ),
					number_format( $row['sgst'], 2, '.', '' ),
					number_format( $row['cess'], 2, '.', '' ),
					rtrim( rtrim( number_format( $row['rate'], 2, '.', '' ), '0' ), '.' ),
				)
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing the output stream.
		fclose( $out );
		exit;
	}
}
