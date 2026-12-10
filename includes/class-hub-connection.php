<?php
/**
 * Connect the store to the Kanon Hub with a one-time code.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Kanon staff give the store a one-time code (KANON-XXXX-XXXX-XXXX-XXXX). The store owner enters it
 * here and approves access on WooCommerce's own screen (/wc-auth/v1/authorize). WooCommerce then
 * creates a Read/Write REST API key and sends it straight to the Hub with the code; nobody copies
 * the key, and this plugin never sees or stores it.
 *
 * The Hub saves the key for the store address Kanon staff entered when making the code, so a code
 * cannot attach a different store. The plugin talks to the Hub only through that browser approval,
 * and checkout never depends on the Hub.
 *
 * "Connected" here means a Kanon key exists in WooCommerce. Disconnect deletes it, which stops the
 * Hub's access at once; reconnecting makes a new key and removes the old ones.
 */
final class Hub_Connection {

	/** Shown on WooCommerce's approval screen and used to name the key ("Kanon Logistics - API (date)"). */
	const APP_NAME = 'Kanon Logistics';

	/** No 0/O or 1/I. Must match the Hub's WooCommerceStoreConnect alphabet. */
	const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	/**
	 * The Hub's address, HTTPS only. Null when it is missing or not HTTPS.
	 */
	public static function hub_url(): ?string {
		$url = untrailingslashit( (string) KANON_CONNECTOR_HUB_URL );

		return 0 === strpos( $url, 'https://' ) && wp_http_validate_url( $url ) ? $url : null;
	}

	/**
	 * The code as KANON-XXXX-XXXX-XXXX-XXXX, or null if it cannot be one. Spaces, dashes and case do not matter.
	 *
	 * @param string $code What the user typed.
	 */
	public static function normalize_code( string $code ): ?string {
		$plain = (string) preg_replace( '/[^A-Z0-9]/', '', strtoupper( $code ) );
		if ( 0 === strpos( $plain, 'KANON' ) ) {
			$plain = substr( $plain, 5 );
		}
		if ( 16 !== strlen( $plain ) || strspn( $plain, self::ALPHABET ) !== 16 ) {
			return null;
		}

		return 'KANON-' . implode( '-', str_split( $plain, 4 ) );
	}

	/**
	 * WooCommerce's approval screen for this code. It comes back to the Kanon Hub tab with our nonce.
	 *
	 * @param string $code Normalized code.
	 */
	public static function authorize_url( string $code ): string {
		$return = add_query_arg( 'kanon-connect', wp_create_nonce( 'kanon_connector_hub_return' ), Admin::page_url( 'hub' ) );

		return add_query_arg(
			array(
				'app_name'     => rawurlencode( self::APP_NAME ),
				'scope'        => 'read_write',
				'user_id'      => rawurlencode( $code ),
				'return_url'   => rawurlencode( $return ),
				'callback_url' => rawurlencode( self::hub_url() . '/integrations/woocommerce/connect' ),
			),
			wc_get_endpoint_url( 'wc-auth/v1', 'authorize', home_url( '/' ) )
		);
	}

	/**
	 * Kanon's WooCommerce API keys, newest first. Only the last 7 characters of a key are stored by WooCommerce.
	 *
	 * @return array<int, array{key_id: int, permissions: string, truncated_key: string, description: string, last_access: ?string}>
	 */
	public static function keys(): array {
		global $wpdb;
		$like = $wpdb->esc_like( self::APP_NAME . ' - API (' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WooCommerce has no API to list keys; this is an admin screen read.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT key_id, permissions, truncated_key, description, last_access FROM {$wpdb->prefix}woocommerce_api_keys WHERE description LIKE %s ORDER BY key_id DESC", $like ),
			ARRAY_A
		);

		return array_map(
			static function ( $row ) {
				return array(
					'key_id'        => (int) $row['key_id'],
					'permissions'   => (string) $row['permissions'],
					'truncated_key' => (string) $row['truncated_key'],
					'description'   => (string) $row['description'],
					'last_access'   => $row['last_access'] ? (string) $row['last_access'] : null,
				);
			},
			(array) $rows
		);
	}

	/**
	 * Delete every Kanon key except the newest, after a reconnect.
	 *
	 * @return int Keys deleted.
	 */
	public static function remove_older(): int {
		return self::delete_keys( array_slice( self::keys(), 1 ) );
	}

	/**
	 * Delete every Kanon key. The Hub loses access at once.
	 *
	 * @return int Keys deleted.
	 */
	public static function disconnect(): int {
		return self::delete_keys( self::keys() );
	}

	/**
	 * Delete these keys by id.
	 *
	 * @param array<int, array{key_id: int}> $keys Keys from keys().
	 */
	private static function delete_keys( array $keys ): int {
		global $wpdb;
		$deleted = 0;
		foreach ( $keys as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- same delete WooCommerce's own key screen runs.
			$deleted += (int) $wpdb->delete( $wpdb->prefix . 'woocommerce_api_keys', array( 'key_id' => (int) $key['key_id'] ), array( '%d' ) );
		}

		return $deleted;
	}
}
