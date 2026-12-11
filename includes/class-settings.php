<?php
/**
 * Stored settings.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * One option array, read through get() so every caller sees the same defaults.
 */
final class Settings {

	const OPTION = 'kanon_connector_settings';

	/**
	 * Defaults for a fresh install.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			// Stock fields are read-only for products Kanon fulfills. On for a new install; activation saves
			// these defaults once, so a store that already has the plugin keeps its own setting.
			'fulfills_store' => true,
			// Where the weekly product data email goes. Empty means the site admin email.
			'contact_email'  => '',
			'portal_url'     => 'https://hub.kanonlogistics.com',
			'weekly_email'   => true,
			// "stable" for client stores, "beta" for Kanon's own stores that test releases first.
			'update_channel' => 'stable',
		);
	}

	/**
	 * All settings merged over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();

		return $all[ $key ] ?? null;
	}

	/**
	 * Settings that change how the store behaves or where it updates from. Only site
	 * administrators (manage_options) can change them; shop managers see them read-only.
	 */
	const ADMIN_ONLY = array( 'fulfills_store', 'portal_url', 'update_channel' );

	/**
	 * Whether the current user may change the admin-only settings.
	 */
	public static function current_user_is_admin(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Validate and save raw form input. Unknown keys are dropped. Admin-only settings keep their
	 * stored values unless $privileged is true.
	 *
	 * @param array<string, mixed> $input      Unslashed form input.
	 * @param bool                 $privileged Whether admin-only settings may change.
	 */
	public static function save( array $input, bool $privileged = true ): void {
		$portal = esc_url_raw( trim( (string) ( $input['portal_url'] ?? '' ), " \n\r\t\v\0" ), array( 'https' ) );
		$email  = sanitize_email( (string) ( $input['contact_email'] ?? '' ) );
		$clean  = array(
			'fulfills_store' => ! empty( $input['fulfills_store'] ),
			'contact_email'  => is_email( $email ) ? $email : '',
			'portal_url'     => '' !== $portal ? $portal : self::defaults()['portal_url'],
			'weekly_email'   => ! empty( $input['weekly_email'] ),
			'update_channel' => 'beta' === ( $input['update_channel'] ?? '' ) ? 'beta' : 'stable',
		);

		if ( ! $privileged ) {
			$current = self::all();
			foreach ( self::ADMIN_ONLY as $key ) {
				$clean[ $key ] = $current[ $key ];
			}
		}

		update_option( self::OPTION, $clean, false );
	}

	/**
	 * Address for Kanon notices from this store.
	 */
	public static function notice_email(): string {
		$email = (string) self::get( 'contact_email' );

		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}
}
