<?php
/**
 * Per-request record of which experiment arm was actually delivered (D1).
 *
 * Measurement (exposure, the tracking config, conversions) must describe what
 * the visitor saw, not what they were assigned. A page test arm counts as
 * delivered on this request only when all of these hold:
 *
 * - the page being rendered is one of the test's arm pages (original page =
 *   control, a variant page = that variant);
 * - no site-wide test took over this request's body, and no header/footer
 *   split suppressed page tests (RWGO_Sitewide::request_suppresses_page_tests());
 * - the visitor belongs to this test in its exclusion layer, if any (RG-4);
 * - this is not an admin "no swap" preview, and variant B is routable;
 * - the visitor already has an assignment for the test (made by the page
 *   swapper, never here), and it equals the rendered arm.
 *
 * Anything else records nothing. Before 0.5.15, exposure and conversions used
 * the assignment, so a page test switched off by a site-wide header/footer test
 * was still measured as if each visitor had seen their assigned arm.
 *
 * Delivered arms are also kept in a signed, HttpOnly cookie (rwgo_dlv) so that
 * conversions sent later through REST, including from cached pages, can be
 * checked against a real delivery. Each entry carries the experiment's
 * measurement epoch: after an epoch change (restart, allocation change) an
 * older delivery no longer attributes conversions until the visitor is
 * delivered again. The cookie is only written when it changes.
 *
 * @package ReactWooGeoOptimise
 */

defined( 'ABSPATH' ) || exit;

/**
 * Delivery registry.
 */
final class RWGO_Delivery {

	const COOKIE      = 'rwgo_dlv';
	const COOKIE_DAYS = 30;
	const MAX_ENTRIES = 50;

	/**
	 * Results for this request, keyed by experiment key.
	 *
	 * @var array<string, array{delivered:bool, arm:string, reason:string}>
	 */
	private static $results = array();

	/**
	 * Delivered arms read from or written to the cookie this request.
	 *
	 * @var array<string, array{a:string, e:int}>|null
	 */
	private static $delivered_map = null;

	/**
	 * Arm the page renders for this test: control on the original page, the
	 * variant id on a variant page, '' when the page is not one of its arms.
	 *
	 * @param array<string, mixed> $cfg     Normalised experiment config.
	 * @param int                  $page_id Page being rendered.
	 * @return string
	 */
	public static function rendered_arm( array $cfg, $page_id ) {
		$page_id = (int) $page_id;
		if ( $page_id <= 0 ) {
			return '';
		}
		if ( (int) ( $cfg['source_page_id'] ?? 0 ) === $page_id ) {
			return 'control';
		}
		foreach ( isset( $cfg['variants'] ) && is_array( $cfg['variants'] ) ? $cfg['variants'] : array() as $row ) {
			if ( is_array( $row ) && ! empty( $row['variant_id'] ) && (int) ( $row['page_id'] ?? 0 ) === $page_id ) {
				return sanitize_key( (string) $row['variant_id'] );
			}
		}
		return '';
	}

	/**
	 * The visitor's existing assignment for a test. Read-only: never assigns.
	 *
	 * @param array<string, mixed> $cfg Experiment config.
	 * @return string
	 */
	public static function assigned_arm( array $cfg ) {
		$key = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
		if ( '' === $key || ! class_exists( 'RWGO_Assignment', false ) ) {
			return '';
		}
		$map = RWGO_Assignment::get_map();
		if ( ! isset( $map[ $key ] ) ) {
			return '';
		}
		$arm   = sanitize_key( (string) $map[ $key ] );
		$slugs = class_exists( 'RWGO_Experiment_Service', false ) ? RWGO_Experiment_Service::assignment_variant_slugs( $cfg ) : array( 'control', 'var_b' );
		return in_array( $arm, $slugs, true ) ? $arm : '';
	}

	/**
	 * Decide, once per request and test, whether an arm was delivered here.
	 *
	 * @param array<string, mixed> $cfg                Experiment config.
	 * @param int                  $page_id            Page being rendered.
	 * @param int                  $experiment_post_id Experiment post id.
	 * @return array{delivered:bool, arm:string, reason:string}
	 */
	public static function resolve( array $cfg, $page_id, $experiment_post_id = 0 ) {
		$key = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
		if ( '' === $key ) {
			return self::result( false, '', 'no_key' );
		}
		if ( isset( self::$results[ $key ] ) ) {
			return self::$results[ $key ];
		}
		if ( class_exists( 'RWGO_Experiment_Repository', false ) && method_exists( 'RWGO_Experiment_Repository', 'normalize_page_bindings' ) ) {
			$cfg = RWGO_Experiment_Repository::normalize_page_bindings( $cfg, (int) $experiment_post_id, false );
		}
		$result               = self::decide( $cfg, (int) $page_id, (int) $experiment_post_id );
		/**
		 * Delivery decision for one page test on this request.
		 *
		 * Returning delivered=true for an arm the visitor did not see corrupts
		 * measurement; this filter exists for diagnostics and tests.
		 *
		 * @param array{delivered:bool, arm:string, reason:string} $result Decision.
		 * @param array<string, mixed>                              $cfg    Experiment config.
		 * @param int                                               $page_id Page id.
		 */
		$result               = apply_filters( 'rwgo_delivery_result', $result, $cfg, (int) $page_id );
		$result               = self::result( ! empty( $result['delivered'] ), (string) ( $result['arm'] ?? '' ), (string) ( $result['reason'] ?? '' ) );
		self::$results[ $key ] = $result;
		if ( $result['delivered'] ) {
			self::remember_delivered( $key, $result['arm'] );
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $cfg                Normalised config.
	 * @param int                  $page_id            Page id.
	 * @param int                  $experiment_post_id Experiment post id.
	 * @return array{delivered:bool, arm:string, reason:string}
	 */
	private static function decide( array $cfg, $page_id, $experiment_post_id ) {
		if ( class_exists( 'RWGO_Sitewide', false ) && RWGO_Sitewide::is_sitewide_config( $cfg ) ) {
			return self::result( false, '', 'sitewide_config' );
		}
		$rendered = self::rendered_arm( $cfg, $page_id );
		if ( '' === $rendered ) {
			return self::result( false, '', 'not_an_arm_page' );
		}
		if ( class_exists( 'RWGO_Sitewide', false ) && RWGO_Sitewide::request_suppresses_page_tests() ) {
			return self::result( false, '', 'sitewide_handled' );
		}
		if ( 'control' === $rendered && self::is_admin_no_swap_preview() ) {
			return self::result( false, '', 'preview' );
		}
		if ( class_exists( 'RWGO_Experiment_Service', false ) && ! RWGO_Experiment_Service::variant_b_is_routable( $cfg, $experiment_post_id ) ) {
			return self::result( false, '', 'variant_not_routable' );
		}
		$assigned = self::assigned_arm( $cfg );
		if ( '' === $assigned ) {
			return self::result( false, '', 'unassigned' );
		}
		if ( $assigned !== $rendered ) {
			return self::result( false, '', 'arm_mismatch' );
		}
		if ( class_exists( 'RWGO_Layers', false ) && ! RWGO_Layers::visitor_in_test( $cfg, false ) ) {
			return self::result( false, '', 'outside_layer_allocation' );
		}
		return self::result( true, $rendered, 'delivered' );
	}

	/**
	 * Server check for an exposure reported by the browser on a cached page:
	 * the same rules, evaluated for the page the browser says it rendered.
	 *
	 * @param array<string, mixed> $cfg                Experiment config.
	 * @param int                  $page_id            Page the browser rendered.
	 * @param string               $arm                Arm the cached page carries.
	 * @param int                  $experiment_post_id Experiment post id.
	 * @return array{delivered:bool, arm:string, reason:string}
	 */
	public static function verify_reported( array $cfg, $page_id, $arm, $experiment_post_id = 0 ) {
		if ( class_exists( 'RWGO_Experiment_Repository', false ) && method_exists( 'RWGO_Experiment_Repository', 'normalize_page_bindings' ) ) {
			$cfg = RWGO_Experiment_Repository::normalize_page_bindings( $cfg, (int) $experiment_post_id, false );
		}
		if ( class_exists( 'RWGO_Sitewide', false ) && RWGO_Sitewide::is_sitewide_config( $cfg ) ) {
			return self::result( false, '', 'sitewide_config' );
		}
		$rendered = self::rendered_arm( $cfg, (int) $page_id );
		if ( '' === $rendered || sanitize_key( (string) $arm ) !== $rendered ) {
			return self::result( false, '', 'not_an_arm_page' );
		}
		if ( class_exists( 'RWGO_Sitewide', false ) && RWGO_Sitewide::would_suppress_page_test( (int) $page_id ) ) {
			return self::result( false, '', 'sitewide_handled' );
		}
		if ( class_exists( 'RWGO_Experiment_Service', false ) && ! RWGO_Experiment_Service::variant_b_is_routable( $cfg, $experiment_post_id ) ) {
			return self::result( false, '', 'variant_not_routable' );
		}
		$assigned = self::assigned_arm( $cfg );
		if ( '' === $assigned ) {
			return self::result( false, '', 'unassigned' );
		}
		if ( $assigned !== $rendered ) {
			return self::result( false, '', 'arm_mismatch' );
		}
		if ( class_exists( 'RWGO_Layers', false ) && ! RWGO_Layers::visitor_in_test( $cfg, false ) ) {
			return self::result( false, '', 'outside_layer_allocation' );
		}
		self::remember_delivered( sanitize_key( (string) $cfg['experiment_key'] ), $rendered );
		return self::result( true, $rendered, 'delivered' );
	}

	/**
	 * Arm this browser was shown for a test, from the signed cookie.
	 *
	 * @param string $experiment_key Key.
	 * @return string
	 */
	public static function delivered_arm( $experiment_key ) {
		$key = sanitize_key( (string) $experiment_key );
		$map = self::delivered_map();
		if ( ! isset( $map[ $key ] ) || $map[ $key ]['e'] !== self::epoch_for( $key ) ) {
			return '';
		}
		return $map[ $key ]['a'];
	}

	/**
	 * Whether this page test is switched off right now for the given arm,
	 * because a site-wide test would handle that arm's page (P21-1). A
	 * conversion sent while suppressed is never credited, even when an earlier
	 * delivery cookie names the arm.
	 *
	 * @param array<string, mixed> $cfg Experiment config.
	 * @param string               $arm Arm.
	 * @return bool
	 */
	public static function currently_suppressed( array $cfg, $arm ) {
		if ( ! class_exists( 'RWGO_Sitewide', false ) ) {
			return false;
		}
		$page_id = self::page_for_arm( $cfg, sanitize_key( (string) $arm ) );
		return $page_id > 0 && RWGO_Sitewide::would_suppress_page_test( $page_id );
	}

	/**
	 * @param array<string, mixed> $cfg Config.
	 * @param string               $arm Arm.
	 * @return int
	 */
	private static function page_for_arm( array $cfg, $arm ) {
		foreach ( isset( $cfg['variants'] ) && is_array( $cfg['variants'] ) ? $cfg['variants'] : array() as $v ) {
			if ( is_array( $v ) && isset( $v['variant_id'] ) && sanitize_key( (string) $v['variant_id'] ) === $arm ) {
				return isset( $v['page_id'] ) ? (int) $v['page_id'] : 0;
			}
		}
		return 'control' === $arm && isset( $cfg['source_page_id'] ) ? (int) $cfg['source_page_id'] : 0;
	}

	/**
	 * Current measurement epoch for a key (1 when epochs are unavailable).
	 *
	 * @param string $key Key.
	 * @return int
	 */
	private static function epoch_for( $key ) {
		return class_exists( 'RWGO_Measurement_Epochs', false ) ? max( 1, (int) RWGO_Measurement_Epochs::current_epoch( $key ) ) : 1;
	}

	/**
	 * Decisions made on this request (diagnostics).
	 *
	 * @return array<string, array{delivered:bool, arm:string, reason:string}>
	 */
	public static function all() {
		return self::$results;
	}

	/**
	 * Tests only.
	 *
	 * @return void
	 */
	public static function reset() {
		self::$results       = array();
		self::$delivered_map = null;
	}

	// ----- Internals ---------------------------------------------------

	/**
	 * @param bool   $delivered Delivered.
	 * @param string $arm       Arm.
	 * @param string $reason    Reason code.
	 * @return array{delivered:bool, arm:string, reason:string}
	 */
	private static function result( $delivered, $arm, $reason ) {
		return array(
			'delivered' => (bool) $delivered,
			'arm'       => $delivered ? sanitize_key( (string) $arm ) : '',
			'reason'    => sanitize_key( (string) $reason ),
		);
	}

	/**
	 * @return bool
	 */
	private static function is_admin_no_swap_preview() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview flag, capability checked.
		if ( empty( $_GET['rwgo_no_swap'] ) || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return false;
		}
		return class_exists( 'RWGO_Admin', false ) && current_user_can( RWGO_Admin::required_capability() );
	}

	/**
	 * @return array<string, array{a:string, e:int}>
	 */
	private static function delivered_map() {
		if ( null !== self::$delivered_map ) {
			return self::$delivered_map;
		}
		self::$delivered_map = array();
		if ( empty( $_COOKIE[ self::COOKIE ] ) || ! is_string( $_COOKIE[ self::COOKIE ] ) ) {
			return self::$delivered_map;
		}
		$raw   = (string) wp_unslash( $_COOKIE[ self::COOKIE ] );
		$parts = explode( '.', $raw, 2 );
		if ( 2 !== count( $parts ) || ! hash_equals( self::sign( $parts[0] ), $parts[1] ) ) {
			return self::$delivered_map;
		}
		$json = base64_decode( strtr( $parts[0], '-_', '+/' ), true );
		$dec  = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( is_array( $dec ) ) {
			foreach ( $dec as $k => $v ) {
				// Entries without an epoch are never trusted.
				if ( is_string( $k ) && '' !== sanitize_key( $k ) && is_array( $v ) && isset( $v['a'], $v['e'] ) && is_string( $v['a'] ) && '' !== sanitize_key( $v['a'] ) && is_int( $v['e'] ) && $v['e'] >= 1 ) {
					self::$delivered_map[ sanitize_key( $k ) ] = array( 'a' => sanitize_key( $v['a'] ), 'e' => $v['e'] );
				}
			}
		}
		return self::$delivered_map;
	}

	/**
	 * @param string $key Experiment key.
	 * @param string $arm Arm.
	 * @return void
	 */
	private static function remember_delivered( $key, $arm ) {
		$map   = self::delivered_map();
		$epoch = self::epoch_for( $key );
		if ( '' === $key || '' === $arm || ( isset( $map[ $key ] ) && $map[ $key ]['a'] === $arm && $map[ $key ]['e'] === $epoch ) ) {
			return;
		}
		$map[ $key ] = array( 'a' => $arm, 'e' => $epoch );
		if ( count( $map ) > self::MAX_ENTRIES ) {
			$map = array_slice( $map, -self::MAX_ENTRIES, null, true );
		}
		self::$delivered_map = $map;
		$payload = rtrim( strtr( base64_encode( (string) wp_json_encode( $map ) ), '+/', '-_' ), '=' );
		$value   = $payload . '.' . self::sign( $payload );
		$_COOKIE[ self::COOKIE ] = $value;
		if ( headers_sent() ) {
			return;
		}
		$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$dom  = defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '';
		setcookie( self::COOKIE, $value, time() + self::COOKIE_DAYS * DAY_IN_SECONDS, $path, $dom, is_ssl(), true );
		if ( class_exists( 'RWGO_Cache_Compat', false ) ) {
			// Like a new assignment cookie: this response must not become the shared cached page.
			RWGO_Cache_Compat::on_new_assignment_cookie();
		}
	}

	/**
	 * @param string $payload Payload.
	 * @return string
	 */
	private static function sign( $payload ) {
		$salt = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'rwgo-delivery';
		return substr( hash_hmac( 'sha256', 'rwgo_dlv|' . (string) $payload, $salt ), 0, 32 );
	}
}
