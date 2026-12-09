<?php
/**
 * Stock lock for products Kanon fulfills.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Kanon sets stock for the products it fulfills. When "Kanon fulfills this store" is on, stock
 * edits typed by people are ignored and a notice says why. That covers the product edit screen,
 * variations (including variation bulk actions), quick edit, bulk edit, CSV product import, and
 * the product block editor (REST calls signed with a logged-in user's cookie and nonce).
 *
 * Everything else still changes stock as normal: orders, refunds, other plugins, WP-CLI, cron, and
 * REST calls authenticated with API keys or application passwords (which Kanon and ShipStation use).
 *
 * Only the products named in the request are guarded, so a save that touches other products (an
 * order, a bundle plugin syncing components) is never undone. Switching stock management on and
 * setting a first quantity is always allowed, so new products can be set up before Kanon takes over.
 */
final class Stock_Lock {

	const EXEMPT_META = '_kanon_not_fulfilled';
	const NOTICE_KEY  = 'kanon_connector_stock_lock_notice_';

	/**
	 * True only while handling a request where a person can type a stock number.
	 *
	 * @var bool
	 */
	private static $guarding = false;

	/**
	 * Product IDs this request edits, or null for any product (CSV import, block editor).
	 *
	 * @var int[]|null
	 */
	private static $guarded_ids = null;

	/**
	 * Products whose stock edit was ignored during this request.
	 *
	 * @var string[]
	 */
	private static $blocked = array();

	/**
	 * Register hooks.
	 */
	public static function boot(): void {
		add_action( 'load-post.php', array( self::class, 'guard_edit_form' ) );
		add_action( 'load-edit.php', array( self::class, 'guard_bulk_edit' ) );
		add_action( 'wp_ajax_inline-save', array( self::class, 'guard_quick_edit' ), 0 );
		add_action( 'wp_ajax_woocommerce_save_variations', array( self::class, 'guard_variations' ), 0 );
		add_action( 'wp_ajax_woocommerce_bulk_edit_variations', array( self::class, 'guard_variations' ), 0 );
		add_action( 'wp_ajax_woocommerce_do_ajax_product_import', array( self::class, 'guard' ), 0 );
		add_filter( 'rest_pre_dispatch', array( self::class, 'guard_rest' ), 10, 3 );

		add_action( 'woocommerce_before_product_object_save', array( self::class, 'keep_stock' ) );
		add_action( 'shutdown', array( self::class, 'remember_notice' ) );
		add_action( 'admin_notices', array( self::class, 'show_notice' ) );

		add_action( 'woocommerce_product_options_stock_status', array( self::class, 'exempt_field' ) );
		add_action( 'woocommerce_product_options_stock_fields', array( self::class, 'locked_note' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_exempt_field' ), 5 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
	}

	/**
	 * Whether the lock is switched on for this store.
	 */
	public static function enabled(): bool {
		return (bool) Settings::get( 'fulfills_store' );
	}

	/**
	 * Whether a product's stock is set by Kanon. Variations follow their parent's exemption.
	 *
	 * @param \WC_Product $product Product or variation.
	 */
	public static function is_locked( \WC_Product $product ): bool {
		if ( ! self::enabled() ) {
			return false;
		}
		$owner = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $owner ) {
			return true;
		}

		return 'yes' !== $owner->get_meta( self::EXEMPT_META, true );
	}

	/*
	 * The guard_* handlers only decide whether to watch this request, and for which products.
	 * WordPress and WooCommerce verify each save's own nonce and capability.
	 * phpcs:disable WordPress.Security.NonceVerification
	 */

	/**
	 * Product edit form: a POST to post.php for a product.
	 */
	public static function guard_edit_form(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$id     = isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;
		if ( 'POST' === $method && $id && 'product' === get_post_type( $id ) ) {
			self::guard( array( $id ) );
		}
	}

	/**
	 * Products list bulk edit.
	 */
	public static function guard_bulk_edit(): void {
		if ( ! isset( $_REQUEST['bulk_edit'] ) || 'product' !== sanitize_key( wp_unslash( $_REQUEST['post_type'] ?? '' ) ) ) {
			return;
		}
		$ids = isset( $_REQUEST['post'] ) ? array_map( 'absint', (array) wp_unslash( $_REQUEST['post'] ) ) : array();
		if ( $ids ) {
			self::guard( $ids );
		}
	}

	/**
	 * Products list quick edit.
	 */
	public static function guard_quick_edit(): void {
		$id = isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;
		if ( $id && 'product' === get_post_type( $id ) ) {
			self::guard( array( $id ) );
		}
	}

	/**
	 * Variation saves and variation bulk actions, which name their parent product.
	 */
	public static function guard_variations(): void {
		$id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		if ( $id ) {
			self::guard( array( $id ) );
		}
	}

	// phpcs:enable WordPress.Security.NonceVerification

	/**
	 * Product block editor and other wp-admin screens that save products over REST with the
	 * logged-in user's cookie and nonce. Calls authenticated with API keys or application passwords
	 * send no nonce, so Kanon's and ShipStation's stock updates are never guarded.
	 *
	 * @param mixed            $result  Dispatch result so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed Unchanged.
	 */
	public static function guard_rest( $result, $server, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! preg_match( '#^/wc/v[0-9]+/products#', $request->get_route() ) ) {
			return $result;
		}
		$nonce = (string) $request->get_header( 'x_wp_nonce' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_param( '_wpnonce' );
		}
		if ( '' !== $nonce && is_user_logged_in() && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			self::guard();
		}

		return $result;
	}

	/**
	 * Start guarding stock edits for this request.
	 *
	 * @param int[]|null $ids Products the request edits, or null for any product.
	 */
	public static function guard( $ids = null ): void {
		self::$guarding    = true;
		self::$guarded_ids = is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : null;
	}

	/**
	 * Undo a stock change made through a guarded screen.
	 *
	 * WC_Data keeps the stored values in get_data() and the pending edits in get_changes(), so
	 * setting the stored value back cancels the edit without touching any other field.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public static function keep_stock( $product ): void {
		if ( ! self::$guarding || ! $product instanceof \WC_Product || ! $product->get_id() || ! self::is_locked( $product ) ) {
			return;
		}
		if ( null !== self::$guarded_ids && ! array_intersect( array( $product->get_id(), $product->get_parent_id() ), self::$guarded_ids ) ) {
			return;
		}
		$changes = $product->get_changes();
		$stored  = $product->get_data();
		// A product being created (post-new.php saves its auto-draft) has no stock for Kanon to protect yet.
		if ( 'auto-draft' === ( $stored['status'] ?? '' ) ) {
			return;
		}
		$undone = false;
		// Only stock that is already managed is protected: switching management on with a first quantity is allowed.
		if ( $stored['manage_stock'] && array_key_exists( 'stock_quantity', $changes ) && $changes['stock_quantity'] != $stored['stock_quantity'] ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "5" and 5 are the same stock.
			$product->set_stock_quantity( $stored['stock_quantity'] );
			$undone = true;
		}
		// Switching stock management off would let the product sell without limit.
		if ( $stored['manage_stock'] && array_key_exists( 'manage_stock', $changes ) && ! $changes['manage_stock'] ) {
			$product->set_manage_stock( true );
			$undone = true;
		}
		if ( $undone ) {
			self::$blocked[] = $product->get_name();
		}
	}

	/**
	 * Keep the notice for the next admin page (saves redirect before notices render).
	 */
	public static function remember_notice(): void {
		if ( self::$blocked && get_current_user_id() ) {
			set_transient( self::NOTICE_KEY . get_current_user_id(), array_values( array_unique( self::$blocked ) ), 5 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Show which stock edits were ignored.
	 */
	public static function show_notice(): void {
		$key   = self::NOTICE_KEY . get_current_user_id();
		$names = get_transient( $key );
		if ( ! is_array( $names ) || ! $names ) {
			return;
		}
		delete_transient( $key );
		$shown = array_slice( $names, 0, 5 );
		$more  = count( $names ) - count( $shown );
		echo '<div class="notice notice-warning is-dismissible"><p>';
		echo esc_html__( 'Stock was not changed for products Kanon fulfills. Kanon updates their stock from the warehouse count.', 'kanon-connector' ) . ' ';
		echo esc_html( implode( ', ', $shown ) );
		if ( $more > 0 ) {
			/* translators: %d: number of further products. */
			echo ' ' . esc_html( sprintf( _n( 'Plus %d more product.', 'Plus %d more products.', $more, 'kanon-connector' ), $more ) );
		}
		echo '</p></div>';
	}

	/**
	 * "Not fulfilled by Kanon" checkbox in the product's Inventory tab.
	 */
	public static function exempt_field(): void {
		if ( ! self::enabled() ) {
			return;
		}
		woocommerce_wp_checkbox(
			array(
				'id'          => self::EXEMPT_META,
				'label'       => __( 'Not fulfilled by Kanon', 'kanon-connector' ),
				'description' => __( 'Tick if you ship this product yourself. Its stock can then be edited here.', 'kanon-connector' ),
			)
		);
		wp_nonce_field( 'kanon_connector_exempt', 'kanon_connector_exempt_nonce' );
	}

	/**
	 * Note beside the stock fields while they are locked.
	 */
	public static function locked_note(): void {
		global $product_object;
		if ( ! $product_object instanceof \WC_Product || ! self::is_locked( $product_object ) ) {
			return;
		}
		echo '<p class="form-field kanon-connector-locked-note"><span class="description">';
		echo esc_html__( 'Kanon fulfills this product and sets its stock from the warehouse. Stock edits here are ignored.', 'kanon-connector' );
		echo '</span></p>';
	}

	/**
	 * Save the exemption before WooCommerce saves the product, so this same save sees it.
	 *
	 * @param \WC_Product $product Product being saved.
	 */
	public static function save_exempt_field( $product ): void {
		if ( ! self::enabled() || ! $product instanceof \WC_Product ) {
			return;
		}
		$nonce = isset( $_POST['kanon_connector_exempt_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['kanon_connector_exempt_nonce'] ) ) : '';
		// edit_product is WooCommerce's meta capability, mapped per product.
		if ( ! wp_verify_nonce( $nonce, 'kanon_connector_exempt' ) || ! current_user_can( 'edit_product', $product->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$product->update_meta_data( self::EXEMPT_META, isset( $_POST[ self::EXEMPT_META ] ) ? 'yes' : 'no' );
	}

	/**
	 * Make locked stock inputs read-only on the product screens. The server-side check above is
	 * what enforces the lock; this only stops people typing a number that will be ignored.
	 *
	 * @param string $hook Admin page hook.
	 */
	public static function assets( string $hook ): void {
		if ( ! self::enabled() || ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script( 'kanon-connector-stock-lock', KANON_CONNECTOR_URL . 'assets/stock-lock.js', array( 'jquery' ), KANON_CONNECTOR_VERSION, true );
		wp_localize_script(
			'kanon-connector-stock-lock',
			'kanonConnectorStockLock',
			array(
				'exemptField' => self::EXEMPT_META,
				'title'       => __( 'Kanon sets this stock from the warehouse count.', 'kanon-connector' ),
			)
		);
	}
}
