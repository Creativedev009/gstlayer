<?php
/**
 * PDF tax invoice rendering (dompdf, bundled).
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the invoice HTML and renders it to PDF.
 */
final class Pdf {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Order GST service.
	 *
	 * @var Order_GST
	 */
	private $order_gst;

	/**
	 * Constructor.
	 *
	 * @param Settings  $settings  Settings.
	 * @param Order_GST $order_gst Order GST.
	 */
	public function __construct( Settings $settings, Order_GST $order_gst ) {
		$this->settings  = $settings;
		$this->order_gst = $order_gst;
	}

	/**
	 * Base directory for generated files (protected from direct web access).
	 *
	 * @param string $sub Sub directory.
	 * @return string Path without trailing slash.
	 */
	public function dir( $sub = 'invoices' ) {
		$upload = wp_upload_dir();
		$base   = trailingslashit( $upload['basedir'] ) . 'gstlayer';
		$path   = $base . '/' . $sub;

		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing a protection file once.
			file_put_contents( $base . '/.htaccess', "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" );
		}
		foreach ( array( $base, $path ) as $d ) {
			if ( ! file_exists( $d . '/index.html' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing an empty index once.
				file_put_contents( $d . '/index.html', '' );
			}
		}
		return $path;
	}

	/**
	 * Whether the invoice PDF can be produced for an order.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public function is_available( \WC_Order $order ) {
		return null !== $this->order_gst->get_invoice( $order );
	}

	/**
	 * Suggested file name for downloads.
	 *
	 * @param array $doc Document row.
	 * @return string
	 */
	public function filename( array $doc ) {
		$safe = preg_replace( '/[^A-Za-z0-9\-]+/', '-', (string) $doc['number'] );
		return 'tax-invoice-' . trim( $safe, '-' ) . '.pdf';
	}

	/**
	 * Build the invoice HTML.
	 *
	 * @param \WC_Order $order Order.
	 * @return string|\WP_Error
	 */
	public function html( \WC_Order $order ) {
		$doc = $this->order_gst->get_invoice( $order );
		if ( ! $doc ) {
			return new \WP_Error( 'gstlayer_no_invoice', __( 'No tax invoice has been issued for this order yet.', 'gstlayer' ) );
		}
		$breakdown = $this->order_gst->get_breakdown( $order, true );
		$supplier  = $this->supplier();

		$args = array(
			'order'     => $order,
			'doc'       => $doc,
			'breakdown' => $breakdown,
			'supplier'  => $supplier,
			'pdf'       => $this,
			'title'     => 'composition' === $supplier['type'] ? __( 'BILL OF SUPPLY', 'gstlayer' ) : __( 'TAX INVOICE', 'gstlayer' ),
		);

		/**
		 * Filter the invoice template arguments.
		 *
		 * @since 0.1.0
		 * @param array     $args  Template arguments.
		 * @param \WC_Order $order Order.
		 */
		$args = apply_filters( 'gstlayer_invoice_template_args', $args, $order );

		return $this->render_template( 'invoice.php', GSTLAYER_PATH . 'templates/invoice.php', $args );
	}

	/**
	 * Render a theme-overridable template to HTML.
	 *
	 * @param string $name         Template file name looked up under yourtheme/gstlayer/.
	 * @param string $default_path Plugin fallback path.
	 * @param array  $args         Variables for the template.
	 * @return string
	 */
	public function render_template( $name, $default_path, array $args ) {
		$template = locate_template( array( 'gstlayer/' . $name ) );
		if ( '' === $template ) {
			$template = $default_path;
		}

		ob_start();
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Standard template variable injection.
		extract( $args, EXTR_SKIP );
		include $template;
		return (string) ob_get_clean();
	}

	/**
	 * Render the invoice to PDF bytes.
	 *
	 * @param \WC_Order $order Order.
	 * @return string|\WP_Error PDF binary.
	 */
	public function render( \WC_Order $order ) {
		$html = $this->html( $order );
		if ( is_wp_error( $html ) ) {
			return $html;
		}

		/**
		 * Filter the stylesheet file loaded into the PDF engine for the tax invoice.
		 *
		 * @since 0.2.2
		 * @param string    $stylesheet Absolute path to a CSS file, or '' for none.
		 * @param \WC_Order $order      Order.
		 */
		$stylesheet = (string) apply_filters( 'gstlayer_invoice_stylesheet', GSTLAYER_PATH . 'assets/css/invoice.css', $order );

		return $this->render_html( $html, $stylesheet );
	}

	/**
	 * Render arbitrary document HTML to PDF bytes with the plugin's dompdf configuration.
	 *
	 * @param string $html       Document HTML.
	 * @param string $stylesheet Optional absolute path to a CSS file to apply to the document.
	 * @return string|\WP_Error PDF binary.
	 */
	public function render_html( $html, $stylesheet = '' ) {
		if ( ! class_exists( '\Dompdf\Dompdf' ) ) {
			$autoload = GSTLAYER_PATH . 'vendor/autoload.php';
			if ( ! is_readable( $autoload ) ) {
				return new \WP_Error( 'gstlayer_no_dompdf', __( 'PDF engine missing: run composer install or reinstall the plugin.', 'gstlayer' ) );
			}
			require_once $autoload;
		}

		$cache = $this->dir( 'cache' );

		try {
			$options = new \Dompdf\Options();
			$options->set( 'isRemoteEnabled', false );
			$options->set( 'isHtml5ParserEnabled', true );
			$options->set( 'defaultFont', 'DejaVu Sans' );
			$options->set( 'defaultMediaType', 'print' );
			$options->set( 'isPhpEnabled', false );
			$options->set( 'tempDir', $cache );
			$options->set( 'fontCache', $cache );
			$chroot     = array( $this->dir( 'invoices' ), wp_upload_dir()['basedir'] );
			$stylesheet = '' !== $stylesheet && is_readable( $stylesheet ) ? $stylesheet : '';
			if ( '' !== $stylesheet ) {
				// The PDF engine reads the stylesheet itself; it may only open files inside these directories.
				$chroot[] = dirname( $stylesheet );
			}
			$options->set( 'chroot', $chroot );

			$dompdf = new \Dompdf\Dompdf( $options );
			$dompdf->loadHtml( $html, 'UTF-8' );
			if ( '' !== $stylesheet ) {
				$this->link_stylesheet( $dompdf->getDom(), $stylesheet );
			}
			$dompdf->setPaper( 'A4', 'portrait' );
			$dompdf->render();
			return (string) $dompdf->output();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'gstlayer_pdf_failed', $e->getMessage() );
		}
	}

	/**
	 * Reference a stylesheet file from the PDF source document, as the first sheet in its head, so that the
	 * PDF engine loads it in normal cascade order (a template's own rules still come later and win).
	 *
	 * @param \DOMDocument $dom        Parsed source document.
	 * @param string       $stylesheet Absolute path to the CSS file.
	 */
	private function link_stylesheet( \DOMDocument $dom, $stylesheet ) {
		$xpath  = new \DOMXPath( $dom );
		$parent = $xpath->query( '//head' )->item( 0 );
		if ( ! $parent ) {
			$parent = $xpath->query( '/*' )->item( 0 );
		}
		if ( ! $parent ) {
			return;
		}
		$link = $dom->createElement( 'link' );
		$link->setAttribute( 'rel', 'stylesheet' );
		$link->setAttribute( 'type', 'text/css' );
		$link->setAttribute( 'href', $stylesheet );
		$parent->insertBefore( $link, $xpath->query( 'node()[1]', $parent )->item( 0 ) );
	}

	/**
	 * Write (or refresh) the PDF file for an order and return its path.
	 *
	 * @param \WC_Order $order   Order.
	 * @param bool      $refresh Regenerate even if a file exists.
	 * @return string|\WP_Error Absolute path.
	 */
	public function file( \WC_Order $order, $refresh = false ) {
		$doc = $this->order_gst->get_invoice( $order );
		if ( ! $doc ) {
			return new \WP_Error( 'gstlayer_no_invoice', __( 'No tax invoice has been issued for this order yet.', 'gstlayer' ) );
		}
		$name = substr( md5( $order->get_order_key() . '|' . $doc['number'] . '|' . wp_salt( 'auth' ) ), 0, 16 ) . '-' . $this->filename( $doc );
		$path = $this->dir( 'invoices' ) . '/' . $name;

		if ( $refresh || ! file_exists( $path ) ) {
			$pdf = $this->render( $order );
			if ( is_wp_error( $pdf ) ) {
				return $pdf;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Binary write to the plugin's own protected directory.
			if ( false === file_put_contents( $path, $pdf ) ) {
				return new \WP_Error( 'gstlayer_write_failed', __( 'Could not write the invoice PDF to the uploads directory.', 'gstlayer' ) );
			}
		}
		return $path;
	}

	/**
	 * Send the PDF to the browser and exit.
	 *
	 * @param \WC_Order $order  Order.
	 * @param bool      $inline Display inline instead of download.
	 */
	public function stream( \WC_Order $order, $inline = false ) {
		$doc = $this->order_gst->get_invoice( $order );
		$pdf = $doc ? $this->render( $order ) : new \WP_Error( 'gstlayer_no_invoice', __( 'No tax invoice has been issued for this order yet.', 'gstlayer' ) );
		if ( is_wp_error( $pdf ) ) {
			wp_die( esc_html( $pdf->get_error_message() ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . $this->filename( $doc ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF body.
		echo $pdf;
		exit;
	}

	/**
	 * Supplier block printed on every document.
	 *
	 * @return array
	 */
	public function supplier() {
		return array(
			'legal_name' => (string) $this->settings->get( 'legal_name', '' ),
			'trade_name' => (string) $this->settings->get( 'trade_name', '' ),
			'gstin'      => (string) $this->settings->get( 'gstin', '' ),
			'address_1'  => (string) $this->settings->get( 'address_1', '' ),
			'address_2'  => (string) $this->settings->get( 'address_2', '' ),
			'city'       => (string) $this->settings->get( 'city', '' ),
			'state_code' => $this->settings->supplier_gst_code(),
			'state_name' => States::name( $this->settings->supplier_gst_code() ),
			'postcode'   => (string) $this->settings->get( 'postcode', '' ),
			'phone'      => (string) $this->settings->get( 'phone', '' ),
			'email'      => (string) $this->settings->get( 'email', '' ),
			'type'       => (string) $this->settings->get( 'supplier_type', 'regular' ),
			'logo'       => $this->logo_path(),
		);
	}

	/**
	 * Absolute path of the configured logo, or ''.
	 *
	 * @return string
	 */
	public function logo_path() {
		$id = (int) $this->settings->get( 'invoice_logo_id', 0 );
		if ( ! $id ) {
			return '';
		}
		$path = get_attached_file( $id );
		if ( ! $path || ! is_readable( $path ) ) {
			return '';
		}
		$mime = get_post_mime_type( $id );
		return in_array( $mime, array( 'image/png', 'image/jpeg', 'image/gif' ), true ) ? $path : '';
	}

	/**
	 * Format a money value for the invoice (plain, two decimals).
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function money( $amount ) {
		return number_format( (float) $amount, 2, '.', ',' );
	}

	/**
	 * Amount in words, Indian numbering (lakh, crore). Rupees and paise.
	 *
	 * @param float $amount Amount.
	 * @return string e.g. "One Thousand One Hundred Seventy-Three Rupees and Seventy-Six Paise Only"
	 */
	public static function amount_in_words( $amount ) {
		$amount = round( (float) $amount, 2 );
		$rupees = (int) floor( $amount );
		$paise  = (int) round( ( $amount - $rupees ) * 100 );

		$words = self::integer_words( $rupees );
		$out   = ( '' === $words ? 'Zero' : $words ) . ' Rupees';
		if ( $paise > 0 ) {
			$out .= ' and ' . self::integer_words( $paise ) . ' Paise';
		}
		return $out . ' Only';
	}

	/**
	 * Integer to English words using the Indian grouping.
	 *
	 * @param int $n Non-negative integer.
	 * @return string
	 */
	private static function integer_words( $n ) {
		$n = (int) $n;
		if ( 0 === $n ) {
			return '';
		}
		$parts = array();
		$units = array(
			array( 10000000, 'Crore' ),
			array( 100000, 'Lakh' ),
			array( 1000, 'Thousand' ),
			array( 100, 'Hundred' ),
		);
		foreach ( $units as $unit ) {
			if ( $n >= $unit[0] ) {
				$count   = intdiv( $n, $unit[0] );
				$n      %= $unit[0];
				$parts[] = self::below_hundred( $count ) . ' ' . $unit[1];
			}
		}
		if ( $n > 0 ) {
			$parts[] = self::below_hundred( $n );
		}
		return implode( ' ', $parts );
	}

	/**
	 * 1–99 in words.
	 *
	 * @param int $n Number.
	 * @return string
	 */
	private static function below_hundred( $n ) {
		$ones = array( '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen' );
		$tens = array( '', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety' );
		if ( $n < 20 ) {
			return $ones[ $n ];
		}
		$t = intdiv( $n, 10 );
		$o = $n % 10;
		return $tens[ $t ] . ( $o ? '-' . $ones[ $o ] : '' );
	}
}
