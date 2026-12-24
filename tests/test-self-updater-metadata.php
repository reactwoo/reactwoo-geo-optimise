<?php
/**
 * Decision 415a: release metadata passthrough in the fallback updater.
 *
 * Run with: php tests/test-self-updater-metadata.php
 *
 * Checks that when Geo Core's satellite updater is absent, icons, banners,
 * tested (tested_up_to), requires (min_wp), requires_php (min_php) and
 * changelog_html from the update check reach site_transient_update_plugins
 * and plugins_api, with URLs and HTML sanitized, and that missing or empty
 * metadata degrades gracefully.
 *
 * @package reactwoo-geo-optimise
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'RWGO_VERSION', '0.5.0' );
define( 'RWGO_FILE', dirname( __DIR__ ) . '/reactwoo-geo-optimise.php' );
define( 'RWGO_PATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = 0;
$GLOBALS['rw_posts'] = array();
$GLOBALS['rw_post_response'] = array( 'response' => array( 'code' => 200 ), 'body' => '' );
$GLOBALS['rw_transients'] = array();
$GLOBALS['rw_filters'] = array();
$GLOBALS['rw_site'] = false;
$_SERVER['HTTP_HOST'] = 'shop.reactwoo.com';

function meta_assert( $label, $condition ) {
	if ( $condition ) {
		++$GLOBALS['passed'];
		echo "PASS: {$label}\n";
		return;
	}
	++$GLOBALS['failed'];
	echo "FAIL: {$label}\n";
}

class WP_Error { // phpcs:ignore
	public function __construct( $code = '', $message = '' ) { unset( $code, $message ); }
}
function __( $text, $domain = 'default' ) { unset( $domain ); return $text; } // phpcs:ignore
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { unset( $hook, $callback, $priority, $args ); } // phpcs:ignore
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { // phpcs:ignore
	$GLOBALS['rw_filters'][ $hook ][] = $callback;
}
function has_filter( $hook, $callback = false ) { unset( $hook, $callback ); return false; } // phpcs:ignore
function apply_filters( $tag, $value ) { // phpcs:ignore
	$args = func_get_args();
	if ( 'rwgo_self_updater_http' === $tag && null !== $GLOBALS['rw_http_override'] ) {
		return $GLOBALS['rw_http_override'];
	}
	if ( 'rwgo_self_updater_bearer' === $tag ) {
		return 'jwt-token';
	}
	return $value;
	unset( $args );
}
function plugin_basename( $file ) { return 'reactwoo-geo-optimise/' . basename( (string) $file ); } // phpcs:ignore
function home_url( $path = '' ) { unset( $path ); return 'https://shop.reactwoo.com/'; } // phpcs:ignore
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); } // phpcs:ignore
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); } // phpcs:ignore
function wp_json_encode( $value ) { return json_encode( $value ); } // phpcs:ignore
function is_wp_error( $thing ) { return $thing instanceof WP_Error; } // phpcs:ignore
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); } // phpcs:ignore
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); } // phpcs:ignore
function esc_url_raw( $url ) { // phpcs:ignore
	$url = trim( (string) $url );
	return preg_match( '#^https?://#i', $url ) ? str_replace( array( '"', "'", '<', '>', ' ' ), '', $url ) : '';
}
function wp_kses_post( $html ) { // phpcs:ignore
	$html = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $html );
	return preg_replace( '#\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')#i', '', $html );
}
function wp_remote_post( $url, $args = array() ) { // phpcs:ignore
	$GLOBALS['rw_posts'][] = array( 'url' => $url, 'args' => $args );
	return $GLOBALS['rw_post_response'];
}
function wp_remote_get( $url, $args = array() ) { unset( $args ); $GLOBALS['rw_posts'][] = array( 'url' => $url ); return $GLOBALS['rw_post_response']; } // phpcs:ignore
function wp_remote_retrieve_response_code( $r ) { return isset( $r['response']['code'] ) ? (int) $r['response']['code'] : 0; } // phpcs:ignore
function wp_remote_retrieve_body( $r ) { return isset( $r['body'] ) ? (string) $r['body'] : ''; } // phpcs:ignore
function wp_remote_retrieve_header( $r, $h ) { unset( $r, $h ); return ''; } // phpcs:ignore
function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['rw_transients'][ $key ] = array( 'value' => $value, 'ttl' => (int) $ttl ); return true; } // phpcs:ignore
function get_transient( $key ) { return isset( $GLOBALS['rw_transients'][ $key ] ) ? $GLOBALS['rw_transients'][ $key ]['value'] : false; } // phpcs:ignore
function delete_transient( $key ) { unset( $GLOBALS['rw_transients'][ $key ] ); return true; } // phpcs:ignore
function get_site_transient( $key ) { return 'update_plugins' === $key ? $GLOBALS['rw_site'] : false; } // phpcs:ignore
function download_url( $url, $timeout = 300 ) { unset( $url, $timeout ); return '/tmp/update.zip'; } // phpcs:ignore
$GLOBALS['rw_http_override'] = null;



class RWGO_Platform_Client { // phpcs:ignore
	public static function get_bearer_for_updates() { return 'jwt-token'; }
	public static function token_covers_optimise( $token ) { return '' !== (string) $token; }
}

require_once dirname( __DIR__ ) . '/includes/class-rwgo-self-updater.php';

$basename = 'reactwoo-geo-optimise/reactwoo-geo-optimise.php';
$signed   = 'https://downloads.reactwoo.com/r2/reactwoo-geo-optimise-0.99.0.zip?X-Amz-Signature=abc';

function meta_reset() {
	$GLOBALS['rw_transients'] = array();
	$GLOBALS['rw_posts']      = array();
	if ( method_exists( 'RWGO_Self_Updater', 'clear_request_cache_for_tests' ) ) {
		RWGO_Self_Updater::clear_request_cache_for_tests();
	}
}

function meta_respond( array $body ) {
	$GLOBALS['rw_post_response'] = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $body ) );
	$GLOBALS['rw_http_override'] = array( 'code' => 200, 'data' => $body );
}

function meta_transient() {
	$t          = new stdClass();
	$t->checked = array( 'reactwoo-geo-optimise/reactwoo-geo-optimise.php' => '0.5.0' );
	return RWGO_Self_Updater::filter_update_transient( $t );
}

function meta_api() {
	$args       = new stdClass();
	$args->slug = 'reactwoo-geo-optimise';
	return RWGO_Self_Updater::filter_plugins_api( false, 'plugin_information', $args );
}

$full = array(
	'update'        => true,
	'download_url'  => $signed,
	'version'       => '0.99.0',
	'icons'         => array(
		'1x'  => 'https://example.com/icon-128x128.png',
		'2x'  => 'https://example.com/icon-256x256.png',
		'bad' => 'javascript:alert(1)',
		'ftp' => 'ftp://example.com/icon.png',
	),
	'banners'       => array(
		'low'  => 'https://example.com/banner-772x250.png',
		'high' => 'https://example.com/banner-1544x500.png',
	),
	'min_wp'        => '6.2',
	'tested_up_to'  => '7.2',
	'min_php'       => '7.4',
	'changelog_html' => '<h4>0.99.0</h4><ul><li>Fixed &amp; improved</li></ul><script>alert(1)</script>',
);

// Unit-level parsing.
$meta = RWGO_Self_Updater::metadata_from_rows( array( $full ) );
meta_assert( 'icons keep only http(s) URLs', isset( $meta['icons'] ) && array( '1x' => 'https://example.com/icon-128x128.png', '2x' => 'https://example.com/icon-256x256.png' ) === $meta['icons'] );
meta_assert( 'banners are read', isset( $meta['banners']['low'], $meta['banners']['high'] ) );
meta_assert( 'tested_up_to maps to tested', isset( $meta['tested'] ) && '7.2' === $meta['tested'] );
meta_assert( 'min_wp maps to requires', isset( $meta['requires'] ) && '6.2' === $meta['requires'] );
meta_assert( 'min_php maps to requires_php', isset( $meta['requires_php'] ) && '7.4' === $meta['requires_php'] );
meta_assert( 'changelog_html is kept and scripts are stripped', isset( $meta['changelog_html'] ) && false !== strpos( $meta['changelog_html'], '<h4>0.99.0</h4>' ) && false === stripos( $meta['changelog_html'], '<script' ) );
$alias = RWGO_Self_Updater::metadata_from_rows( array( array( 'tested' => '7.1', 'requires' => '6.0' ) ) );
meta_assert( 'tested and requires are accepted when tested_up_to and min_wp are absent', '7.1' === $alias['tested'] && '6.0' === $alias['requires'] );
$nested = RWGO_Self_Updater::metadata_from_rows( array( array( 'update' => true ), array( 'tested_up_to' => '7.2' ) ) );
meta_assert( 'metadata nested in a data object is read', isset( $nested['tested'] ) && '7.2' === $nested['tested'] );
meta_assert( 'missing metadata yields an empty map', array() === RWGO_Self_Updater::metadata_from_rows( array( array( 'version' => '1.0.0' ) ) ) );
meta_assert(
	'empty metadata yields an empty map',
	array() === RWGO_Self_Updater::metadata_from_rows(
		array(
			array(
				'icons'          => array(),
				'banners'        => null,
				'tested_up_to'   => '',
				'min_wp'         => '  ',
				'changelog_html' => '',
			),
		)
	)
);
meta_assert( 'a string icon becomes icons.default', array( 'default' => 'https://example.com/i.png' ) === RWGO_Self_Updater::metadata_from_rows( array( array( 'icons' => 'https://example.com/i.png' ) ) )['icons'] );

// Full metadata through the transient and plugins_api.
meta_reset();
meta_respond( $full );
$updated = meta_transient();
$row     = isset( $updated->response[ $basename ] ) ? $updated->response[ $basename ] : null;
meta_assert( 'the transient offers the newer version', is_object( $row ) && '0.99.0' === $row->new_version );
meta_assert( 'the transient row carries icons', is_object( $row ) && isset( $row->icons['1x'], $row->icons['2x'] ) && ! isset( $row->icons['bad'], $row->icons['ftp'] ) );
meta_assert( 'the transient row carries banners', is_object( $row ) && isset( $row->banners['low'], $row->banners['high'] ) );
meta_assert( 'the transient row carries tested 7.2', is_object( $row ) && isset( $row->tested ) && '7.2' === $row->tested );
meta_assert( 'the transient row carries requires 6.2', is_object( $row ) && isset( $row->requires ) && '6.2' === $row->requires );
meta_assert( 'the transient row does not expose the signed URL', is_object( $row ) && false === strpos( json_encode( $row ), 'X-Amz-' ) );
foreach ( $GLOBALS['rw_transients'] as $key => $cached ) {
	if ( 0 === strpos( (string) $key, 'no-cache-' ) ) {
		meta_assert( 'the offer cache keeps metadata but not the signed URL', false === strpos( json_encode( $cached ), 'X-Amz-' ) );
	}
}

$api = meta_api();
meta_assert( 'plugins_api returns plugin information', is_object( $api ) && 'reactwoo-geo-optimise' === $api->slug && '0.99.0' === $api->version );
meta_assert( 'plugins_api carries icons and banners', is_object( $api ) && isset( $api->icons['2x'], $api->banners['high'] ) );
meta_assert( 'plugins_api carries tested and requires', is_object( $api ) && isset( $api->tested, $api->requires ) && '7.2' === $api->tested && '6.2' === $api->requires );
meta_assert( 'plugins_api puts changelog_html in sections.changelog', is_object( $api ) && isset( $api->sections['changelog'] ) && false !== strpos( $api->sections['changelog'], '<li>Fixed &amp; improved</li>' ) && false === stripos( $api->sections['changelog'], '<script' ) );
meta_assert( 'plugins_api keeps the description section', is_object( $api ) && isset( $api->sections['description'] ) );
$other       = new stdClass();
$other->slug = 'some-other-plugin';
meta_assert( 'plugins_api ignores other plugins', 'keep' === RWGO_Self_Updater::filter_plugins_api( 'keep', 'plugin_information', $other ) );



// Missing metadata: nothing is added, the update still works.
meta_reset();
meta_respond( array( 'update' => true, 'download_url' => $signed, 'version' => '0.99.0' ) );
$updated = meta_transient();
$row     = isset( $updated->response[ $basename ] ) ? $updated->response[ $basename ] : null;
meta_assert( 'without metadata the update row is still offered', is_object( $row ) && '0.99.0' === $row->new_version );
meta_assert( 'without metadata no icons, banners, tested or requires are set', is_object( $row ) && ! isset( $row->icons, $row->banners, $row->tested, $row->requires ) );
$api = meta_api();
meta_assert( 'without metadata plugins_api adds no changelog', is_object( $api ) && ! isset( $api->sections['changelog'] ) && ! isset( $api->icons ) );

// Empty metadata.
meta_reset();
meta_respond( array( 'update' => true, 'download_url' => $signed, 'version' => '0.99.0', 'icons' => array(), 'banners' => array( 'low' => '' ), 'tested_up_to' => '', 'min_wp' => null, 'changelog_html' => '   ' ) );
$updated = meta_transient();
$row     = isset( $updated->response[ $basename ] ) ? $updated->response[ $basename ] : null;
meta_assert( 'empty metadata adds no icons, banners, tested or requires', is_object( $row ) && ! isset( $row->icons, $row->banners, $row->tested, $row->requires ) );
$api = meta_api();
meta_assert( 'empty changelog_html adds no changelog section', is_object( $api ) && ! isset( $api->sections['changelog'] ) );

echo "\n{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit( $GLOBALS['failed'] > 0 ? 1 : 0 );
