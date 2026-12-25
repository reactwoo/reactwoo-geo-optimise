<?php
/**
 * P22-3: per-arm "assigned" and "served" counters that do not lose updates
 * under concurrent traffic.
 *
 * The old counters read a whole option array, added one and wrote it back,
 * so parallel requests overwrote each other (Grok measured 1,666 counted for
 * 2,000 delivered). Each experiment/arm pair now has its own non-autoloaded
 * option row, incremented with a single atomic SQL statement. Totals stored
 * in the old options before this version are kept and added on read.
 *
 * Winners never used these counters (they use exposures); they feed the admin
 * snapshot, Insights and "Visitors assigned".
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic per-arm counters.
 */
final class RWGO_Counters {

	/** Row-name prefixes by counter kind. */
	const PREFIX = array(
		'assigned' => 'rwgo_cnt_a:',
		'served'   => 'rwgo_cnt_s:',
	);

	/** Totals kept from before 0.6.0, by counter kind. */
	const LEGACY = array(
		'assigned' => 'rwgo_experiment_variant_counts',
		'served'   => 'rwgo_experiment_variant_served',
	);

	/**
	 * Option-row name for one counter, or '' when it can't be stored that way.
	 *
	 * @param string $kind    assigned|served.
	 * @param string $key     Experiment key.
	 * @param string $variant Arm.
	 * @return string
	 */
	public static function name( $kind, $key, $variant ) {
		$key     = sanitize_key( (string) $key );
		$variant = sanitize_key( (string) $variant );
		if ( ! isset( self::PREFIX[ $kind ] ) || '' === $key || '' === $variant ) {
			return '';
		}
		$name = self::PREFIX[ $kind ] . $key . ':' . $variant;
		return strlen( $name ) <= 191 ? $name : '';
	}

	/**
	 * Add one.
	 *
	 * @param string $kind    assigned|served.
	 * @param string $key     Experiment key.
	 * @param string $variant Arm.
	 * @return void
	 */
	public static function increment( $kind, $key, $variant ) {
		global $wpdb;
		$name = self::name( $kind, $key, $variant );
		if ( '' === $name ) {
			return;
		}
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'prepare' ) ) {
			// One statement: the database serialises concurrent increments.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table.
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", $name ) );
			return;
		}
		// No database (unit tests): plain option.
		$all = get_option( 'rwgo_cnt_fallback', array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $name ] = (int) ( $all[ $name ] ?? 0 ) + 1;
		update_option( 'rwgo_cnt_fallback', $all, false );
	}

	/**
	 * Totals: experiment key => arm => count.
	 *
	 * @param string $kind assigned|served.
	 * @return array<string, array<string, int>>
	 */
	public static function read( $kind ) {
		global $wpdb;
		if ( ! isset( self::PREFIX[ $kind ] ) ) {
			return array();
		}
		$legacy = get_option( self::LEGACY[ $kind ], array() );
		$rows   = array();
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'get_results' ) && method_exists( $wpdb, 'esc_like' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table.
			$res = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX[ $kind ] ) . '%' ), defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
			foreach ( is_array( $res ) ? $res : array() as $r ) {
				$rows[ (string) $r['option_name'] ] = (int) $r['option_value'];
			}
		} else {
			$all = get_option( 'rwgo_cnt_fallback', array() );
			foreach ( is_array( $all ) ? $all : array() as $name => $n ) {
				if ( 0 === strpos( (string) $name, self::PREFIX[ $kind ] ) ) {
					$rows[ (string) $name ] = (int) $n;
				}
			}
		}
		return self::merge( is_array( $legacy ) ? $legacy : array(), $rows, self::PREFIX[ $kind ] );
	}

	/**
	 * Legacy totals plus per-row counts. Pure.
	 *
	 * @param array<string, mixed> $legacy Old nested option.
	 * @param array<string, int>   $rows   Row name => count.
	 * @param string               $prefix Row prefix.
	 * @return array<string, array<string, int>>
	 */
	public static function merge( array $legacy, array $rows, $prefix ) {
		$out = array();
		foreach ( $legacy as $key => $arms ) {
			if ( ! is_array( $arms ) ) {
				continue;
			}
			foreach ( $arms as $arm => $n ) {
				$out[ (string) $key ][ (string) $arm ] = (int) $n;
			}
		}
		foreach ( $rows as $name => $n ) {
			if ( 0 !== strpos( (string) $name, $prefix ) ) {
				continue;
			}
			$parts = explode( ':', substr( (string) $name, strlen( $prefix ) ) );
			if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
				continue;
			}
			$out[ $parts[0] ][ $parts[1] ] = (int) ( $out[ $parts[0] ][ $parts[1] ] ?? 0 ) + max( 0, (int) $n );
		}
		return $out;
	}

	/**
	 * Clear a counter kind (admin "reset counts").
	 *
	 * @param string $kind assigned|served.
	 * @return void
	 */
	public static function reset( $kind ) {
		global $wpdb;
		if ( ! isset( self::PREFIX[ $kind ] ) ) {
			return;
		}
		delete_option( self::LEGACY[ $kind ] );
		if ( is_object( $wpdb ) && isset( $wpdb->options ) && method_exists( $wpdb, 'query' ) && method_exists( $wpdb, 'esc_like' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core options table.
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX[ $kind ] ) . '%' ) );
			return;
		}
		$all = get_option( 'rwgo_cnt_fallback', array() );
		foreach ( is_array( $all ) ? array_keys( $all ) : array() as $name ) {
			if ( 0 === strpos( (string) $name, self::PREFIX[ $kind ] ) ) {
				unset( $all[ $name ] );
			}
		}
		update_option( 'rwgo_cnt_fallback', $all, false );
	}
}
