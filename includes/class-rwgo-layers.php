<?php
/**
 * RG-4: mutually exclusive experiment layers.
 *
 * Tests in one layer never reach the same visitor. Each visitor gets one
 * stable random slot (0-99) per layer, kept in the assignment cookie, and each
 * test owns a contiguous range of slots sized by its share. Slots not owned
 * by any test are a holdout: those visitors see no test from the layer.
 *
 * Allocations change only with explicit confirmation, and every change starts
 * a new measurement epoch for the layer's tests (PR #21 contract), so results
 * from before and after the change are never mixed and earlier delivery
 * cookies stop attributing conversions.
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Layer store and maths.
 */
final class RWGO_Layers {

	const OPTION = 'rwgo_layers';

	/**
	 * All layers: array<id, {id, label, surface, allocations: list<{key, share}>,
	 * revision, confirmed_at, confirmed_by}>.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all() {
		$raw = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $id => $layer ) {
			$norm = self::normalize( $layer );
			if ( null !== $norm && $norm['id'] === (string) $id ) {
				$out[ $norm['id'] ] = $norm;
			}
		}
		return $out;
	}

	/**
	 * @param string $id Layer id.
	 * @return array<string, mixed>|null
	 */
	public static function get( $id ) {
		$all = self::all();
		$id  = sanitize_key( (string) $id );
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Validate a layer. Null when unusable.
	 *
	 * @param mixed $layer Raw.
	 * @return array<string, mixed>|null
	 */
	public static function normalize( $layer ) {
		if ( ! is_array( $layer ) || empty( $layer['id'] ) ) {
			return null;
		}
		$alloc = array();
		$seen  = array();
		$total = 0;
		foreach ( isset( $layer['allocations'] ) && is_array( $layer['allocations'] ) ? $layer['allocations'] : array() as $a ) {
			$key   = is_array( $a ) && isset( $a['key'] ) ? sanitize_key( (string) $a['key'] ) : '';
			$share = is_array( $a ) && isset( $a['share'] ) ? (int) $a['share'] : -1;
			if ( '' === $key || isset( $seen[ $key ] ) || $share < 1 || $share > 100 ) {
				return null;
			}
			$seen[ $key ] = true;
			$total       += $share;
			$alloc[]      = array( 'key' => $key, 'share' => $share );
		}
		if ( $total > 100 || array() === $alloc ) {
			return null;
		}
		return array(
			'id'           => sanitize_key( (string) $layer['id'] ),
			'label'        => isset( $layer['label'] ) ? sanitize_text_field( (string) $layer['label'] ) : '',
			'surface'      => isset( $layer['surface'] ) ? sanitize_text_field( (string) $layer['surface'] ) : '',
			'allocations'  => $alloc,
			'revision'     => isset( $layer['revision'] ) ? max( 1, (int) $layer['revision'] ) : 1,
			'confirmed_at' => isset( $layer['confirmed_at'] ) ? (string) $layer['confirmed_at'] : '',
			'confirmed_by' => isset( $layer['confirmed_by'] ) ? (int) $layer['confirmed_by'] : 0,
		);
	}

	/**
	 * Slot ranges per test: array<key, array{from:int, to:int}> (inclusive).
	 * Order is the allocation order, so ranges are stable while allocations
	 * are unchanged.
	 *
	 * @param array<string, mixed> $layer Layer.
	 * @return array<string, array{from:int, to:int}>
	 */
	public static function ranges( array $layer, $include_released = true ) {
		$out  = array();
		$from = 0;
		foreach ( $layer['allocations'] as $a ) {
			if ( $include_released || 0 !== strpos( $a['key'], '_released_' ) ) {
				$out[ $a['key'] ] = array( 'from' => $from, 'to' => $from + (int) $a['share'] - 1 );
			}
			$from += (int) $a['share'];
		}
		return $out;
	}

	/**
	 * Which test (if any) owns a slot.
	 *
	 * @param array<string, mixed> $layer Layer.
	 * @param int                  $slot  0-99.
	 * @return string Experiment key, or '' for the holdout.
	 */
	public static function owner_of_slot( array $layer, $slot ) {
		foreach ( self::ranges( $layer ) as $key => $r ) {
			if ( $slot >= $r['from'] && $slot <= $r['to'] ) {
				return 0 === strpos( (string) $key, '_released_' ) ? '' : (string) $key;
			}
		}
		return '';
	}

	/**
	 * Whether this visitor may enter the test. Tests without a layer: always.
	 * A test that names a missing or unreadable layer, or is not allocated in
	 * it, is not entered (fail closed: never risk overlap).
	 *
	 * @param array<string, mixed> $cfg    Experiment config.
	 * @param bool                 $assign Give the visitor a slot if missing.
	 * @return bool
	 */
	public static function visitor_in_test( array $cfg, $assign = true ) {
		$layer_id = isset( $cfg['layer'] ) ? sanitize_key( (string) $cfg['layer'] ) : '';
		if ( '' === $layer_id ) {
			return true;
		}
		$layer = self::get( $layer_id );
		$key   = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
		if ( null === $layer || '' === $key ) {
			return false;
		}
		$slot = RWGO_Assignment::layer_slot( $layer_id, (bool) $assign );
		return $slot >= 0 && self::owner_of_slot( $layer, $slot ) === $key;
	}

	/**
	 * Suggested allocation for a set of tests: equal shares of 100.
	 *
	 * @param list<string> $keys Experiment keys.
	 * @return list<array{key:string, share:int}>
	 */
	public static function suggest( array $keys ) {
		$keys = array_values( array_unique( array_filter( array_map( 'sanitize_key', $keys ) ) ) );
		$n    = count( $keys );
		if ( 0 === $n ) {
			return array();
		}
		$base = intdiv( 100, $n );
		$out  = array();
		foreach ( $keys as $i => $k ) {
			$out[] = array( 'key' => $k, 'share' => $base + ( $i < 100 - $base * $n ? 1 : 0 ) );
		}
		return $out;
	}

	/**
	 * Save a layer after explicit confirmation. Bumps the revision when the
	 * allocations change, and returns the experiment keys whose measurement
	 * must move to a new epoch (every test in the layer before or after).
	 *
	 * @param array<string, mixed> $layer     Proposed layer.
	 * @param bool                 $confirmed The admin ticked the confirmation.
	 * @param int                  $user_id   Who confirmed.
	 * @param string               $now       GMT datetime.
	 * @return array{ok:bool, error:string, layer:array<string,mixed>|null, restart:list<string>}
	 */
	public static function save( array $layer, $confirmed, $user_id, $now ) {
		$fail = static function ( $code ) {
			return array( 'ok' => false, 'error' => $code, 'layer' => null, 'restart' => array() );
		};
		if ( true !== $confirmed ) {
			return $fail( 'allocation_not_confirmed' );
		}
		$norm = self::normalize( $layer );
		if ( null === $norm ) {
			return $fail( 'allocation_invalid' );
		}
		$all     = self::all();
		$before  = isset( $all[ $norm['id'] ] ) ? $all[ $norm['id'] ] : null;
		$changed = null === $before || $before['allocations'] !== $norm['allocations'];
		// A test may sit in one layer only.
		foreach ( $all as $other ) {
			if ( $other['id'] === $norm['id'] ) {
				continue;
			}
			foreach ( $other['allocations'] as $a ) {
				foreach ( $norm['allocations'] as $b ) {
					if ( $a['key'] === $b['key'] ) {
						return $fail( 'test_in_other_layer' );
					}
				}
			}
		}
		$norm['revision']     = null === $before ? 1 : ( $changed ? $before['revision'] + 1 : $before['revision'] );
		$norm['confirmed_at'] = (string) $now;
		$norm['confirmed_by'] = (int) $user_id;
		$all[ $norm['id'] ]   = $norm;
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $all, false );
		}
		$restart = array();
		if ( $changed ) {
			foreach ( array_merge( null === $before ? array() : $before['allocations'], $norm['allocations'] ) as $a ) {
				$restart[ $a['key'] ] = true;
			}
		}
		return array( 'ok' => true, 'error' => '', 'layer' => $norm, 'restart' => array_keys( $restart ) );
	}

	/**
	 * Remove a test from its layer (when the test ends). The remaining tests
	 * keep their ranges, so their visitors are undisturbed; the freed range
	 * becomes holdout until an admin reallocates.
	 *
	 * @param string $layer_id Layer.
	 * @param string $key      Experiment key.
	 * @return void
	 */
	public static function release( $layer_id, $key ) {
		$all = self::all();
		$id  = sanitize_key( (string) $layer_id );
		if ( ! isset( $all[ $id ] ) ) {
			return;
		}
		$keep = array();
		foreach ( $all[ $id ]['allocations'] as $a ) {
			$keep[] = $a['key'] === sanitize_key( (string) $key ) ? array( 'key' => '_released_' . substr( md5( $a['key'] ), 0, 8 ), 'share' => $a['share'] ) : $a;
		}
		$all[ $id ]['allocations'] = $keep;
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $all, false );
		}
	}
}
