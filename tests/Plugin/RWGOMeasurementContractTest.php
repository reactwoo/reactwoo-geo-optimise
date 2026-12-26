<?php
/**
 * rwgo.measurement/v1 contract: shared fixtures, fail-closed states, interval
 * semantics, epochs and delivery-cookie invalidation. See
 * docs/MEASUREMENT-CONTRACT.md and docs/contracts/.
 *
 * @package ReactWoo_Geo_Optimise
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-sitewide.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-assignment.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-experiment-service.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-delivery.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-measurement-epochs.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-exposure.php';

/**
 * @covers RWGO_Measurement_Epochs
 * @covers RWGO_Delivery
 */
class RWGOMeasurementContractTest extends PHPUnit\Framework\TestCase {

	private const COMPUTED_AT = '2026-12-25 08:00:00';

	protected function setUp(): void {
		$_COOKIE = array();
		unset( $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] );
		RWGO_Delivery::reset();
		RWGO_Measurement_Epochs::reset_cache();
		$GLOBALS['rwga_test_options'][ RWGO_Measurement_Epochs::ASSESSED_OPTION ] = array( 'assessed_at' => '2026-12-24 09:00:00' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['rwga_test_options'][ RWGO_Measurement_Epochs::ASSESSED_OPTION ], $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] );
		RWGO_Measurement_Epochs::reset_cache();
	}

	/**
	 * Put stored meta for a key into the per-request cache (no WP_Query here).
	 *
	 * @param string $key  Key.
	 * @param mixed  $meta Meta.
	 */
	private function store( string $key, $meta ): void {
		$p     = new ReflectionProperty( 'RWGO_Measurement_Epochs', 'meta_cache' );
		$p->setAccessible( true );
		$cache = (array) $p->getValue();
		$cache[ $key ] = $meta;
		$p->setValue( null, $cache );
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public function fixtures(): array {
		$out = array();
		foreach ( glob( dirname( __DIR__, 2 ) . '/docs/contracts/measurement/*.json' ) as $f ) {
			$out[ basename( $f, '.json' ) ] = array( $f );
		}
		return $out;
	}

	public function test_every_shared_fixture_is_reproduced_exactly(): void {
		$files = $this->fixtures();
		$this->assertSame( array( 'malformed', 'missing', 'missing-record', 'new-epoch', 'partial', 'restart', 'valid' ), $this->sorted( array_keys( $files ) ) );
		foreach ( $files as $name => $args ) {
			$doc   = json_decode( (string) file_get_contents( $args[0] ), true );
			$state = RWGO_Measurement_Epochs::state( (bool) $doc['input']['assessed'], $doc['input']['stored_meta'], false );
			$agg   = $doc['measurement']['aggregates']['by_variant'] ?? array( 'control' => array( 'exposures' => 1200, 'conversions' => 84 ), 'var_b' => array( 'exposures' => 1188, 'conversions' => 97 ) );
			$row   = RWGO_Measurement_Epochs::contract_row( $state, $agg, self::COMPUTED_AT );
			$this->assertSame( $doc['measurement'], $row, "fixture {$name}" );
		}
	}

	/**
	 * @param list<string> $a List.
	 * @return list<string>
	 */
	private function sorted( array $a ): array {
		sort( $a );
		return $a;
	}

	public function test_unassessed_and_malformed_fail_closed_without_aggregates(): void {
		$agg = array( 'control' => array( 'exposures' => 5, 'conversions' => 1 ) );
		foreach ( array(
			'unassessed' => array( false, null ),
			'unknown'    => array( true, 'not-an-array' ),
		) as $status => $in ) {
			$row = RWGO_Measurement_Epochs::contract_row( RWGO_Measurement_Epochs::state( $in[0], $in[1] ), $agg, self::COMPUTED_AT );
			$this->assertSame( $status, $row['status'] );
			$this->assertFalse( $row['eligible'] );
			$this->assertNull( $row['aggregates'], 'consumers must not receive counts they could mistake for valid ones' );
		}
	}

	public function test_malformed_variants_are_each_rejected(): void {
		$bad = array(
			array( 'status' => 'weird' ),
			array( 'status' => 'valid', 'epoch' => 0 ),
			array( 'status' => 'valid', 'epoch' => '1' ),
			array( 'status' => 'partial', 'unreliable' => array() ),
			array( 'status' => 'partial', 'unreliable' => array( array( 'start' => '2026-12-02 00:00:00', 'end' => '2026-12-01 00:00:00' ) ) ),
			array( 'status' => 'restart', 'epoch' => 2 ),
			array( 'status' => 'valid', 'unreliable' => 'x' ),
		);
		foreach ( $bad as $i => $meta ) {
			$this->assertSame( 'unknown', RWGO_Measurement_Epochs::state( true, $meta )['status'], "case {$i}" );
		}
		$missing = RWGO_Measurement_Epochs::state( true, null );
		$this->assertSame( 'unassessed', $missing['status'], 'S21-4: an assessed site does not make a test without a record reliable' );
		$this->assertSame( 'missing_record', $missing['reason'] );
		$this->assertTrue( $missing['fail_closed'] );
	}

	public function test_exclusion_is_half_open_and_honours_valid_since(): void {
		$this->store(
			'exp_a',
			array(
				'status'      => 'partial',
				'epoch'       => 2,
				'epoch_start' => '2026-12-10 00:00:00',
				'valid_since' => '2026-12-10 00:00:00',
				'unreliable'  => array( array( 'start' => '2026-12-12 00:00:00', 'end' => '2026-12-13 00:00:00' ) ),
			)
		);
		$x = RWGO_Measurement_Epochs::exclusion_sql( 'exp_a' );
		$this->assertSame( ' AND created_at_gmt >= %s AND NOT (created_at_gmt >= %s AND created_at_gmt < %s)', $x['sql'] );
		$this->assertSame( array( '2026-12-10 00:00:00', '2026-12-12 00:00:00', '2026-12-13 00:00:00' ), $x['args'] );

		// Mirror the SQL in PHP to pin boundary behaviour.
		$counts = static function ( string $t ) use ( $x ): bool {
			list( $since, $s, $e ) = $x['args'];
			return $t >= $since && ! ( $t >= $s && $t < $e );
		};
		$this->assertFalse( $counts( '2026-12-09 23:59:59' ) );
		$this->assertTrue( $counts( '2026-12-10 00:00:00' ), 'valid_since is inclusive' );
		$this->assertFalse( $counts( '2026-12-12 00:00:00' ), 'period start is inclusive' );
		$this->assertTrue( $counts( '2026-12-13 00:00:00' ), 'period end is exclusive' );
	}

	public function test_fail_closed_states_exclude_everything(): void {
		$this->store( 'exp_bad', array( 'status' => 'nope' ) );
		$this->assertSame( ' AND 1 = 0', RWGO_Measurement_Epochs::exclusion_sql( 'exp_bad' )['sql'] );
		unset( $GLOBALS['rwga_test_options'][ RWGO_Measurement_Epochs::ASSESSED_OPTION ] );
		RWGO_Measurement_Epochs::reset_cache();
		$this->assertSame( ' AND 1 = 0', RWGO_Measurement_Epochs::exclusion_sql( 'exp_clean' )['sql'] );
		$this->assertTrue( RWGO_Measurement_Epochs::has_unreliable( 'exp_clean' ) );
	}

	public function test_revision_changes_with_epoch_and_periods_but_not_with_counts(): void {
		$a = RWGO_Measurement_Epochs::state( true, array( 'status' => 'valid', 'epoch' => 1 ) );
		$b = RWGO_Measurement_Epochs::state( true, array( 'status' => 'valid', 'epoch' => 2, 'epoch_start' => '2026-12-20 00:00:00', 'valid_since' => '2026-12-20 00:00:00' ) );
		$c = RWGO_Measurement_Epochs::state( true, array( 'status' => 'partial', 'epoch' => 1, 'unreliable' => array( array( 'start' => '2026-12-01 00:00:00', 'end' => '2026-12-02 00:00:00' ) ) ) );
		$this->assertNotSame( $a['revision'], $b['revision'] );
		$this->assertNotSame( $a['revision'], $c['revision'] );
		$r1 = RWGO_Measurement_Epochs::contract_row( $a, array( 'control' => array( 'exposures' => 1, 'conversions' => 0 ) ), self::COMPUTED_AT );
		$r2 = RWGO_Measurement_Epochs::contract_row( $a, array( 'control' => array( 'exposures' => 9, 'conversions' => 3 ) ), '2026-12-26 00:00:00' );
		$this->assertSame( $r1['revision'], $r2['revision'] );
		$this->assertSame( $r1['revision'], $r1['aggregates']['provenance']['revision'] );
		$this->assertSame( 1, $r1['aggregates']['provenance']['epoch'] );
	}

	public function test_stale_delivery_cookie_stops_attributing_after_epoch_change(): void {
		$cfg = array(
			'experiment_key' => 'exp_home',
			'status'         => 'active',
			'source_page_id' => 10,
			'variants'       => array(
				array( 'variant_id' => 'control', 'page_id' => 10 ),
				array( 'variant_id' => 'var_b', 'page_id' => 11 ),
			),
		);
		$this->store( 'exp_home', array( 'status' => 'valid', 'epoch' => 1 ) );
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'exp_home' => 'var_b' ) );
		$this->assertTrue( RWGO_Delivery::resolve( $cfg, 11 )['delivered'] );
		$signed = $_COOKIE[ RWGO_Delivery::COOKIE ];

		// Epoch moves on (restart or allocation change); the old cookie arrives.
		RWGO_Delivery::reset();
		RWGO_Measurement_Epochs::reset_cache();
		$this->store( 'exp_home', array( 'status' => 'valid', 'epoch' => 2, 'epoch_start' => '2026-12-25 00:00:00', 'valid_since' => '2026-12-25 00:00:00' ) );
		$_COOKIE = array(
			RWGO_Delivery::COOKIE   => $signed,
			RWGO_Assignment::COOKIE => wp_json_encode( array( 'exp_home' => 'var_b' ) ),
		);
		$this->assertSame( '', RWGO_Delivery::delivered_arm( 'exp_home' ), 'a delivery from epoch 1 must not credit epoch 2' );

		// Re-delivery in the new epoch restores attribution.
		$this->assertTrue( RWGO_Delivery::resolve( $cfg, 11 )['delivered'] );
		$this->assertSame( 'var_b', RWGO_Delivery::delivered_arm( 'exp_home' ) );
		$this->assertNotSame( $signed, $_COOKIE[ RWGO_Delivery::COOKIE ] );
	}

	public function test_legacy_cookie_without_epoch_is_not_trusted(): void {
		// Old 0.5.15 pre-release format: plain arm strings.
		$payload = rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'exp_home' => 'var_b' ) ) ), '+/', '-_' ), '=' );
		$m       = new ReflectionMethod( 'RWGO_Delivery', 'sign' );
		$m->setAccessible( true );
		$_COOKIE = array( RWGO_Delivery::COOKIE => $payload . '.' . $m->invoke( null, $payload ) );
		$this->assertSame( '', RWGO_Delivery::delivered_arm( 'exp_home' ) );
	}

	public function test_s21_4_missing_record_on_an_assessed_site_fails_closed(): void {
		// Assessed site (setUp), but no record stored for this experiment.
		$state = RWGO_Measurement_Epochs::summary( 'exp_without_record' );
		$this->assertSame( 'unassessed', $state['status'] );
		$this->assertTrue( $state['fail_closed'] );
		$this->assertSame( ' AND 1 = 0', RWGO_Measurement_Epochs::exclusion_sql( 'exp_without_record' )['sql'], 'no counts' );
		$row = RWGO_Measurement_Epochs::contract_row( $state, array( 'control' => array( 'exposures' => 500, 'conversions' => 50 ) ), self::COMPUTED_AT );
		$this->assertFalse( $row['eligible'] );
		$this->assertNull( $row['aggregates'], 'Cloud gets no counts it could mistake for valid ones' );
		$this->assertStringContainsString( 'no measurement record', $state['notice'] );
	}

	public function test_s21_4_initial_records_are_explicit_and_conservative(): void {
		$assessed = '2026-12-24 09:00:00';
		$now      = '2026-12-25 10:00:00';

		$none = RWGO_Measurement_Epochs::initial_record( null, $assessed, $now );
		$this->assertSame( array( 'valid', 'initialised_no_history', 1, $now ), array( $none['status'], $none['reason'], $none['epoch'], $none['valid_since'] ) );

		$after = RWGO_Measurement_Epochs::initial_record( '2026-12-24 12:00:00', $assessed, $now );
		$this->assertSame( array( 'valid', 'initialised_after_assessment', 1, $assessed ), array( $after['status'], $after['reason'], $after['epoch'], $after['valid_since'] ), 'all data recorded under 0.5.15 counting' );

		$older = RWGO_Measurement_Epochs::initial_record( '2026-11-01 00:00:00', $assessed, $now );
		$this->assertSame( array( 'restart', 'history_unverified', 2, $now ), array( $older['status'], $older['reason'], $older['epoch'], $older['valid_since'] ) );

		foreach ( array( $none, $after, $older ) as $rec ) {
			$state = RWGO_Measurement_Epochs::state( true, $rec );
			$this->assertFalse( $state['fail_closed'], 'every initial record parses as a usable state' );
		}
		$restart = RWGO_Measurement_Epochs::state( true, $older );
		$this->assertSame( $now, $restart['valid_since'], 'history before the restart is excluded' );
	}

	/** @var array<string, mixed> */
	private $page_cfg = array(
		'experiment_key' => 'exp_home',
		'status'         => 'active',
		'source_page_id' => 10,
		'variants'       => array(
			array( 'variant_id' => 'control', 'page_id' => 10 ),
			array( 'variant_id' => 'var_b', 'page_id' => 11 ),
		),
	);

	private function sitewide_handles( int $page_id ): void {
		$GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] = array(
			'test_type'      => 'sitewide',
			'status'         => 'active',
			'experiment_key' => 'sw1',
			'page_map'       => array( array( 'source_page_id' => $page_id, 'variant_page_id' => 900 + $page_id ) ),
		);
	}

	public function test_p21_1_earlier_delivery_is_not_credited_while_suppressed(): void {
		$this->store( 'exp_home', array( 'status' => 'valid', 'epoch' => 1 ) );
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'exp_home' => 'var_b' ) );
		$this->assertTrue( RWGO_Delivery::resolve( $this->page_cfg, 11 )['delivered'] );
		$this->assertFalse( RWGO_Delivery::currently_suppressed( $this->page_cfg, 'var_b' ) );

		// Returning visitor, cookie intact, but a site-wide test now owns page 11.
		$this->sitewide_handles( 11 );
		$this->assertSame( 'var_b', RWGO_Delivery::delivered_arm( 'exp_home' ), 'the cookie alone still names the arm' );
		$this->assertTrue( RWGO_Delivery::currently_suppressed( $this->page_cfg, 'var_b' ) );
		$this->assertFalse( RWGO_WooCommerce_Goals_Probe::attributable( $this->page_cfg, 'var_b' ), 'server-side conversions follow the same rule' );

		// Control's page is not taken over, so control is not suppressed.
		$this->assertFalse( RWGO_Delivery::currently_suppressed( $this->page_cfg, 'control' ) );
	}

	public function test_woocommerce_conversions_need_a_delivery_not_an_assignment(): void {
		$this->store( 'exp_home', array( 'status' => 'valid', 'epoch' => 1 ) );
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'exp_home' => 'var_b' ) );
		$this->assertFalse( RWGO_WooCommerce_Goals_Probe::attributable( $this->page_cfg, 'var_b' ), 'assigned but never shown' );
		RWGO_Delivery::resolve( $this->page_cfg, 11 );
		$this->assertTrue( RWGO_WooCommerce_Goals_Probe::attributable( $this->page_cfg, 'var_b' ) );
		$this->assertFalse( RWGO_WooCommerce_Goals_Probe::attributable( $this->page_cfg, 'control' ) );
	}

	public function test_o1_visitors_with_the_same_assignment_get_distinct_exposure_ids(): void {
		$same = wp_json_encode( array( 'exp_home' => 'var_b' ) );
		$ids  = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$_COOKIE = array(
				RWGO_Assignment::COOKIE        => $same,
				RWGO_Exposure::VISITOR_COOKIE => bin2hex( random_bytes( 16 ) ),
			);
			$ids[] = RWGO_Exposure::instance_id( 'exp_home', 'var_b', RWGO_Exposure::session_hash() );
		}
		$this->assertCount( 40, array_unique( $ids ), '40 browsers sharing one assignment map are 40 exposures' );

		// The same browser keeps its id across requests.
		$first = RWGO_Exposure::session_hash();
		$this->assertSame( $first, RWGO_Exposure::session_hash() );

		// The assignment map is never the identity: without a visitor id the
		// hash does not equal a hash of the shared map.
		$_COOKIE = array( RWGO_Assignment::COOKIE => $same );
		$this->assertNotSame( substr( hash( 'sha256', (string) $same ), 0, 32 ), RWGO_Exposure::session_hash() );

		// A malformed visitor cookie is ignored, not trusted as an id.
		$_COOKIE = array( RWGO_Exposure::VISITOR_COOKIE => 'x' );
		$id      = RWGO_Exposure::visitor_id();
		$this->assertNotSame( 'vid:x', $id );
		$this->assertMatchesRegularExpression( '/^(|vid:[a-f0-9]{32})$/', $id, 'either no id or a fresh valid one, never the malformed value' );
	}


	public function test_o1_restart_targets_page_tests_with_history_only(): void {
		$experiments = array(
			array( 'id' => 1, 'key' => 'exp_with_data', 'sitewide' => false ),
			array( 'id' => 2, 'key' => 'exp_no_data', 'sitewide' => false ),
			array( 'id' => 3, 'key' => 'sw_test', 'sitewide' => true ),
		);
		$windows     = array(
			'exp_with_data' => array( 'first' => '2026-10-01 00:00:00', 'last' => '2026-12-20 00:00:00' ),
			'sw_test'       => array( 'first' => '2026-11-01 00:00:00', 'last' => '2026-12-20 00:00:00' ),
		);
		$this->assertSame( array( 1 ), RWGO_Measurement_Epochs::o1_targets( $experiments, $windows ) );
	}

	public function test_o1_restart_state_counts_from_the_restart_and_explains_why(): void {
		$meta  = array( 'status' => 'valid', 'reason' => 'exposure_undercount', 'epoch' => 2, 'epoch_start' => '2026-12-25 06:00:00', 'valid_since' => '2026-12-25 06:00:00', 'unreliable' => array() );
		$state = RWGO_Measurement_Epochs::state( true, $meta, true );
		$this->assertSame( 2, $state['epoch'] );
		$this->assertSame( '2026-12-25 06:00:00', $state['valid_since'] );
		$this->assertStringContainsString( 'too low', $state['notice'] );
		$this->assertStringContainsString( '2026-12-25', $state['notice'] );
		$this->store( 'exp_o1', $meta );
		$this->assertSame( ' AND created_at_gmt >= %s', RWGO_Measurement_Epochs::exclusion_sql( 'exp_o1' )['sql'] );
		$this->assertTrue( RWGO_Measurement_Epochs::has_unreliable( 'exp_o1' ), 'winners use valid-period counts only' );
	}
}

/**
 * Exposes RWGO_WooCommerce_Goals::attributable() without loading WooCommerce.
 */
final class RWGO_WooCommerce_Goals_Probe {
	/**
	 * @param array<string, mixed> $cfg Config.
	 * @param string               $arm Arm.
	 * @return bool
	 */
	public static function attributable( array $cfg, $arm ) {
		if ( ! class_exists( 'RWGO_WooCommerce_Goals', false ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-woocommerce-goals.php';
		}
		return RWGO_WooCommerce_Goals::attributable( $cfg, $arm );
	}
}
