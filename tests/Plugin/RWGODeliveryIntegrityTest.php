<?php
/**
 * D1 measurement integrity: delivery decisions, the signed delivery cookie and
 * classification of unreliable history. No WordPress request is required.
 *
 * @package ReactWoo_Geo_Optimise
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-sitewide.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-assignment.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-experiment-service.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-delivery.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-measurement-epochs.php';

/**
 * @covers RWGO_Delivery
 * @covers RWGO_Measurement_Epochs
 */
class RWGODeliveryIntegrityTest extends PHPUnit\Framework\TestCase {

	/** @var array<string, mixed> */
	private $cfg = array(
		'experiment_key' => 'exp_home',
		'status'         => 'active',
		'source_page_id' => 10,
		'variants'       => array(
			array( 'variant_id' => 'control', 'page_id' => 10 ),
			array( 'variant_id' => 'var_b', 'page_id' => 11 ),
		),
	);

	protected function setUp(): void {
		$_COOKIE = array();
		$_GET    = array();
		// P22-6: these are unpaid-plan (no stacking) cases; never inherit
		// another test file's stacking filter.
		unset( $GLOBALS['rwga_test_filters']['rwgo_stacking_allowed'] );
		unset( $GLOBALS['rwga_test_options']['rwgo_settings'] ); // No licence key: unpaid plan.
		RWGO_Delivery::reset();
		$this->set_sitewide_handled( false );
	}

	protected function tearDown(): void {
		// PHPUnit runs every case in the same worker. A case ending with a
		// handled site-wide request must not suppress the next test class.
		$this->set_sitewide_handled( false );
		RWGO_Delivery::reset();
		$_COOKIE = array();
		$_GET    = array();
	}

	private function set_sitewide_handled( bool $on ): void {
		$p = new ReflectionProperty( 'RWGO_Sitewide', 'handled' );
		$p->setAccessible( true );
		$p->setValue( null, $on );
	}

	private function assign( string $arm ): void {
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'exp_home' => $arm ) );
	}

	public function test_rendered_arm_follows_the_page_not_the_cookie(): void {
		$this->assertSame( 'control', RWGO_Delivery::rendered_arm( $this->cfg, 10 ) );
		$this->assertSame( 'var_b', RWGO_Delivery::rendered_arm( $this->cfg, 11 ) );
		$this->assertSame( '', RWGO_Delivery::rendered_arm( $this->cfg, 99 ) );
	}

	public function test_assignment_lookup_is_read_only(): void {
		$this->assertSame( '', RWGO_Delivery::assigned_arm( $this->cfg ) );
		$this->assertArrayNotHasKey( RWGO_Assignment::COOKIE, $_COOKIE, 'looking up an assignment must never create one' );
		$this->assign( 'var_b' );
		$this->assertSame( 'var_b', RWGO_Delivery::assigned_arm( $this->cfg ) );
		$this->assign( 'nonsense' );
		$this->assertSame( '', RWGO_Delivery::assigned_arm( $this->cfg ) );
	}

	public function test_matching_assignment_on_its_page_is_delivered(): void {
		$this->assign( 'control' );
		$r = RWGO_Delivery::resolve( $this->cfg, 10 );
		$this->assertTrue( $r['delivered'] );
		$this->assertSame( 'control', $r['arm'] );

		RWGO_Delivery::reset();
		$this->assign( 'var_b' );
		$r = RWGO_Delivery::resolve( $this->cfg, 11 );
		$this->assertTrue( $r['delivered'] );
		$this->assertSame( 'var_b', $r['arm'] );
	}

	public function test_d1_sitewide_handled_request_delivers_nothing(): void {
		// The defect: variant-B visitor on the original page while a site-wide
		// header/footer test handles the request. Before 0.5.15 this counted as B.
		$this->assign( 'var_b' );
		$this->set_sitewide_handled( true );
		$r = RWGO_Delivery::resolve( $this->cfg, 10 );
		$this->assertFalse( $r['delivered'] );
		$this->assertSame( 'sitewide_handled', $r['reason'] );

		RWGO_Delivery::reset();
		$this->assign( 'control' );
		$r = RWGO_Delivery::resolve( $this->cfg, 10 );
		$this->assertFalse( $r['delivered'], 'control is not counted either, or the report would only collect one arm' );
	}

	public function test_arm_mismatch_and_unassigned_deliver_nothing(): void {
		$this->assign( 'var_b' );
		$r = RWGO_Delivery::resolve( $this->cfg, 10 );
		$this->assertFalse( $r['delivered'], 'assigned B but shown control (e.g. a cached page without the redirect)' );
		$this->assertSame( 'arm_mismatch', $r['reason'] );

		RWGO_Delivery::reset();
		$_COOKIE = array();
		$r = RWGO_Delivery::resolve( $this->cfg, 11 );
		$this->assertFalse( $r['delivered'], 'a direct visit to the variant URL without an assignment' );
		$this->assertSame( 'unassigned', $r['reason'] );

		RWGO_Delivery::reset();
		$this->assign( 'control' );
		$this->assertSame( 'not_an_arm_page', RWGO_Delivery::resolve( $this->cfg, 99 )['reason'] );
	}

	public function test_sitewide_configs_are_never_page_deliveries(): void {
		$this->assign( 'control' );
		$cfg              = $this->cfg;
		$cfg['test_type'] = 'sitewide';
		$this->assertSame( 'sitewide_config', RWGO_Delivery::resolve( $cfg, 10 )['reason'] );
	}

	public function test_delivery_cookie_round_trip_and_tamper(): void {
		$this->assign( 'var_b' );
		$this->assertTrue( RWGO_Delivery::resolve( $this->cfg, 11 )['delivered'] );
		$this->assertSame( 'var_b', RWGO_Delivery::delivered_arm( 'exp_home' ) );
		$signed = $_COOKIE[ RWGO_Delivery::COOKIE ];

		// A later request reads it back from the cookie alone.
		RWGO_Delivery::reset();
		$_COOKIE = array( RWGO_Delivery::COOKIE => $signed );
		$this->assertSame( 'var_b', RWGO_Delivery::delivered_arm( 'exp_home' ) );

		// Changing the payload without the signature is ignored.
		RWGO_Delivery::reset();
		list( $payload, $sig ) = explode( '.', $signed, 2 );
		$forged  = rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'exp_home' => 'control' ) ) ), '+/', '-_' ), '=' );
		$_COOKIE = array( RWGO_Delivery::COOKIE => $forged . '.' . $sig );
		$this->assertSame( '', RWGO_Delivery::delivered_arm( 'exp_home' ) );
		unset( $payload );
	}

	public function test_undelivered_request_does_not_write_the_cookie(): void {
		$this->assign( 'var_b' );
		$this->set_sitewide_handled( true );
		RWGO_Delivery::resolve( $this->cfg, 10 );
		$this->assertArrayNotHasKey( RWGO_Delivery::COOKIE, $_COOKIE );
		$this->assertSame( '', RWGO_Delivery::delivered_arm( 'exp_home' ), 'a conversion for this test will be refused' );
	}

	public function test_history_valid_when_no_sitewide_overlap(): void {
		$r = RWGO_Measurement_Epochs::classify(
			array( 'start' => '2026-10-01 00:00:00', 'end' => '2026-11-01 00:00:00' ),
			array( array( 'start' => '2026-11-05 00:00:00', 'end' => '2026-12-01 00:00:00' ) ),
			array(),
			'2026-12-24 00:00:00'
		);
		$this->assertSame( 'valid', $r['status'] );
		$this->assertSame( array(), $r['unreliable'] );
	}

	public function test_history_partial_flags_only_the_overlap(): void {
		$r = RWGO_Measurement_Epochs::classify(
			array( 'start' => '2026-10-01 00:00:00', 'end' => '2026-12-20 00:00:00' ),
			array(
				array( 'start' => '2026-11-01 00:00:00', 'end' => '2026-11-10 00:00:00' ),
				array( 'start' => '2026-11-09 00:00:00', 'end' => '2026-11-15 00:00:00' ),
			),
			array(),
			'2026-12-24 00:00:00'
		);
		$this->assertSame( 'partial', $r['status'] );
		$this->assertSame( array( array( 'start' => '2026-11-01 00:00:00', 'end' => '2026-11-15 00:00:00' ) ), $r['unreliable'], 'overlapping site-wide periods merge' );
	}

	public function test_history_restarts_when_validity_cannot_be_established(): void {
		$r = RWGO_Measurement_Epochs::classify(
			array( 'start' => '2026-10-01 00:00:00', 'end' => '2026-12-20 00:00:00' ),
			array(),
			array( array( 'start' => '2026-12-01 00:00:00', 'end' => '2026-12-05 00:00:00' ) ),
			'2026-12-24 09:00:00'
		);
		$this->assertSame( 'restart', $r['status'] );
		$this->assertSame( '2026-12-24 09:00:00', $r['epoch_start'] );
		$this->assertSame( '2026-12-24 09:00:00', $r['unreliable'][0]['end'], 'everything before the patch is left out of winners' );
	}

	public function test_unknown_events_that_do_not_overlap_leave_history_valid(): void {
		$r = RWGO_Measurement_Epochs::classify(
			array( 'start' => '2026-10-01 00:00:00', 'end' => '2026-10-20 00:00:00' ),
			array(),
			array( array( 'start' => '2026-12-01 00:00:00', 'end' => '2026-12-05 00:00:00' ) ),
			'2026-12-24 09:00:00'
		);
		$this->assertSame( 'valid', $r['status'] );
	}

	public function test_unpublished_variant_b_is_never_delivered(): void {
		$GLOBALS['rwgo_test_post_status'][11] = 'draft';
		try {
			$cfg = array(
				'experiment_key' => 'exp_draft',
				'status'         => 'active',
				'source_page_id' => 10,
				'variants'       => array(
					array( 'variant_id' => 'control', 'page_id' => 10 ),
					array( 'variant_id' => 'var_b', 'page_id' => 11 ),
				),
			);
			$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'exp_draft' => 'var_b' ) );
			$r = RWGO_Delivery::resolve( $cfg, 11 );
			$this->assertFalse( $r['delivered'] );
			$this->assertSame( 'variant_not_routable', $r['reason'] );
		} finally {
			unset( $GLOBALS['rwgo_test_post_status'][11] );
		}
	}
}
