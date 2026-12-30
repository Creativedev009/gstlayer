<?php
/**
 * Plugin bootstrap.
 *
 * @package GSTLayer
 */

namespace GSTLayer;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin services together.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	public $settings;

	/**
	 * Documents (invoice register) service.
	 *
	 * @var Documents
	 */
	public $documents;

	/**
	 * Tax rates service.
	 *
	 * @var Tax_Rates
	 */
	public $tax_rates;

	/**
	 * Order GST computation service.
	 *
	 * @var Order_GST
	 */
	public $order_gst;

	/**
	 * PDF service.
	 *
	 * @var Pdf
	 */
	public $pdf;

	/**
	 * Whether init() already ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Get the singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Boot services. Called on plugins_loaded once WooCommerce is confirmed active.
	 */
	public function init() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->settings  = new Settings();
		$this->documents = new Documents();
		$this->tax_rates = new Tax_Rates( $this->settings );
		$this->order_gst = new Order_GST( $this->settings, $this->tax_rates, $this->documents );

		$this->pdf = new Pdf( $this->settings, $this->order_gst );

		$this->settings->init();
		$this->order_gst->init();
		( new Customer( $this->pdf, $this->order_gst ) )->init();

		( new Product_Fields( $this->settings ) )->init();
		( new Checkout_Fields( $this->settings ) )->init();

		if ( is_admin() ) {
			( new Admin( $this->settings, $this->tax_rates, $this->documents ) )->init();
			( new Reports( $this->settings, $this->documents, $this->order_gst ) )->init();
			Install::maybe_upgrade();
		}
	}
}
