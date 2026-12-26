<?php
/**
 * RG-4: how two tests that run together combine.
 *
 * For a page test (A) stacked with another test (B), visitors are joined by
 * their per-browser hash (rwgo_vid, 0.5.15+) across both tests' exposures,
 * using each test's valid measurement periods only. The result is a cross-tab
 * of A's version by B's version, with visitors, converting visitors, rates and
 * 95% intervals, and an interaction check:
 *
 *   effect of A when B shows control   d0 = p(A=b, B=c) - p(A=c, B=c)
 *   effect of A when B shows its variant d1 = p(A=b, B=v) - p(A=c, B=v)
 *   interaction = d1 - d0, with a 95% interval (normal approximation).
 *
 * Approved rules (ChatGPT, 24 Dec):
 * - Each cell needs >= 100 visitors and >= 20 converting visitors, otherwise
 *   "not enough reliable data".
 * - An interaction is reported only when its 95% interval excludes zero AND
 *   its size is at least 20% of the pooled baseline rate.
 * - Fixed horizon: the verdict is computed once, at the first moment every
 *   cell meets the minimum, and kept (checkpoint) until either test's
 *   measurement revision changes. Later data is shown, not re-tested, so
 *   repeated looks do not inflate false alarms.
 * - No combined winner is ever declared.
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interaction analysis.
 */
final class RWGO_Interaction {

	const MIN_VISITORS    = 100;
	const MIN_CONVERSIONS = 20;
	const PRACTICAL_SHARE = 0.20;
	const Z95             = 1.959964;
	const OPTION          = 'rwgo_interaction_checkpoints';

	/**
	 * Wilson 95% interval for a proportion.
	 *
	 * @param int $x Successes.
	 * @param int $n Trials.
	 * @return array{low:float, high:float}
	 */
	public static function wilson( $x, $n ) {
		if ( $n <= 0 ) {
			return array( 'low' => 0.0, 'high' => 0.0 );
		}
		$z  = self::Z95;
		$p  = $x / $n;
		$d  = 1 + $z * $z / $n;
		$c  = ( $p + $z * $z / ( 2 * $n ) ) / $d;
		$h  = ( $z * sqrt( $p * ( 1 - $p ) / $n + $z * $z / ( 4 * $n * $n ) ) ) / $d;
		return array( 'low' => max( 0.0, $c - $h ), 'high' => min( 1.0, $c + $h ) );
	}

	/**
	 * Analyse a 2x2 cross-tab. Pure.
	 *
	 * @param array<string, array<string, array{n:int, conv:int}>> $cells  [a_arm][b_arm].
	 * @param array{0:string,1:string}                             $a_arms A control, A variant.
	 * @param array{0:string,1:string}                             $b_arms B control, B variant.
	 * @return array<string, mixed>
	 */
	public static function analyse( array $cells, array $a_arms, array $b_arms ) {
		$table   = array();
		$missing = array();
		foreach ( $a_arms as $a ) {
			foreach ( $b_arms as $b ) {
				$n    = (int) ( $cells[ $a ][ $b ]['n'] ?? 0 );
				$conv = min( $n, (int) ( $cells[ $a ][ $b ]['conv'] ?? 0 ) );
				$ci   = self::wilson( $conv, $n );
				$table[ $a ][ $b ] = array(
					'visitors'    => $n,
					'conversions' => $conv,
					'rate'        => $n > 0 ? $conv / $n : null,
					'ci'          => $ci,
				);
				if ( $n < self::MIN_VISITORS || $conv < self::MIN_CONVERSIONS ) {
					$missing[] = array(
						'a'                 => $a,
						'b'                 => $b,
						'visitors_needed'   => max( 0, self::MIN_VISITORS - $n ),
						'conversions_needed' => max( 0, self::MIN_CONVERSIONS - $conv ),
					);
				}
			}
		}
		$out = array(
			'cells'   => $table,
			'status'  => 'insufficient_data',
			'missing' => $missing,
		);
		if ( array() !== $missing ) {
			return $out;
		}
		list( $ac, $av ) = $a_arms;
		list( $bc, $bv ) = $b_arms;
		$p   = static function ( $a, $b ) use ( $table ) {
			return (float) $table[ $a ][ $b ]['rate'];
		};
		$var = static function ( $a, $b ) use ( $table, $p ) {
			$n = $table[ $a ][ $b ]['visitors'];
			return $p( $a, $b ) * ( 1 - $p( $a, $b ) ) / $n;
		};
		$d0          = $p( $av, $bc ) - $p( $ac, $bc );
		$d1          = $p( $av, $bv ) - $p( $ac, $bv );
		$interaction = $d1 - $d0;
		$se          = sqrt( $var( $av, $bc ) + $var( $ac, $bc ) + $var( $av, $bv ) + $var( $ac, $bv ) );
		$baseline    = ( $table[ $ac ][ $bc ]['conversions'] + $table[ $ac ][ $bv ]['conversions'] ) / max( 1, $table[ $ac ][ $bc ]['visitors'] + $table[ $ac ][ $bv ]['visitors'] );
		$low         = $interaction - self::Z95 * $se;
		$high        = $interaction + self::Z95 * $se;
		$clear       = $low > 0 || $high < 0;
		$practical   = abs( $interaction ) >= self::PRACTICAL_SHARE * $baseline;
		$out['effect_when_b_control'] = $d0;
		$out['effect_when_b_variant'] = $d1;
		$out['interaction']           = $interaction;
		$out['interaction_ci']        = array( 'low' => $low, 'high' => $high );
		$out['baseline']              = $baseline;
		$out['practical_threshold']   = self::PRACTICAL_SHARE * $baseline;
		$out['status']                = $clear && $practical ? 'interaction' : ( $clear ? 'small_interaction' : 'no_clear_interaction' );
		return $out;
	}

	/**
	 * Cross-tab from stored events (valid periods of both tests).
	 *
	 * @param array<string, mixed> $a_cfg Page test (A).
	 * @param string               $b_key Other test (B).
	 * @return array<string, array<string, array{n:int, conv:int}>>
	 */
	public static function cross_tab( array $a_cfg, $b_key ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! class_exists( 'RWGO_Event_Store', false ) ) {
			return array();
		}
		$t     = RWGO_Event_Store::table_name();
		$a_key = sanitize_text_field( (string) ( $a_cfg['experiment_key'] ?? '' ) );
		$b_key = sanitize_text_field( (string) $b_key );
		$ea    = RWGO_Event_Store::excluded_periods_sql( $a_key );
		$eb    = RWGO_Event_Store::excluded_periods_sql( $b_key );
		$goals = self::goal_filter( $a_cfg );
		if ( '' === $a_key || '' === $b_key || null === $goals ) {
			return array();
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name; placeholders match args.
		$sql  = "SELECT ea.arm AS a_arm, eb.arm AS b_arm, COUNT(*) AS n, SUM(CASE WHEN g.session_hash IS NULL THEN 0 ELSE 1 END) AS conv
			FROM ( SELECT session_hash, MIN(variant_id) AS arm FROM {$t} WHERE experiment_key = %s AND event_type = 'experiment_exposure' AND session_hash <> ''" . $ea['sql'] . " GROUP BY session_hash ) ea
			JOIN ( SELECT session_hash, MIN(variant_id) AS arm FROM {$t} WHERE experiment_key = %s AND event_type = 'experiment_exposure' AND session_hash <> ''" . $eb['sql'] . " GROUP BY session_hash ) eb ON eb.session_hash = ea.session_hash
			LEFT JOIN ( SELECT DISTINCT session_hash FROM {$t} WHERE experiment_key = %s AND event_type = 'goal_fired' AND session_hash <> ''" . $goals['sql'] . $ea['sql'] . " ) g ON g.session_hash = ea.session_hash
			GROUP BY ea.arm, eb.arm";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $a_key ), $ea['args'], array( $b_key ), $eb['args'], array( $a_key ), $goals['args'], $ea['args'] ) ), ARRAY_A );
		// phpcs:enable
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$out[ sanitize_key( (string) $r['a_arm'] ) ][ sanitize_key( (string) $r['b_arm'] ) ] = array( 'n' => (int) $r['n'], 'conv' => (int) $r['conv'] );
		}
		return $out;
	}

	/**
	 * Goal pairs counted for test A (same as its primary report).
	 *
	 * @param array<string, mixed> $cfg Config.
	 * @return array{sql:string, args:list<string>}|null Null when no goal is defined.
	 */
	private static function goal_filter( array $cfg ) {
		$pairs = class_exists( 'RWGO_Experiment_Measurements', false ) ? RWGO_Experiment_Measurements::stored_pairs_all_goals( $cfg ) : array();
		$ors   = array();
		$args  = array();
		foreach ( is_array( $pairs ) ? $pairs : array() as $p ) {
			$g = sanitize_key( (string) ( $p['goal_id'] ?? '' ) );
			$h = sanitize_key( (string) ( $p['handler_id'] ?? '' ) );
			if ( '' !== $g && '' !== $h ) {
				$ors[]  = '(goal_id = %s AND handler_id = %s)';
				$args[] = $g;
				$args[] = $h;
			}
		}
		return array() === $ors ? null : array( 'sql' => ' AND (' . implode( ' OR ', $ors ) . ')', 'args' => $args );
	}

	/**
	 * Fixed-horizon verdict: the first complete analysis for this pair at the
	 * current measurement revisions is stored and returned from then on.
	 * Pure apart from storage, which is passed in.
	 *
	 * @param string               $pair      Pair id (both keys).
	 * @param string               $revisions Both measurement revisions.
	 * @param array<string, mixed> $current   analyse() of current data.
	 * @param array<string, mixed> $store     Stored checkpoints (by reference).
	 * @param string               $now       GMT datetime.
	 * @return array{verdict:array<string,mixed>|null, checkpoint_at:string, current:array<string,mixed>}
	 */
	public static function checkpoint( $pair, $revisions, array $current, array &$store, $now ) {
		$saved = isset( $store[ $pair ] ) && is_array( $store[ $pair ] ) && ( $store[ $pair ]['revisions'] ?? '' ) === $revisions ? $store[ $pair ] : null;
		if ( null === $saved && 'insufficient_data' !== $current['status'] ) {
			$saved          = array( 'revisions' => $revisions, 'at' => (string) $now, 'verdict' => $current );
			$store[ $pair ] = $saved;
		} elseif ( null === $saved ) {
			unset( $store[ $pair ] );
		}
		return array(
			'verdict'       => null === $saved ? null : $saved['verdict'],
			'checkpoint_at' => null === $saved ? '' : (string) $saved['at'],
			'current'       => $current,
		);
	}

	/**
	 * Full report row for test A stacked with test B.
	 *
	 * @param array<string, mixed> $a_cfg Test A config.
	 * @param array<string, mixed> $b_cfg Test B config.
	 * @return array<string, mixed>
	 */
	public static function report( array $a_cfg, array $b_cfg ) {
		$a_key = sanitize_key( (string) ( $a_cfg['experiment_key'] ?? '' ) );
		$b_key = sanitize_key( (string) ( $b_cfg['experiment_key'] ?? '' ) );
		$b_arms = array( 'control', 'var_b' );
		$current = self::analyse( self::cross_tab( $a_cfg, $b_key ), array( 'control', 'var_b' ), $b_arms );
		$revs    = '';
		if ( class_exists( 'RWGO_Measurement_Epochs', false ) ) {
			$revs = RWGO_Measurement_Epochs::summary( $a_key )['revision'] . ':' . RWGO_Measurement_Epochs::summary( $b_key )['revision'];
		}
		$store  = get_option( self::OPTION, array() );
		$store  = is_array( $store ) ? $store : array();
		$before = $store;
		$res    = self::checkpoint( $a_key . '|' . $b_key, $revs, $current, $store, gmdate( 'Y-m-d H:i:s' ) );
		if ( $store !== $before ) {
			update_option( self::OPTION, $store, false );
		}
		return $res;
	}
}
