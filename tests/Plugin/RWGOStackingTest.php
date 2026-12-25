<?php
/**
 * RG-4: layers (allocation, exclusivity, stability, confirmation, epochs)
 * and stacking rules (which tests run together and why not).
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! function_exists( 'wp_rand' ) ) {
	/**
	 * @param int $min Min.
	 * @param int $max Max.
	 * @return int
	 */
	function wp_rand( $min = 0, $max = 0 ) { // phpcs:ignore
		return random_int( (int) $min, (int) $max );
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-sitewide.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-assignment.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-layers.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-stacking.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-delivery.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-measurement-epochs.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-theme-context.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-stacking-admin.php';

/**
 * @covers RWGO_Layers
 * @covers RWGO_Stacking
 */
class RWGOStackingTest extends PHPUnit\Framework\TestCase {

	protected function setUp(): void {
		$_COOKIE = array();
		RWGO_Assignment::reset_request_slots();
		RWGO_Delivery::reset();
		$this->sitewide_state( false, false );
		unset( $GLOBALS['rwga_test_filters']['rwgo_stacking_allowed'] );
		unset( $GLOBALS['rwga_test_options'][ RWGO_Layers::OPTION ], $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] );
	}

	protected function tearDown(): void {
		// P22-6: leave no stacking filter or site-wide state for other test files.
		unset( $GLOBALS['rwga_test_filters']['rwgo_stacking_allowed'] );
		unset( $GLOBALS['rwga_test_options'][ RWGO_Layers::OPTION ], $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] );
		$this->sitewide_state( false, false );
		RWGO_Delivery::reset();
	}

	private function layer( array $alloc, string $id = 'home' ): array {
		return array( 'id' => $id, 'label' => 'Home page', 'surface' => 'page:10', 'allocations' => $alloc );
	}

	private function page_test( string $key, int $source, int $variant, string $layer = '' ): array {
		return array(
			'experiment_key' => $key,
			'source_page_id' => $source,
			'layer'          => $layer,
			'variants'       => array(
				array( 'variant_id' => 'control', 'page_id' => $source ),
				array( 'variant_id' => 'var_b', 'page_id' => $variant ),
			),
		);
	}

	public function test_ranges_are_contiguous_and_slots_belong_to_exactly_one_test(): void {
		$l = RWGO_Layers::normalize( $this->layer( array( array( 'key' => 'a', 'share' => 50 ), array( 'key' => 'b', 'share' => 30 ) ) ) );
		$this->assertSame( array( 'a' => array( 'from' => 0, 'to' => 49 ), 'b' => array( 'from' => 50, 'to' => 79 ) ), RWGO_Layers::ranges( $l ) );
		$owners = array();
		for ( $slot = 0; $slot < 100; $slot++ ) {
			$owners[ RWGO_Layers::owner_of_slot( $l, $slot ) ][] = $slot;
		}
		$this->assertCount( 50, $owners['a'] );
		$this->assertCount( 30, $owners['b'] );
		$this->assertCount( 20, $owners[''], 'unallocated slots are a holdout' );
	}

	public function test_invalid_allocations_are_rejected(): void {
		foreach ( array(
			array( array( 'key' => 'a', 'share' => 60 ), array( 'key' => 'b', 'share' => 41 ) ),
			array( array( 'key' => 'a', 'share' => 0 ) ),
			array( array( 'key' => 'a', 'share' => 50 ), array( 'key' => 'a', 'share' => 10 ) ),
			array(),
		) as $i => $alloc ) {
			$this->assertNull( RWGO_Layers::normalize( $this->layer( $alloc ) ), "case {$i}" );
		}
	}

	public function test_suggestion_splits_evenly_and_sums_to_100(): void {
		$this->assertSame( array( array( 'key' => 'a', 'share' => 50 ), array( 'key' => 'b', 'share' => 50 ) ), RWGO_Layers::suggest( array( 'a', 'b' ) ) );
		$three = RWGO_Layers::suggest( array( 'a', 'b', 'c' ) );
		$this->assertSame( 100, array_sum( array_column( $three, 'share' ) ) );
	}

	public function test_saving_needs_explicit_confirmation(): void {
		$r = RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), false, 1, '2026-12-25 09:00:00' );
		$this->assertFalse( $r['ok'] );
		$this->assertSame( 'allocation_not_confirmed', $r['error'] );
		$this->assertNull( RWGO_Layers::get( 'home' ) );
		$r = RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), 'yes', 1, '2026-12-25 09:00:00' );
		$this->assertFalse( $r['ok'], 'truthy is not confirmation' );
	}

	public function test_allocation_changes_restart_measurement_and_bump_revision(): void {
		$r1 = RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$this->assertTrue( $r1['ok'] );
		$this->assertSame( 1, $r1['layer']['revision'] );
		$this->assertSame( array( 'a', 'b' ), $r1['restart'] );

		$same = RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), true, 1, '2026-12-25 10:00:00' );
		$this->assertSame( 1, $same['layer']['revision'] );
		$this->assertSame( array(), $same['restart'], 'reconfirming the same split restarts nothing' );

		$moved = RWGO_Layers::save( $this->layer( array( array( 'key' => 'a', 'share' => 70 ), array( 'key' => 'b', 'share' => 30 ) ) ), true, 2, '2026-12-25 11:00:00' );
		$this->assertSame( 2, $moved['layer']['revision'] );
		$this->assertSame( array( 'a', 'b' ), $moved['restart'] );
		$this->assertSame( 2, $moved['layer']['confirmed_by'] );
	}

	public function test_a_test_cannot_sit_in_two_layers(): void {
		RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$r = RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'b', 'c' ) ), 'other' ), true, 1, '2026-12-25 09:00:00' );
		$this->assertSame( 'test_in_other_layer', $r['error'] );
	}

	public function test_visitors_are_exclusive_stable_and_split_as_allocated(): void {
		RWGO_Layers::save( $this->layer( array( array( 'key' => 'a', 'share' => 50 ), array( 'key' => 'b', 'share' => 30 ) ) ), true, 1, '2026-12-25 09:00:00' );
		$a      = $this->page_test( 'a', 10, 11, 'home' );
		$b      = $this->page_test( 'b', 10, 12, 'home' );
		$counts = array( 'a' => 0, 'b' => 0, 'none' => 0, 'both' => 0 );
		// 2,000 returning visitors, each holding a stored slot.
		for ( $i = 0; $i < 2000; $i++ ) {
			RWGO_Assignment::reset_request_slots();
			$_COOKIE = array( RWGO_Assignment::COOKIE => wp_json_encode( array( '_l_home' => (string) ( $i % 100 ) ) ) );
			$in_a    = RWGO_Layers::visitor_in_test( $a );
			$in_b    = RWGO_Layers::visitor_in_test( $b );
			$this->assertSame( $in_a, RWGO_Layers::visitor_in_test( $a, false ), 'read-only check agrees' );
			$counts[ $in_a && $in_b ? 'both' : ( $in_a ? 'a' : ( $in_b ? 'b' : 'none' ) ) ]++;
		}
		$this->assertSame( 0, $counts['both'], 'never in two tests of one layer' );
		$this->assertSame( array( 'a' => 1000, 'b' => 600, 'none' => 400, 'both' => 0 ), $counts );
	}

	public function test_new_visitors_get_a_random_slot_kept_for_the_request(): void {
		RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$a    = $this->page_test( 'a', 10, 11, 'home' );
		$b    = $this->page_test( 'b', 10, 12, 'home' );
		$seen = array( 'a' => 0, 'b' => 0 );
		for ( $i = 0; $i < 2000; $i++ ) {
			RWGO_Assignment::reset_request_slots();
			$_COOKIE = array();
			$in_a    = RWGO_Layers::visitor_in_test( $a );
			$in_b    = RWGO_Layers::visitor_in_test( $b );
			$this->assertNotSame( $in_a, $in_b, 'exactly one of the two, with no holdout' );
			$this->assertSame( $in_a, RWGO_Layers::visitor_in_test( $a ), 'stable within the request' );
			++$seen[ $in_a ? 'a' : 'b' ];
		}
		$this->assertEqualsWithDelta( 1000, $seen['a'], 90, 'a 50/50 split, within 4 standard deviations' );
	}


	public function test_missing_layer_or_unallocated_test_fails_closed(): void {
		$this->assertFalse( RWGO_Layers::visitor_in_test( $this->page_test( 'a', 10, 11, 'ghost' ) ) );
		RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$this->assertFalse( RWGO_Layers::visitor_in_test( $this->page_test( 'zz', 10, 11, 'home' ) ) );
		$this->assertTrue( RWGO_Layers::visitor_in_test( $this->page_test( 'free', 20, 21 ) ), 'no layer: unchanged behaviour' );
	}

	public function test_read_only_check_never_assigns_a_slot(): void {
		RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$this->assertFalse( RWGO_Layers::visitor_in_test( $this->page_test( 'a', 10, 11, 'home' ), false ) );
		$this->assertArrayNotHasKey( RWGO_Assignment::COOKIE, $_COOKIE );
	}

	public function test_releasing_a_test_keeps_other_visitors_in_place(): void {
		RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$before = RWGO_Layers::ranges( RWGO_Layers::get( 'home' ) );
		RWGO_Layers::release( 'home', 'a' );
		$after = RWGO_Layers::ranges( RWGO_Layers::get( 'home' ) );
		$this->assertSame( $before['b'], $after['b'] );
		$this->assertArrayNotHasKey( 'a', $after );
		$this->assertSame( '', RWGO_Layers::owner_of_slot( RWGO_Layers::get( 'home' ), 10 ), 'freed range becomes holdout' );
	}

	public function test_layer_slots_are_hidden_from_the_public_assignment_map(): void {
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_x' => 'var_b', '_l_home' => '42' ) );
		$this->assertSame( array( 'rwgo_page_10_ab_x' => 'var_b' ), RWGO_Assignment::get_map() );
		$this->assertSame( 42, RWGO_Assignment::layer_slot( 'home', false ) );
	}

	public function test_rules_for_every_combination(): void {
		$layers = array( 'home' => RWGO_Layers::normalize( $this->layer( RWGO_Layers::suggest( array( 'a', 'b' ) ) ) ) );
		$s      = static function ( array $cfg ) {
			return RWGO_Stacking::surfaces( $cfg );
		};
		$hf     = array( 'kind' => 'sitewide', 'key' => 'sw', 'header_footer' => true, 'pages' => array(), 'source' => 0, 'layer' => '' );
		$map    = array( 'kind' => 'sitewide', 'key' => 'sw', 'header_footer' => false, 'pages' => array( 10, 99 ), 'source' => 0, 'layer' => '' );

		$cases = array(
			'different pages'          => array( $s( $this->page_test( 'a', 10, 11 ) ), $s( $this->page_test( 'c', 20, 21 ) ), true, null ),
			'header/footer, paid'      => array( $s( $this->page_test( 'a', 10, 11 ) ), $hf, true, 'stacked_with_header_footer' ),
			'header/footer, unpaid'    => array( $s( $this->page_test( 'a', 10, 11 ) ), $hf, false, 'paused_by_sitewide' ),
			'site-wide body overlap'   => array( $s( $this->page_test( 'a', 10, 11 ) ), $map, true, 'sitewide_body_overlap' ),
			'same page, no layer'      => array( $s( $this->page_test( 'a', 10, 11 ) ), $s( $this->page_test( 'b', 10, 12 ) ), true, 'same_page_needs_layer' ),
			'same page, unpaid'        => array( $s( $this->page_test( 'a', 10, 11 ) ), $s( $this->page_test( 'b', 10, 12 ) ), false, 'same_page_needs_plan' ),
			'same page, same layer'    => array( $s( $this->page_test( 'a', 10, 11, 'home' ) ), $s( $this->page_test( 'b', 10, 12, 'home' ) ), true, 'exclusive_in_layer' ),
			'variant page reused'      => array( $s( $this->page_test( 'a', 10, 11 ) ), $s( $this->page_test( 'c', 20, 11 ) ), true, 'page_overlap' ),
			'two site-wide tests'      => array( $hf, array_merge( $map, array( 'key' => 'sw2' ) ), true, 'one_sitewide_only' ),
			'site-wide checked first'  => array( $map, $s( $this->page_test( 'a', 10, 11 ) ), true, 'mapped_page_has_test' ),
			'site-wide h/f, paid'      => array( $hf, $s( $this->page_test( 'a', 10, 11 ) ), true, 'stacked_with_page_test' ),
			'site-wide h/f, unpaid'    => array( $hf, $s( $this->page_test( 'a', 10, 11 ) ), false, 'pauses_page_test' ),
		);
		foreach ( $cases as $label => $c ) {
			$rel = RWGO_Stacking::relation( $c[0], $c[1], $c[2], $layers );
			$this->assertSame( $c[3], null === $rel ? null : $rel['code'], $label );
		}
	}

	public function test_check_blocks_and_explains_in_plain_language(): void {
		$layers = array();
		$rows   = RWGO_Stacking::check(
			$this->page_test( 'b', 10, 12 ),
			array( array( 'cfg' => $this->page_test( 'a', 10, 11 ), 'title' => 'Homepage headline' ) ),
			true,
			$layers
		);
		$this->assertTrue( RWGO_Stacking::blocks( $rows ) );
		$this->assertSame( 'same_page_needs_layer', $rows[0]['code'] );
		$this->assertStringContainsString( 'Homepage headline', $rows[0]['message'] );
		$this->assertStringNotContainsString( 'layer', strtolower( $rows[0]['message'] ), 'no internal jargon' );

		$orphan = RWGO_Stacking::check( $this->page_test( 'b', 10, 12, 'gone' ), array(), true, $layers );
		$this->assertSame( 'layer_unallocated', $orphan[0]['code'] );
		$this->assertFalse( RWGO_Stacking::blocks( RWGO_Stacking::check( $this->page_test( 'c', 30, 31 ), array(), true, $layers ) ) );
	}

	private function sitewide_state( bool $handled, bool $body ): void {
		foreach ( array( 'handled' => $handled, 'body_handled' => $body ) as $prop => $val ) {
			$r = new ReflectionProperty( 'RWGO_Sitewide', $prop );
			$r->setAccessible( true );
			$r->setValue( null, $val );
		}
	}

	private function allow_stacking( bool $allowed ): void {
		$GLOBALS['rwga_test_filters']['rwgo_stacking_allowed'] = array(
			static function () use ( $allowed ) {
				return $allowed;
			},
		);
	}

	public function test_header_footer_split_suppresses_page_tests_only_without_the_paid_plan(): void {
		$this->sitewide_state( true, false );
		$this->allow_stacking( false );
		$this->assertTrue( RWGO_Sitewide::request_suppresses_page_tests() );
		$this->allow_stacking( true );
		$this->assertFalse( RWGO_Sitewide::request_suppresses_page_tests(), 'stacked: page test runs under the new header' );
		$this->sitewide_state( true, true );
		$this->assertTrue( RWGO_Sitewide::request_suppresses_page_tests(), 'a body takeover always wins' );
		$this->sitewide_state( false, false );
		$this->assertFalse( RWGO_Sitewide::request_suppresses_page_tests() );
	}

	public function test_p22_1_unpaid_split_pauses_page_tests_from_config_alone(): void {
		// Real Elementor Pro timing: the site-wide test has not marked the
		// request yet (and the theme builder class may not be loaded).
		$this->sitewide_state( false, false );
		$this->allow_stacking( false );
		$GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] = array(
			'test_type'      => 'sitewide',
			'status'         => 'active',
			'experiment_key' => 'sw',
			'theme_context'  => array( 'control' => array( 'header' => 101, 'footer' => 102 ), 'variant' => array( 'header' => 201, 'footer' => 202 ) ),
		);
		$this->assertTrue( RWGO_Sitewide::unpaid_split_pauses_page_tests(), 'config pauses' );
		$this->assertTrue( RWGO_Sitewide::request_suppresses_page_tests(), 'page swapper stands aside: no redirect to variant B' );
		$this->assertTrue( RWGO_Sitewide::would_suppress_page_test( 10 ), 'would suppress' );

		$cfg           = $this->page_test( 'rwgo_page_10_ab_x', 10, 11 );
		$cfg['status'] = 'active';
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_x' => 'var_b' ) );
		$this->assertFalse( RWGO_Delivery::resolve( $cfg, 11 )['delivered'], 'variant B is never delivered' );
		RWGO_Delivery::reset();

		$this->allow_stacking( true );
		$this->assertFalse( RWGO_Sitewide::unpaid_split_pauses_page_tests(), 'paid: stacking allowed' );
		$this->assertTrue( RWGO_Delivery::resolve( $cfg, 11 )['delivered'] );
		RWGO_Delivery::reset();

		$this->allow_stacking( false );
		$GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ]['status'] = 'paused';
		$this->assertFalse( RWGO_Sitewide::unpaid_split_pauses_page_tests(), 'only while the site-wide test is active' );
		$GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] = array( 'test_type' => 'sitewide', 'status' => 'active', 'experiment_key' => 'sw', 'page_map' => array( array( 'source_page_id' => 50, 'variant_page_id' => 51 ) ) );
		$this->assertFalse( RWGO_Sitewide::unpaid_split_pauses_page_tests(), 'a page-map-only site-wide test does not pause other pages' );
		unset( $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] );
	}

	public function test_p22_2_cross_tabs_show_only_partners_that_ran_together_whatever_their_status(): void {
		$hf = static function ( $key, $status ) {
			return array(
				'test_type'      => 'sitewide',
				'experiment_key' => $key,
				'status'         => $status,
				'theme_context'  => array( 'control' => array( 'header' => 1, 'footer' => 2 ), 'variant' => array( 'header' => 3, 'footer' => 4 ) ),
			);
		};
		$partners = array(
			array( 'cfg' => $hf( 'sw_ended', 'completed' ), 'title' => 'Old header', 'post_id' => 1 ),
			array( 'cfg' => $hf( 'sw_now', 'active' ), 'title' => 'New footer', 'post_id' => 2 ),
			array( 'cfg' => array( 'test_type' => 'sitewide', 'experiment_key' => 'sw_map', 'status' => 'active', 'page_map' => array( array( 'source_page_id' => 50, 'variant_page_id' => 51 ) ) ), 'title' => 'Map only', 'post_id' => 3 ),
		);
		$asked  = array();
		$report = static function ( array $a, array $b ) use ( &$asked ) {
			$asked[] = $b['experiment_key'];
			$n       = 'sw_ended' === $b['experiment_key'] ? 500 : 0; // Only the ended test shared visitors.
			$cell    = array( 'visitors' => $n, 'conversions' => 0 );
			return array( 'current' => array( 'cells' => array( 'control' => array( 'control' => $cell, 'var_b' => $cell ), 'var_b' => array( 'control' => $cell, 'var_b' => $cell ) ) ), 'verdict' => null );
		};
		$pairs = RWGO_Stacking_Admin::cross_tab_pairs( $this->page_test( 'rwgo_page_10_ab_x', 10, 11 ), $partners, $report );
		$this->assertSame( array( 'Old header (no longer running)' ), array_column( $pairs, 'title' ), 'finished pair kept; no "0 of 0" table for a test it never ran with' );
		$this->assertSame( array( 'sw_ended', 'sw_now' ), $asked, 'page-map-only tests are not header/footer partners' );
		$this->assertSame( array(), RWGO_Stacking_Admin::cross_tab_pairs( $hf( 'sw', 'active' ), $partners, $report ), 'only page tests get cross-tabs' );
	}

	public function test_stacked_page_test_is_delivered_under_a_header_footer_split(): void {
		$cfg = $this->page_test( 'rwgo_page_10_ab_x', 10, 11 );
		$cfg['status'] = 'active';
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_x' => 'var_b' ) );
		$this->sitewide_state( true, false );
		$this->allow_stacking( false );
		$this->assertFalse( RWGO_Delivery::resolve( $cfg, 11 )['delivered'] );
		RWGO_Delivery::reset();
		$this->allow_stacking( true );
		$r = RWGO_Delivery::resolve( $cfg, 11 );
		$this->assertTrue( $r['delivered'] );
		$this->assertSame( 'var_b', $r['arm'] );
	}

	public function test_delivery_respects_layer_membership(): void {
		RWGO_Layers::save( $this->layer( RWGO_Layers::suggest( array( 'rwgo_page_10_ab_a', 'rwgo_page_10_ab_b' ) ) ), true, 1, '2026-12-25 09:00:00' );
		$b           = $this->page_test( 'rwgo_page_10_ab_b', 10, 12, 'home' );
		$b['status'] = 'active';
		// Stale arm cookie for test b, but the visitor's slot (10) belongs to test a.
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_b' => 'var_b', '_l_home' => '10' ) );
		$r = RWGO_Delivery::resolve( $b, 12 );
		$this->assertFalse( $r['delivered'] );
		$this->assertSame( 'outside_layer_allocation', $r['reason'] );
		RWGO_Delivery::reset();
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_b' => 'var_b', '_l_home' => '70' ) );
		$this->assertTrue( RWGO_Delivery::resolve( $b, 12 )['delivered'] );
	}
}
