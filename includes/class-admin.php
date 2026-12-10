<?php
/**
 * Admin screens.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce > Kanon, with five tabs: Status, Kanon Hub, ShipStation, Product data and Settings. Every screen
 * and form needs the manage_woocommerce capability, and every form carries a nonce.
 */
final class Admin {

	const PAGE       = 'kanon-connector';
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Register hooks.
	 */
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 60 );
		add_action( 'admin_post_kanon_connector_save', array( self::class, 'handle_save' ) );
		add_action( 'admin_post_kanon_connector_audit', array( self::class, 'handle_audit' ) );
		add_action( 'wp_ajax_kanon_connector_audit_step', array( self::class, 'ajax_audit_step' ) );
		add_action( 'admin_post_kanon_connector_rates', array( self::class, 'handle_rates' ) );
		add_action( 'admin_post_kanon_connector_hub_connect', array( self::class, 'handle_hub_connect' ) );
		add_action( 'admin_post_kanon_connector_hub_disconnect', array( self::class, 'handle_hub_disconnect' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_dashboard_setup', array( self::class, 'dashboard_widget' ) );
		add_filter( 'plugin_action_links_' . KANON_CONNECTOR_BASENAME, array( self::class, 'action_links' ) );
	}

	/**
	 * URL of one tab.
	 *
	 * @param string $tab Tab key.
	 */
	public static function page_url( string $tab = 'status' ): string {
		return add_query_arg(
			array(
				'page' => self::PAGE,
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Tabs, in order.
	 *
	 * @return array<string, string>
	 */
	private static function tabs(): array {
		return array(
			'status'      => __( 'Status', 'kanon-connector' ),
			'hub'         => __( 'Kanon Hub', 'kanon-connector' ),
			'shipstation' => __( 'ShipStation', 'kanon-connector' ),
			'products'    => __( 'Product data', 'kanon-connector' ),
			'settings'    => __( 'Settings', 'kanon-connector' ),
		);
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu(): void {
		add_submenu_page( 'woocommerce', __( 'Kanon Connector', 'kanon-connector' ), __( 'Kanon', 'kanon-connector' ), self::CAPABILITY, self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public static function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Status', 'kanon-connector' ) . '</a>' );

		return $links;
	}

	/**
	 * Styles and the copy button script, on our page only.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( string $hook ): void {
		if ( 'woocommerce_page_' . self::PAGE !== $hook && 'index.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'kanon-connector-admin', KANON_CONNECTOR_URL . 'assets/admin.css', array(), KANON_CONNECTOR_VERSION );
		wp_enqueue_script( 'kanon-connector-admin', KANON_CONNECTOR_URL . 'assets/admin.js', array(), KANON_CONNECTOR_VERSION, true );
		wp_localize_script(
			'kanon-connector-admin',
			'kanonConnectorAdmin',
			array(
				'copied' => __( 'Copied', 'kanon-connector' ),
				'failed' => __( 'Copy failed. Select the text and copy it by hand.', 'kanon-connector' ),
			)
		);
	}

	/**
	 * Current tab from the URL, limited to known tabs.
	 */
	private static function current_tab(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'status';

		return array_key_exists( $tab, self::tabs() ) ? $tab : 'status';
	}

	/**
	 * Page shell and tab dispatch.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'kanon-connector' ) );
		}
		$current = self::current_tab();
		echo '<div class="wrap kanon-connector">';
		echo '<h1 class="kanon-connector-title"><img src="' . esc_url( plugins_url( 'assets/icon.svg', KANON_CONNECTOR_FILE ) ) . '" width="32" height="32" alt=""> ' . esc_html__( 'Kanon Connector', 'kanon-connector' ) . '</h1>';
		self::flash();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::tabs() as $key => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
				esc_url( self::page_url( $key ) ),
				$key === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
		switch ( $current ) {
			case 'hub':
				self::render_hub();
				break;
			case 'shipstation':
				self::render_shipstation();
				break;
			case 'products':
				self::render_products();
				break;
			case 'settings':
				self::render_settings();
				break;
			default:
				self::render_status();
		}
		echo '</div>';
	}

	/**
	 * One-time message after a form post.
	 */
	private static function flash(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; value is matched against a fixed list.
		$message = isset( $_GET['kanon-message'] ) ? sanitize_key( wp_unslash( $_GET['kanon-message'] ) ) : '';
		$texts   = array(
			'saved'   => __( 'Settings saved.', 'kanon-connector' ),
			'queued'  => __( 'Product check started. Refresh this page in a minute to see the results.', 'kanon-connector' ),
			'running' => __( 'A product check is already running.', 'kanon-connector' ),
			'rates'   => __( 'Rate order saved. Shoppers see it the next time their checkout refreshes.', 'kanon-connector' ),
			'reset'   => __( 'Rate order cleared. Checkout shows ShipStation\'s order again.', 'kanon-connector' ),
			'badcode' => __( 'That is not a Kanon connection code. It looks like KANON-ABCD-EFGH-JKLM-NPQR.', 'kanon-connector' ),
			'nohub'   => __( 'This build has no Kanon Hub address. Contact Kanon support.', 'kanon-connector' ),
			'removed' => __( 'Disconnected. The Kanon Hub no longer has access to this store. Checkout and ShipStation keep working.', 'kanon-connector' ),
		);
		if ( isset( $texts[ $message ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $texts[ $message ] ) . '</p></div>';
		}
	}

	/**
	 * Status badge.
	 *
	 * @param string $status pass, warn or fail.
	 */
	private static function badge( string $status ): string {
		$labels = array(
			Setup_Check::PASS => __( 'OK', 'kanon-connector' ),
			Setup_Check::WARN => __( 'Check', 'kanon-connector' ),
			Setup_Check::FAIL => __( 'Fix', 'kanon-connector' ),
		);

		return sprintf( '<span class="kanon-connector-badge is-%1$s">%2$s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ?? $status ) );
	}

	/**
	 * Status tab: the setup checklist and diagnostics.
	 */
	private static function render_status(): void {
		$checks  = Setup_Check::run();
		$summary = Setup_Check::summary( $checks );
		echo '<p class="kanon-connector-lead">';
		if ( 0 === $summary[ Setup_Check::FAIL ] && 0 === $summary[ Setup_Check::WARN ] ) {
			esc_html_e( 'Everything Kanon needs is in place.', 'kanon-connector' );
		} else {
			esc_html_e( 'Some items need attention. Orders keep flowing to ShipStation while you work through them.', 'kanon-connector' );
		}
		echo '</p><table class="widefat striped kanon-connector-checks"><tbody>';
		foreach ( $checks as $check ) {
			echo '<tr><td class="kanon-connector-status">' . self::badge( $check['status'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
			echo '<td><strong>' . esc_html( $check['label'] ) . '</strong><br>' . esc_html( $check['detail'] ) . '</td><td class="kanon-connector-action">';
			if ( $check['url'] && Setup_Check::PASS !== $check['status'] ) {
				echo '<a class="button" href="' . esc_url( $check['url'] ) . '">' . esc_html( $check['action'] ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Diagnostics', 'kanon-connector' ) . '</h2>';
		echo '<p>' . esc_html__( 'If Kanon support asks for diagnostics, copy this and send it. It contains versions and check results, and no keys or customer data.', 'kanon-connector' ) . '</p>';
		echo '<textarea id="kanon-connector-diagnostics" class="large-text code" rows="8" readonly>' . esc_textarea( self::diagnostics( $checks ) ) . '</textarea>';
		echo '<p><button type="button" class="button" data-kanon-copy="#kanon-connector-diagnostics">' . esc_html__( 'Copy diagnostics', 'kanon-connector' ) . '</button></p>';
	}

	/**
	 * Diagnostics text: versions and check results only.
	 *
	 * @param array<int, array<string, string>> $checks Check results.
	 */
	private static function diagnostics( array $checks ): string {
		$lines = array(
			'Kanon Connector ' . KANON_CONNECTOR_VERSION,
			'Site: ' . home_url(),
			'WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . ', WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : 'missing' ),
			'ShipStation for WooCommerce ' . ( ShipStation::version() ?? 'missing' ),
			'Update channel: ' . Settings::get( 'update_channel' ) . ', auto-update: ' . ( Updates::auto_update_enabled() ? 'on' : 'off' ),
			'Stock lock: ' . ( Stock_Lock::enabled() ? 'on' : 'off' ),
			'Rate order: ' . self::rate_order_summary(),
			'Kanon Hub: ' . ( Hub_Connection::keys() ? 'connected' : 'not connected' ),
			'',
		);
		foreach ( $checks as $check ) {
			$lines[] = strtoupper( $check['status'] ) . '  ' . $check['label'] . ': ' . $check['detail'];
		}

		return implode( "\n", $lines );
	}

	/**
	 * Kanon Hub tab: connect with a one-time code, or disconnect. No key is ever shown.
	 */
	private static function render_hub(): void {
		// Back from WooCommerce's approval screen. Our own nonce rides in the return URL, so a forged link cannot delete keys.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the kanon-connect value is the nonce, checked here.
		$returned = isset( $_GET['kanon-connect'] ) ? sanitize_text_field( wp_unslash( $_GET['kanon-connect'] ) ) : '';
		$success  = isset( $_GET['success'] ) ? sanitize_key( wp_unslash( $_GET['success'] ) ) : '';
		// phpcs:enable
		if ( '' !== $returned && wp_verify_nonce( $returned, 'kanon_connector_hub_return' ) ) {
			if ( '1' === $success && Hub_Connection::keys() ) {
				Hub_Connection::remove_older();
				echo '<div class="notice notice-success"><p>' . esc_html__( 'Connected. Kanon is now importing your products and orders; this can take a few minutes.', 'kanon-connector' ) . '</p></div>';
			} else {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'Not connected: access was not approved. Nothing was changed.', 'kanon-connector' ) . '</p></div>';
			}
		}

		$keys = Hub_Connection::keys();
		echo '<p class="kanon-connector-lead">' . esc_html__( 'The Kanon Hub reads your products and orders and keeps stock in step with Kanon\'s warehouse. Checkout and ShipStation do not depend on it.', 'kanon-connector' ) . '</p>';

		if ( $keys ) {
			$key  = $keys[0];
			$date = preg_match( '/\((\d{4}-\d{2}-\d{2})/', $key['description'], $m ) ? $m[1] : '';
			echo '<table class="widefat striped kanon-connector-checks"><tbody><tr><td class="kanon-connector-status">' . self::badge( Setup_Check::PASS ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
			echo '<strong>' . esc_html__( 'Connected to the Kanon Hub', 'kanon-connector' ) . '</strong><br>';
			echo esc_html(
				sprintf(
					/* translators: 1: last 7 characters of the key, 2: date created, 3: last used, 4: access level */
					__( 'WooCommerce API key ending %1$s, created %2$s, last used %3$s. Access: %4$s.', 'kanon-connector' ),
					$key['truncated_key'],
					$date ? $date : __( 'unknown', 'kanon-connector' ),
					$key['last_access'] ? $key['last_access'] : __( 'not yet', 'kanon-connector' ),
					'read_write' === $key['permissions'] ? __( 'read and write', 'kanon-connector' ) : $key['permissions']
				)
			);
			echo '</td></tr></tbody></table>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(this.dataset.confirm);" data-confirm="' . esc_attr__( 'Disconnect from the Kanon Hub? Kanon stops seeing new orders and cannot update stock until you connect again.', 'kanon-connector' ) . '">';
			echo '<input type="hidden" name="action" value="kanon_connector_hub_disconnect">';
			wp_nonce_field( 'kanon_connector_hub_disconnect' );
			submit_button( __( 'Disconnect', 'kanon-connector' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<h2>' . esc_html__( 'Connect again', 'kanon-connector' ) . '</h2>';
			echo '<p>' . esc_html__( 'Only needed if Kanon asks. A new code replaces the current key.', 'kanon-connector' ) . '</p>';
		} else {
			echo '<h2>' . esc_html__( 'Connect to the Kanon Hub', 'kanon-connector' ) . '</h2>';
			echo '<ol class="kanon-connector-steps">';
			echo '<li>' . esc_html__( 'Enter the connection code Kanon sent you.', 'kanon-connector' ) . '</li>';
			echo '<li>' . esc_html__( 'WooCommerce asks you to approve Read/Write access for Kanon Logistics. Click Approve.', 'kanon-connector' ) . '</li>';
			echo '<li>' . esc_html__( 'You come back here. WooCommerce sends the key straight to Kanon; nobody needs to copy it.', 'kanon-connector' ) . '</li>';
			echo '</ol>';
		}

		if ( null === Hub_Connection::hub_url() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'This build has no Kanon Hub address. Contact Kanon support.', 'kanon-connector' ) . '</p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kanon_connector_hub_connect">';
		wp_nonce_field( 'kanon_connector_hub_connect' );
		echo '<p><label for="kanon-connector-code">' . esc_html__( 'Connection code', 'kanon-connector' ) . '</label><br>';
		echo '<input type="text" id="kanon-connector-code" name="kanon_code" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="KANON-XXXX-XXXX-XXXX-XXXX" required></p>';
		submit_button( $keys ? __( 'Connect again', 'kanon-connector' ) : __( 'Connect to Kanon Hub', 'kanon-connector' ), 'primary', 'submit', false );
		echo '<p class="description">' . esc_html__( 'A code works once and expires after 24 hours. If it has expired, ask Kanon for a new one.', 'kanon-connector' ) . '</p>';
		echo '</form>';
	}

	/**
	 * Send the user to WooCommerce's approval screen for this code.
	 */
	public static function handle_hub_connect(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'kanon-connector' ), 403 );
		}
		check_admin_referer( 'kanon_connector_hub_connect' );
		$code = Hub_Connection::normalize_code( isset( $_POST['kanon_code'] ) ? sanitize_text_field( wp_unslash( $_POST['kanon_code'] ) ) : '' );
		if ( null === Hub_Connection::hub_url() ) {
			wp_safe_redirect( add_query_arg( 'kanon-message', 'nohub', self::page_url( 'hub' ) ) );
			exit;
		}
		if ( null === $code ) {
			wp_safe_redirect( add_query_arg( 'kanon-message', 'badcode', self::page_url( 'hub' ) ) );
			exit;
		}
		wp_safe_redirect( Hub_Connection::authorize_url( $code ) );
		exit;
	}

	/**
	 * Delete Kanon's WooCommerce keys.
	 */
	public static function handle_hub_disconnect(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'kanon-connector' ), 403 );
		}
		check_admin_referer( 'kanon_connector_hub_disconnect' );
		Hub_Connection::disconnect();
		wp_safe_redirect( add_query_arg( 'kanon-message', 'removed', self::page_url( 'hub' ) ) );
		exit;
	}

	/**
	 * ShipStation tab: what Kanon needs and where it lives. No keys are shown here.
	 */
	private static function render_shipstation(): void {
		$last  = ShipStation::last_success();
		$rates = ShipStation::checkout_rates();
		echo '<h2>' . esc_html__( 'Connect this store to Kanon\'s ShipStation', 'kanon-connector' ) . '</h2>';
		echo '<p>' . esc_html__( 'Orders go straight from this store to Kanon\'s ShipStation account. Kanon needs four values, all shown on the ShipStation for WooCommerce settings page: Store URL, Consumer Key, Consumer Secret and Authentication Key.', 'kanon-connector' ) . '</p>';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Store URL', 'kanon-connector' ) . '</th><td><code id="kanon-connector-store-url">' . esc_html( home_url() ) . '</code> ';
		echo '<button type="button" class="button button-small" data-kanon-copy="#kanon-connector-store-url">' . esc_html__( 'Copy', 'kanon-connector' ) . '</button></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Keys', 'kanon-connector' ) . '</th><td>';
		if ( ShipStation::is_active() ) {
			echo '<a class="button button-primary" href="' . esc_url( ShipStation::settings_url() ) . '">' . esc_html__( 'Open ShipStation credentials', 'kanon-connector' ) . '</a>';
			echo '<p class="description">' . esc_html__( 'Send them to Kanon through a secure channel, never by plain email. Kanon Connector does not copy or store them.', 'kanon-connector' ) . '</p>';
		} else {
			esc_html_e( 'Install and activate ShipStation for WooCommerce first.', 'kanon-connector' );
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Last connection', 'kanon-connector' ) . '</th><td>';
		if ( null === $last ) {
			esc_html_e( 'ShipStation has not connected yet.', 'kanon-connector' );
		} else {
			/* translators: %1$s: time since, %2$s: date and time. */
			echo esc_html( sprintf( __( '%1$s ago (%2$s)', 'kanon-connector' ), human_time_diff( $last ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) ) );
		}
		echo '</td></tr></tbody></table>';

		echo '<h2>' . esc_html__( 'Checkout rates', 'kanon-connector' ) . '</h2>';
		echo '<p>' . esc_html__( 'Shipping prices at checkout come from ShipStation Checkout Rates. Kanon sets the services, the handling markup and the backup rate in ShipStation, so they are not changed here.', 'kanon-connector' ) . '</p>';
		$rows = array(
			'provisioned'  => __( 'Connected by Kanon in ShipStation', 'kanon-connector' ),
			'enabled'      => __( '"Enable Checkout Rates at checkout" ticked', 'kanon-connector' ),
			'zone_enabled' => __( '"ShipStation Rates" enabled in a shipping zone', 'kanon-connector' ),
		);
		echo '<ul class="kanon-connector-list">';
		foreach ( $rows as $key => $label ) {
			$state = $rates[ $key ];
			echo '<li>' . self::badge( true === $state ? Setup_Check::PASS : ( null === $state ? Setup_Check::WARN : Setup_Check::FAIL ) ) . ' ' . esc_html( $label ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		}
		echo '</ul><p><a class="button" href="' . esc_url( ShipStation::zones_url() ) . '">' . esc_html__( 'Shipping zones', 'kanon-connector' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( ShipStation::settings_url() ) . '">' . esc_html__( 'ShipStation settings', 'kanon-connector' ) . '</a></p>';

		self::render_rate_order();
	}

	/**
	 * Rate order form: arrange the ShipStation rates and choose which starts selected.
	 */
	private static function render_rate_order(): void {
		$rows     = Rate_Order::admin_rows();
		$settings = Rate_Order::settings();
		echo '<h2 id="rate-order">' . esc_html__( 'Rate order at checkout', 'kanon-connector' ) . '</h2>';
		echo '<p>' . esc_html__( 'Choose the order shoppers see the ShipStation rates in, and which one starts selected. A shopper can still pick any rate, and keeps the one they picked.', 'kanon-connector' ) . '</p>';
		if ( ! $rows ) {
			echo '<p class="description">' . esc_html__( 'No ShipStation rates seen yet. They appear here after checkout shows rates for a shipping address. To fill the list, add a product to the cart and enter an address at checkout.', 'kanon-connector' ) . '</p>';

			return;
		}
		$saved = (bool) $settings['order'] || '' !== $settings['default'];
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kanon_connector_rates">';
		wp_nonce_field( 'kanon_connector_rates' );
		echo '<table class="widefat striped kanon-connector-rates"><thead><tr>';
		echo '<th class="kanon-connector-rate-move">' . esc_html__( 'Order', 'kanon-connector' ) . '</th>';
		echo '<th>' . esc_html__( 'Rate', 'kanon-connector' ) . '</th>';
		echo '<th>' . esc_html__( 'Last seen', 'kanon-connector' ) . '</th>';
		echo '<th class="kanon-connector-rate-default">' . esc_html__( 'Starts selected', 'kanon-connector' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as $id => $row ) {
			$label = $row['label'];
			echo '<tr data-kanon-rate-row>';
			echo '<td class="kanon-connector-rate-move"><input type="hidden" name="rate_order[]" value="' . esc_attr( $id ) . '">';
			/* translators: %s: rate name. */
			echo '<button type="button" class="button button-small" data-kanon-move="up" aria-label="' . esc_attr( sprintf( __( 'Move %s up', 'kanon-connector' ), $label ) ) . '">&uarr;</button> ';
			/* translators: %s: rate name. */
			echo '<button type="button" class="button button-small" data-kanon-move="down" aria-label="' . esc_attr( sprintf( __( 'Move %s down', 'kanon-connector' ), $label ) ) . '">&darr;</button></td>';
			echo '<td><strong>' . esc_html( $label ) . '</strong><br><code>' . esc_html( $id ) . '</code></td>';
			echo '<td>' . ( $row['seen'] ? esc_html( sprintf( /* translators: %s: time since. */ __( '%s ago', 'kanon-connector' ), human_time_diff( $row['seen'] ) ) ) : '<span class="description">' . esc_html__( 'Not recently', 'kanon-connector' ) . '</span>' ) . '</td>';
			echo '<td class="kanon-connector-rate-default"><input type="radio" name="rate_default" value="' . esc_attr( $id ) . '"' . checked( $settings['default'], $id, false ) . ' aria-label="' . esc_attr( sprintf( /* translators: %s: rate name. */ __( 'Start with %s selected', 'kanon-connector' ), $label ) ) . '"></td>';
			echo '</tr>';
		}
		echo '</tbody><tfoot><tr><td colspan="3">' . esc_html__( 'No default: the first rate in the list starts selected', 'kanon-connector' ) . '</td>';
		echo '<td class="kanon-connector-rate-default"><input type="radio" name="rate_default" value=""' . checked( $settings['default'], '', false ) . ' aria-label="' . esc_attr__( 'No default', 'kanon-connector' ) . '"></td></tr></tfoot></table>';
		echo '<p class="description">' . esc_html__( 'Only ShipStation rates move. Free shipping and other methods stay where WooCommerce puts them. A rate ShipStation adds later goes to the end of the list until you move it.', 'kanon-connector' ) . '</p>';
		echo '<p>';
		submit_button( __( 'Save rate order', 'kanon-connector' ), 'primary', 'submit', false );
		if ( $saved ) {
			echo ' ';
			submit_button( __( 'Use ShipStation\'s order', 'kanon-connector' ), 'secondary', 'rate_reset', false );
		}
		echo '</p></form>';
	}

	/**
	 * One line for diagnostics.
	 */
	private static function rate_order_summary(): string {
		$settings = Rate_Order::settings();
		if ( ! $settings['order'] && '' === $settings['default'] ) {
			return 'ShipStation order';
		}

		return implode( ' > ', $settings['order'] ) . '; default ' . ( '' !== $settings['default'] ? $settings['default'] : 'first' );
	}

	/**
	 * Product data tab.
	 */
	private static function render_products(): void {
		$result  = Product_Audit::result();
		$running = Product_Audit::is_running();
		$labels  = Product_Audit::labels();
		echo '<p>' . esc_html__( 'Checkout rates are worked out from each product\'s weight, and Kanon matches products by SKU. Products without these can show wrong rates or be picked wrongly.', 'kanon-connector' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kanon_connector_audit">';
		wp_nonce_field( 'kanon_connector_audit' );
		submit_button( $running ? __( 'Check running…', 'kanon-connector' ) : __( 'Check products now', 'kanon-connector' ), 'secondary', 'submit', false, $running ? array( 'disabled' => 'disabled' ) : array() );
		echo '</form>';
		$progress = Product_Audit::progress();
		if ( $progress ) {
			// admin.js checks the products in small steps from this page and moves the bar after each one.
			printf(
				'<div class="kanon-connector-progress" data-kanon-audit data-kanon-ajax="%1$s" data-kanon-nonce="%2$s">',
				esc_url( admin_url( 'admin-ajax.php' ) ),
				esc_attr( wp_create_nonce( 'kanon_connector_audit_step' ) )
			);
			printf( '<progress max="%1$d" value="%2$d"></progress>', max( 1, $progress['total'] ), $progress['seen'] );
			echo '<p>' . sprintf(
				/* translators: %1$s: products checked so far, %2$s: products to check. */
				esc_html__( 'Checking products: %1$s of %2$s. Keep this page open to see it finish; it also finishes in the background if you leave.', 'kanon-connector' ),
				'<span data-kanon-seen>' . (int) $progress['seen'] . '</span>',
				'<span data-kanon-total>' . (int) $progress['total'] . '</span>'
			) . ( $result ? ' ' . esc_html__( 'The results below are from the last finished check.', 'kanon-connector' ) : '' ) . '</p></div>';
		}
		if ( ! $result ) {
			if ( ! $progress ) {
				echo '<p>' . esc_html__( 'No check has finished yet. Checks also run daily.', 'kanon-connector' ) . '</p>';
			}

			return;
		}

		/* translators: %1$d: products checked, %2$s: time since. */
		echo '<p>' . esc_html( sprintf( __( 'Checked %1$d shippable products %2$s ago.', 'kanon-connector' ), (int) $result['scanned'], human_time_diff( (int) $result['finished_at'] ) ) ) . '</p>';
		echo '<ul class="kanon-connector-counts">';
		foreach ( $labels as $key => $label ) {
			printf( '<li><strong>%1$d</strong> %2$s</li>', (int) ( $result['counts'][ $key ] ?? 0 ), esc_html( $label ) );
		}
		echo '</ul>';
		if ( empty( $result['issues'] ) ) {
			echo '<p>' . esc_html__( 'Nothing to fix.', 'kanon-connector' ) . '</p>';

			return;
		}
		$per_page = 100;
		$total    = count( $result['issues'] );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging.
		$paged  = isset( $_GET['paged'] ) ? min( $pages, max( 1, absint( $_GET['paged'] ) ) ) : 1;
		$issues = array_slice( $result['issues'], ( $paged - 1 ) * $per_page, $per_page, true );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Product', 'kanon-connector' ) . '</th><th>' . esc_html__( 'SKU', 'kanon-connector' ) . '</th><th>' . esc_html__( 'Problems', 'kanon-connector' ) . '</th></tr></thead><tbody>';
		foreach ( $issues as $id => $problems ) {
			$product = wc_get_product( (int) $id );
			if ( ! $product ) {
				continue;
			}
			$edit_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
			$names   = array_map(
				static function ( $problem ) use ( $labels ) {
					return $labels[ $problem ] ?? $problem;
				},
				array_unique( (array) $problems )
			);
			// The variation's own SKU ("edit" context); "view" would show the parent's SKU in its place.
			$sku  = (string) $product->get_sku( 'edit' );
			$name = $product->get_name();
			if ( $product->is_type( 'variation' ) && '' === wc_get_formatted_variation( $product, true, false ) ) {
				/* translators: %1$s: parent product name, %2$d: variation ID. */
				$name = sprintf( __( '%1$s, variation #%2$d', 'kanon-connector' ), $name, $product->get_id() );
			}
			printf(
				'<tr><td><a href="%1$s">%2$s</a></td><td>%3$s</td><td>%4$s</td></tr>',
				esc_url( (string) get_edit_post_link( $edit_id ) ),
				esc_html( $name ),
				'' === $sku ? '<span class="description">' . esc_html__( 'None', 'kanon-connector' ) . '</span>' : '<code>' . esc_html( $sku ) . '</code>',
				esc_html( implode( ', ', $names ) )
			);
		}
		echo '</tbody></table>';
		if ( $pages > 1 ) {
			echo '<p class="kanon-connector-pages">';
			for ( $page = 1; $page <= $pages; $page++ ) {
				if ( $page === $paged ) {
					echo '<strong>' . (int) $page . '</strong> ';
				} else {
					echo '<a href="' . esc_url( add_query_arg( 'paged', $page, self::page_url( 'products' ) ) ) . '">' . (int) $page . '</a> ';
				}
			}
			echo '</p>';
		}
		if ( ! empty( $result['truncated'] ) ) {
			/* translators: %d: listed count. */
			echo '<p>' . esc_html( sprintf( __( 'Showing the first %d products. Fix these and run the check again to see the rest.', 'kanon-connector' ), Product_Audit::MAX_LISTED ) ) . '</p>';
		}
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings(): void {
		$settings = Settings::all();
		$admin    = Settings::current_user_is_admin();
		if ( ! $admin ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Stock, portal and update settings can only be changed by a site administrator.', 'kanon-connector' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="kanon_connector_save">';
		wp_nonce_field( 'kanon_connector_save' );
		echo '<table class="form-table"><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Stock', 'kanon-connector' ) . '</th><td><label><input type="checkbox" name="fulfills_store" value="1"' . checked( $settings['fulfills_store'], true, false ) . disabled( ! $admin, true, false ) . '> ';
		esc_html_e( 'Kanon fulfills this store: Kanon sets stock, and stock edits in wp-admin are ignored', 'kanon-connector' );
		echo '</label><p class="description">' . esc_html__( 'A product you ship yourself can be exempted with "Not fulfilled by Kanon" in its Inventory tab. Orders, refunds and Kanon\'s updates still change stock.', 'kanon-connector' ) . '</p></td></tr>';

		echo '<tr><th scope="row"><label for="kanon-contact">' . esc_html__( 'Contact email', 'kanon-connector' ) . '</label></th><td><input type="email" id="kanon-contact" class="regular-text" name="contact_email" value="' . esc_attr( $settings['contact_email'] ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">';
		echo '<p class="description">' . esc_html__( 'Who gets Kanon Connector emails. Empty uses the site admin email.', 'kanon-connector' ) . '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Weekly email', 'kanon-connector' ) . '</th><td><label><input type="checkbox" name="weekly_email" value="1"' . checked( $settings['weekly_email'], true, false ) . '> ';
		esc_html_e( 'Email a summary on Mondays when products are missing shipping data', 'kanon-connector' );
		echo '</label></td></tr>';

		echo '<tr><th scope="row"><label for="kanon-portal">' . esc_html__( 'Kanon portal', 'kanon-connector' ) . '</label></th><td><input type="url" id="kanon-portal" class="regular-text" name="portal_url" value="' . esc_attr( $settings['portal_url'] ) . '"' . disabled( ! $admin, true, false ) . '>';
		if ( $settings['portal_url'] ) {
			echo ' <a class="button" target="_blank" rel="noopener noreferrer" href="' . esc_url( $settings['portal_url'] ) . '">' . esc_html__( 'Open', 'kanon-connector' ) . '</a>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Updates', 'kanon-connector' ) . '</th><td><label><input type="checkbox" name="auto_update" value="1"' . checked( Updates::auto_update_enabled(), true, false ) . disabled( ! current_user_can( 'update_plugins' ), true, false ) . '> ';
		esc_html_e( 'Keep Kanon Connector updated automatically', 'kanon-connector' );
		echo '</label><p class="description">' . esc_html__( 'Same switch as "Enable auto-updates" on the Plugins screen.', 'kanon-connector' ) . '</p>';
		echo '<p><label for="kanon-channel">' . esc_html__( 'Release channel', 'kanon-connector' ) . '</label> <select id="kanon-channel" name="update_channel"' . disabled( ! $admin, true, false ) . '>';
		echo '<option value="stable"' . selected( $settings['update_channel'], 'stable', false ) . '>' . esc_html__( 'Stable', 'kanon-connector' ) . '</option>';
		echo '<option value="beta"' . selected( $settings['update_channel'], 'beta', false ) . '>' . esc_html__( 'Beta (Kanon test stores only)', 'kanon-connector' ) . '</option>';
		echo '</select></p></td></tr>';

		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * Save settings.
	 */
	public static function handle_save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'kanon-connector' ), 403 );
		}
		check_admin_referer( 'kanon_connector_save' );
		$input = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized in Settings::save().
		Settings::save( is_array( $input ) ? $input : array(), Settings::current_user_is_admin() );
		if ( current_user_can( 'update_plugins' ) ) {
			Updates::set_auto_update( ! empty( $input['auto_update'] ) );
		}
		wp_safe_redirect( add_query_arg( 'kanon-message', 'saved', self::page_url( 'settings' ) ) );
		exit;
	}

	/**
	 * Save or clear the rate order.
	 */
	public static function handle_rates(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'kanon-connector' ), 403 );
		}
		check_admin_referer( 'kanon_connector_rates' );
		if ( isset( $_POST['rate_reset'] ) ) {
			Rate_Order::reset();
			$message = 'reset';
		} else {
			// Each id is checked against the ShipStation rate id pattern in Rate_Order::save().
			$order   = isset( $_POST['rate_order'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['rate_order'] ) ) : array();
			$default = isset( $_POST['rate_default'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_default'] ) ) : '';
			Rate_Order::save( $order, $default );
			$message = 'rates';
		}
		wp_safe_redirect( add_query_arg( 'kanon-message', $message, self::page_url( 'shipstation' ) ) . '#rate-order' );
		exit;
	}

	/**
	 * Start a product check.
	 */
	public static function handle_audit(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to run this check.', 'kanon-connector' ), 403 );
		}
		check_admin_referer( 'kanon_connector_audit' );
		$queued = Product_Audit::queue();
		wp_safe_redirect( add_query_arg( 'kanon-message', $queued ? 'queued' : 'running', self::page_url( 'products' ) ) );
		exit;
	}

	/**
	 * One step of a running product check, for the progress bar on the Product data tab.
	 */
	public static function ajax_audit_step(): void {
		check_ajax_referer( 'kanon_connector_audit_step' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}
		$progress = Product_Audit::step();
		wp_send_json_success(
			array(
				'done'  => null === $progress,
				'seen'  => $progress['seen'] ?? 0,
				'total' => $progress['total'] ?? 0,
			)
		);
	}

	/**
	 * Small dashboard widget for store managers.
	 */
	public static function dashboard_widget(): void {
		if ( current_user_can( self::CAPABILITY ) ) {
			wp_add_dashboard_widget( 'kanon_connector_status', __( 'Kanon fulfillment', 'kanon-connector' ), array( self::class, 'render_dashboard_widget' ) );
		}
	}

	/**
	 * Dashboard widget body.
	 */
	public static function render_dashboard_widget(): void {
		$summary = Setup_Check::summary( Setup_Check::run() );
		$result  = Product_Audit::result();
		echo '<ul class="kanon-connector-list">';
		if ( $summary[ Setup_Check::FAIL ] ) {
			/* translators: %d: number of setup items. */
			$text = sprintf( _n( '%d setup item to fix', '%d setup items to fix', $summary[ Setup_Check::FAIL ], 'kanon-connector' ), $summary[ Setup_Check::FAIL ] );
		} elseif ( $summary[ Setup_Check::WARN ] ) {
			/* translators: %d: number of setup items. */
			$text = sprintf( _n( '%d setup item to check', '%d setup items to check', $summary[ Setup_Check::WARN ], 'kanon-connector' ), $summary[ Setup_Check::WARN ] );
		} else {
			$text = __( 'Setup complete', 'kanon-connector' );
		}
		echo '<li>' . self::badge( $summary[ Setup_Check::FAIL ] ? Setup_Check::FAIL : ( $summary[ Setup_Check::WARN ] ? Setup_Check::WARN : Setup_Check::PASS ) ) . ' ' . esc_html( $text ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		if ( $result ) {
			/* translators: %d: products. */
			echo '<li>' . self::badge( $result['products'] ? Setup_Check::WARN : Setup_Check::PASS ) . ' ' . esc_html( sprintf( _n( '%d product needs shipping data', '%d products need shipping data', (int) $result['products'], 'kanon-connector' ), (int) $result['products'] ) ) . '</li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- badge() escapes.
		}
		echo '</ul><p><a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Open Kanon Connector', 'kanon-connector' ) . '</a></p>';
	}
}
