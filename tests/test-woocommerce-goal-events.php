<?php
/**
 * WC21-6: WooCommerce server-side conversions, end to end, in their own
 * process (it defines WooCommerce stand-ins that must not leak into PHPUnit).
 *
 * Covers every supported event (add to cart, begin checkout, purchase) for:
 * a delivered visitor, an assigned-but-undelivered visitor, consent refused,
 * site-wide suppression and an old-epoch delivery; plus duplicate protection
 * and that the handlers leave the cart, session and order untouched apart
 * from their own markers.
 *
 * Run: php tests/test-woocommerce-goal-events.php
 *
 * @package ReactWoo_Geo_Optimise
 */

// phpcs:disable

require dirname( __DIR__ ) . '/tests/bootstrap.php';

$GLOBALS['fired']   = array();
$GLOBALS['passed']  = 0;
$GLOBALS['failed']  = 0;

function check( $label, $ok ) {
	if ( $ok ) {
		$GLOBALS['passed']++;
		echo "PASS: {$label}\n";
	} else {
		$GLOBALS['failed']++;
		echo "FAIL: {$label}\n";
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		if ( 'rwgo_goal_fired' === $hook ) {
			$GLOBALS['fired'][] = $args[0];
		}
	}
}
if ( ! function_exists( 'wp_get_post_parent_id' ) ) {
	function wp_get_post_parent_id( $id ) { return 0; }
}
function wc_get_product( $id ) { return null; }
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $len = 12, $special = true, $extra = false ) { return substr( bin2hex( random_bytes( 16 ) ), 0, $len ); }
}
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post { public $ID; public function __construct( $id ) { $this->ID = $id; } }
}

// WooCommerce stand-ins.
class WooCommerce {}
class RW_Test_Session {
	public $data = array();
	public function get( $k, $d = null ) { return $this->data[ $k ] ?? $d; }
	public function set( $k, $v ) { $this->data[ $k ] = $v; }
}
class RW_Test_Item {
	private $pid;
	public function __construct( $pid ) { $this->pid = $pid; }
	public function get_product_id() { return $this->pid; }
	public function get_variation_id() { return 0; }
}
class RW_Test_Order {
	public $meta  = array();
	public $saves = 0;
	public $items;
	public function __construct( array $pids ) { $this->items = array_map( function ( $p ) { return new RW_Test_Item( $p ); }, $pids ); }
	public function get_meta( $k, $single = true ) { return $this->meta[ $k ] ?? ''; }
	public function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	public function save() { $this->saves++; }
	public function get_items() { return $this->items; }
}
$GLOBALS['wc_session'] = new RW_Test_Session();
$GLOBALS['orders']     = array();
class RW_Test_Cart {
	public $items = 1;
	public function is_empty() { return 0 === $this->items; }
}
$GLOBALS['wc_cart']      = new RW_Test_Cart();
$GLOBALS['is_checkout']  = false;
$GLOBALS['wc_endpoint']  = '';
function WC() { return (object) array( 'session' => $GLOBALS['wc_session'], 'cart' => $GLOBALS['wc_cart'] ); }
function is_checkout() { return $GLOBALS['is_checkout']; }
function is_wc_endpoint_url( $e = '' ) { return '' !== $GLOBALS['wc_endpoint'] && ( '' === $e || $e === $GLOBALS['wc_endpoint'] ); }
function wc_get_order( $id ) { return $GLOBALS['orders'][ $id ] ?? false; }

// Plugin collaborators.
class RWGO_Settings {
	public static function woocommerce_goal_hooks_enabled() { return true; }
}
class RWGO_Goal_Service {
	public static function is_assignment_only( $cfg ) { return false; }
}

$base = dirname( __DIR__ ) . '/includes/';
foreach ( array( 'class-rwgo-sitewide.php', 'class-rwgo-assignment.php', 'class-rwgo-experiment-service.php', 'class-rwgo-delivery.php', 'class-rwgo-measurement-epochs.php', 'class-rwgo-theme-context.php', 'class-rwgo-exposure.php', 'class-rwgo-event-payload.php', 'class-rwgo-woocommerce-goals.php' ) as $f ) {
	require_once $base . $f;
}

$cfg = array(
	'experiment_key' => 'rwgo_page_10_ab_shop',
	'status'         => 'active',
	'source_page_id' => 10,
	'variants'       => array(
		array( 'variant_id' => 'control', 'page_id' => 10 ),
		array( 'variant_id' => 'var_b', 'page_id' => 11 ),
	),
	'goals'          => array(
		array( 'goal_id' => 'g_cart', 'goal_type' => 'add_to_cart', 'handlers' => array( array( 'handler_id' => 'h_cart', 'handler_type' => 'woocommerce', 'hook_strategy' => 'add_to_cart' ) ) ),
		array( 'goal_id' => 'g_co', 'goal_type' => 'begin_checkout', 'handlers' => array( array( 'handler_id' => 'h_co', 'handler_type' => 'woocommerce', 'hook_strategy' => 'begin_checkout' ) ) ),
		array( 'goal_id' => 'g_buy', 'goal_type' => 'purchase', 'handlers' => array( array( 'handler_id' => 'h_buy', 'handler_type' => 'woocommerce', 'hook_strategy' => 'purchase' ) ) ),
	),
);

class RWGO_Experiment_Repository {
	public static function query_experiments( $args = array() ) { return array( new WP_Post( 500 ) ); }
	public static function get_config( $id ) { return $GLOBALS['cfg']; }
	public static function normalize_page_bindings( $cfg, $id = 0, $persist = false ) { return $cfg; }
	public static function get_active_touching_page( $page_id ) {
		return in_array( (int) $page_id, array( 10, 11 ), true ) ? array( array( 'post' => new WP_Post( 500 ), 'config' => $GLOBALS['cfg'] ) ) : array();
	}
}
$GLOBALS['cfg'] = $cfg;

$GLOBALS['rwga_test_options'][ RWGO_Measurement_Epochs::ASSESSED_OPTION ] = array( 'assessed_at' => '2026-12-24 09:00:00' );
$set_record = function ( array $meta ) {
	$p = new ReflectionProperty( 'RWGO_Measurement_Epochs', 'meta_cache' );
	$p->setAccessible( true );
	$p->setValue( null, array( 'rwgo_page_10_ab_shop' => $meta ) );
};

/**
 * New visitor state: cookies, session, delivery, epoch record.
 */
function visitor( $arm, $delivered, $set_record ) {
	$_COOKIE = array( RWGO_Assignment::COOKIE => wp_json_encode( array( 'rwgo_page_10_ab_shop' => $arm ) ) );
	$GLOBALS['wc_session'] = new RW_Test_Session();
	$GLOBALS['fired']      = array();
	unset( $GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ], $GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] );
	RWGO_Delivery::reset();
	RWGO_Measurement_Epochs::reset_cache();
	$set_record( array( 'status' => 'valid', 'epoch' => 1 ) );
	if ( $delivered ) {
		$page = 'control' === $arm ? 10 : 11;
		$r    = RWGO_Delivery::resolve( $GLOBALS['cfg'], $page );
		check( "setup: {$arm} delivered", $r['delivered'] );
	}
}

function run_all_events( $order_id ) {
	RWGO_WooCommerce_Goals::on_add_to_cart( 'k1', 10, 1, 0, array(), array() );
	RWGO_WooCommerce_Goals::on_add_to_cart( 'k2', 10, 1, 0, array(), array() );
	RWGO_WooCommerce_Goals::on_before_checkout();
	RWGO_WooCommerce_Goals::on_before_checkout();
	$GLOBALS['orders'][ $order_id ] = new RW_Test_Order( array( 10 ) );
	RWGO_WooCommerce_Goals::on_thankyou( $order_id );
	RWGO_WooCommerce_Goals::on_thankyou( $order_id ); // Thank-you page reloaded.
}

function by_goal() {
	$out = array( 'add_to_cart' => 0, 'begin_checkout' => 0, 'purchase' => 0 );
	foreach ( $GLOBALS['fired'] as $p ) {
		$out[ $p['goal_type'] ]++;
	}
	return $out;
}

// 1. Delivered variant B visitor: every event recorded once, with dedupe.
visitor( 'var_b', true, $set_record );
run_all_events( 1001 );
$g = by_goal();
check( 'add to cart: each add counts (allow_multiple)', 2 === $g['add_to_cart'] );
check( 'begin checkout: once per session', 1 === $g['begin_checkout'] );
check( 'purchase: once per order, even when the thank-you page reloads', 1 === $g['purchase'] );
check( 'all conversions credited to the delivered arm', array( 'var_b' ) === array_values( array_unique( array_column( $GLOBALS['fired'], 'variant_id' ) ) ) );
check( 'purchase carries the order id', 1001 === ( $GLOBALS['fired'][3]['meta']['order_id'] ?? null ) );
check( 'order marked once, saved per thank-you load only', array( 'rwgo_page_10_ab_shop' ) === $GLOBALS['orders'][1001]->meta['_rwgo_purchase_goals_fired'] );
check( 'session holds only our marker', array( 'rwgo_begin_checkout_fired' ) === array_keys( $GLOBALS['wc_session']->data ) );

// 2. Assigned but never shown the variant: nothing.
visitor( 'var_b', false, $set_record );
run_all_events( 1002 );
check( 'assigned without delivery: no conversions', array() === $GLOBALS['fired'] );

// 3. Consent refused: nothing.
visitor( 'var_b', true, $set_record );
$GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] = array( function () { return false; } );
run_all_events( 1003 );
check( 'consent refused: no conversions', array() === $GLOBALS['fired'] );

// 4. Site-wide test now replaces the variant page: nothing.
visitor( 'var_b', true, $set_record );
$GLOBALS['rwga_test_options'][ RWGO_Sitewide::OPTION ] = array( 'test_type' => 'sitewide', 'status' => 'active', 'experiment_key' => 'sw', 'page_map' => array( array( 'source_page_id' => 11, 'variant_page_id' => 911 ) ) );
run_all_events( 1004 );
check( 'suppressed by a site-wide test: no conversions', array() === $GLOBALS['fired'] );

// 5. Delivery from an earlier measurement epoch: nothing.
visitor( 'var_b', true, $set_record );
RWGO_Measurement_Epochs::reset_cache();
$set_record( array( 'status' => 'valid', 'epoch' => 2, 'epoch_start' => '2026-12-25 00:00:00', 'valid_since' => '2026-12-25 00:00:00' ) );
run_all_events( 1005 );
check( 'earlier epoch: no conversions', array() === $GLOBALS['fired'] );

// 6. Control visitor delivered: credited to control.
visitor( 'control', true, $set_record );
run_all_events( 1006 );
$g = by_goal();
check( 'control delivered: events recorded for control', 1 === $g['purchase'] && array( 'control' ) === array_values( array_unique( array_column( $GLOBALS['fired'], 'variant_id' ) ) ) );

// 7. WC21-7: Checkout block (no woocommerce_before_checkout_form): begin
// checkout counted when the checkout page is served, once per session, and
// not on order-received / order-pay or with an empty cart.
visitor( 'var_b', true, $set_record );
$GLOBALS['is_checkout'] = true;
RWGO_WooCommerce_Goals::on_checkout_page();
RWGO_WooCommerce_Goals::on_checkout_page();
check( 'block checkout: begin checkout recorded from the page alone, once', 1 === by_goal()['begin_checkout'] );
RWGO_WooCommerce_Goals::on_before_checkout(); // Classic hook too, same request.
check( 'block + classic hooks in one session: still once', 1 === by_goal()['begin_checkout'] );
visitor( 'var_b', true, $set_record );
$GLOBALS['wc_endpoint'] = 'order-received';
RWGO_WooCommerce_Goals::on_checkout_page();
$GLOBALS['wc_endpoint'] = 'order-pay';
RWGO_WooCommerce_Goals::on_checkout_page();
$GLOBALS['wc_endpoint']    = '';
$GLOBALS['wc_cart']->items = 0;
RWGO_WooCommerce_Goals::on_checkout_page();
$GLOBALS['wc_cart']->items = 1;
$GLOBALS['is_checkout']    = false;
RWGO_WooCommerce_Goals::on_checkout_page();
check( 'block checkout: not on endpoints, empty cart or other pages', array() === $GLOBALS['fired'] );

// 8. WC21-8: a refused attempt (consent denied) does not set the markers,
// so the same session / order counts once consent is given.
visitor( 'var_b', true, $set_record );
$GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] = array( function () { return false; } );
RWGO_WooCommerce_Goals::on_before_checkout();
$GLOBALS['orders'][1008] = new RW_Test_Order( array( 10 ) );
RWGO_WooCommerce_Goals::on_thankyou( 1008 );
check( 'refused: no session marker', array() === ( $GLOBALS['wc_session']->data['rwgo_begin_checkout_fired'] ?? array() ) );
check( 'refused: no order marker and no order save', ! isset( $GLOBALS['orders'][1008]->meta['_rwgo_purchase_goals_fired'] ) && 0 === $GLOBALS['orders'][1008]->saves );
unset( $GLOBALS['rwga_test_filters']['rwgo_measurement_allowed'] );
RWGO_WooCommerce_Goals::on_before_checkout();
RWGO_WooCommerce_Goals::on_thankyou( 1008 );
$g = by_goal();
check( 'allowed later: begin checkout and purchase counted once', 1 === $g['begin_checkout'] && 1 === $g['purchase'] );

// 9. E21-1: the exposure id changes with the measurement epoch (and keeps
// the pre-0.5.15 id for epoch 1).
$legacy = 'exp_' . substr( hash( 'sha256', 'k|var_b|vid:abc|' . gmdate( 'Y-m-d' ) ), 0, 48 );
check( 'exposure id: epoch 1 unchanged from 0.5.14', $legacy === RWGO_Exposure::instance_id( 'k', 'var_b', 'vid:abc' ) && $legacy === RWGO_Exposure::instance_id( 'k', 'var_b', 'vid:abc', 1 ) );
check( 'exposure id: new epoch, new exposure the same day', RWGO_Exposure::instance_id( 'k', 'var_b', 'vid:abc', 2 ) !== $legacy && RWGO_Exposure::instance_id( 'k', 'var_b', 'vid:abc', 2 ) !== RWGO_Exposure::instance_id( 'k', 'var_b', 'vid:abc', 3 ) );

// 10. E21-1 end to end: a same-day epoch restart gives the re-delivered
// visitor a new exposure id (so the store's dedupe no longer drops it).
$_COOKIE = array( 'rwgo_vid' => str_repeat( 'a', 32 ) );
RWGO_Measurement_Epochs::reset_cache();
$set_record( array( 'status' => 'valid', 'epoch' => 1 ) );
$first = RWGO_Exposure::record( $GLOBALS['cfg'], 'var_b', 10, 11, 500 );
RWGO_Measurement_Epochs::reset_cache();
$set_record( array( 'status' => 'valid', 'epoch' => 2, 'epoch_start' => gmdate( 'Y-m-d 00:00:00' ), 'valid_since' => gmdate( 'Y-m-d 00:00:00' ) ) );
$second = RWGO_Exposure::record( $GLOBALS['cfg'], 'var_b', 10, 11, 500 );
check( 'exposure recorded in both epochs', is_array( $first ) && is_array( $second ) );
check( 'restart: a different exposure id the same day', is_array( $first ) && is_array( $second ) && $first['event_instance_id'] !== $second['event_instance_id'] );

echo "\n{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit( $GLOBALS['failed'] > 0 ? 1 : 0 );
