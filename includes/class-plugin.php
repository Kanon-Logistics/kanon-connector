<?php
/**
 * Bootstrap.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the parts together once WooCommerce has loaded. Kanon Connector adds no shipping method
 * and never calls the Hub from checkout. Its only checkout hooks are Rate_Order's, which reorder
 * ShipStation's rates and pick the default, and change nothing until the store saves an order.
 */
final class Plugin {

	/**
	 * Load once plugins are loaded.
	 */
	public static function boot(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( self::class, 'missing_woocommerce' ) );

			return;
		}
		Product_Audit::boot();
		Stock_Lock::boot();
		Rate_Order::boot();
		if ( is_admin() ) {
			Admin::boot();
		}
	}

	/**
	 * Activation: turn on automatic updates once and queue the first product check.
	 */
	public static function activate(): void {
		Updates::initialize_auto_update();
		if ( false === get_option( Settings::OPTION ) ) {
			add_option( Settings::OPTION, Settings::defaults(), '', false );
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( Product_Audit::ACTION_START, array(), Product_Audit::GROUP, true );
		}
	}

	/**
	 * Deactivation: stop scheduled work. Settings stay until the plugin is deleted.
	 */
	public static function deactivate(): void {
		Product_Audit::unschedule();
		delete_option( Product_Audit::RUN_OPTION );
	}

	/**
	 * Shown when WooCommerce is missing (WordPress 6.5+ normally blocks activation first).
	 */
	public static function missing_woocommerce(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Kanon Connector needs WooCommerce to be active.', 'kanon-connector' ) . '</p></div>';
	}
}
