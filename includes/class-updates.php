<?php
/**
 * Signed updates from Kanon's release repository.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin Update Checker reads GitHub releases from KANON_CONNECTOR_UPDATE_REPO and offers them on the
 * normal Plugins screen. Three rules keep a bad release from reaching client stores:
 *
 * 1. Only a published GitHub release with an attached kanon-connector.zip counts. The library's
 *    fallbacks (highest tag, branch) are switched off, so GitHub's auto-generated source zip is
 *    never installed.
 * 2. Every zip must carry a valid Ed25519 signature (kanon-connector.zip.v2.sig) made with Kanon's
 *    private signing key. The public key is built into the plugin. The signature covers the
 *    plugin slug, the release's version and the zip's SHA-256, so a zip from anyone else, or an
 *    older signed zip posted as a newer version, is refused before it is unpacked. That holds even
 *    for someone who takes over the GitHub repository.
 * 3. The release must be newer than the installed version, and a pre-release version (with a
 *    suffix such as -beta.1) installs only on beta-channel stores.
 * 4. Without both a repository URL and a public key, the update checker does not start at all.
 *
 * Stable releases may also carry kanon-connector.zip.sig, a signature over the zip alone, so stores
 * still on 1.2.1 or older can update. This version ignores it. bin/publish-release.ps1 makes both.
 *
 * Automatic updates use WordPress's own per-plugin setting, so the toggle in Kanon's settings and
 * the "Enable auto-updates" link on the Plugins screen are the same switch.
 */
final class Updates {

	const SLUG             = 'kanon-connector';
	const ASSET_PATTERN    = '/^kanon-connector\.zip$/';
	const AUTO_INIT_OPTION = 'kanon_connector_auto_update_initialized';
	const SIGNATURE_SUFFIX = '.v2.sig';
	const VERSION_PATTERN  = '[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.]+)?';

	/**
	 * The update checker, once started.
	 *
	 * @var object|null
	 */
	private static $checker = null;

	/**
	 * The update checker, or null when updates are not configured.
	 *
	 * @return object|null
	 */
	public static function checker() {
		return self::$checker;
	}

	/**
	 * Start the update checker. Runs when the plugin file loads, as the library expects.
	 */
	public static function boot(): void {
		if ( ! self::source_configured() ) {
			return;
		}
		$library = KANON_CONNECTOR_DIR . 'vendor/plugin-update-checker/plugin-update-checker.php';
		if ( ! is_readable( $library ) ) {
			// A broken build must not take the site down. Updates simply stop until it is reinstalled.
			return;
		}
		require_once $library;

		$checker       = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
			self::repo_url(),
			KANON_CONNECTOR_FILE,
			self::SLUG
		);
		self::$checker = $checker;
		$api           = $checker->getVcsApi();
		// Install the attached kanon-connector.zip, never GitHub's auto-generated source zip.
		$api->enableReleaseAssets( self::ASSET_PATTERN, \YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api::REQUIRE_RELEASE_ASSETS );
		// Releases only: no falling back to the highest tag or the branch when a release is missing or unreadable.
		add_filter(
			$checker->getUniqueName( 'vcs_update_detection_strategies' ),
			static function ( $strategies ) {
				return array_intersect_key( (array) $strategies, array( \YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api::STRATEGY_LATEST_RELEASE => true ) );
			}
		);
		if ( 'beta' === Settings::get( 'update_channel' ) ) {
			// Beta stores also take GitHub pre-releases, so new versions reach Kanon's own stores first.
			$api->setReleaseFilter(
				static function () {
					return true;
				},
				\YahnisElsts\PluginUpdateChecker\v6p0\Vcs\Api::RELEASE_FILTER_ALL
			);
		}

		add_filter( 'upgrader_pre_download', array( self::class, 'verified_download' ), 10, 4 );
	}

	/**
	 * Repository URL with a trailing slash.
	 */
	private static function repo_url(): string {
		return trailingslashit( (string) KANON_CONNECTOR_UPDATE_REPO );
	}

	/**
	 * The 32-byte public key, or null if it is missing or malformed.
	 */
	private static function public_key(): ?string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a public key, not hiding code.
		$key = base64_decode( (string) KANON_CONNECTOR_UPDATE_PUBLIC_KEY, true );

		return false !== $key && 32 === strlen( $key ) ? $key : null;
	}

	/**
	 * Whether this build knows where updates come from and how to check them.
	 */
	public static function source_configured(): bool {
		return 0 === strpos( (string) KANON_CONNECTOR_UPDATE_REPO, 'https://github.com/' ) && null !== self::public_key();
	}

	/**
	 * The message a release signature covers. bin/sign.php builds the same string.
	 *
	 * @param string $version Release version, without the "v" of the tag.
	 * @param string $sha256  Lowercase hex SHA-256 of kanon-connector.zip.
	 */
	public static function signed_message( string $version, string $sha256 ): string {
		return self::SLUG . "\n" . $version . "\n" . $sha256;
	}

	/**
	 * Download a Kanon Connector update ourselves and install it only if its signature checks out.
	 * Other plugins' downloads pass straight through.
	 *
	 * @param mixed  $reply      Short-circuit value from earlier filters.
	 * @param string $package    Package URL.
	 * @param mixed  $upgrader   WP_Upgrader instance.
	 * @param array  $hook_extra Upgrade context.
	 * @return mixed File path on success, WP_Error on failure, or $reply for other packages.
	 */
	public static function verified_download( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		$ours = is_array( $hook_extra ) && ( $hook_extra['plugin'] ?? '' ) === KANON_CONNECTOR_BASENAME;
		if ( false !== $reply || ! $ours ) {
			return $reply;
		}
		$releases = self::repo_url() . 'releases/download/';
		$key      = self::public_key();
		// Exactly .../releases/download/v{version}/kanon-connector.zip: the version is the release's tag.
		$pattern = '#^' . preg_quote( $releases, '#' ) . 'v(' . self::VERSION_PATTERN . ')/kanon-connector\.zip$#D';
		if ( null === $key || ! preg_match( $pattern, (string) $package, $match ) ) {
			return new \WP_Error( 'kanon_connector_untrusted_package', __( 'Kanon Connector update refused: the package does not come from Kanon\'s release repository.', 'kanon-connector' ) );
		}
		$version = $match[1];
		if ( ! version_compare( $version, (string) KANON_CONNECTOR_VERSION, '>' ) ) {
			return new \WP_Error( 'kanon_connector_not_newer', __( 'Kanon Connector update refused: the release is not newer than the installed version.', 'kanon-connector' ) );
		}
		// A pre-release version (1.3.0-beta.1) is for beta-channel stores only, even if it is posted as a normal release.
		if ( false !== strpos( $version, '-' ) && 'beta' !== Settings::get( 'update_channel' ) ) {
			return new \WP_Error( 'kanon_connector_prerelease', __( 'Kanon Connector update refused: this is a beta release and the store is on the stable channel.', 'kanon-connector' ) );
		}

		$signature = wp_safe_remote_get( $package . self::SIGNATURE_SUFFIX, array( 'timeout' => 30 ) );
		$encoded   = 200 === (int) wp_remote_retrieve_response_code( $signature ) ? trim( (string) wp_remote_retrieve_body( $signature ), " \n\r\t\v\0" ) : '';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a signature, not hiding code.
		$raw = base64_decode( $encoded, true );
		if ( false === $raw || 64 !== strlen( $raw ) ) {
			return new \WP_Error( 'kanon_connector_missing_signature', __( 'Kanon Connector update refused: the release has no valid signature file.', 'kanon-connector' ) );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = download_url( $package, 300 );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$sha256 = (string) hash_file( 'sha256', $file );
		$valid  = false;
		try {
			$valid = 64 === strlen( $sha256 ) && sodium_crypto_sign_verify_detached( $raw, self::signed_message( $version, $sha256 ), $key );
		} catch ( \Throwable $e ) {
			$valid = false;
		}
		if ( ! $valid ) {
			wp_delete_file( $file );

			return new \WP_Error( 'kanon_connector_bad_signature', __( 'Kanon Connector update refused: the signature does not match. The update was not installed.', 'kanon-connector' ) );
		}

		return $file;
	}

	/**
	 * Whether WordPress will install updates for this plugin automatically.
	 */
	public static function auto_update_enabled(): bool {
		if ( ( defined( 'AUTOMATIC_UPDATER_DISABLED' ) && AUTOMATIC_UPDATER_DISABLED ) || ( function_exists( 'wp_is_auto_update_enabled_for_type' ) && ! wp_is_auto_update_enabled_for_type( 'plugin' ) ) ) {
			return false;
		}
		$listed = in_array( KANON_CONNECTOR_BASENAME, (array) get_site_option( 'auto_update_plugins', array() ), true );
		if ( ! function_exists( 'wp_is_auto_update_forced_for_item' ) ) {
			return $listed;
		}
		$forced = wp_is_auto_update_forced_for_item( 'plugin', null, (object) array( 'plugin' => KANON_CONNECTOR_BASENAME ) );

		return null === $forced ? $listed : (bool) $forced;
	}

	/**
	 * Turn automatic updates on or off in WordPress's own list.
	 *
	 * @param bool $enabled On or off.
	 */
	public static function set_auto_update( bool $enabled ): void {
		$plugins = (array) get_site_option( 'auto_update_plugins', array() );
		$plugins = array_values( array_diff( $plugins, array( KANON_CONNECTOR_BASENAME ) ) );
		if ( $enabled ) {
			$plugins[] = KANON_CONNECTOR_BASENAME;
		}
		update_site_option( 'auto_update_plugins', $plugins );
	}

	/**
	 * On first activation, turn automatic updates on. Later activations respect the store's choice.
	 */
	public static function initialize_auto_update(): void {
		if ( get_site_option( self::AUTO_INIT_OPTION ) ) {
			return;
		}
		self::set_auto_update( true );
		update_site_option( self::AUTO_INIT_OPTION, 1 );
	}
}
