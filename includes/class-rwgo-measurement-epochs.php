<?php
/**
 * Measurement epochs and unreliable history (D1, all plans).
 *
 * Before 0.5.15 a page test was measured by assignment, even on requests where
 * a site-wide test had taken over the page (header/footer split or page map).
 * Exposure and conversions in those periods may describe arms the visitor never
 * saw. History is kept untouched; this class only decides which periods count.
 *
 * Assessment runs once per site, at the first load of 0.5.15. For every page
 * test with events:
 *
 * - **valid:** no site-wide test was measured while it ran. Nothing changes.
 * - **partial:** a known site-wide test (an experiment post with
 *   test_type=sitewide) overlapped. The overlap, padded by a day on each
 *   side, is flagged unreliable; the rest stays valid.
 * - **restart:** events exist for an experiment key that matches no
 *   experiment post (a deleted test, possibly site-wide) and they overlap.
 *   Validity cannot be established, so everything before the patch is
 *   flagged and a new measurement epoch starts at the patch.
 *
 * Unreliable periods are left out of winner calculations, automatic promotion
 * and anything derived from them (RWGO_Event_Store $valid_only). Raw rows stay.
 *
 * @package ReactWooGeoOptimise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Measurement epochs.
 */
final class RWGO_Measurement_Epochs {

	const META            = '_rwgo_measurement_integrity';
	const ASSESSED_OPTION = 'rwgo_d1_assessment';
	const SCHEMA          = 1;
	const PAD_SECONDS     = 86400; // One day.

	/**
	 * Per-request cache of periods by experiment key.
	 *
	 * @var array<string, list<array{start:string, end:string}>>
	 */
	private static $cache = array();

	/**
	 * Per-request cache of stored meta by experiment key (null = none).
	 *
	 * @var array<string, mixed>
	 */
	private static $meta_cache = array();

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_assess' ) );
	}

	/**
	 * Run the one-off assessment if it has not run on this site.
	 *
	 * @return void
	 */
	public static function maybe_assess() {
		$fresh = false;
		if ( ! self::is_assessed() ) {
			self::assess_all( gmdate( 'Y-m-d H:i:s' ) );
			$fresh = true;
		}
		self::maybe_restart_for_undercount();
		if ( $fresh || false === get_transient( self::SWEEP_TRANSIENT ) ) {
			self::ensure_records( gmdate( 'Y-m-d H:i:s' ) );
			set_transient( self::SWEEP_TRANSIENT, 1, HOUR_IN_SECONDS );
		}
	}

	/** Throttle for the record sweep. */
	const SWEEP_TRANSIENT = 'rwgo_mi_record_sweep';

	/**
	 * S21-4: give every experiment that has no integrity record an explicit
	 * one. Existing records, including malformed ones, are never overwritten
	 * (malformed stays "unknown" until someone looks at it).
	 *
	 * @param string $now GMT datetime.
	 * @return int Records written.
	 */
	public static function ensure_records( $now ) {
		$done        = get_option( self::ASSESSED_OPTION, array() );
		$assessed_at = is_array( $done ) && self::is_datetime( $done['assessed_at'] ?? '' ) ? (string) $done['assessed_at'] : '';
		if ( '' === $assessed_at ) {
			return 0;
		}
		$windows = self::event_windows();
		$n       = 0;
		foreach ( self::experiments() as $row ) {
			$raw = get_post_meta( $row['id'], self::META, true );
			if ( '' !== $raw && false !== $raw && null !== $raw ) {
				continue;
			}
			$first = isset( $windows[ $row['key'] ] ) ? (string) $windows[ $row['key'] ]['first'] : null;
			update_post_meta( $row['id'], self::META, self::initial_record( $first, $assessed_at, (string) $now ) );
			++$n;
		}
		self::reset_cache();
		return $n;
	}

	/**
	 * Write a record for one new experiment straight away (creation), so it
	 * never waits for the hourly sweep. No-op when a record exists.
	 *
	 * @param int $post_id Experiment post.
	 * @return bool Written.
	 */
	public static function ensure_record_for( $post_id ) {
		$post_id = (int) $post_id;
		$raw     = $post_id > 0 ? get_post_meta( $post_id, self::META, true ) : 'x';
		if ( '' !== $raw && false !== $raw && null !== $raw ) {
			return false;
		}
		$done        = get_option( self::ASSESSED_OPTION, array() );
		$assessed_at = is_array( $done ) && self::is_datetime( $done['assessed_at'] ?? '' ) ? (string) $done['assessed_at'] : '';
		if ( '' === $assessed_at ) {
			return false;
		}
		$cfg     = class_exists( 'RWGO_Experiment_Repository', false ) ? RWGO_Experiment_Repository::get_config( $post_id ) : array();
		$key     = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
		$windows = '' !== $key ? self::event_windows() : array();
		$first   = isset( $windows[ $key ] ) ? (string) $windows[ $key ]['first'] : null;
		update_post_meta( $post_id, self::META, self::initial_record( $first, $assessed_at, gmdate( 'Y-m-d H:i:s' ) ) );
		self::reset_cache();
		return true;
	}

	/**
	 * Initial record for an experiment that has none. Pure.
	 *
	 * - No events yet: valid from now.
	 * - Every event recorded after the site assessment (so under 0.5.15
	 *   delivery-based, per-browser measurement): valid from the assessment.
	 * - Any older event: its history cannot be verified, so measurement
	 *   restarts now and everything before is excluded.
	 *
	 * @param string|null $first_event First event time (GMT) or null.
	 * @param string      $assessed_at Site assessment time (GMT).
	 * @param string      $now         GMT datetime.
	 * @return array<string, mixed>
	 */
	public static function initial_record( $first_event, $assessed_at, $now ) {
		$base = array( 'schema' => self::SCHEMA, 'unreliable' => array() );
		if ( null === $first_event || '' === $first_event ) {
			return array_merge( $base, array( 'status' => 'valid', 'reason' => 'initialised_no_history', 'epoch' => 1, 'epoch_start' => (string) $now, 'valid_since' => (string) $now ) );
		}
		if ( (string) $first_event >= (string) $assessed_at ) {
			return array_merge( $base, array( 'status' => 'valid', 'reason' => 'initialised_after_assessment', 'epoch' => 1, 'epoch_start' => (string) $assessed_at, 'valid_since' => (string) $assessed_at ) );
		}
		return array_merge(
			$base,
			array(
				'status'      => 'restart',
				'reason'      => 'history_unverified',
				'epoch'       => 2,
				'epoch_start' => (string) $now,
				'valid_since' => (string) $now,
				'unreliable'  => array( array( 'start' => '1970-01-01 00:00:00', 'end' => (string) $now ) ),
			)
		);
	}

	/** One-off O1 restart record. */
	const O1_OPTION = 'rwgo_o1_epoch_restart';

	/**
	 * O1: exposures recorded before 0.5.15 were de-duplicated on a value
	 * shared by many visitors, so they are too low and conversion rates too
	 * high. Once per site, start a new epoch for every page test that has
	 * history. Earlier data is kept but no longer counts.
	 *
	 * @return void
	 */
	public static function maybe_restart_for_undercount() {
		if ( false !== get_option( self::O1_OPTION, false ) ) {
			return;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$ids = self::o1_targets( self::experiments(), self::event_windows() );
		foreach ( $ids as $id ) {
			self::start_new_epoch( $id, 'exposure_undercount', $now );
		}
		update_option(
			self::O1_OPTION,
			array(
				'restarted_at' => $now,
				'experiments'  => count( $ids ),
			),
			false
		);
	}

	/**
	 * Page tests (not site-wide) that have recorded events.
	 *
	 * @param list<array{id:int, key:string, sitewide:bool}> $experiments Experiments.
	 * @param array<string, mixed>                           $windows     Event windows by key.
	 * @return list<int>
	 */
	public static function o1_targets( array $experiments, array $windows ) {
		$ids = array();
		foreach ( $experiments as $row ) {
			if ( empty( $row['sitewide'] ) && isset( $windows[ $row['key'] ] ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	/**
	 * Assess every page test. Idempotent per site: stores the result option.
	 *
	 * @param string $patch_at GMT datetime the delivery-verified epoch starts.
	 * @return array{assessed_at:string, counts:array<string,int>}
	 */
	public static function assess_all( $patch_at ) {
		$experiments = self::experiments();
		$known_keys  = array();
		$sitewide    = array();
		foreach ( $experiments as $row ) {
			$known_keys[ $row['key'] ] = true;
			if ( $row['sitewide'] ) {
				$sitewide[] = $row['key'];
			}
		}
		$windows     = self::event_windows();
		$sw_periods  = array();
		foreach ( $sitewide as $key ) {
			if ( isset( $windows[ $key ] ) ) {
				$sw_periods[] = self::pad( $windows[ $key ]['first'], $windows[ $key ]['last'], $patch_at );
			}
		}
		// A site-wide test active now overlaps until the patch, whatever its events say.
		$active_sw = class_exists( 'RWGO_Sitewide', false ) ? RWGO_Sitewide::active_config() : null;
		if ( is_array( $active_sw ) && ! empty( $active_sw['experiment_key'] ) ) {
			$k = sanitize_key( (string) $active_sw['experiment_key'] );
			if ( isset( $windows[ $k ] ) ) {
				$sw_periods[] = array( 'start' => self::shift( $windows[ $k ]['first'], -self::PAD_SECONDS ), 'end' => $patch_at );
			}
		}
		$unknown = array();
		foreach ( $windows as $key => $w ) {
			if ( ! isset( $known_keys[ $key ] ) ) {
				$unknown[] = self::pad( $w['first'], $w['last'], $patch_at );
			}
		}

		$counts = array( 'valid' => 0, 'partial' => 0, 'restart' => 0 );
		foreach ( $experiments as $row ) {
			if ( $row['sitewide'] || ! isset( $windows[ $row['key'] ] ) ) {
				continue;
			}
			$mine   = array( 'start' => $windows[ $row['key'] ]['first'], 'end' => self::shift( $windows[ $row['key'] ]['last'], 1 ) );
			$result = self::classify( $mine, $sw_periods, $unknown, $patch_at );
			update_post_meta( $row['id'], self::META, $result );
			++$counts[ $result['status'] ];
		}

		$summary = array(
			'schema'      => self::SCHEMA,
			'assessed_at' => (string) $patch_at,
			'counts'      => $counts,
		);
		update_option( self::ASSESSED_OPTION, $summary, false );
		self::$cache      = array();
		self::$meta_cache = array();
		return $summary;
	}

	/**
	 * Pure classification (unit-tested).
	 *
	 * @param array{start:string, end:string}       $mine      The test's own event window.
	 * @param list<array{start:string, end:string}> $sitewide  Known site-wide periods.
	 * @param list<array{start:string, end:string}> $unknown   Periods of events with no experiment post.
	 * @param string                                $patch_at  Patch time.
	 * @return array<string, mixed>
	 */
	public static function classify( array $mine, array $sitewide, array $unknown, $patch_at ) {
		foreach ( $unknown as $u ) {
			if ( self::overlaps( $mine, $u ) ) {
				return array(
					'schema'      => self::SCHEMA,
					'status'      => 'restart',
					'reason'      => 'history_unverifiable',
					'epoch'       => 2,
					'epoch_start' => (string) $patch_at,
					'unreliable'  => array( array( 'start' => '1970-01-01 00:00:00', 'end' => (string) $patch_at ) ),
				);
			}
		}
		$hits = array();
		foreach ( $sitewide as $p ) {
			if ( self::overlaps( $mine, $p ) ) {
				$hits[] = array(
					'start' => max( $mine['start'], $p['start'] ),
					'end'   => min( $mine['end'], $p['end'] ),
				);
			}
		}
		if ( array() === $hits ) {
			return array(
				'schema'      => self::SCHEMA,
				'status'      => 'valid',
				'reason'      => '',
				'epoch'       => 1,
				'epoch_start' => '',
				'unreliable'  => array(),
			);
		}
		return array(
			'schema'      => self::SCHEMA,
			'status'      => 'partial',
			'reason'      => 'sitewide_overlap',
			'epoch'       => 1,
			'epoch_start' => '',
			'unreliable'  => self::merge( $hits ),
		);
	}

	/**
	 * Unreliable periods for an experiment key, [start, end) in GMT.
	 *
	 * @param string $experiment_key Key.
	 * @return list<array{start:string, end:string}>
	 */
	public static function unreliable_periods( $experiment_key ) {
		$key = sanitize_key( (string) $experiment_key );
		if ( '' === $key ) {
			return array();
		}
		if ( ! isset( self::$cache[ $key ] ) ) {
			self::$cache[ $key ] = self::summary( $key )['unreliable'];
		}
		return self::$cache[ $key ];
	}

	/**
	 * SQL exclusion for counts that must use valid data only. Fails closed:
	 * an unassessed or unreadable record excludes everything.
	 *
	 * @param string $experiment_key Key.
	 * @return array{sql:string, args:list<string>}
	 */
	public static function exclusion_sql( $experiment_key ) {
		$state = self::summary( $experiment_key );
		if ( ! empty( $state['fail_closed'] ) ) {
			return array( 'sql' => ' AND 1 = 0', 'args' => array() );
		}
		$sql  = '';
		$args = array();
		if ( '' !== $state['valid_since'] ) {
			$sql   .= ' AND created_at_gmt >= %s';
			$args[] = (string) $state['valid_since'];
		}
		foreach ( $state['unreliable'] as $p ) {
			$sql   .= ' AND NOT (created_at_gmt >= %s AND created_at_gmt < %s)';
			$args[] = (string) $p['start'];
			$args[] = (string) $p['end'];
		}
		return array( 'sql' => $sql, 'args' => $args );
	}

	/**
	 * Integrity state for one experiment (reports, winners, snapshot).
	 *
	 * Status:
	 * - valid / partial / restart: assessed (see class doc);
	 * - unassessed: the one-off assessment has not run on this site yet;
	 * - unknown: stored metadata is malformed.
	 * The last two fail closed: no winner, no recommendation.
	 *
	 * Time semantics: GMT 'Y-m-d H:i:s'. Data counts when it is at or after
	 * valid_since (if set) and outside every unreliable period, each a
	 * half-open interval [start, end).
	 *
	 * @param string $experiment_key Key.
	 * @return array{status:string, reason:string, epoch:int, valid_since:string, epoch_start:string, unreliable:list<array{start:string,end:string}>, revision:string, notice:string, fail_closed:bool}
	 */
	public static function summary( $experiment_key ) {
		$key = sanitize_key( (string) $experiment_key );
		return self::state( self::is_assessed(), self::meta_for_key( $key ), true );
	}

	/**
	 * Pure state builder (unit-tested, used for the shared fixtures).
	 *
	 * @param bool       $assessed Whether the site assessment ran.
	 * @param mixed      $meta     Stored post meta (array), null when none.
	 * @param bool       $notices  Include translated notices.
	 * @return array<string, mixed>
	 */
	public static function state( $assessed, $meta, $notices = false ) {
		$out = array(
			'status'      => 'valid',
			'reason'      => '',
			'epoch'       => 1,
			'valid_since' => '',
			'epoch_start' => '',
			'unreliable'  => array(),
			'revision'    => '',
			'notice'      => '',
			'fail_closed' => false,
		);
		if ( ! $assessed ) {
			$out['status']      = 'unassessed';
			$out['reason']      = 'assessment_pending';
			$out['fail_closed'] = true;
		} elseif ( null === $meta || '' === $meta ) {
			// S21-4: an assessed site does not make an experiment's history
			// reliable. No record, no results.
			$out['status']      = 'unassessed';
			$out['reason']      = 'missing_record';
			$out['fail_closed'] = true;
		} else {
			$parsed = self::parse_meta( $meta );
			if ( null === $parsed ) {
				$out['status']      = 'unknown';
				$out['reason']      = 'malformed_metadata';
				$out['fail_closed'] = true;
			} else {
				$out = array_merge( $out, $parsed );
			}
		}
		$out['revision'] = substr(
			hash(
				'sha256',
				(string) wp_json_encode(
					array(
						'schema'      => self::SCHEMA,
						'status'      => $out['status'],
						'epoch'       => $out['epoch'],
						'valid_since' => $out['valid_since'],
						'unreliable'  => $out['unreliable'],
					)
				)
			),
			0,
			16
		);
		if ( $notices ) {
			$out['notice'] = self::notice_for( $out );
		}
		return $out;
	}

	/**
	 * Validate stored metadata. Null when malformed.
	 *
	 * @param mixed $meta Meta.
	 * @return array<string, mixed>|null
	 */
	private static function parse_meta( $meta ) {
		if ( ! is_array( $meta ) || ! isset( $meta['status'] ) || ! in_array( $meta['status'], array( 'valid', 'partial', 'restart' ), true ) ) {
			return null;
		}
		$epoch = isset( $meta['epoch'] ) ? $meta['epoch'] : 1;
		if ( ! is_int( $epoch ) || $epoch < 1 ) {
			return null;
		}
		$periods = array();
		if ( isset( $meta['unreliable'] ) ) {
			if ( ! is_array( $meta['unreliable'] ) ) {
				return null;
			}
			foreach ( $meta['unreliable'] as $p ) {
				if ( ! is_array( $p ) || ! self::is_datetime( $p['start'] ?? null ) || ! self::is_datetime( $p['end'] ?? null ) || $p['start'] >= $p['end'] ) {
					return null;
				}
				$periods[] = array( 'start' => (string) $p['start'], 'end' => (string) $p['end'] );
			}
		}
		$epoch_start = isset( $meta['epoch_start'] ) ? (string) $meta['epoch_start'] : '';
		if ( '' !== $epoch_start && ! self::is_datetime( $epoch_start ) ) {
			return null;
		}
		if ( 'partial' === $meta['status'] && array() === $periods ) {
			return null;
		}
		if ( 'restart' === $meta['status'] && '' === $epoch_start ) {
			return null;
		}
		$valid_since = isset( $meta['valid_since'] ) && self::is_datetime( $meta['valid_since'] ) ? (string) $meta['valid_since'] : ( 'restart' === $meta['status'] ? $epoch_start : '' );
		return array(
			'status'      => (string) $meta['status'],
			'reason'      => isset( $meta['reason'] ) ? sanitize_key( (string) $meta['reason'] ) : '',
			'epoch'       => $epoch,
			'valid_since' => $valid_since,
			'epoch_start' => $epoch_start,
			'unreliable'  => $periods,
		);
	}

	/**
	 * @param array<string, mixed> $state State.
	 * @return string
	 */
	private static function notice_for( array $state ) {
		if ( 'exposure_undercount' === $state['reason'] && empty( $state['fail_closed'] ) ) {
			/* translators: %s: date (UTC). */
			return sprintf( __( 'Visitor counts recorded before %s were too low, which made conversion rates look higher than they were. Results are counted from that date. Earlier data is kept but not used to pick a winner.', 'reactwoo-geo-optimise' ), substr( (string) $state['valid_since'], 0, 10 ) );
		}
		switch ( $state['status'] ) {
			case 'partial':
				return __( 'Some earlier results for this test were measured while a site-wide test was running, which could switch this test off without the report knowing. Those periods are kept but left out of the winner calculation.', 'reactwoo-geo-optimise' );
			case 'restart':
				/* translators: %s: date measurement restarted (UTC). */
				return sprintf( __( 'Results before %s could not be confirmed as reliable, so measurement restarted then. Earlier data is kept but not used to pick a winner.', 'reactwoo-geo-optimise' ), substr( (string) $state['valid_since'], 0, 10 ) );
			case 'unassessed':
				return 'missing_record' === $state['reason']
					? __( 'This test has no measurement record yet, so no results or winner are shown. Geo Optimise creates one automatically within the hour. Data recorded since the site was last checked will count. If older data can\'t be confirmed as reliable, counting restarts and the older data is kept but not used to pick a winner.', 'reactwoo-geo-optimise' )
					: __( 'Measurement checks for this test have not run yet. No winner is shown until they have.', 'reactwoo-geo-optimise' );
			case 'unknown':
				return __( 'This test\'s measurement record could not be read, so no winner is shown. Contact support if this persists.', 'reactwoo-geo-optimise' );
		}
		if ( (int) $state['epoch'] > 1 && '' !== $state['valid_since'] ) {
			/* translators: %s: date (UTC). */
			return sprintf( __( 'Results are counted from %s, when this test\'s measurement last restarted.', 'reactwoo-geo-optimise' ), substr( (string) $state['valid_since'], 0, 10 ) );
		}
		return '';
	}

	/**
	 * Current measurement epoch (1 when never restarted).
	 *
	 * @param string $experiment_key Key.
	 * @return int
	 */
	public static function current_epoch( $experiment_key ) {
		return (int) self::summary( $experiment_key )['epoch'];
	}

	/**
	 * Start a new measurement epoch for one experiment (for example when its
	 * allocation changes). Earlier data is kept; it stops counting.
	 *
	 * @param int    $experiment_post_id Experiment post.
	 * @param string $reason             Reason code.
	 * @param string $now                GMT datetime.
	 * @return array<string, mixed> New stored meta.
	 */
	public static function start_new_epoch( $experiment_post_id, $reason, $now ) {
		$meta   = get_post_meta( (int) $experiment_post_id, self::META, true );
		$parsed = self::parse_meta( is_array( $meta ) ? $meta : array( 'status' => 'valid', 'epoch' => 1 ) );
		$base   = null === $parsed ? array( 'status' => 'valid', 'epoch' => 1, 'unreliable' => array() ) : $parsed;
		$new    = array(
			'schema'      => self::SCHEMA,
			'status'      => 'partial' === $base['status'] ? 'partial' : ( 'restart' === $base['status'] ? 'restart' : 'valid' ),
			'reason'      => sanitize_key( (string) $reason ),
			'epoch'       => (int) $base['epoch'] + 1,
			'epoch_start' => (string) $now,
			'valid_since' => (string) $now,
			'unreliable'  => $base['unreliable'],
		);
		update_post_meta( (int) $experiment_post_id, self::META, $new );
		self::$cache      = array();
		self::$meta_cache = array();
		return $new;
	}

	/**
	 * Measurement block for the AI/Cloud snapshot (schema rwgo.measurement/v1).
	 * Times are ISO 8601 UTC; intervals are half-open [start, end).
	 *
	 * @param array<string, mixed>                                    $state      From state()/summary().
	 * @param array<string, array{exposures:int, conversions:int}>|null $aggregates Valid-only counts per variant, null to omit.
	 * @param string                                                  $computed_at GMT datetime.
	 * @return array<string, mixed>
	 */
	public static function contract_row( array $state, $aggregates, $computed_at ) {
		$iso = static function ( $dt ) {
			return '' === (string) $dt ? null : str_replace( ' ', 'T', (string) $dt ) . 'Z';
		};
		$periods = array();
		foreach ( $state['unreliable'] as $p ) {
			$periods[] = array( 'start' => $iso( $p['start'] ), 'end' => $iso( $p['end'] ) );
		}
		$eligible = empty( $state['fail_closed'] ) && is_array( $aggregates );
		return array(
			'schema'             => 'rwgo.measurement/v1',
			'status'             => (string) $state['status'],
			'reason'             => (string) $state['reason'],
			'epoch'              => (int) $state['epoch'],
			'revision'           => (string) $state['revision'],
			'valid_since'        => $iso( $state['valid_since'] ),
			'unreliable_periods' => $periods,
			'interval_semantics' => 'utc_half_open',
			'eligible'           => $eligible,
			'aggregates'         => $eligible
				? array(
					'by_variant' => $aggregates,
					'provenance' => array(
						'source'      => 'rwgo_event_store',
						'filter'      => 'valid_periods_only',
						'epoch'       => (int) $state['epoch'],
						'revision'    => (string) $state['revision'],
						'computed_at' => $iso( $computed_at ),
					),
				)
				: null,
		);
	}

	/**
	 * @return bool
	 */
	public static function is_assessed() {
		$done = get_option( self::ASSESSED_OPTION, array() );
		return is_array( $done ) && ! empty( $done['assessed_at'] );
	}

	/**
	 * @param string $experiment_key Key.
	 * @return bool
	 */
	public static function has_unreliable( $experiment_key ) {
		$state = self::summary( $experiment_key );
		return ! empty( $state['fail_closed'] ) || array() !== $state['unreliable'] || '' !== $state['valid_since'];
	}

	/**
	 * Tests only.
	 *
	 * @return void
	 */
	public static function reset_cache() {
		self::$cache      = array();
		self::$meta_cache = array();
	}

	// ----- Internals ---------------------------------------------------

	/**
	 * @param string $key Key.
	 * @return array<string, mixed>|null
	 */
	private static function meta_for_key( $key ) {
		if ( array_key_exists( $key, self::$meta_cache ) ) {
			return self::$meta_cache[ $key ];
		}
		$meta = null;
		if ( '' !== $key && class_exists( 'RWGO_Experiment_Repository', false ) ) {
			$post = RWGO_Experiment_Repository::find_by_experiment_key( $key );
			if ( $post instanceof \WP_Post ) {
				$raw = get_post_meta( $post->ID, self::META, true );
				// Anything stored but not readable fails closed in state().
				$meta = ( '' === $raw || false === $raw ) ? null : $raw;
			}
		}
		self::$meta_cache[ $key ] = $meta;
		return $meta;
	}

	/**
	 * Every experiment post, any status (trash included), with its key.
	 *
	 * @return list<array{id:int, key:string, sitewide:bool}>
	 */
	private static function experiments() {
		$out = array();
		if ( ! class_exists( 'RWGO_Experiment_CPT', false ) ) {
			return $out;
		}
		$ids = get_posts(
			array(
				'post_type'        => RWGO_Experiment_CPT::POST_TYPE,
				'post_status'      => 'any',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		$trash = get_posts(
			array(
				'post_type'        => RWGO_Experiment_CPT::POST_TYPE,
				'post_status'      => 'trash',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		foreach ( array_unique( array_merge( (array) $ids, (array) $trash ) ) as $id ) {
			$cfg = RWGO_Experiment_Repository::get_config( (int) $id );
			$key = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
			if ( '' === $key ) {
				continue;
			}
			$out[] = array(
				'id'       => (int) $id,
				'key'      => $key,
				'sitewide' => class_exists( 'RWGO_Sitewide', false ) && RWGO_Sitewide::is_sitewide_config( $cfg ),
			);
		}
		return $out;
	}

	/**
	 * First and last event time per experiment key.
	 *
	 * @return array<string, array{first:string, last:string}>
	 */
	private static function event_windows() {
		global $wpdb;
		if ( ! class_exists( 'RWGO_Event_Store', false ) ) {
			return array();
		}
		$table = RWGO_Event_Store::table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- own table, no input.
		$rows = $wpdb->get_results( "SELECT experiment_key, MIN(created_at_gmt) AS f, MAX(created_at_gmt) AS l FROM {$table} WHERE experiment_key <> '' GROUP BY experiment_key", ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$k = sanitize_key( (string) ( $r['experiment_key'] ?? '' ) );
			if ( '' !== $k && self::is_datetime( $r['f'] ?? '' ) && self::is_datetime( $r['l'] ?? '' ) ) {
				$out[ $k ] = array( 'first' => (string) $r['f'], 'last' => (string) $r['l'] );
			}
		}
		return $out;
	}

	/**
	 * @param string $first    First event.
	 * @param string $last     Last event.
	 * @param string $patch_at Upper bound.
	 * @return array{start:string, end:string}
	 */
	private static function pad( $first, $last, $patch_at ) {
		$end = self::shift( $last, self::PAD_SECONDS );
		return array(
			'start' => self::shift( $first, -self::PAD_SECONDS ),
			'end'   => $end > $patch_at ? (string) $patch_at : $end,
		);
	}

	/**
	 * @param string $dt      GMT datetime.
	 * @param int    $seconds Offset.
	 * @return string
	 */
	private static function shift( $dt, $seconds ) {
		return gmdate( 'Y-m-d H:i:s', (int) strtotime( $dt . ' UTC' ) + (int) $seconds );
	}

	/**
	 * Half-open overlap.
	 *
	 * @param array{start:string, end:string} $a A.
	 * @param array{start:string, end:string} $b B.
	 * @return bool
	 */
	private static function overlaps( array $a, array $b ) {
		return $a['start'] < $b['end'] && $b['start'] < $a['end'];
	}

	/**
	 * @param list<array{start:string, end:string}> $periods Periods.
	 * @return list<array{start:string, end:string}>
	 */
	private static function merge( array $periods ) {
		usort(
			$periods,
			static function ( $a, $b ) {
				return strcmp( $a['start'], $b['start'] );
			}
		);
		$out = array();
		foreach ( $periods as $p ) {
			$n = count( $out );
			if ( $n > 0 && $p['start'] <= $out[ $n - 1 ]['end'] ) {
				$out[ $n - 1 ]['end'] = max( $out[ $n - 1 ]['end'], $p['end'] );
				continue;
			}
			$out[] = $p;
		}
		return $out;
	}

	/**
	 * @param mixed $v Value.
	 * @return bool
	 */
	private static function is_datetime( $v ) {
		return is_string( $v ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v );
	}
}
