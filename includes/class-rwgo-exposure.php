<?php
/**
 * Experiment exposure: first-class event when a variant experience is rendered.
 *
 * Complements {@see RWGO_Stats::record_variant_served()} option counters with
 * session/day-deduped rows in {@see RWGO_Event_Store}.
 *
 * @package ReactWooGeoOptimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records experiment_exposure events.
 */
class RWGO_Exposure {

	/** Per-browser measurement id (O1). */
	const VISITOR_COOKIE = 'rwgo_vid';

	/**
	 * Record exposure for a rendered variant (safe to call on every page view).
	 *
	 * @param array<string, mixed> $cfg              Experiment config.
	 * @param string               $variant_slug     Resolved variant.
	 * @param int                  $page_context_id  Control / source page id.
	 * @param int                  $page_variant_id  Post ID being viewed.
	 * @param int                  $experiment_id    Experiment CPT id.
	 * @return array<string, mixed>|null Normalized payload when newly recorded; null if skipped/deduped.
	 */
	public static function record( array $cfg, $variant_slug, $page_context_id, $page_variant_id, $experiment_id = 0 ) {
		if ( class_exists( 'RWGO_Theme_Context', false ) && ! RWGO_Theme_Context::allow_measurement() ) {
			return null;
		}
		$experiment_key = isset( $cfg['experiment_key'] ) ? sanitize_text_field( (string) $cfg['experiment_key'] ) : '';
		$variant_slug   = sanitize_key( (string) $variant_slug );
		if ( '' === $experiment_key || '' === $variant_slug ) {
			return null;
		}

		$session_hash = self::session_hash();
		if ( '' === $session_hash ) {
			return null;
		}
		// E21-1: one exposure per visitor, arm, day *and* measurement epoch, so a
		// visitor re-delivered after a same-day restart is counted again.
		$epoch        = class_exists( 'RWGO_Measurement_Epochs', false ) ? RWGO_Measurement_Epochs::current_epoch( $experiment_key ) : 1;
		$instance_id  = self::instance_id( $experiment_key, $variant_slug, $session_hash, $epoch );

		if ( class_exists( 'RWGO_Event_Store', false ) && RWGO_Event_Store::has_event_instance_id( $instance_id ) ) {
			return null;
		}

		$parts = array(
			'event_instance_id'     => $instance_id,
			'event_type'            => 'experiment_exposure',
			'experiment_id'         => (int) $experiment_id,
			'experiment_key'        => $experiment_key,
			'variant_id'            => $variant_slug,
			'variant_label'         => class_exists( 'RWGO_GTM_Handoff', false )
				? (string) ( RWGO_GTM_Handoff::variant_labels_map( $cfg )[ $variant_slug ] ?? $variant_slug )
				: $variant_slug,
			'page_context_id'       => (int) $page_context_id,
			'page_variant_post_id'  => (int) $page_variant_id,
			'session_hash'          => $session_hash,
			'source'                => 'geo_optimise_exposure',
		);

		$payload = class_exists( 'RWGO_Event_Payload', false )
			? RWGO_Event_Payload::normalize_experiment_exposure( $parts )
			: $parts;

		/**
		 * Before exposure persistence.
		 *
		 * @param array<string, mixed> $payload Exposure payload.
		 * @param array<string, mixed> $cfg     Experiment config.
		 */
		$payload = apply_filters( 'rwgo_experiment_exposure_payload', $payload, $cfg );

		/**
		 * Experiment exposure recorded (or about to persist).
		 *
		 * @param array<string, mixed> $payload Canonical exposure payload.
		 */
		do_action( 'rwgo_experiment_exposure', $payload );

		return is_array( $payload ) ? $payload : null;
	}

	/**
	 * Stable browser session hash from assignment cookie (or daily IP/UA fallback).
	 *
	 * @return string
	 */
	/**
	 * RG-4: the same per-browser hash as session_hash(), read-only: never
	 * creates the visitor cookie. Conversions carry it so reports can link a
	 * visitor's conversions to the versions they saw of other tests.
	 *
	 * @return string '' when the browser has no rwgo_vid.
	 */
	public static function existing_session_hash() {
		$v = isset( $_COOKIE[ self::VISITOR_COOKIE ] ) && is_string( $_COOKIE[ self::VISITOR_COOKIE ] )
			? preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $_COOKIE[ self::VISITOR_COOKIE ] ) )
			: '';
		return 32 === strlen( (string) $v ) ? substr( hash( 'sha256', 'vid:' . $v ), 0, 32 ) : '';
	}

	/**
	 * Per-browser hash for exposures (creates rwgo_vid when allowed).
	 *
	 * @return string
	 */
	public static function session_hash() {
		// O1: dedupe per visitor. The assignment cookie holds only the
		// experiment => arm map, which is the same for many visitors, so it
		// must not be used as an identity.
		$raw = self::visitor_id();
		if ( '' === $raw ) {
			$fingerprint = class_exists( 'RWGO_Theme_Context', false ) ? RWGO_Theme_Context::may_use_network_fingerprint() : true;
			if ( ! $fingerprint ) {
				return '';
			}
			$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
			$ua  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
			$raw = $ip . '|' . $ua . '|' . gmdate( 'Y-m-d' );
		}
		return substr( hash( 'sha256', $raw ), 0, 32 );
	}

	/**
	 * Random per-browser id in the first-party HttpOnly cookie rwgo_vid,
	 * created on first need. Only reached after the measurement-consent check
	 * in record(). Empty when it cannot be set (output already started).
	 *
	 * @return string
	 */
	public static function visitor_id() {
		if ( ! empty( $_COOKIE[ self::VISITOR_COOKIE ] ) && is_string( $_COOKIE[ self::VISITOR_COOKIE ] ) ) {
			$v = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $_COOKIE[ self::VISITOR_COOKIE ] ) );
			if ( 32 === strlen( (string) $v ) ) {
				return 'vid:' . $v;
			}
		}
		if ( headers_sent() ) {
			return '';
		}
		$v    = bin2hex( random_bytes( 16 ) );
		$path = defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/';
		$dom  = defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '';
		setcookie( self::VISITOR_COOKIE, $v, time() + 30 * 86400, $path, $dom, is_ssl(), true );
		$_COOKIE[ self::VISITOR_COOKIE ] = $v;
		if ( class_exists( 'RWGO_Cache_Compat', false ) ) {
			RWGO_Cache_Compat::on_new_assignment_cookie();
		}
		return 'vid:' . $v;
	}

	/**
	 * @param string $experiment_key Key.
	 * @param string $variant_slug   Variant.
	 * @param string $session_hash   Session hash.
	 * @param int    $epoch          Measurement epoch (1 keeps the pre-0.5.15 id,
	 *                               so an upgrade mid-day does not double count).
	 * @return string
	 */
	public static function instance_id( $experiment_key, $variant_slug, $session_hash, $epoch = 1 ) {
		$epoch  = max( 1, (int) $epoch );
		$digest = hash( 'sha256', $experiment_key . '|' . $variant_slug . '|' . $session_hash . '|' . gmdate( 'Y-m-d' ) . ( $epoch > 1 ? '|e' . $epoch : '' ) );
		return 'exp_' . substr( $digest, 0, 48 );
	}
}
