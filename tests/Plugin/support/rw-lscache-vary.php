<?php
/**
 * Plugin Name: RW LSCache vary (shared A/B buckets)
 * Description: Drops the per-visitor rwgo_site cookie from the LiteSpeed vary so visitors on the same arm share cache entries. The arm is still keyed by rwgo_ab.
 *
 * Why this is safe: rwgo_ab holds only the arm map ({"rev3-sitewide":"control"}).
 * When the incoming rwgo_ab does not match the arm Geo Optimise serves, or rwgo_site
 * is missing or rewritten, Geo Optimise marks the response no-cache
 * (RWGO_Cache_Compat::on_new_assignment_cookie / rwgo-sitewide-assign), so every
 * cached response was rendered for the arm its rwgo_ab bucket names.
 *
 * Rollback: delete this file, restore the .htaccess backup, purge LSCache.
 *
 * @package RW
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'rw_lscv_drop' ) ) {
	/**
	 * @param mixed $cookies Vary cookie names.
	 * @return mixed
	 */
	function rw_lscv_drop( $cookies ) {
		if ( ! is_array( $cookies ) ) {
			return $cookies;
		}
		return array_values(
			array_filter(
				$cookies,
				static function ( $c ) {
					return 'rwgo_site' !== strtolower( trim( (string) $c ) );
				}
			)
		);
	}

	/**
	 * Rewrite every queued X-LiteSpeed-Vary line into one line without cookie=rwgo_site.
	 *
	 * @return void
	 */
	function rw_lscv_fix_header() {
		if ( headers_sent() ) {
			return;
		}
		$tokens = array();
		$found  = false;
		foreach ( headers_list() as $line ) {
			if ( is_string( $line ) && preg_match( '/^X-LiteSpeed-Vary:\s*(.*)$/i', $line, $m ) ) {
				$found = true;
				foreach ( explode( ',', $m[1] ) as $part ) {
					$part = trim( $part );
					if ( '' === $part || 'cookie=rwgo_site' === strtolower( $part ) ) {
						continue;
					}
					$tokens[ strtolower( $part ) ] = $part;
				}
			}
		}
		if ( ! $found ) {
			return;
		}
		header_remove( 'X-LiteSpeed-Vary' );
		if ( $tokens ) {
			header( 'X-LiteSpeed-Vary: ' . implode( ',', $tokens ), true );
		}
	}
}

add_filter( 'litespeed_vary_cookies', 'rw_lscv_drop', 9999 );
add_filter( 'litespeed_vary_curr_cookies', 'rw_lscv_drop', 9999 );
add_action( 'template_redirect', 'rw_lscv_fix_header', PHP_INT_MAX );
if ( function_exists( 'header_register_callback' ) ) {
	header_register_callback( 'rw_lscv_fix_header' );
}
