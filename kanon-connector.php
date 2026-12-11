<?php
/**
 * Plugin Name:          Kanon Connector
 * Plugin URI:           https://kanonlogistics.com
 * Description:          Connects a WooCommerce store to Kanon Logistics fulfillment: one-code Kanon Hub connection, ShipStation setup checks, checkout rate order, product data checks, and stock protection for products Kanon fulfills.
 * Version:              1.2.1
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

define( 'KANON_CONNECTOR_VERSION', '1.2.1' );
define( 'KANON_CONNECTOR_FILE', __FILE__ );
define( 'KANON_CONNECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'KANON_CONNECTOR_URL', plugin_dir_url( __FILE__ ) );
define( 'KANON_CONNECTOR_BASENAME', plugin_basename( __FILE__ ) );

/*
 * Where updates come from: the public GitHub repository whose releases carry kanon-connector.zip
 * and its .sig. Each release needs a tag such as v1.0.1. The owner's spelling must match GitHub's
 * (Kanon-Logistics), because download URLs are checked against it. Empty turns updates off.
 * A site can override it by defining KANON_CONNECTOR_UPDATE_REPO in wp-config.php.
 */
if ( ! defined( 'KANON_CONNECTOR_UPDATE_REPO' ) ) {
	define( 'KANON_CONNECTOR_UPDATE_REPO', 'https://github.com/Kanon-Logistics/kanon-connector' );
}

/*
 * Ed25519 public key (base64) that every release zip must be signed with. Made with bin/keygen.php
 * on Dec 9 2026. The private key lives only in Sean's password manager: releases are signed on his
 * computer with bin/publish-release.ps1, never in GitHub Actions. Updates stay off unless both this
 * key and the repository URL are set.
 */
if ( ! defined( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY' ) ) {
	define( 'KANON_CONNECTOR_UPDATE_PUBLIC_KEY', 'ewDXIVtGoeKs8x2uC+mtHglXvilpls4T3ZGwTgbSxTw=' );
}

/*
 * The Kanon Hub, which receives the store's WooCommerce key when the store connects with a code.
 * A site can override it by defining KANON_CONNECTOR_HUB_URL in wp-config.php (for example for testing).
 */
if ( ! defined( 'KANON_CONNECTOR_HUB_URL' ) ) {
	define( 'KANON_CONNECTOR_HUB_URL', 'https://hub.kanonlogistics.com' );
}

require_once KANON_CONNECTOR_DIR . 'includes/class-settings.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-shipstation.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-setup-check.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-product-audit.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-stock-lock.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-rate-order.php';
require_once KANON_CONNECTOR_DIR . 'includes/class-hub-connection.php';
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
