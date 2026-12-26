<?php
/**
 * WC21-6: WooCommerce server-side goals are hooked exactly once, and credit a
 * conversion only for a real delivery in the current epoch, with consent and
 * without site-wide suppression.
 *
 * Event-level checks (add to cart, begin checkout, purchase, duplicates) run in
 * their own process: tests/test-woocommerce-goal-events.php.
 *
 * @package ReactWoo_Geo_Optimise
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-sitewide.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-assignment.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-experiment-service.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-delivery.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-measurement-epochs.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-theme-context.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-woocommerce-goals.php';

/**
 * @covers RWGO_WooCommerce_Goals
 */
class RWGOWooCommerceGoalsTest extends PHPUnit\Framework\TestCase {

	/** @var array<string, mixed> */
	private $cfg = array(
		'experiment_key' => 'rwgo_page_10_ab_wc',
		'status'         => 'active',
		'source_page_id' => 10,
		'variants'       => array(
			array( 'variant_id' => 'control', 'page_id' => 10 ),
			array( 'variant_id' => 'var_b', 'page_id' => 11 ),
		),
	);

	protected function setUp(): void {
		$_COOKIE = array();
		RWGO_WooCommerce_Goals::reset_for_tests();
		RWGO_Delivery::reset();
		RWGO_Measurement_Epochs::reset_cache();
		unset( $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ], $GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] );
		$GLOBALS['rwga_test_options'][ RWGO_Measurement_Epochs::ASSESSED_OPTION ] = array( 'assessed_at' => '2026-12-24 09:00:00' );
		$this->record( array( 'status' => 'valid', 'epoch' => 1 ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['rwga_test_options'][ RWGO_Measurement_Epochs::ASSESSED_OPTION ], $GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] );
		RWGO_Measurement_Epochs::reset_cache();
	}

	/**
	 * @param array<string, mixed> $meta Integrity record.
	 */
	private function record( array $meta ): void {
		$p = new ReflectionProperty( 'RWGO_Measurement_Epochs', 'meta_cache' );
		$p->setAccessible( true );
		$p->setValue( null, array( 'rwgo_page_10_ab_wc' => $meta ) );
	}

	private function deliver_b(): void {
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_wc' => 'var_b' ) );
		$this->assertTrue( RWGO_Delivery::resolve( $this->cfg, 11 )['delivered'] );
	}

	public function test_hooks_register_exactly_once(): void {
		RWGO_WooCommerce_Goals::register();
		RWGO_WooCommerce_Goals::register();
		$this->assertSame( array( array( 'hook' => 'woocommerce_init', 'priority' => 10 ) ), RWGO_WooCommerce_Goals::registered_hooks() );
		RWGO_WooCommerce_Goals::init();
		RWGO_WooCommerce_Goals::init();
		$this->assertSame(
			array(
				array( 'hook' => 'woocommerce_init', 'priority' => 10 ),
				array( 'hook' => 'woocommerce_add_to_cart', 'priority' => 25 ),
				array( 'hook' => 'woocommerce_before_checkout_form', 'priority' => 5 ),
				array( 'hook' => 'template_redirect', 'priority' => 20 ),
				array( 'hook' => 'woocommerce_thankyou', 'priority' => 25 ),
			),
			RWGO_WooCommerce_Goals::registered_hooks(),
			'each supported WooCommerce event hooked once'
		);
	}

	public function test_boot_does_not_defer_registration_to_a_priority_already_running(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/class-rwgo-plugin.php' );
		$this->assertDoesNotMatchRegularExpression( "/add_action\\(\\s*'plugins_loaded'[^;]{0,400}WooCommerce_Goals::register/s", $src, 'WC21-6 regression: never hooked from inside plugins_loaded 20' );
		$this->assertMatchesRegularExpression( '/^\\s*RWGO_WooCommerce_Goals::register\\(\\);/m', $src );
	}

	public function test_conversion_needs_a_real_delivery(): void {
		$_COOKIE[ RWGO_Assignment::COOKIE ] = wp_json_encode( array( 'rwgo_page_10_ab_wc' => 'var_b' ) );
		$this->assertFalse( RWGO_WooCommerce_Goals::attributable( $this->cfg, 'var_b' ), 'assigned but never shown' );
		$this->deliver_b();
		$this->assertTrue( RWGO_WooCommerce_Goals::attributable( $this->cfg, 'var_b' ) );
		$this->assertFalse( RWGO_WooCommerce_Goals::attributable( $this->cfg, 'control' ), 'only the delivered arm' );
	}

	public function test_conversion_needs_consent(): void {
		$this->deliver_b();
		$GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] = array(
			static function () {
				return false;
			},
		);
		$this->assertFalse( RWGO_WooCommerce_Goals::attributable( $this->cfg, 'var_b' ) );
	}

	public function test_conversion_needs_the_current_epoch(): void {
		$this->deliver_b();
		$cookie = $_COOKIE[ RWGO_Delivery::COOKIE ];
		RWGO_Delivery::reset();
		RWGO_Measurement_Epochs::reset_cache();
		$this->record( array( 'status' => 'valid', 'epoch' => 2, 'epoch_start' => '2026-12-25 00:00:00', 'valid_since' => '2026-12-25 00:00:00' ) );
		$_COOKIE[ RWGO_Delivery::COOKIE ] = $cookie;
		$this->assertFalse( RWGO_WooCommerce_Goals::attributable( $this->cfg, 'var_b' ), 'a delivery from an earlier epoch credits nothing' );
	}

	public function test_conversion_is_refused_while_suppressed(): void {
		$this->deliver_b();
		$GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] = array(
			'test_type'      => 'sitewide',
			'status'         => 'active',
			'experiment_key' => 'sw1',
			'page_map'       => array( array( 'source_page_id' => 11, 'variant_page_id' => 911 ) ),
		);
		$this->assertFalse( RWGO_WooCommerce_Goals::attributable( $this->cfg, 'var_b' ) );
	}
}
