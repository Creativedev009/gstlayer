<?php
/**
 * Plugin Name: GSTLayer
 * Plugin URI:  https://store.creativesolutiondev.com/
 * Description: GST-compliant tax invoices, HSN/SAC codes, buyer GSTIN at checkout and GST reports for WooCommerce — generated on your own server. Nothing is sent to a third party.
 * Version:     0.2.3
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author:      Jasmeet Saini
 * Author URI:  https://profiles.wordpress.org/jasmeetsaini/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: gstlayer
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * WC requires at least: 8.9
 *
 * @package GSTLayer
 */

defined( 'ABSPATH' ) || exit;

define( 'GSTLAYER_VERSION', '0.2.3' );
define( 'GSTLAYER_DB_VERSION', '2' );
define( 'GSTLAYER_FILE', __FILE__ );
define( 'GSTLAYER_PATH', plugin_dir_path( __FILE__ ) );
define( 'GSTLAYER_URL', plugin_dir_url( __FILE__ ) );
define( 'GSTLAYER_BASENAME', plugin_basename( __FILE__ ) );

/**
 * PSR-4-style autoloader for the GSTLayer namespace.
 *
 * GSTLayer\Foo_Bar => includes/class-foo-bar.php
 *
 * @param string $class_name Fully qualified class name.
 */
spl_autoload_register(
	function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'GSTLayer\\' ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( 'GSTLayer\\' ) );
		$relative = strtolower( str_replace( '_', '-', $relative ) );
		$file     = GSTLAYER_PATH . 'includes/class-' . $relative . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'GSTLayer\\Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'GSTLayer\\Install', 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
					if ( ! current_user_can( 'activate_plugins' ) || ! $screen || 'plugins' !== $screen->id ) {
						return;
					}
					echo '<div class="notice notice-error"><p>';
					esc_html_e( 'GSTLayer requires WooCommerce to be installed and active.', 'gstlayer' );
					echo '</p></div>';
				}
			);
			return;
		}
		GSTLayer\Plugin::instance()->init();
	}
);
