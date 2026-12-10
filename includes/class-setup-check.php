<?php
/**
 * Setup checklist.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Each check returns a status (pass, warn, fail), a short label, a one-line detail, and where
 * to fix it. Checks only read state; none of them changes anything.
 */
final class Setup_Check {

	const PASS = 'pass';
	const WARN = 'warn';
	const FAIL = 'fail';

	/** ShipStation polls a connected store every few minutes; a day of silence means it stopped. */
	const CONNECTION_STALE_HOURS = 24;

	/**
	 * Run every check.
	 *
	 * @return array<int, array{id: string, status: string, label: string, detail: string, url: string, action: string}>
	 */
	public static function run(): array {
		$checks = array(
			self::woocommerce(),
			self::shipstation_plugin(),
			self::shipstation_connection(),
			self::checkout_rates(),
			self::live_rates(),
			self::store_country(),
			self::products(),
			self::updates(),
		);

		// A check with nothing to say (null) is left off the list.
		return array_values( array_filter( $checks ) );
	}

	/**
	 * Counts by status.
	 *
	 * @param array<int, array<string, string>> $checks Check results.
	 * @return array{pass: int, warn: int, fail: int}
	 */
	public static function summary( array $checks ): array {
		$summary = array(
			self::PASS => 0,
			self::WARN => 0,
			self::FAIL => 0,
		);
		foreach ( $checks as $check ) {
			++$summary[ $check['status'] ];
		}

		return $summary;
	}

	/**
	 * Build one result.
	 *
	 * @param string $id     Check id.
	 * @param string $status Status.
	 * @param string $label  Label.
	 * @param string $detail Detail line.
	 * @param string $url    Where to fix it.
	 * @param string $action Link text.
	 * @return array{id: string, status: string, label: string, detail: string, url: string, action: string}
	 */
	private static function result( string $id, string $status, string $label, string $detail, string $url = '', string $action = '' ): array {
		return array(
			'id'     => $id,
			'status' => $status,
			'label'  => $label,
			'detail' => $detail,
			'url'    => $url,
			'action' => $action,
		);
	}

	/**
	 * WooCommerce and HPOS.
	 */
	private static function woocommerce(): array {
		$label = __( 'WooCommerce', 'kanon-connector' );
		if ( ! defined( 'WC_VERSION' ) ) {
			return self::result( 'woocommerce', self::FAIL, $label, __( 'WooCommerce is not active.', 'kanon-connector' ), admin_url( 'plugins.php' ), __( 'Plugins', 'kanon-connector' ) );
		}
		$hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		return self::result(
			'woocommerce',
			self::PASS,
			$label,
			sprintf(
				/* translators: %1$s: WooCommerce version, %2$s: order storage name. */
				__( 'Version %1$s. Order storage: %2$s.', 'kanon-connector' ),
				WC_VERSION,
				$hpos ? __( 'High-Performance Order Storage', 'kanon-connector' ) : __( 'WordPress posts', 'kanon-connector' )
			)
		);
	}

	/**
	 * Official ShipStation plugin installed, active, new enough.
	 */
	private static function shipstation_plugin(): array {
		$label   = __( 'ShipStation for WooCommerce plugin', 'kanon-connector' );
		$version = ShipStation::version();
		if ( null === $version ) {
			return self::result( 'shipstation_plugin', self::FAIL, $label, __( 'Not active. Kanon receives orders through it.', 'kanon-connector' ), admin_url( 'plugin-install.php?s=ShipStation%20for%20WooCommerce&tab=search&type=term' ), __( 'Install it', 'kanon-connector' ) );
		}
		if ( ! ShipStation::is_supported_version() ) {
			return self::result(
				'shipstation_plugin',
				self::WARN,
				$label,
				/* translators: %1$s: installed version, %2$s: required version. */
				sprintf( __( 'Version %1$s. Update to %2$s or later for Checkout Rates.', 'kanon-connector' ), $version, ShipStation::MIN_VERSION ),
				admin_url( 'plugins.php' ),
				__( 'Plugins', 'kanon-connector' )
			);
		}

		/* translators: %s: version. */
		return self::result( 'shipstation_plugin', self::PASS, $label, sprintf( __( 'Version %s.', 'kanon-connector' ), $version ) );
	}

	/**
	 * ShipStation has reached the store recently.
	 */
	private static function shipstation_connection(): array {
		$label = __( 'ShipStation connection', 'kanon-connector' );
		if ( ! ShipStation::is_active() ) {
			return self::result( 'shipstation_connection', self::FAIL, $label, __( 'Waiting for the ShipStation plugin.', 'kanon-connector' ) );
		}
		$last = ShipStation::last_success();
		if ( null === $last ) {
			return self::result( 'shipstation_connection', self::FAIL, $label, __( 'ShipStation has not connected to this store yet. Send Kanon the credentials from the ShipStation tab.', 'kanon-connector' ), Admin::page_url( 'shipstation' ), __( 'ShipStation tab', 'kanon-connector' ) );
		}
		/* translators: %s: time since, for example "5 mins". */
		$ago = sprintf( __( 'Last connected %s ago.', 'kanon-connector' ), human_time_diff( $last ) );
		if ( $last < time() - self::CONNECTION_STALE_HOURS * HOUR_IN_SECONDS ) {
			return self::result( 'shipstation_connection', self::FAIL, $label, $ago . ' ' . __( 'Orders may not be reaching Kanon. Contact Kanon.', 'kanon-connector' ), ShipStation::settings_url(), __( 'ShipStation settings', 'kanon-connector' ) );
		}

		return self::result( 'shipstation_connection', self::PASS, $label, $ago );
	}

	/**
	 * ShipStation Checkout Rates on, in WooCommerce and in at least one zone.
	 */
	private static function checkout_rates(): array {
		$label = __( 'ShipStation Checkout Rates', 'kanon-connector' );
		if ( ! ShipStation::is_supported_version() ) {
			return self::result( 'checkout_rates', self::FAIL, $label, __( 'Needs ShipStation for WooCommerce 5.4 or later.', 'kanon-connector' ) );
		}
		$rates = ShipStation::checkout_rates();
		if ( false === $rates['provisioned'] ) {
			return self::result( 'checkout_rates', self::FAIL, $label, __( 'Not connected yet. Kanon connects Checkout Rates for this store in ShipStation.', 'kanon-connector' ) );
		}
		if ( false === $rates['enabled'] ) {
			return self::result( 'checkout_rates', self::FAIL, $label, __( 'Connected but switched off. Tick "Enable Checkout Rates at checkout" in the ShipStation settings.', 'kanon-connector' ), ShipStation::settings_url(), __( 'ShipStation settings', 'kanon-connector' ) );
		}
		if ( false === $rates['zone_added'] ) {
			return self::result( 'checkout_rates', self::FAIL, $label, __( 'No shipping zone uses it. Add the "ShipStation Rates" method to each zone that should show live rates.', 'kanon-connector' ), ShipStation::zones_url(), __( 'Shipping zones', 'kanon-connector' ) );
		}
		if ( false === $rates['zone_enabled'] ) {
			return self::result( 'checkout_rates', self::FAIL, $label, __( 'Added to a zone but disabled there. Enable the "ShipStation Rates" method.', 'kanon-connector' ), ShipStation::zones_url(), __( 'Shipping zones', 'kanon-connector' ) );
		}
		if ( in_array( null, $rates, true ) ) {
			return self::result( 'checkout_rates', self::WARN, $label, __( 'Could not read every Checkout Rates setting from this ShipStation version. Check it at checkout.', 'kanon-connector' ), ShipStation::zones_url(), __( 'Shipping zones', 'kanon-connector' ) );
		}

		return self::result( 'checkout_rates', self::PASS, $label, __( 'On, and used by at least one shipping zone. Test a checkout address to confirm a quote.', 'kanon-connector' ) );
	}

	/**
	 * The retired Live Rates plugin, listed only while it is still active.
	 *
	 * @return array<string, string>|null
	 */
	private static function live_rates(): ?array {
		$label = __( 'Live Rates for ShipStation (retired)', 'kanon-connector' );
		if ( ShipStation::live_rates_active() ) {
			return self::result( 'live_rates', self::WARN, $label, __( 'Still active. Remove it once Checkout Rates works, or shoppers may see two sets of rates. It also stores a ShipStation API key on this site.', 'kanon-connector' ), admin_url( 'plugins.php' ), __( 'Plugins', 'kanon-connector' ) );
		}

		return null;
	}

	/**
	 * Store country must be the US for Checkout Rates.
	 */
	private static function store_country(): array {
		$label   = __( 'Store country', 'kanon-connector' );
		$country = function_exists( 'wc_get_base_location' ) ? (string) ( wc_get_base_location()['country'] ?? '' ) : '';
		$rates   = ShipStation::checkout_rates();
		if ( null === $rates['supported_country'] && '' !== $country && 'US' !== $country ) {
			/* translators: %s: country code. */
			return self::result( 'store_country', self::WARN, $label, sprintf( __( 'Set to %s. Checkout Rates needs a store address in the United States.', 'kanon-connector' ), $country ), admin_url( 'admin.php?page=wc-settings&tab=general' ), __( 'General settings', 'kanon-connector' ) );
		}
		if ( false === $rates['supported_country'] ) {
			/* translators: %s: country code. */
			return self::result( 'store_country', self::FAIL, $label, sprintf( __( 'Set to %s. Checkout Rates needs a store address in the United States (WooCommerce > Settings > General). Customers can be anywhere.', 'kanon-connector' ), $country ), admin_url( 'admin.php?page=wc-settings&tab=general' ), __( 'General settings', 'kanon-connector' ) );
		}

		/* translators: %s: country code. */
		return self::result( 'store_country', self::PASS, $label, sprintf( __( 'Set to %s.', 'kanon-connector' ), $country ) );
	}

	/**
	 * Product data check result.
	 */
	private static function products(): array {
		$label  = __( 'Product shipping data', 'kanon-connector' );
		$result = Product_Audit::result();
		$url    = Admin::page_url( 'products' );
		if ( ! $result ) {
			return self::result( 'products', self::WARN, $label, Product_Audit::is_running() ? __( 'First check is running.', 'kanon-connector' ) : __( 'Not checked yet.', 'kanon-connector' ), $url, __( 'Product data', 'kanon-connector' ) );
		}
		$counts = $result['counts'];
		if ( ! empty( $counts[ Product_Audit::WEIGHT ] ) || ! empty( $counts[ Product_Audit::DUPLICATE ] ) || ! empty( $counts[ Product_Audit::SKU ] ) ) {
			/* translators: %d: number of products. */
			return self::result( 'products', self::FAIL, $label, sprintf( _n( '%d product is missing a weight or SKU, or shares a SKU. It can get wrong rates or be fulfilled wrongly.', '%d products are missing a weight or SKU, or share a SKU. They can get wrong rates or be fulfilled wrongly.', (int) $result['products'], 'kanon-connector' ), (int) $result['products'] ), $url, __( 'Product data', 'kanon-connector' ) );
		}
		if ( ! empty( $counts[ Product_Audit::DIMENSIONS ] ) ) {
			/* translators: %d: number of products. */
			return self::result( 'products', self::WARN, $label, sprintf( _n( '%d product has no dimensions. ShipStation uses its backup dimensions instead.', '%d products have no dimensions. ShipStation uses its backup dimensions instead.', (int) $counts[ Product_Audit::DIMENSIONS ], 'kanon-connector' ), (int) $counts[ Product_Audit::DIMENSIONS ] ), $url, __( 'Product data', 'kanon-connector' ) );
		}

		/* translators: %d: number of products. */
		return self::result( 'products', self::PASS, $label, sprintf( __( 'All %d shippable products have a weight, dimensions and a unique SKU.', 'kanon-connector' ), (int) $result['scanned'] ) );
	}

	/**
	 * Update source and auto-update.
	 */
	private static function updates(): array {
		$label = __( 'Plugin updates', 'kanon-connector' );
		if ( ! Updates::source_configured() ) {
			return self::result( 'updates', self::WARN, $label, __( 'No update source is set in this build, so updates must be installed by hand.', 'kanon-connector' ) );
		}
		if ( ! Updates::auto_update_enabled() ) {
			return self::result( 'updates', self::WARN, $label, __( 'Automatic updates are off. Kanon recommends turning them on.', 'kanon-connector' ), Admin::page_url( 'settings' ), __( 'Settings', 'kanon-connector' ) );
		}

		return self::result( 'updates', self::PASS, $label, __( 'Automatic updates are on.', 'kanon-connector' ) );
	}
}
