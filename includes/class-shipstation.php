<?php
/**
 * Read-only view of the official ShipStation for WooCommerce plugin.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Everything Kanon Connector knows about ShipStation comes from the official plugin's own
 * classes and options. Nothing here stores, copies or shows its keys. Each lookup checks
 * that the class still exists, so a future ShipStation release degrades to "unknown"
 * instead of a fatal error.
 */
final class ShipStation {

	const PLUGIN_FILE      = 'woocommerce-shipstation-integration/woocommerce-shipstation.php';
	const MIN_VERSION      = '5.4.0';
	const LIVE_RATES_FILE  = 'live-rates-for-shipstation/live-rates-for-shipstation.php';
	const LAST_SUCCESS_OPT = 'woocommerce_shipstation_last_success_ts';
	const RATES_METHOD_ID  = 'shipstation_checkout_rates';

	/**
	 * Installed and active version, or null.
	 */
	public static function version(): ?string {
		return defined( 'WC_SHIPSTATION_VERSION' ) ? (string) WC_SHIPSTATION_VERSION : null;
	}

	/**
	 * Whether the official plugin is active.
	 */
	public static function is_active(): bool {
		return null !== self::version();
	}

	/**
	 * Whether the active version is new enough for Checkout Rates.
	 */
	public static function is_supported_version(): bool {
		$version = self::version();

		return null !== $version && version_compare( $version, self::MIN_VERSION, '>=' );
	}

	/**
	 * When ShipStation last reached this store successfully, as a Unix time, or null if never recorded.
	 */
	public static function last_success(): ?int {
		$constant = '\WooCommerce\Shipping\ShipStation\Connection_Log::LAST_SUCCESS_OPTION';
		$option   = defined( $constant ) ? (string) constant( $constant ) : self::LAST_SUCCESS_OPT;
		$value    = (int) get_option( $option, 0 );

		return $value > 0 ? $value : null;
	}

	/**
	 * Whether the official plugin has an authentication key set (the value itself is never read out).
	 */
	public static function has_auth_key(): bool {
		return '' !== (string) get_option( 'woocommerce_shipstation_auth_key', '' );
	}

	/**
	 * Checkout Rates state, each value true, false or null (unknown on this plugin version).
	 *
	 * @return array{provisioned: ?bool, enabled: ?bool, zone_added: ?bool, zone_enabled: ?bool, supported_country: ?bool}
	 */
	public static function checkout_rates(): array {
		$options  = '\WooCommerce\Shipping\ShipStation\Checkout\Checkout_Rates_Options';
		$features = '\WooCommerce\Shipping\ShipStation\Features';

		return array(
			// ShipStation sends the store its rates URL when Checkout Rates is connected on ShipStation's side.
			'provisioned'       => self::ask( array( $options, 'is_configured' ) ),
			// "Enable Checkout Rates at checkout" in WooCommerce > Settings > Integration > ShipStation.
			'enabled'           => self::ask( array( $options, 'get_enabled' ) ),
			'zone_added'        => self::ask( array( $options, 'is_shipping_method_added' ) ) ?? self::zone_method( false ),
			'zone_enabled'      => self::ask( array( $options, 'is_shipping_method_enabled' ) ) ?? self::zone_method( true ),
			'supported_country' => self::ask( array( $features, 'is_checkout_rates_supported_country' ) ),
		);
	}

	/**
	 * Call one of the official plugin's static helpers. Any change on its side (class renamed,
	 * method removed or no longer static, an error inside it) gives null ("unknown") instead of
	 * an error that could stop wp-admin loading.
	 *
	 * @param array{0: string, 1: string} $callback Class and method.
	 */
	private static function ask( array $callback ): ?bool {
		if ( ! self::is_active() || ! class_exists( $callback[0] ) || ! is_callable( $callback ) ) {
			return null;
		}
		try {
			$method = new \ReflectionMethod( $callback[0], $callback[1] );
			if ( ! $method->isStatic() || ! $method->isPublic() ) {
				return null;
			}

			return (bool) call_user_func( $callback );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Fallback zone lookup when the official helper is missing.
	 *
	 * @param bool $enabled_only Only count enabled methods.
	 */
	private static function zone_method( bool $enabled_only ): ?bool {
		if ( ! self::is_active() ) {
			return null;
		}
		global $wpdb;
		$sql      = "SELECT 1 FROM {$wpdb->prefix}woocommerce_shipping_zone_methods WHERE method_id = %s" . ( $enabled_only ? ' AND is_enabled = 1' : '' ) . ' LIMIT 1';
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; value prepared.
		$found = $wpdb->get_var( $wpdb->prepare( $sql, self::RATES_METHOD_ID ) );
		$wpdb->suppress_errors( $previous );

		return null !== $found;
	}

	/**
	 * Whether the retired Live Rates for ShipStation plugin is still active.
	 */
	public static function live_rates_active(): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( self::LIVE_RATES_FILE );
	}

	/**
	 * Admin URL of the official plugin's settings, where its credentials are shown.
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=integration&section=shipstation' );
	}

	/**
	 * Admin URL of WooCommerce shipping zones.
	 */
	public static function zones_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=shipping' );
	}
}
