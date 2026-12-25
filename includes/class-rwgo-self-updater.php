<?php
/**
 * Update check used when Geo Core does not provide one.
 *
 * The WordPress.org Geo Core package loads a stub whose register() ignores
 * this plugin. Support Connector checks the catalog itself. Optimise does too,
 * only in that case, so a ReactWoo-channel Geo Core does not check twice.
 *
 * The catalog returns 401 for reactwoo-geo-optimise unless a license token is
 * sent. The token must cover Geo Optimise. A Geo Core Pro token is not used.
 * This class does not publish a download URL of its own.
 *
 * @package ReactWooGeoOptimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fallback plugin update check.
 */
class RWGO_Self_Updater {

	const CATALOG_SLUG = 'reactwoo-geo-optimise';

	const CHECK_URL = 'https://api.reactwoo.com/api/v5/updates/check';

	const PACKAGE_PREFIX = 'https://api.reactwoo.com/rwgo-update-placeholder/';

	/**
	 * @param bool $core_filter_hooked Geo Core's real updater filter is already registered.
	 * @return bool
	 */
	public static function should_install_fallback( $core_filter_hooked ) {
		return ! $core_filter_hooked;
	}

	/**
	 * @return void
	 */
	public static function register_fallback() {
		$hooked = false;
		if ( function_exists( 'has_filter' ) && class_exists( 'RWGC_Satellite_Updater', false ) ) {
			$hooked = false !== has_filter( 'pre_set_site_transient_update_plugins', array( 'RWGC_Satellite_Updater', 'filter_update_transient' ) );
		}
		if ( ! self::should_install_fallback( $hooked ) || ! function_exists( 'add_filter' ) ) {
			return;
		}
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'filter_update_transient' ), 50, 1 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'filter_upgrader_pre_download' ), 10, 4 );
		add_filter( 'plugins_api', array( __CLASS__, 'filter_plugins_api' ), 50, 3 );
	}

	/**
	 * @param object $stored   Previously saved transient.
	 * @param object $incoming Transient about to be saved.
	 * @return bool
	 */
	public static function is_last_checked_only( $stored, $incoming ) {
		if ( ! is_object( $stored ) || ! is_object( $incoming ) ) {
			return false;
		}
		if ( $stored === $incoming ) {
			return true;
		}
		$left  = clone $stored;
		$right = clone $incoming;
		unset( $left->last_checked, $right->last_checked );
		return $left == $right;
	}

	/**
	 * Decide whether the check response is a newer installable offer.
	 *
	 * @param string $current   Installed version.
	 * @param int    $http_code HTTP status.
	 * @param mixed  $data      Decoded JSON.
	 * @return array{version:string,package:string}|null
	 */
	public static function offer_from_response( $current, $http_code, $data ) {
		if ( 200 !== (int) $http_code || ! is_array( $data ) ) {
			return null;
		}
		if ( empty( $data['update'] ) || empty( $data['version'] ) || empty( $data['download_url'] ) ) {
			return null;
		}
		$version = (string) $data['version'];
		$package = (string) $data['download_url'];
		if ( ! self::package_is_https( $package ) ) {
			return null;
		}
		if ( version_compare( (string) $current, $version, '>=' ) ) {
			return null;
		}
		$rows = array( $data );
		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$rows[] = $data['data'];
		}
		$offer = array_merge(
			array(
				'version' => $version,
				'package' => $package,
			),
			self::metadata_from_rows( $rows )
		);
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && array_key_exists( 'sha256', $row ) ) {
				$offer['sha256'] = $row['sha256'];
				break;
			}
		}
		return $offer;
	}

	/**
	 * @param object               $transient Update transient.
	 * @param string               $basename  Plugin basename.
	 * @param array<string,string> $offer     Version and package URL.
	 * @return object
	 */
	public static function apply_offer( $transient, $basename, array $offer ) {
		if ( ! is_object( $transient ) || '' === (string) $basename ) {
			return $transient;
		}
		if ( ! isset( $transient->response ) || ! is_array( $transient->response ) ) {
			$transient->response = array();
		}
		$info              = new stdClass();
		$info->slug        = self::CATALOG_SLUG;
		$info->plugin      = (string) $basename;
		$info->new_version = (string) $offer['version'];
		$info->package     = self::PACKAGE_PREFIX . rawurlencode( self::CATALOG_SLUG )
			. '?version=' . rawurlencode( (string) $offer['version'] )
			. '&current=' . rawurlencode( isset( $offer['current'] ) ? (string) $offer['current'] : '' );
		self::apply_metadata( $info, $offer, false );
		$transient->response[ (string) $basename ] = $info;
		return $transient;
	}

	/**
	 * Plugin details ("View details") for this plugin, with release metadata.
	 *
	 * @param mixed  $result Existing API result.
	 * @param string $action plugins_api action.
	 * @param mixed  $args   Request args.
	 * @return mixed
	 */
	public static function filter_plugins_api( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}
		$slug = '';
		if ( is_object( $args ) && isset( $args->slug ) ) {
			$slug = (string) $args->slug;
		} elseif ( is_array( $args ) && isset( $args['slug'] ) ) {
			$slug = (string) $args['slug'];
		}
		if ( self::CATALOG_SLUG !== $slug ) {
			return $result;
		}
		$current = defined( 'RWGO_VERSION' ) ? RWGO_VERSION : '';
		$offer   = self::request_offer( $current );
		if ( ! is_array( $offer ) || empty( $offer['version'] ) ) {
			return $result;
		}
		$api                = new stdClass();
		$api->name          = 'ReactWoo Geo Optimise';
		$api->slug          = self::CATALOG_SLUG;
		$api->version       = (string) $offer['version'];
		$api->download_link = self::PACKAGE_PREFIX . rawurlencode( self::CATALOG_SLUG )
			. '?version=' . rawurlencode( (string) $offer['version'] )
			. '&current=' . rawurlencode( (string) $current );
		$api->sections      = array(
			'description' => 'ReactWoo Geo Optimise.',
		);
		self::apply_metadata( $api, $offer, true );
		return $api;
	}

	/**
	 * @param object $transient Update transient.
	 * @return object
	 */
	public static function filter_update_transient( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) || ! is_array( $transient->checked ) ) {
			return $transient;
		}
		if ( function_exists( 'get_site_transient' ) && self::is_last_checked_only( get_site_transient( 'update_plugins' ), $transient ) ) {
			return $transient;
		}
		$basename = defined( 'RWGO_FILE' ) ? plugin_basename( RWGO_FILE ) : 'reactwoo-geo-optimise/reactwoo-geo-optimise.php';
		if ( ! isset( $transient->checked[ $basename ] ) ) {
			return $transient;
		}
		$current = (string) $transient->checked[ $basename ];
		$offer   = self::request_offer( $current );
		if ( null === $offer ) {
			return $transient;
		}
		$offer['current'] = $current;
		return self::apply_offer( $transient, $basename, $offer );
	}

	/**
	 * @param mixed  $reply   Short-circuit result.
	 * @param string $package Package URL from the transient.
	 * @return mixed
	 */
	public static function filter_upgrader_pre_download( $reply, $package ) {
		if ( false !== $reply || ! is_string( $package ) || 0 !== strpos( $package, self::PACKAGE_PREFIX ) ) {
			return $reply;
		}
		$current = '';
		$parts   = explode( '?', $package, 2 );
		if ( isset( $parts[1] ) ) {
			$query = array();
			parse_str( (string) $parts[1], $query );
			if ( isset( $query['current'] ) && is_scalar( $query['current'] ) ) {
				$current = (string) $query['current'];
			}
		}
		$offer = self::request_offer( $current );
		if ( null === $offer || ! self::package_is_https( $offer['package'] ) || ! function_exists( 'download_url' ) ) {
			return $reply;
		}
		$sha256 = array_key_exists( 'sha256', $offer ) ? $offer['sha256'] : null;
		if ( null === $sha256 || '' === $sha256 ) {
			// 420a D13: no checksum, no download.
			return new WP_Error(
				'rwgo_updater_sha256_missing',
				'ReactWoo did not send a checksum for this update, so it was not installed. Open Plugins and try again.'
			);
		}
		if ( ! self::sha256_is_well_formed( $sha256 ) ) {
			// 420a D13: a non-string or non-64-hex checksum is refused before downloading.
			return new WP_Error(
				'rwgo_updater_bad_sha256',
				'ReactWoo returned an invalid checksum for this update, so it was not downloaded.'
			);
		}
		return self::verify_download( download_url( $offer['package'], 300 ), $sha256 );
	}

	/**
	 * Check a downloaded update zip against the sha256 published by reactwoo-api.
	 *
	 * reactwoo-api publishes a sha256 for every release (it refuses to publish
	 * without one), so a missing value fails closed (420a D13).
	 * When it sends one, the file must match; a malformed value fails closed.
	 *
	 * @param mixed $tmp_file Result of download_url(): local path or WP_Error.
	 * @param mixed $sha256   Expected sha256 from the API, or null when absent.
	 * @return mixed The verified local path, the original error, or a WP_Error.
	 */
	public static function verify_download( $tmp_file, $sha256 ) {
		if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $tmp_file ) ) || ( class_exists( 'WP_Error', false ) && $tmp_file instanceof WP_Error ) || ! is_string( $tmp_file ) || '' === $tmp_file ) {
			return $tmp_file;
		}
		if ( null === $sha256 || '' === $sha256 ) {
			self::discard_download( $tmp_file );
			return new WP_Error(
				'rwgo_updater_sha256_missing',
				'ReactWoo did not send a checksum for this update, so it was not installed. Open Plugins and try again.'
			);
		}
		$expected = is_string( $sha256 ) ? strtolower( trim( $sha256 ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) ) {
			self::discard_download( $tmp_file );
			return new WP_Error(
				'rwgo_updater_bad_sha256',
				'ReactWoo returned an invalid checksum for this update, so it was not installed.'
			);
		}
		$actual = is_readable( $tmp_file ) ? hash_file( 'sha256', $tmp_file ) : false;
		if ( ! is_string( $actual ) || ! hash_equals( $expected, strtolower( $actual ) ) ) {
			self::discard_download( $tmp_file );
			return new WP_Error(
				'rwgo_updater_sha256_mismatch',
				'The downloaded ReactWoo update did not match its published checksum, so it was not installed. Open Plugins and try again.'
			);
		}
		return $tmp_file;
	}

	/**
	 * True when the value is a sha256 hex digest (64 hex characters).
	 *
	 * @param mixed $sha256 Value from the API.
	 * @return bool
	 */
	public static function sha256_is_well_formed( $sha256 ) {
		return is_string( $sha256 ) && 1 === preg_match( '/^[a-f0-9]{64}$/', strtolower( trim( $sha256 ) ) );
	}

	/**
	 * @param string $tmp_file Downloaded temp file.
	 * @return void
	 */
	private static function discard_download( $tmp_file ) {
		if ( is_string( $tmp_file ) && '' !== $tmp_file && file_exists( $tmp_file ) ) {
			unlink( $tmp_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}

	/**
	 * Signed catalog URLs must be https and must not carry the license token.
	 *
	 * @param string $package Download URL.
	 * @return bool
	 */
	public static function package_is_https( $package ) {
		if ( ! is_string( $package ) || ! preg_match( '#^https://#i', $package ) ) {
			return false;
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $package ) : parse_url( $package );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$haystack = strtolower( $package );
		if ( false !== strpos( $haystack, 'bearer ' ) || false !== strpos( $haystack, 'license_key' ) || false !== strpos( $haystack, 'access_token' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * @param string $current Installed version.
	 * @return array{version:string,package:string}|null
	 */
	public static function request_offer( $current ) {
		$bearer = self::bearer();
		if ( '' === $bearer ) {
			return null;
		}
		$body = array(
			'slug'            => self::CATALOG_SLUG,
			'current_version' => (string) $current,
			'channel'         => 'stable',
			'site_host'       => self::site_host(),
		);
		$forced = apply_filters( 'rwgo_self_updater_http', null, $body );
		if ( is_array( $forced ) && isset( $forced['code'] ) ) {
			return self::offer_from_response( $current, (int) $forced['code'], isset( $forced['data'] ) ? $forced['data'] : null );
		}
		if ( ! function_exists( 'wp_remote_post' ) ) {
			return null;
		}
		$response = wp_remote_post(
			self::CHECK_URL,
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $bearer,
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return self::offer_from_response( $current, $code, $data );
	}

	/**
	 * @return string
	 */
	private static function bearer() {
		$forced = apply_filters( 'rwgo_self_updater_bearer', null );
		if ( is_string( $forced ) ) {
			return self::entitled_bearer( $forced );
		}
		if ( ! class_exists( 'RWGO_Platform_Client', false ) ) {
			return '';
		}
		$token = RWGO_Platform_Client::get_bearer_for_updates();
		return self::entitled_bearer( is_string( $token ) ? $token : '' );
	}

	/**
	 * Update checks run only with a token whose package or product_slugs covers Geo Optimise.
	 *
	 * @param string $token Bearer.
	 * @return string
	 */
	private static function entitled_bearer( $token ) {
		if ( ! is_string( $token ) || '' === $token || ! class_exists( 'RWGO_Platform_Client', false ) ) {
			return '';
		}
		if ( ! RWGO_Platform_Client::token_covers_optimise( $token ) ) {
			return '';
		}
		return $token;
	}

	/**
	 * @return string
	 */
	private static function site_host() {
		if ( ! function_exists( 'home_url' ) ) {
			return 'localhost';
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? $host : 'localhost';
	}

	/**
	 * Release metadata keys carried from the update check to the Plugins screen.
	 */
	const METADATA_KEYS = array( 'icons', 'banners', 'tested', 'requires', 'requires_php', 'changelog_html' );

	/**
	 * Read icons, banners, tested/tested_up_to, requires/min_wp, min_php and changelog_html
	 * from the update check response. Missing or empty values are left out.
	 *
	 * @param array<int, mixed> $rows Response objects, outermost first.
	 * @return array<string, mixed>
	 */
	public static function metadata_from_rows( array $rows ) {
		$pick = static function ( $keys ) use ( $rows ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				foreach ( $keys as $key ) {
					if ( isset( $row[ $key ] ) && '' !== $row[ $key ] && array() !== $row[ $key ] ) {
						return $row[ $key ];
					}
				}
			}
			return null;
		};
		$out  = array();
		$icons = self::sanitize_url_map( $pick( array( 'icons' ) ) );
		if ( $icons ) {
			$out['icons'] = $icons;
		}
		$banners = self::sanitize_url_map( $pick( array( 'banners' ) ) );
		if ( $banners ) {
			$out['banners'] = $banners;
		}
		$tested = $pick( array( 'tested_up_to', 'tested' ) );
		if ( is_scalar( $tested ) && '' !== trim( (string) $tested ) ) {
			$out['tested'] = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $tested ) : trim( (string) $tested );
		}
		$requires = $pick( array( 'min_wp', 'requires' ) );
		if ( is_scalar( $requires ) && '' !== trim( (string) $requires ) ) {
			$out['requires'] = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $requires ) : trim( (string) $requires );
		}
		$requires_php = $pick( array( 'min_php', 'requires_php' ) );
		if ( is_scalar( $requires_php ) && '' !== trim( (string) $requires_php ) ) {
			$out['requires_php'] = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $requires_php ) : trim( (string) $requires_php );
		}
		$changelog = $pick( array( 'changelog_html' ) );
		if ( is_string( $changelog ) && '' !== trim( $changelog ) ) {
			$out['changelog_html'] = function_exists( 'wp_kses_post' ) ? wp_kses_post( $changelog ) : $changelog;
		}
		return $out;
	}

	/**
	 * Keep only http(s) URLs from an icons or banners map.
	 *
	 * @param mixed $map Map of size => URL.
	 * @return array<string, string>
	 */
	private static function sanitize_url_map( $map ) {
		if ( is_string( $map ) && '' !== trim( $map ) ) {
			$map = array( 'default' => $map );
		}
		if ( ! is_array( $map ) ) {
			return array();
		}
		$out = array();
		foreach ( $map as $key => $url ) {
			if ( ! is_string( $key ) || ! is_string( $url ) || ! preg_match( '#^https?://#i', trim( $url ) ) ) {
				continue;
			}
			$clean = function_exists( 'esc_url_raw' ) ? esc_url_raw( trim( $url ) ) : trim( $url );
			if ( '' !== $clean ) {
				$out[ function_exists( 'sanitize_key' ) ? sanitize_key( $key ) : strtolower( (string) $key ) ] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Copy release metadata onto an update row or a plugin information object.
	 *
	 * @param stdClass             $target        Update row or plugins_api result.
	 * @param array<string, mixed> $info          Offer with optional metadata.
	 * @param bool                 $with_sections Also set sections['changelog'] (plugins_api).
	 * @return void
	 */
	private static function apply_metadata( $target, $info, $with_sections ) {
		if ( ! is_object( $target ) || ! is_array( $info ) ) {
			return;
		}
		foreach ( array( 'icons', 'banners' ) as $key ) {
			if ( ! empty( $info[ $key ] ) && is_array( $info[ $key ] ) ) {
				$target->{$key} = $info[ $key ];
			}
		}
		foreach ( array( 'tested', 'requires', 'requires_php' ) as $key ) {
			if ( ! empty( $info[ $key ] ) && is_scalar( $info[ $key ] ) ) {
				$target->{$key} = (string) $info[ $key ];
			}
		}
		if ( $with_sections && ! empty( $info['changelog_html'] ) && is_string( $info['changelog_html'] ) ) {
			if ( ! isset( $target->sections ) || ! is_array( $target->sections ) ) {
				$target->sections = array();
			}
			$target->sections['changelog'] = $info['changelog_html'];
		}
	}
}
