<?php
/**
 * Decision 417b: client-side sha256 verification of downloaded update zips in the Geo Optimise fallback updater.
 *
 * Run with: php tests/test-self-updater-sha256.php
 *
 * @package reactwoo-geo-optimise
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'RWGO_VERSION', '0.0.1' );
$_SERVER['HTTP_HOST'] = 'shop.reactwoo.com';

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = 0;
$GLOBALS['rw_posts'] = array();
$GLOBALS['rw_post_response'] = array( 'response' => array( 'code' => 200 ), 'body' => '' );
$GLOBALS['rw_get_response'] = array( 'response' => array( 'code' => 200 ), 'body' => '' );
$GLOBALS['rw_http_override'] = null;
$GLOBALS['rw_transients'] = array();
$GLOBALS['rw_downloads'] = array();
$GLOBALS['sha_source'] = '';

function sha_assert( $label, $condition ) {
	if ( $condition ) {
		++$GLOBALS['passed'];
		echo "PASS: {$label}\n";
		return;
	}
	++$GLOBALS['failed'];
	echo "FAIL: {$label}\n";
}

class WP_Error { // phpcs:ignore
	public $code;
	public $message;
	public function __construct( $code = '', $message = '', $data = '' ) { $this->code = (string) $code; $this->message = (string) $message; unset( $data ); }
	public function get_error_code() { return $this->code; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; } // phpcs:ignore
function __( $text, $domain = 'default' ) { unset( $domain ); return $text; } // phpcs:ignore
function add_action( $hook, $callback, $priority = 10, $args = 1 ) { unset( $hook, $callback, $priority, $args ); } // phpcs:ignore
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { unset( $hook, $callback, $priority, $args ); } // phpcs:ignore
function has_filter( $hook, $callback = false ) { unset( $hook, $callback ); return false; } // phpcs:ignore
function apply_filters( $tag, $value ) { // phpcs:ignore
	if ( 'rwgo_self_updater_http' === $tag && null !== $GLOBALS['rw_http_override'] ) {
		return $GLOBALS['rw_http_override'];
	}
	if ( 'rwgo_self_updater_bearer' === $tag ) {
		return 'jwt-token';
	}
	return $value;
}
function plugin_basename( $file ) { return 'reactwoo-geo-optimise/' . basename( (string) $file ); } // phpcs:ignore
function home_url( $path = '' ) { unset( $path ); return 'https://shop.reactwoo.com/'; } // phpcs:ignore
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); } // phpcs:ignore
function untrailingslashit( $s ) { return rtrim( (string) $s, '/\\' ); } // phpcs:ignore
function wp_json_encode( $value ) { return json_encode( $value ); } // phpcs:ignore
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); } // phpcs:ignore
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); } // phpcs:ignore
function wp_remote_post( $url, $args = array() ) { $GLOBALS['rw_posts'][] = array( 'url' => $url, 'args' => $args ); return $GLOBALS['rw_post_response']; } // phpcs:ignore
function wp_remote_get( $url, $args = array() ) { $GLOBALS['rw_posts'][] = array( 'url' => $url, 'args' => $args ); return $GLOBALS['rw_get_response']; } // phpcs:ignore
function wp_remote_retrieve_response_code( $r ) { return isset( $r['response']['code'] ) ? (int) $r['response']['code'] : 0; } // phpcs:ignore
function wp_remote_retrieve_body( $r ) { return isset( $r['body'] ) ? (string) $r['body'] : ''; } // phpcs:ignore
function wp_remote_retrieve_header( $r, $h ) { return isset( $r['headers'][ $h ] ) ? (string) $r['headers'][ $h ] : ''; } // phpcs:ignore
function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['rw_transients'][ $key ] = $value; unset( $ttl ); return true; } // phpcs:ignore
function get_transient( $key ) { return isset( $GLOBALS['rw_transients'][ $key ] ) ? $GLOBALS['rw_transients'][ $key ] : false; } // phpcs:ignore
function delete_transient( $key ) { unset( $GLOBALS['rw_transients'][ $key ] ); return true; } // phpcs:ignore
function get_site_transient( $key ) { unset( $key ); return false; } // phpcs:ignore

/**
 * Fake download: copies the current source zip to a fresh temp file, like download_url().
 */
function download_url( $url, $timeout = 300 ) { // phpcs:ignore
	$GLOBALS['rw_downloads'][] = (string) $url;
	unset( $timeout );
	if ( ! empty( $GLOBALS['sha_download_error'] ) ) {
		return new WP_Error( 'http_404', 'Not found' );
	}
	$tmp = tempnam( sys_get_temp_dir(), 'rwsha' );
	copy( $GLOBALS['sha_source'], $tmp );
	$GLOBALS['sha_last_tmp'] = $tmp;
	return $tmp;
}

class RWGO_Platform_Client { // phpcs:ignore
	public static function get_bearer_for_updates() { return 'jwt-token'; }
	public static function token_covers_optimise( $token ) { return '' !== (string) $token; }
}

require_once dirname( __DIR__ ) . '/includes/class-rwgo-self-updater.php';

function sha_respond( $sha, $include = true ) {
	$data = array( 'update' => true, 'version' => '0.99.0', 'download_url' => 'https://downloads.reactwoo.com/r2/optimise.zip?X-Amz-Signature=abc' );
	if ( $include ) {
		$data['sha256'] = $sha;
	}
	$GLOBALS['rw_http_override'] = array( 'code' => 200, 'data' => $data );
}

// Build a real zip and a tampered copy.
$dir  = sys_get_temp_dir() . '/rw-sha-417b-' . getmypid();
@mkdir( $dir );
$good = $dir . '/good.zip';
$zip  = new ZipArchive();
$zip->open( $good, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'reactwoo-geo-optimise/readme.txt', 'good release' );
$zip->close();
$bad = $dir . '/tampered.zip';
copy( $good, $bad );
file_put_contents( $bad, 'tampered', FILE_APPEND );
$good_sha = hash_file( 'sha256', $good );
sha_assert( 'fixture: tampered zip differs from the good zip', hash_file( 'sha256', $bad ) !== $good_sha );

// Valid zip.
$GLOBALS['sha_source'] = $good;
sha_respond( $good_sha );
$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
sha_assert( 'D4: a valid zip passes verification', is_string( $result ) && is_file( $result ) && $good_sha === hash_file( 'sha256', $result ) );
sha_assert( 'D4: the verified local temp file is returned for WP_Upgrader', is_string( $result ) && isset( $GLOBALS['sha_last_tmp'] ) && $result === $GLOBALS['sha_last_tmp'] );
if ( is_string( $result ) && is_file( $result ) ) {
	unlink( $result );
}

// Uppercase hash with surrounding whitespace is normalized.
sha_respond( '  ' . strtoupper( $good_sha ) . "\n" );
$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
sha_assert( 'D4: an uppercase sha256 is normalized and matches', is_string( $result ) && is_file( $result ) );
if ( is_string( $result ) && is_file( $result ) ) {
	unlink( $result );
}

// Tampered zip.
$GLOBALS['sha_source'] = $bad;
sha_respond( $good_sha );
$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
$tmp    = $GLOBALS['sha_last_tmp'];
sha_assert( 'D4: a tampered zip returns WP_Error', $result instanceof WP_Error && 'rwgo_updater_sha256_mismatch' === $result->get_error_code() );
sha_assert( 'D4: a tampered zip temp file is unlinked', is_string( $tmp ) && ! file_exists( $tmp ) );

// Malformed sha256 fails closed.
$GLOBALS['sha_source'] = $good;
foreach ( array( 'abc123', str_repeat( 'g', 64 ), substr( $good_sha, 0, 63 ), $good_sha . '00', array( $good_sha ) ) as $i => $malformed ) {
	sha_respond( $malformed );
	$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
	$tmp    = $GLOBALS['sha_last_tmp'];
	sha_assert( 'D4: malformed sha256 #' . ( $i + 1 ) . ' returns WP_Error', $result instanceof WP_Error && 'rwgo_updater_bad_sha256' === $result->get_error_code() );
	sha_assert( 'D4: malformed sha256 #' . ( $i + 1 ) . ' unlinks the temp file', is_string( $tmp ) && ! file_exists( $tmp ) );
}

// 420a D13: no sha256 from the API fails closed, before any download.
foreach ( array( 'absent' => array( null, false ), 'null' => array( null, true ), 'empty' => array( '', true ) ) as $label => $case ) {
	sha_respond( $case[0], $case[1] );
	$before = count( $GLOBALS['rw_downloads'] ?? array() );
	$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
	sha_assert( "D13: sha256 {$label} returns WP_Error", $result instanceof WP_Error && 'rwgo_updater_sha256_missing' === $result->get_error_code() );
	sha_assert( "D13: sha256 {$label} downloads nothing", count( $GLOBALS['rw_downloads'] ?? array() ) === $before );
}
$probe = tempnam( sys_get_temp_dir(), 'rwd13' );
$r13   = RWGO_Self_Updater::verify_download( $probe, null );
sha_assert( 'D13: verify_download refuses a missing sha256 and unlinks the file', $r13 instanceof WP_Error && 'rwgo_updater_sha256_missing' === $r13->get_error_code() && ! file_exists( $probe ) );

// 420a D13: malformed (non-string, non-64-hex, whitespace) sha256 is refused before downloading.
foreach ( array( 'abc123', str_repeat( 'g', 64 ), substr( $good_sha, 0, 63 ), $good_sha . '00', '   ', array( $good_sha ), 12345 ) as $i => $malformed ) {
	sha_respond( $malformed );
	$GLOBALS['rw_downloads'] = array();
	$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
	sha_assert( 'D13: malformed sha256 (pre-download) #' . ( $i + 1 ) . ' returns WP_Error without downloading', $result instanceof WP_Error && 'rwgo_updater_bad_sha256' === $result->get_error_code() && array() === $GLOBALS['rw_downloads'] );
}

// A failed download is returned as-is.
$GLOBALS['sha_download_error'] = true;
sha_respond( $good_sha );
$result = RWGO_Self_Updater::filter_upgrader_pre_download( false, 'https://api.reactwoo.com/rwgo-update-placeholder/reactwoo-geo-optimise?version=0.99.0&current=0.5.0' );
sha_assert( 'D4: a download error is passed through unchanged', $result instanceof WP_Error && 'http_404' === $result->get_error_code() );
$GLOBALS['sha_download_error'] = false;

// Direct checks of the verifier.
$copy = $dir . '/copy.zip';
copy( $good, $copy );
sha_assert( 'verify_download returns the file on match', $copy === RWGO_Self_Updater::verify_download( $copy, $good_sha ) && is_file( $copy ) );
$err = new WP_Error( 'x', 'y' );
sha_assert( 'verify_download returns a WP_Error download unchanged', $err === RWGO_Self_Updater::verify_download( $err, $good_sha ) );

@unlink( $good );
@unlink( $bad );
@unlink( $copy );
@rmdir( $dir );

echo "\n{$GLOBALS['passed']} passed, {$GLOBALS['failed']} failed\n";
exit( $GLOBALS['failed'] > 0 ? 1 : 0 );
