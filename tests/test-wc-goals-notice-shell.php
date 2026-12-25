<?php
/**
 * N21-1 (standalone): the promoted-tests review notice shows on Geo Core's
 * app-shell screens (rwgc_platform_admin_notices) and on plain admin screens
 * (admin_notices), once per page.
 *
 * Run: php tests/test-wc-goals-notice-shell.php
 *
 * @package ReactWoo_Geo_Optimise
 */

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['hooks']   = array();
$GLOBALS['options'] = array( 'rwgo_wc_goals_recorded_since' => '2026-12-25 12:00:00' );
function add_action( $hook, $cb ) { $GLOBALS['hooks'][ $hook ][] = $cb; }
function do_action( $hook ) { foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $cb ) { call_user_func( $cb ); } }
function get_option( $k, $d = false ) { return $GLOBALS['options'][ $k ] ?? $d; }
function add_option( $k, $v ) { $GLOBALS['options'][ $k ] = $v; }
function update_option( $k, $v ) { $GLOBALS['options'][ $k ] = $v; }
function current_user_can( $c ) { return 'manage_options' === $c; }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ); }
function wp_unslash( $v ) { return $v; }
function __( $t ) { return $t; }
function esc_html__( $t ) { return $t; }
function esc_html( $t ) { return htmlspecialchars( (string) $t ); }
function esc_url( $u ) { return (string) $u; }
function add_query_arg( $k, $v ) { return '?' . $k . '=' . $v; }
function wp_nonce_url( $u, $a ) { return $u . '&_wpnonce=x'; }
function get_the_title( $id ) { return 'Test ' . $id; }
function get_edit_post_link( $id ) { return '/edit/' . $id; }
final class RWGO_Promotion_Log {
	public static $asked = 0;
	public static function list_recent( $n ) { self::$asked = $n; return array( (object) array( 'experiment_post_id' => 5, 'created_at_gmt' => '2026-11-01 10:00:00' ) ); }
}
final class RWGO_Experiment_Repository {
	public static function get_config( $id ) { return array( 'goals' => array( array( 'goal_type' => 'purchase' ) ) ); }
}
require dirname( __DIR__ ) . '/includes/class-rwgo-wc-goals-notice.php';

$fails = 0;
function check( $label, $ok ) { global $fails; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n"; $fails += $ok ? 0 : 1; }

RWGO_WC_Goals_Notice::init();
check( 'hooked to the Geo Core shell notice area', isset( $GLOBALS['hooks']['rwgc_platform_admin_notices'] ) );
check( 'and to plain admin_notices', isset( $GLOBALS['hooks']['admin_notices'] ) );

$_GET['page'] = 'rwgo-reports';
ob_start();
do_action( 'rwgc_platform_admin_notices' ); // App shell (admin_notices removed).
do_action( 'admin_notices' );               // Would print again on a non-shell screen.
$out = ob_get_clean();
check( 'shown on a Geo Optimise shell screen', false !== strpos( $out, 'Please review these promoted tests' ) && false !== strpos( $out, '/edit/5' ) );
check( 'shown once per page', 1 === substr_count( $out, 'Please review these promoted tests' ) );
check( 'reads up to 200 promotions', 200 === RWGO_Promotion_Log::$asked );

echo 0 === $fails ? "OK\n" : "FAILED ({$fails})\n";
exit( 0 === $fails ? 0 : 1 );
