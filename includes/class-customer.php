<?php
/**
 * Customer-facing invoice access: My Account, order details, emails.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Customer invoice delivery.
 */
final class Customer {

	const ACTION = 'gstlayer_customer_invoice';

	/**
	 * PDF service.
	 *
	 * @var Pdf
	 */
	private $pdf;

	/**
	 * Order GST.
	 *
	 * @var Order_GST
	 */
	private $order_gst;

	/**
	 * Constructor.
	 *
	 * @param Pdf       $pdf       PDF service.
	 * @param Order_GST $order_gst Order GST.
	 */
	public function __construct( Pdf $pdf, Order_GST $order_gst ) {
		$this->pdf       = $pdf;
		$this->order_gst = $order_gst;
	}

	/**
	 * Hooks.
	 */
	public function init() {
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'my_orders_action' ), 10, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_details_button' ) );
		add_filter( 'woocommerce_email_attachments', array( $this, 'email_attachments' ), 10, 3 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_download' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle_download' ) );
	}

	/**
	 * Download URL for a customer (signed with the order key).
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public function url( \WC_Order $order ) {
		return add_query_arg(
			array(
				'action'   => self::ACTION,
				'order_id' => $order->get_id(),
				'key'      => $order->get_order_key(),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * "Tax invoice" button on My Account → Orders.
	 *
	 * @param array     $actions Actions.
	 * @param \WC_Order $order   Order.
	 * @return array
	 */
	public function my_orders_action( $actions, $order ) {
		if ( $order instanceof \WC_Order && $this->pdf->is_available( $order ) ) {
			$actions['gstlayer_invoice'] = array(
				'url'        => $this->url( $order ),
				'name'       => __( 'Tax invoice', 'gstlayer' ),
				/* translators: %s: order number */
				'aria-label' => sprintf( __( 'Download tax invoice for order %s (PDF)', 'gstlayer' ), $order->get_order_number() ),
			);
		}
		return $actions;
	}

	/**
	 * Download button under the order details table (thank-you page and My Account view).
	 *
	 * @param \WC_Order $order Order.
	 */
	public function order_details_button( $order ) {
		if ( ! $order instanceof \WC_Order || ! $this->pdf->is_available( $order ) ) {
			return;
		}
		$doc = $this->order_gst->get_invoice( $order );
		echo '<p class="gstlayer-invoice-link"><a class="button" href="' . esc_url( $this->url( $order ) ) . '">';
		/* translators: %s: invoice number */
		echo esc_html( sprintf( __( 'Download tax invoice %s (PDF)', 'gstlayer' ), $doc['number'] ) );
		echo '</a></p>';
	}

	/**
	 * Attach the PDF to customer emails once the invoice exists.
	 *
	 * @param array  $attachments Attachments.
	 * @param string $email_id    Email ID.
	 * @param mixed  $email_object      Email object (order).
	 * @return array
	 */
	public function email_attachments( $attachments, $email_id, $email_object ) {
		$ids = array( 'customer_processing_order', 'customer_completed_order', 'customer_invoice' );
		/**
		 * Filter which emails carry the tax invoice PDF.
		 *
		 * @since 0.1.0
		 * @param string[] $ids Email IDs.
		 */
		$ids = apply_filters( 'gstlayer_invoice_email_ids', $ids );

		if ( ! in_array( $email_id, $ids, true ) || ! $email_object instanceof \WC_Order || ! $this->pdf->is_available( $email_object ) ) {
			return $attachments;
		}
		$file = $this->pdf->file( $email_object, true );
		if ( ! is_wp_error( $file ) ) {
			$attachments[] = $file;
		}
		return $attachments;
	}

	/**
	 * Serve the PDF to the customer.
	 *
	 * The link is sent by email and shown to guests on the order-received page, so it cannot carry a WordPress
	 * nonce (nonces belong to a logged-in session and expire within a day). It is authorised the way WooCommerce
	 * authorises its own order-received and pay links: by the order's secret key, which every link built by
	 * url() includes and which is compared in constant time below. The request only reads a PDF.
	 */
	public function handle_download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Authorised by the secret order key; see the method comment.
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			wp_die( esc_html__( 'Order not found.', 'gstlayer' ), 404 );
		}

		if ( '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			wp_die( esc_html__( 'You are not allowed to view this invoice.', 'gstlayer' ), 403 );
		}

		$this->pdf->stream( $order, false );
	}
}
