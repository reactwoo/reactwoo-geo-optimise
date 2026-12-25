<?php
/**
 * P22-3: per-arm counters are incremented atomically and keep old totals.
 *
 * @package ReactWoo_Geo_Optimise
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-counters.php';

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) {
		unset( $GLOBALS['rwga_test_options'][ $option ] );
		return true;
	}
}

/** Records the SQL a counter sends. */
final class RWGO_Test_Counter_Db {
	public $options = 'wp_options';
	public $sql     = array();
	public function prepare( $q, ...$args ) {
		foreach ( $args as $a ) {
			$at = strpos( $q, '%s' );
			$q  = substr( $q, 0, $at ) . "'" . addslashes( (string) $a ) . "'" . substr( $q, $at + 2 );
		}
		return $q;
	}
	public function query( $q ) {
		$this->sql[] = $q;
		return 1;
	}
	public function esc_like( $t ) {
		return addcslashes( $t, '_%\\' );
	}
	public function get_results( $q, $o = null ) {
		$this->sql[] = $q;
		return array(
			array( 'option_name' => 'rwgo_cnt_a:rwgo_page_10_ab_x:var_b', 'option_value' => '7' ),
			array( 'option_name' => 'rwgo_cnt_a:rwgo_page_10_ab_x:control', 'option_value' => '3' ),
			array( 'option_name' => 'rwgo_cnt_a:broken', 'option_value' => '9' ),
		);
	}
}

/**
 * @covers RWGO_Counters
 */
class RWGOCountersTest extends TestCase {

	protected function setUp(): void {
		$this->tearDown();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['rwga_test_options']['rwgo_cnt_fallback'], $GLOBALS['rwga_test_options']['rwgo_experiment_variant_counts'] );
	}

	public function test_increment_is_one_atomic_statement(): void {
		$GLOBALS['wpdb'] = new RWGO_Test_Counter_Db();
		RWGO_Counters::increment( 'assigned', 'rwgo_page_10_ab_x', 'var_b' );
		$this->assertCount( 1, $GLOBALS['wpdb']->sql );
		$sql = $GLOBALS['wpdb']->sql[0];
		$this->assertStringContainsString( "VALUES ('rwgo_cnt_a:rwgo_page_10_ab_x:var_b', '1', 'no') ON DUPLICATE KEY UPDATE option_value = CAST(option_value AS UNSIGNED) + 1", $sql );
		$this->assertStringNotContainsString( 'SELECT', $sql, 'no read-modify-write' );
	}

	public function test_read_adds_rows_to_totals_kept_from_before(): void {
		$GLOBALS['wpdb'] = new RWGO_Test_Counter_Db();
		$GLOBALS['rwga_test_options']['rwgo_experiment_variant_counts'] = array( 'rwgo_page_10_ab_x' => array( 'var_b' => 100, 'control' => 90 ), 'old' => array( 'control' => 4 ) );
		$this->assertSame(
			array( 'rwgo_page_10_ab_x' => array( 'var_b' => 107, 'control' => 93 ), 'old' => array( 'control' => 4 ) ),
			RWGO_Counters::read( 'assigned' )
		);
		$this->assertStringContainsString( "LIKE 'rwgo\\\\_cnt\\\\_a:%'", end( $GLOBALS['wpdb']->sql ), 'underscores escaped in LIKE' );
	}

	public function test_names_are_bounded_and_kinds_are_separate(): void {
		$this->assertSame( '', RWGO_Counters::name( 'other', 'k', 'a' ) );
		$this->assertSame( '', RWGO_Counters::name( 'assigned', str_repeat( 'k', 200 ), 'a' ) );
		$this->assertSame( 'rwgo_cnt_s:k:a', RWGO_Counters::name( 'served', 'k', 'a' ) );
		$this->assertSame( array(), RWGO_Counters::merge( array(), array( 'rwgo_cnt_s:k:a' => 3 ), RWGO_Counters::PREFIX['assigned'] ) );
	}

	public function test_without_a_database_it_still_counts(): void {
		$GLOBALS['wpdb'] = null;
		RWGO_Counters::increment( 'assigned', 'k', 'var_b' );
		RWGO_Counters::increment( 'assigned', 'k', 'var_b' );
		RWGO_Counters::increment( 'served', 'k', 'var_b' );
		$this->assertSame( array( 'k' => array( 'var_b' => 2 ) ), RWGO_Counters::read( 'assigned' ) );
		RWGO_Counters::reset( 'assigned' );
		$this->assertSame( array(), RWGO_Counters::read( 'assigned' ) );
		$this->assertSame( array( 'k' => array( 'var_b' => 1 ) ), RWGO_Counters::read( 'served' ) );
	}
}
