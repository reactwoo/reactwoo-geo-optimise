<?php
/**
 * WC21-6 follow-up: which promoted tests need a second look.
 *
 * @package ReactWoo_Geo_Optimise
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-wc-goals-notice.php';

/**
 * @covers RWGO_WC_Goals_Notice
 */
class RWGOWcGoalsNoticeTest extends TestCase {

	public function test_lists_only_tests_promoted_before_the_fix_with_a_woocommerce_goal(): void {
		$configs = array(
			1 => array( 'goals' => array( array( 'goal_type' => 'purchase' ), array( 'goal_type' => 'page_view' ) ) ),
			2 => array( 'goals' => array( array( 'goal_type' => 'cta_click' ) ) ),
			3 => array( 'goals' => array( array( 'goal_type' => 'add_to_cart' ), array( 'goal_type' => 'begin_checkout' ) ) ),
			4 => array( 'goals' => array( array( 'goal_type' => 'purchase' ) ) ),
			5 => array(),
		);
		$promotions = array(
			array( 'experiment_post_id' => 1, 'created_at_gmt' => '2026-11-02 10:00:00' ),
			array( 'experiment_post_id' => 1, 'created_at_gmt' => '2026-10-02 10:00:00' ),
			array( 'experiment_post_id' => 2, 'created_at_gmt' => '2026-11-02 10:00:00' ),
			array( 'experiment_post_id' => 3, 'created_at_gmt' => '2026-12-01 10:00:00' ),
			array( 'experiment_post_id' => 4, 'created_at_gmt' => '2026-12-26 10:00:00' ),
			array( 'experiment_post_id' => 5, 'created_at_gmt' => '2026-11-02 10:00:00' ),
			array( 'experiment_post_id' => 0, 'created_at_gmt' => '2026-11-02 10:00:00' ),
		);
		$out = RWGO_WC_Goals_Notice::affected(
			$promotions,
			static function ( $id ) use ( $configs ) {
				return $configs[ $id ] ?? null;
			},
			'2026-12-25 12:00:00'
		);
		$this->assertSame( array( 1, 3 ), array_column( $out, 'experiment_id' ), 'not CTA-only, not promoted after the fix, listed once' );
		$this->assertSame( array( 'purchase' ), $out[0]['goal_types'] );
		$this->assertSame( array( 'add_to_cart', 'begin_checkout' ), $out[1]['goal_types'] );
		$this->assertSame( '2026-11-02 10:00:00', $out[0]['promoted_at'], 'most recent promotion first, as listed' );
	}
}
