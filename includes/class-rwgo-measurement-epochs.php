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
	const PAD_SECONDS     = DAY_IN_SECONDS;

	/**
	 * Per-request cache of periods by experiment key.
	 *
	 * @var array<string, list<array{start:string, end:string}>>
	 */
	private static $cache = array();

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
		$done = get_option( self::ASSESSED_OPTION, array() );
		if ( is_array( $done ) && ! empty( $done['assessed_at'] ) ) {
			return;
		}
		self::assess_all( gmdate( 'Y-m-d H:i:s' ) );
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
		self::$cache = array();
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
				'epoch_start' => '',
				'unreliable'  => array(),
			);
		}
		return array(
			'schema'      => self::SCHEMA,
			'status'      => 'partial',
			'reason'      => 'sitewide_overlap',
			'epoch_start' => (string) $patch_at,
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
		if ( isset( self::$cache[ $key ] ) ) {
			return self::$cache[ $key ];
		}
		$out  = array();
		$meta = self::meta_for_key( $key );
		if ( is_array( $meta ) && ! empty( $meta['unreliable'] ) && is_array( $meta['unreliable'] ) ) {
			foreach ( $meta['unreliable'] as $p ) {
				if ( is_array( $p ) && self::is_datetime( $p['start'] ?? '' ) && self::is_datetime( $p['end'] ?? '' ) ) {
					$out[] = array( 'start' => (string) $p['start'], 'end' => (string) $p['end'] );
				}
			}
		}
		self::$cache[ $key ] = $out;
		return $out;
	}

	/**
	 * Integrity summary for reports and the AI/Cloud snapshot.
	 *
	 * @param string $experiment_key Key.
	 * @return array{status:string, reason:string, epoch_start:string, unreliable:list<array{start:string,end:string}>, notice:string}
	 */
	public static function summary( $experiment_key ) {
		$meta   = self::meta_for_key( sanitize_key( (string) $experiment_key ) );
		$status = is_array( $meta ) && isset( $meta['status'] ) ? (string) $meta['status'] : 'valid';
		$out    = array(
			'status'      => $status,
			'reason'      => is_array( $meta ) && isset( $meta['reason'] ) ? (string) $meta['reason'] : '',
			'epoch_start' => is_array( $meta ) && isset( $meta['epoch_start'] ) ? (string) $meta['epoch_start'] : '',
			'unreliable'  => self::unreliable_periods( $experiment_key ),
			'notice'      => '',
		);
		if ( 'partial' === $status ) {
			$out['notice'] = __( 'Some earlier results for this test were measured while a site-wide test was running, which could switch this test off without the report knowing. Those periods are kept but left out of the winner calculation.', 'reactwoo-geo-optimise' );
		} elseif ( 'restart' === $status ) {
			/* translators: %s: date measurement restarted (UTC). */
			$out['notice'] = sprintf( __( 'Results before %s could not be confirmed as reliable, so measurement restarted then. Earlier data is kept but not used to pick a winner.', 'reactwoo-geo-optimise' ), substr( $out['epoch_start'], 0, 10 ) );
		}
		return $out;
	}

	/**
	 * @param string $experiment_key Key.
	 * @return bool
	 */
	public static function has_unreliable( $experiment_key ) {
		return array() !== self::unreliable_periods( $experiment_key );
	}

	/**
	 * Tests only.
	 *
	 * @return void
	 */
	public static function reset_cache() {
		self::$cache = array();
	}

	// ----- Internals ---------------------------------------------------

	/**
	 * @param string $key Key.
	 * @return array<string, mixed>|null
	 */
	private static function meta_for_key( $key ) {
		if ( '' === $key || ! class_exists( 'RWGO_Experiment_Repository', false ) ) {
			return null;
		}
		$post = RWGO_Experiment_Repository::find_by_experiment_key( $key );
		if ( ! $post instanceof \WP_Post ) {
			return null;
		}
		$meta = get_post_meta( $post->ID, self::META, true );
		return is_array( $meta ) ? $meta : null;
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
