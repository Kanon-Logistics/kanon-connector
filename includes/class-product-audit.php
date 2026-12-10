<?php
/**
 * Product data check.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * Finds live products that would break checkout rates or fulfillment: no weight, no dimensions,
 * no SKU, or a SKU used twice. Runs in the background through Action Scheduler (bundled with
 * WooCommerce), one batch of products per action, so a large catalog never slows a page load.
 *
 * Batches walk products by ID ("after the last ID seen"), so products added or published during a
 * run cannot shift the pages and be counted twice. Each run has an ID that is passed to its batch
 * actions; a batch from an older or abandoned run exits without doing anything.
 */
final class Product_Audit {

	const RESULT_OPTION   = 'kanon_connector_audit';
	const RUN_OPTION      = 'kanon_connector_audit_run';
	const GROUP           = 'kanon-connector';
	const ACTION_START    = 'kanon_connector_audit_start';
	const ACTION_DAILY    = 'kanon_connector_audit_daily';
	const ACTION_BATCH    = 'kanon_connector_audit_batch';
	const ACTION_EMAIL    = 'kanon_connector_weekly_email';
	const BATCH_SIZE      = 100;

	/** Products per step when the open Product data page drives the check, so the bar moves in small steps. */
	const STEP_SIZE = 25;

	/** One batch at a time: the page and the background queue can both be working on a run. */
	const LOCK_OPTION  = 'kanon_connector_audit_lock';
	const LOCK_SECONDS = 120;
	const MAX_LISTED      = 1000;
	const STALE_RUN_HOURS = 6;

	/** A run with no finished batch for this long is abandoned, so a lost batch cannot block checks for hours. */
	const IDLE_RUN_MINUTES = 30;

	const WEIGHT     = 'missing_weight';
	const DIMENSIONS = 'missing_dimensions';
	const SKU        = 'missing_sku';
	const DUPLICATE  = 'duplicate_sku';

	/**
	 * Register hooks.
	 */
	public static function boot(): void {
		add_action( self::ACTION_START, array( self::class, 'start' ) );
		add_action( self::ACTION_DAILY, array( self::class, 'start' ) );
		add_action( self::ACTION_BATCH, array( self::class, 'run_batch' ) );
		add_action( self::ACTION_EMAIL, array( self::class, 'send_weekly_email' ) );
		add_action( 'admin_init', array( self::class, 'schedule' ) );
	}

	/**
	 * Human label for each problem type.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			self::WEIGHT     => __( 'No weight', 'kanon-connector' ),
			self::DIMENSIONS => __( 'No dimensions', 'kanon-connector' ),
			self::SKU        => __( 'No SKU', 'kanon-connector' ),
			self::DUPLICATE  => __( 'Duplicate SKU', 'kanon-connector' ),
		);
	}

	/**
	 * Daily check and weekly email, scheduled once. Runs on admin_init only, so the storefront
	 * pays nothing for it.
	 */
	public static function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		// The daily check has its own hook, so a pending one-off "check now" cannot stand in for it.
		if ( ! as_has_scheduled_action( self::ACTION_DAILY, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::ACTION_DAILY, array(), self::GROUP );
		}
		if ( ! as_has_scheduled_action( self::ACTION_EMAIL, array(), self::GROUP ) ) {
			as_schedule_recurring_action( (int) strtotime( 'next monday 14:00 UTC' ), WEEK_IN_SECONDS, self::ACTION_EMAIL, array(), self::GROUP );
		}
	}

	/**
	 * Remove scheduled actions (deactivation and uninstall).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( array( self::ACTION_START, self::ACTION_DAILY, self::ACTION_BATCH, self::ACTION_EMAIL ) as $hook ) {
				as_unschedule_all_actions( $hook, null, self::GROUP );
			}
		}
	}

	/**
	 * Queue a check now. Returns false when one is already running.
	 */
	public static function queue(): bool {
		if ( self::is_running() ) {
			return false;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			// Start the run now (one count query) so the page shows progress straight away; the batches run in the background.
			self::start();

			return true;
		}
		// No Action Scheduler: run inline. Only reachable if WooCommerce is missing it.
		self::start();
		$run = get_option( self::RUN_OPTION );
		while ( is_array( $run ) && 'locked' !== self::process( (string) $run['id'], self::BATCH_SIZE ) ) {
			$run = get_option( self::RUN_OPTION );
		}

		return true;
	}

	/**
	 * The current run, or null. A run older than STALE_RUN_HOURS, or with no progress for
	 * IDLE_RUN_MINUTES, is abandoned and cleared.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function current_run(): ?array {
		$run = get_option( self::RUN_OPTION );
		if ( ! is_array( $run ) ) {
			return null;
		}
		$started = (int) ( $run['started_at'] ?? 0 );
		$touched = (int) ( $run['touched_at'] ?? $started );
		if ( $started <= time() - self::STALE_RUN_HOURS * HOUR_IN_SECONDS || $touched <= time() - self::IDLE_RUN_MINUTES * MINUTE_IN_SECONDS ) {
			delete_option( self::RUN_OPTION );

			return null;
		}

		return $run;
	}

	/**
	 * Whether a check is in progress.
	 */
	public static function is_running(): bool {
		return null !== self::current_run();
	}

	/**
	 * Start a fresh check.
	 */
	public static function start(): void {
		if ( self::is_running() ) {
			return;
		}
		$run = array(
			'id'         => wp_generate_uuid4(),
			'started_at' => time(),
			'touched_at' => time(),
			'last_id'    => 0,
			'total'      => self::count_ids(),
			'seen'       => 0,
			'scanned'    => 0,
			'products'   => 0,
			'counts'     => array_fill_keys( array_keys( self::labels() ), 0 ),
			'issues'     => array(),
		);
		update_option( self::RUN_OPTION, $run, false );
		self::next_batch( $run['id'] );
	}

	/**
	 * Queue the next batch of a run.
	 *
	 * @param string $run_id Run ID.
	 */
	private static function next_batch( string $run_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			// Not "unique": Action Scheduler refuses a unique action while one with the same hook is
			// pending or running, and the batch queuing this one is still running. That silently stopped
			// every check after the first page. The run ID check in run_batch() drops stray batches.
			as_enqueue_async_action( self::ACTION_BATCH, array( $run_id ), self::GROUP );
		}
	}

	/**
	 * How many live products and variations a run walks, for the progress bar.
	 */
	private static function count_ids(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per run.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('product', 'product_variation') AND post_status = 'publish'" );
	}

	/**
	 * Progress of the running check, or null when none is running.
	 *
	 * @return array{seen: int, total: int}|null
	 */
	public static function progress(): ?array {
		$run = self::current_run();
		if ( null === $run ) {
			return null;
		}
		$seen  = (int) ( $run['seen'] ?? 0 );
		$total = max( $seen, (int) ( $run['total'] ?? 0 ) );

		return array(
			'seen'  => $seen,
			'total' => $total,
		);
	}

	/**
	 * Next page of live simple products and variations, by ID.
	 *
	 * @param int $after_id Last ID already checked.
	 * @return int[]
	 */
	private static function next_ids( int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed page per background batch.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product', 'product_variation') AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
				$after_id,
				$limit
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Background batch: check one page of products, then queue the next page or finish.
	 *
	 * @param string $run_id Run this batch belongs to.
	 */
	public static function run_batch( $run_id = '' ): void {
		$state = self::process( (string) $run_id, self::BATCH_SIZE );
		if ( 'more' === $state ) {
			self::next_batch( (string) $run_id );
		} elseif ( 'locked' === $state && function_exists( 'as_schedule_single_action' ) ) {
			// The open Product data page is checking right now. Try again shortly, so the check still
			// finishes if that page is closed.
			as_schedule_single_action( time() + 10, self::ACTION_BATCH, array( (string) $run_id ), self::GROUP );
		}
	}

	/**
	 * One small step for the open Product data page, so its progress bar moves while you watch.
	 * Returns the progress afterwards, or null once the check has finished.
	 *
	 * @return array{seen: int, total: int}|null
	 */
	public static function step(): ?array {
		$run = self::current_run();
		if ( null === $run ) {
			return null;
		}
		self::process( (string) $run['id'], self::STEP_SIZE );
		wp_cache_delete( self::RUN_OPTION, 'options' );

		return self::progress();
	}

	/**
	 * Check up to $size products of a run.
	 *
	 * @param string $run_id Run to work on; anything else is ignored.
	 * @param int    $size   Products to check.
	 * @return string "more", "done", "locked" (another request is working on the run) or "gone".
	 */
	private static function process( string $run_id, int $size ): string {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return 'gone';
		}
		if ( ! self::lock() ) {
			return 'locked';
		}
		try {
			// The other runner may have moved the run on since this request last read it.
			wp_cache_delete( self::RUN_OPTION, 'options' );
			$run = self::current_run();
			if ( null === $run || $run_id !== (string) $run['id'] ) {
				return 'gone';
			}

			$ids         = self::next_ids( (int) $run['last_id'], $size );
			$run['seen'] = (int) ( $run['seen'] ?? 0 ) + count( $ids );
			foreach ( $ids as $id ) {
				$run['last_id'] = $id;
				$product        = wc_get_product( $id );
				if ( ! $product || ! $product->is_type( array( 'simple', 'variation' ) ) || ! self::in_scope( $product ) ) {
					continue;
				}
				++$run['scanned'];
				$problems = self::problems( $product );
				if ( ! $problems ) {
					continue;
				}
				++$run['products'];
				foreach ( $problems as $problem ) {
					++$run['counts'][ $problem ];
				}
				if ( count( $run['issues'] ) < self::MAX_LISTED ) {
					$run['issues'][ $id ] = $problems;
				}
			}

			if ( count( $ids ) === $size ) {
				$run['touched_at'] = time();
				if ( ! update_option( self::RUN_OPTION, $run, false ) ) {
					// The progress could not be saved, so the next batch would repeat this one forever. Stop here.
					delete_option( self::RUN_OPTION );

					return 'gone';
				}

				return 'more';
			}

			self::finish( $run );

			return 'done';
		} finally {
			self::unlock();
		}
	}

	/**
	 * Take the batch lock. An INSERT on the unique option name is atomic, so only one request
	 * gets it. A lock older than LOCK_SECONDS was left by a request that died and is taken over.
	 */
	private static function lock(): bool {
		global $wpdb;
		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock, must not be cached.
		if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK_OPTION, (string) $now ) ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic takeover of a dead lock.
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) $now, self::LOCK_OPTION, $now - self::LOCK_SECONDS ) );
	}

	/**
	 * Release the batch lock.
	 */
	private static function unlock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see lock().
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::LOCK_OPTION ) );
	}

	/**
	 * Whether a product is checked at all: shippable, and for a variation, a live parent.
	 * Disabled variations are stored as "private" and are never reached by the query above.
	 *
	 * @param \WC_Product $product Product or variation.
	 */
	public static function in_scope( \WC_Product $product ): bool {
		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent || 'publish' !== $parent->get_status() ) {
				return false;
			}
		}

		return $product->needs_shipping();
	}

	/**
	 * Problems with one in-scope product, as problem keys (duplicates are found separately).
	 *
	 * Weight and dimensions use WooCommerce's "view" context, where a variation inherits its
	 * parent's values; that is what ShipStation receives, so an inherited value counts. The SKU
	 * uses the "edit" context: a variation without its own SKU would otherwise show its parent's,
	 * and every such variation would look like the same item to Kanon.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return string[]
	 */
	public static function problems( \WC_Product $product ): array {
		$problems = array();
		if ( (float) $product->get_weight() <= 0 ) {
			$problems[] = self::WEIGHT;
		}
		if ( (float) $product->get_length() <= 0 || (float) $product->get_width() <= 0 || (float) $product->get_height() <= 0 ) {
			$problems[] = self::DIMENSIONS;
		}
		if ( '' === (string) $product->get_sku( 'edit' ) ) {
			$problems[] = self::SKU;
		}

		return $problems;
	}

	/**
	 * Live products whose own SKU is shared with another live product, found in one query.
	 *
	 * @return int[]
	 */
	private static function duplicate_sku_ids(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per finished run.
		// The _sku meta is the source of truth. WooCommerce's lookup table misses SKUs that import
		// tools write straight to the database, which is exactly how duplicates usually appear.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- once per finished run.
		$ids = $wpdb->get_col(
			"SELECT m.post_id FROM {$wpdb->postmeta} m
			JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status = 'publish' AND p.post_type IN ('product', 'product_variation')
			JOIN (
				SELECT m2.meta_value AS sku FROM {$wpdb->postmeta} m2
				JOIN {$wpdb->posts} p2 ON p2.ID = m2.post_id AND p2.post_status = 'publish' AND p2.post_type IN ('product', 'product_variation')
				WHERE m2.meta_key = '_sku' AND m2.meta_value <> '' GROUP BY m2.meta_value HAVING COUNT(*) > 1
			) d ON d.sku = m.meta_value
			WHERE m.meta_key = '_sku'"
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Add duplicate SKUs, store the finished result and clear the run.
	 *
	 * @param array<string, mixed> $run Run state.
	 */
	private static function finish( array $run ): void {
		foreach ( self::duplicate_sku_ids() as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! $product->is_type( array( 'simple', 'variation' ) ) || ! self::in_scope( $product ) ) {
				continue;
			}
			++$run['counts'][ self::DUPLICATE ];
			if ( ! self::problems( $product ) ) {
				++$run['products'];
			}
			if ( isset( $run['issues'][ $id ] ) ) {
				$run['issues'][ $id ][] = self::DUPLICATE;
			} elseif ( count( $run['issues'] ) < self::MAX_LISTED ) {
				$run['issues'][ $id ] = array( self::DUPLICATE );
			}
		}
		ksort( $run['issues'] );

		update_option(
			self::RESULT_OPTION,
			array(
				'finished_at' => time(),
				'scanned'     => (int) $run['scanned'],
				'products'    => (int) $run['products'],
				'counts'      => $run['counts'],
				'issues'      => $run['issues'],
				'truncated'   => (int) $run['products'] > count( $run['issues'] ),
			),
			false
		);
		delete_option( self::RUN_OPTION );
	}

	/**
	 * Last finished result, or null if no check has finished yet.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function result(): ?array {
		$result = get_option( self::RESULT_OPTION );

		return is_array( $result ) ? $result : null;
	}

	/**
	 * Weekly email to the store contact when products need attention.
	 */
	public static function send_weekly_email(): void {
		$result = self::result();
		if ( ! Settings::get( 'weekly_email' ) || ! $result || 0 === (int) $result['products'] ) {
			return;
		}

		$lines = array();
		foreach ( self::labels() as $key => $label ) {
			if ( ! empty( $result['counts'][ $key ] ) ) {
				$lines[] = sprintf( '- %s: %d', $label, (int) $result['counts'][ $key ] );
			}
		}
		$count   = (int) $result['products'];
		$subject = sprintf(
			/* translators: %1$s: site name, %2$d: number of products. */
			_n( '[%1$s] %2$d product needs shipping details for Kanon fulfillment', '[%1$s] %2$d products need shipping details for Kanon fulfillment', $count, 'kanon-connector' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$count
		);
		$body = sprintf(
			/* translators: %1$s: list of problems, %2$s: admin URL. */
			__( "Kanon Connector found products that can show wrong shipping rates at checkout or cannot be fulfilled correctly:\n\n%1\$s\n\nSee the list and fix them here:\n%2\$s\n", 'kanon-connector' ),
			implode( "\n", $lines ),
			Admin::page_url( 'products' )
		);

		wp_mail( Settings::notice_email(), $subject, $body );
	}
}
