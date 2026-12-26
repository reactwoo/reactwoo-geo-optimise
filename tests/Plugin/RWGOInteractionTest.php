<?php
/**
 * RG-4: cross-tab statistics, minimum data, practical threshold, fixed
 * horizon checkpoints. Pure maths, no database.
 *
 * @package ReactWoo_Geo_Optimise
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-interaction.php';

/**
 * @covers RWGO_Interaction
 */
class RWGOInteractionTest extends PHPUnit\Framework\TestCase {

	private const A = array( 'control', 'var_b' );
	private const B = array( 'control', 'var_b' );

	/**
	 * @param array<string, array<string, array{0:int,1:float}>> $spec [a][b] => [n, rate].
	 * @return array<string, array<string, array{n:int, conv:int}>>
	 */
	private function cells( array $spec ): array {
		$out = array();
		foreach ( $spec as $a => $row ) {
			foreach ( $row as $b => $v ) {
				$out[ $a ][ $b ] = array( 'n' => $v[0], 'conv' => (int) round( $v[0] * $v[1] ) );
			}
		}
		return $out;
	}

	public function test_wilson_interval_matches_reference_values(): void {
		$ci = RWGO_Interaction::wilson( 20, 100 );
		$this->assertEqualsWithDelta( 0.1334, $ci['low'], 0.0005 );
		$this->assertEqualsWithDelta( 0.2888, $ci['high'], 0.0005 );
		$this->assertSame( array( 'low' => 0.0, 'high' => 0.0 ), RWGO_Interaction::wilson( 0, 0 ) );
	}

	public function test_not_enough_data_says_exactly_what_is_missing(): void {
		$r = RWGO_Interaction::analyse(
			$this->cells( array(
				'control' => array( 'control' => array( 500, 0.1 ), 'var_b' => array( 99, 0.3 ) ),
				'var_b'   => array( 'control' => array( 500, 0.03 ), 'var_b' => array( 500, 0.1 ) ),
			) ),
			self::A,
			self::B
		);
		$this->assertSame( 'insufficient_data', $r['status'] );
		$this->assertArrayNotHasKey( 'interaction', $r, 'no verdict without enough data' );
		$this->assertCount( 2, $r['missing'] );
		$this->assertSame( array( 'a' => 'control', 'b' => 'var_b', 'visitors_needed' => 1, 'conversions_needed' => 0 ), $r['missing'][0] );
		$this->assertSame( 5, $r['missing'][1]['conversions_needed'], '15 of 20 conversions' );
	}

	public function test_same_effect_under_both_versions_is_no_interaction(): void {
		$r = RWGO_Interaction::analyse(
			$this->cells( array(
				'control' => array( 'control' => array( 3000, 0.10 ), 'var_b' => array( 3000, 0.12 ) ),
				'var_b'   => array( 'control' => array( 3000, 0.13 ), 'var_b' => array( 3000, 0.15 ) ),
			) ),
			self::A,
			self::B
		);
		$this->assertSame( 'no_clear_interaction', $r['status'] );
		$this->assertEqualsWithDelta( 0.0, $r['interaction'], 0.0005 );
		$this->assertLessThan( 0, $r['interaction_ci']['low'] );
		$this->assertGreaterThan( 0, $r['interaction_ci']['high'] );
	}

	public function test_opposite_effects_are_a_clear_practical_interaction(): void {
		$r = RWGO_Interaction::analyse(
			$this->cells( array(
				'control' => array( 'control' => array( 2000, 0.10 ), 'var_b' => array( 2000, 0.10 ) ),
				'var_b'   => array( 'control' => array( 2000, 0.15 ), 'var_b' => array( 2000, 0.06 ) ),
			) ),
			self::A,
			self::B
		);
		$this->assertSame( 'interaction', $r['status'] );
		$this->assertEqualsWithDelta( 0.05, $r['effect_when_b_control'], 0.0005 );
		$this->assertEqualsWithDelta( -0.04, $r['effect_when_b_variant'], 0.0005 );
		$this->assertEqualsWithDelta( -0.09, $r['interaction'], 0.0005 );
		$this->assertEqualsWithDelta( 0.10, $r['baseline'], 0.0005 );
	}

	public function test_statistically_clear_but_tiny_interaction_is_not_flagged(): void {
		$r = RWGO_Interaction::analyse(
			$this->cells( array(
				'control' => array( 'control' => array( 2000000, 0.200 ), 'var_b' => array( 2000000, 0.200 ) ),
				'var_b'   => array( 'control' => array( 2000000, 0.205 ), 'var_b' => array( 2000000, 0.200 ) ),
			) ),
			self::A,
			self::B
		);
		$this->assertSame( 'small_interaction', $r['status'], 'below 20% of the 20% baseline' );
		$this->assertEqualsWithDelta( 0.04, $r['practical_threshold'], 0.0001 );
	}

	public function test_verdict_is_fixed_at_the_first_complete_look(): void {
		$store  = array();
		$early  = array( 'status' => 'insufficient_data' );
		$first  = array( 'status' => 'interaction', 'interaction' => -0.09 );
		$later  = array( 'status' => 'no_clear_interaction', 'interaction' => -0.01 );
		$r = RWGO_Interaction::checkpoint( 'a|b', 'r1:s1', $early, $store, '2026-12-25 09:00:00' );
		$this->assertNull( $r['verdict'] );
		$this->assertSame( array(), $store );
		$r = RWGO_Interaction::checkpoint( 'a|b', 'r1:s1', $first, $store, '2026-12-26 09:00:00' );
		$this->assertSame( 'interaction', $r['verdict']['status'] );
		$r = RWGO_Interaction::checkpoint( 'a|b', 'r1:s1', $later, $store, '2026-12-27 09:00:00' );
		$this->assertSame( 'interaction', $r['verdict']['status'], 'later looks do not re-test' );
		$this->assertSame( '2026-12-26 09:00:00', $r['checkpoint_at'] );
		$this->assertSame( 'no_clear_interaction', $r['current']['status'], 'current data still shown' );
		$r = RWGO_Interaction::checkpoint( 'a|b', 'r2:s1', $early, $store, '2026-12-28 09:00:00' );
		$this->assertNull( $r['verdict'], 'a new measurement epoch starts a new horizon' );
		$this->assertArrayNotHasKey( 'a|b', $store );
	}
}
