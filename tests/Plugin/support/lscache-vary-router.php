<?php
/**
 * Isolated HTTP request for the shared LiteSpeed vary tests.
 *
 * @package ReactWoo_Geo_Optimise
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );
define( 'ABSPATH', dirname( __DIR__, 3 ) . '/' );

$q = json_decode( (string) file_get_contents( 'php://input' ), true );
if ( ! is_array( $q ) ) {
	echo 'ready';
	return true;
}
$GLOBALS['hooks']   = array();
$GLOBALS['options'] = isset( $q['options'] ) ? $q['options'] : array();
$GLOBALS['writes']  = 0;

/**
 * Record a hook.
 *
 * @param string   $hook Hook.
 * @param callable $cb   Callback.
 * @param int      $priority Priority.
 * @return true
 */
function add_filter( $hook, $cb, $priority = 10 ) {
	$GLOBALS['hooks'][ $hook ][] = array( $cb, $priority );
	return true;
}

/**
 * Record an action.
 *
 * @param string   $hook Hook.
 * @param callable $cb   Callback.
 * @param int      $priority Priority.
 * @return true
 */
function add_action( $hook, $cb, $priority = 10 ) {
	return add_filter( $hook, $cb, $priority );
}

/**
 * @param string $hook Hook.
 * @return array<int, array>
 */
function rwgo_test_hooks( $hook ) {
	$hooks = isset( $GLOBALS['hooks'][ $hook ] ) ? $GLOBALS['hooks'][ $hook ] : array();
	usort(
		$hooks,
		static function ( $a, $b ) {
			return $a[1] <=> $b[1];
		}
	);
	return $hooks;
}

/**
 * @param string $hook  Hook.
 * @param mixed  $value Value.
 * @return mixed
 */
function apply_filters( $hook, $value ) {
	foreach ( rwgo_test_hooks( $hook ) as $h ) {
		$value = call_user_func( $h[0], $value );
	}
	return $value;
}

/**
 * @param string $hook Hook.
 * @return void
 */
function do_action( $hook ) {
	foreach ( rwgo_test_hooks( $hook ) as $h ) {
		call_user_func( $h[0] );
	}
}

/**
 * @param string $key     Option.
 * @param mixed  $default Default.
 * @return mixed
 */
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default;
}

/**
 * @param string $key   Option.
 * @param mixed  $value Value.
 * @return true
 */
function update_option( $key, $value ) {
	++$GLOBALS['writes'];
	$GLOBALS['options'][ $key ] = $value;
	return true;
}

/**
 * @return bool
 */
function is_admin() {
	return false;
}

header( 'Content-Type: application/json' );
header_register_callback(
	static function () {
		header( 'X-Test-Sentinel: preserved' );
	}
);

if ( ! empty( $q['litespeed'] ) ) {
	define( 'LSCWP_V', '1.0' );
}
if ( array_key_exists( 'filter', $q ) ) {
	add_filter(
		'rwgo_lscache_shared_vary_enabled',
		static function () use ( $q ) {
			return $q['filter'];
		}
	);
}

$legacy = __DIR__ . '/rw-lscache-vary.php';
$mode   = isset( $q['legacy'] ) ? $q['legacy'] : '';
if ( 'before' === $mode ) {
	require $legacy;
}

require ABSPATH . 'includes/class-rwgo-assignment.php';
require ABSPATH . 'includes/class-rwgo-sitewide.php';
require ABSPATH . 'includes/class-rwgo-cache-compat.php';

$times = ! empty( $q['repeat'] ) ? 3 : 1;
for ( $i = 0; $i < $times; $i++ ) {
	RWGO_Cache_Compat::init();
}
if ( 'after' === $mode ) {
	require $legacy;
}

$cases = array(
	array(),
	array( 'rwgo_ab', 'rwgo_site' ),
	array( 4 => 'RWGO_SITE', 7 => ' woocommerce_cart_hash ', 9 => ' rwgo_site ', 12 => 'rwgo_site_extra', 15 => 'rwgo_ab' ),
	array( '', false, null, 0, 12, 'rwgo_site' ),
	array( 'rwgo_site', 'rwgo_site' ),
	null,
	false,
	'rwgo_site',
);
$out = array(
	'hooks'    => array(),
	'direct'   => array(),
	'combined' => array(),
	'current'  => array(),
	'writes'   => $GLOBALS['writes'],
);
foreach ( $GLOBALS['hooks'] as $hook => $list ) {
	foreach ( $list as $h ) {
		$out['hooks'][ $hook ][] = array(
			'callback' => is_array( $h[0] ) ? implode( '::', $h[0] ) : ( is_string( $h[0] ) ? $h[0] : 'closure' ),
			'priority' => $h[1],
		);
	}
}
$direct = ! empty( $q['use_legacy_direct'] ) ? 'rw_lscv_drop' : array( 'RWGO_Cache_Compat', 'drop_lscache_site_cookie' );
foreach ( $cases as $case ) {
	$out['direct'][]   = call_user_func( $direct, $case );
	$out['combined'][] = apply_filters( 'litespeed_vary_cookies', is_array( $case ) ? array( 'rwgo_ab' ) : $case );
	$out['current'][]  = apply_filters( 'litespeed_vary_curr_cookies', $case );
}

if ( ! empty( $q['litespeed'] ) ) {
	do_action( 'send_headers' );
	do_action( 'litespeed_init' );
	do_action( 'template_redirect' );
} else {
	$headers = isset( $q['headers'] ) ? $q['headers'] : array();
	$stage   = isset( $q['stage'] ) ? $q['stage'] : 'final';
	if ( 'final' !== $stage ) {
		foreach ( $headers as $h ) {
			header( $h, false );
		}
		if ( 'template' === $stage ) {
			do_action( 'template_redirect' );
			$out['after_template'] = array_values(
				array_filter(
					headers_list(),
					static function ( $line ) {
						return 0 === stripos( $line, 'X-' );
					}
				)
			);
		}
	} else {
		do_action( 'template_redirect' );
		foreach ( $headers as $h ) {
			header( $h, false );
		}
	}
}

echo json_encode( $out );
return true;
