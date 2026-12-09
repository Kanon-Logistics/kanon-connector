<?php
/**
 * Order and default for ShipStation Checkout Rates.
 *
 * @package KanonConnector
 */

namespace KanonConnector;

defined( 'ABSPATH' ) || exit;

/**
 * ShipStation returns its rates in its own order, and WooCommerce pre-selects the first one.
 * This lets the store choose the order and which rate starts selected.
 *
 * - Every ShipStation rate the store offers is remembered (id and name only), so the
 *   ShipStation tab can list it. A new service shows up there on its own.
 * - Only ShipStation rates move. Other rates (free shipping, local pickup) keep their places.
 * - The default applies only while the shopper has not picked a rate. A rate the shopper
 *   picked stays picked, as WooCommerce does.
 * - Nothing changes at checkout until an order or a default is saved.
 */
final class Rate_Order {

	/** Saved choice: array{order: string[], default: string}. */
	const OPTION = 'kanon_connector_rate_order';

	/** Rates seen at checkout: rate id => array{label: string, seen: int}. */
	const SEEN_OPTION = 'kanon_connector_rates_seen';

	/** Most rates remembered. The oldest drop off first. */
	const MAX_SEEN = 40;

	/** A known rate's "last seen" time is refreshed at most this often, to keep checkout from writing on every request. */
	const SEEN_REFRESH = DAY_IN_SECONDS;

	/** ShipStation Checkout Rates ids are "shipstation_" plus a slug of the service name. */
	const ID_PATTERN = '/^shipstation_[a-z0-9-]{1,80}$/';

	/**
	 * Register the checkout hooks.
	 */
	public static function boot(): void {
		// Late, after other plugins have added or removed rates.
		add_filter( 'woocommerce_package_rates', array( self::class, 'package_rates' ), 100, 2 );
		// After ShipStation's own filter (priority 5). A free-shipping picker at a later priority still wins.
		add_filter( 'woocommerce_shipping_chosen_method', array( self::class, 'chosen_method' ), 10, 3 );
	}

	/**
	 * Saved order and default.
	 *
	 * @return array{order: string[], default: string}
	 */
	public static function settings(): array {
		$stored  = get_option( self::OPTION, array() );
		$stored  = is_array( $stored ) ? $stored : array();
		$order   = array_values( array_filter( (array) ( $stored['order'] ?? array() ), array( self::class, 'valid_id' ) ) );
		$default = (string) ( $stored['default'] ?? '' );

		return array(
			'order'   => array_values( array_unique( $order ) ),
			'default' => self::valid_id( $default ) ? $default : '',
		);
	}

	/**
	 * Whether a value looks like a ShipStation Checkout Rates id.
	 *
	 * @param mixed $id Candidate.
	 */
	public static function valid_id( $id ): bool {
		return is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id );
	}

	/**
	 * Save the order and default from the admin form. Ids that are not ShipStation rate ids are dropped.
	 *
	 * @param mixed $order   Rate ids, first to last.
	 * @param mixed $default Rate id to pre-select, or empty for none.
	 */
	public static function save( $order, $default ): void {
		$order   = array_values( array_unique( array_filter( array_map( 'strval', (array) $order ), array( self::class, 'valid_id' ) ) ) );
		$default = self::valid_id( $default ) ? (string) $default : '';
		update_option(
			self::OPTION,
			array(
				'order'   => $order,
				'default' => $default,
			),
			false
		);
		self::flush_rate_cache();
	}

	/**
	 * Clear the saved order and default. Checkout goes back to ShipStation's order.
	 */
	public static function reset(): void {
		delete_option( self::OPTION );
		self::flush_rate_cache();
	}

	/**
	 * WooCommerce keeps calculated rates in each shopper's session, keyed partly by this
	 * version. Bumping it makes open carts pick up the new order on their next refresh.
	 */
	private static function flush_rate_cache(): void {
		if ( class_exists( '\WC_Cache_Helper' ) ) {
			\WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
	}

	/**
	 * Rates seen at checkout, most recently seen first.
	 *
	 * @return array<string, array{label: string, seen: int}>
	 */
	public static function seen(): array {
		$seen  = get_option( self::SEEN_OPTION, array() );
		$clean = array();
		foreach ( is_array( $seen ) ? $seen : array() as $id => $row ) {
			if ( self::valid_id( $id ) && is_array( $row ) ) {
				$clean[ $id ] = array(
					'label' => (string) ( $row['label'] ?? $id ),
					'seen'  => (int) ( $row['seen'] ?? 0 ),
				);
			}
		}
		uasort(
			$clean,
			static function ( $a, $b ) {
				return $b['seen'] <=> $a['seen'];
			}
		);

		return $clean;
	}

	/**
	 * Rates for the admin list: saved order first, then the rest as last seen.
	 *
	 * @return array<string, array{label: string, seen: int}>
	 */
	public static function admin_rows(): array {
		$seen = self::seen();
		$rows = array();
		foreach ( self::settings()['order'] as $id ) {
			// A saved rate that has not been seen since the list was trimmed still keeps its place.
			$rows[ $id ] = $seen[ $id ] ?? array(
				'label' => $id,
				'seen'  => 0,
			);
		}

		return $rows + $seen;
	}

	/**
	 * Remember the ShipStation rates offered, then put them in the saved order.
	 *
	 * @param mixed $rates   Package rates keyed by rate id.
	 * @param mixed $package Package (unused).
	 * @return mixed
	 */
	public static function package_rates( $rates, $package = array() ) {
		if ( ! is_array( $rates ) ) {
			return $rates;
		}
		try {
			$ids = self::shipstation_ids( $rates );
			if ( ! $ids ) {
				return $rates;
			}
			self::remember( $rates, $ids );

			return self::sort( $rates, $ids, self::settings()['order'] );
		} catch ( \Throwable $e ) {
			// Checkout must never fail because of this. Leave the rates as they came.
			return $rates;
		}
	}

	/**
	 * Pre-select the saved default when WooCommerce is choosing a rate for the shopper.
	 *
	 * WooCommerce calls this only when the shopper has no valid pick for the package, so a
	 * rate the shopper chose is never replaced.
	 *
	 * @param mixed $default       Rate WooCommerce or an earlier filter chose.
	 * @param mixed $rates         Package rates keyed by rate id.
	 * @param mixed $chosen_method Rate stored before this pass.
	 * @return mixed
	 */
	public static function chosen_method( $default, $rates, $chosen_method = '' ) {
		if ( ! is_array( $rates ) ) {
			return $default;
		}
		$preferred = self::settings()['default'];
		if ( '' !== $preferred && isset( $rates[ $preferred ] ) ) {
			return $preferred;
		}

		return $default;
	}

	/**
	 * Ids of the ShipStation Checkout Rates in a package, in their current order.
	 *
	 * @param array $rates Package rates.
	 * @return string[]
	 */
	private static function shipstation_ids( array $rates ): array {
		$ids = array();
		foreach ( $rates as $id => $rate ) {
			if ( $rate instanceof \WC_Shipping_Rate && ShipStation::RATES_METHOD_ID === $rate->get_method_id() && self::valid_id( (string) $id ) ) {
				$ids[] = (string) $id;
			}
		}

		return $ids;
	}

	/**
	 * Put the ShipStation rates in the saved order inside the slots they already hold.
	 * Rates not in the saved order follow the saved ones, in ShipStation's order. Other
	 * methods do not move.
	 *
	 * @param array    $rates Package rates keyed by rate id.
	 * @param string[] $ids   ShipStation rate ids in $rates, in current order.
	 * @param string[] $order Saved order.
	 * @return array
	 */
	public static function sort( array $rates, array $ids, array $order ): array {
		if ( ! $order || count( $ids ) < 2 ) {
			return $rates;
		}
		$rank   = array_flip( $order );
		$sorted = $ids;
		usort(
			$sorted,
			static function ( $a, $b ) use ( $rank, $ids ) {
				$ra = $rank[ $a ] ?? PHP_INT_MAX;
				$rb = $rank[ $b ] ?? PHP_INT_MAX;
				if ( $ra !== $rb ) {
					return $ra <=> $rb;
				}

				// Both unranked: keep ShipStation's order (usort is not stable before PHP 8).
				return array_search( $a, $ids, true ) <=> array_search( $b, $ids, true );
			}
		);
		if ( $sorted === $ids ) {
			return $rates;
		}
		$next = 0;
		$out  = array();
		foreach ( $rates as $id => $rate ) {
			if ( in_array( (string) $id, $ids, true ) ) {
				$take         = $sorted[ $next++ ];
				$out[ $take ] = $rates[ $take ];
			} else {
				$out[ $id ] = $rate;
			}
		}

		return $out;
	}

	/**
	 * Record ShipStation rates for the admin list. Writes only when a rate is new, renamed,
	 * or last recorded more than a day ago.
	 *
	 * @param array    $rates Package rates.
	 * @param string[] $ids   ShipStation rate ids in $rates.
	 */
	private static function remember( array $rates, array $ids ): void {
		$seen    = get_option( self::SEEN_OPTION, array() );
		$seen    = is_array( $seen ) ? $seen : array();
		$now     = time();
		$changed = false;
		foreach ( $ids as $id ) {
			$label = wp_strip_all_tags( (string) $rates[ $id ]->get_label() );
			$label = '' !== $label ? mb_substr( $label, 0, 120 ) : $id;
			$row   = is_array( $seen[ $id ] ?? null ) ? $seen[ $id ] : null;
			if ( null === $row || ( $row['label'] ?? '' ) !== $label || $now - (int) ( $row['seen'] ?? 0 ) > self::SEEN_REFRESH ) {
				$seen[ $id ] = array(
					'label' => $label,
					'seen'  => $now,
				);
				$changed     = true;
			}
		}
		if ( ! $changed ) {
			return;
		}
		if ( count( $seen ) > self::MAX_SEEN ) {
			uasort(
				$seen,
				static function ( $a, $b ) {
					return (int) ( $b['seen'] ?? 0 ) <=> (int) ( $a['seen'] ?? 0 );
				}
			);
			$seen = array_slice( $seen, 0, self::MAX_SEEN, true );
		}
		update_option( self::SEEN_OPTION, $seen, false );
	}
}
