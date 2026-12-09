<?php
/**
 * Plugin Name:          Kanon Connector
 * Plugin URI:           https://kanonlogistics.com
 * Description:          Connects a WooCommerce store to Kanon Logistics fulfillment: ShipStation setup checks, checkout rate order, product data checks, and stock protection for products Kanon fulfills.
 * Version:              1.1.0
 * Author:               Kanon Logistics
 * Author URI:           https://kanonlogistics.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          kanon-connector
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce, woocommerce-shipstation-integration
 * WC requires at least: 8.2
 * WC tested up to:      11.3
 * Update URI:           https://kanonlogistics.com/kanon-connector
 *
 * @package KanonConnector
 */

defined( 'ABSPATH' ) || exit;

define( 'KANON_CONNECTOR_VERSION', '1.1.0' );
define( 'KANON_CONNECTOR_FILE', __FILE__ );
define( 'KANON_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'KANON_CONNECTOR_URL', plugin_dir_url( __FILE__ ) );
define( 'KANON_CONNECTOR_BASENAME', plugin_basename( __FILE__ ) );

/*
 * Where updates come from: the URL of the public GitHub repository that holds release zips
 * (for example https://github.com/your-org/kanon-connector-releases/). Each GitHub release needs a
 * tag such as v1.0.1 and an attached asset named kanon-connector.zip. Leave empty to turn updates off.
 * A site can override it by defining KANON_CONNECTOR_UPDATE_REPO in wp-config.php.
 */
if ( ! defined( 'KANON_CONNECTOR_UPDATE_REPO' ) ) {
	define( 'KANON_CONNECTOR_UPDATE_REPO', '' );
}

/*
 * Ed25519 public key (base64) that every release zip must be signed with. Generate the key pair once
 * with bin/keygen.php; keep the private key only in the release repository's secrets. Updates stay
 * off until both this key and the repository URL are set.
 */
if ( ! defined( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY' ) ) {
	define( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY', '' );
}

require_once KANON_CONNECTOR_DIR . 'includes/class-settings.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-shipstation.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-setup-check.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-product-audit.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-stock-lock.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-rate-order.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-updates.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-admin.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-plugin.php';

// Kanon Connector reads orders only through WooCommerce's own APIs, so it works with HPOS on or off.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

register_activation_hook( __FILE__, array( \KanonConnector\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \KanonConnector\Plugin::class, 'deactivate' ) );

\KanonConnector\Updates::boot();
add_action( 'plugins_loaded', array( \KanonConnector\Plugin::class, 'boot' ), 20 );
