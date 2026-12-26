<?php
/**
 * WC21-6 follow-up: tell admins which promoted tests used WooCommerce goals
 * before 0.5.15, when those goals were never recorded. Their winner was
 * decided without them, so they are worth a second look.
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin notice listing affected promotions.
 */
final class RWGO_WC_Goals_Notice {

	/** When this site first ran a version that records WooCommerce goals. */
	const FIXED_AT_OPTION = 'rwgo_wc_goals_recorded_since';

	/** Set when the admin dismisses the notice. */
	const DISMISSED_OPTION = 'rwgo_wc_goals_notice_dismissed';

	/** WooCommerce goal types that were not recorded before 0.5.15. */
	const GOAL_TYPES = array( 'add_to_cart', 'begin_checkout', 'purchase' );

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'on_admin_init' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		// N21-1: Geo Core's app shell removes admin_notices on its screens and
		// prints its own notice area instead.
		add_action( 'rwgc_platform_admin_notices', array( __CLASS__, 'render' ) );
	}

	/** @var bool Rendered on this page already. */
	private static $rendered = false;

	/**
	 * Record the first run of the fixed version; handle dismissal.
	 *
	 * @return void
	 */
	public static function on_admin_init() {
		if ( false === get_option( self::FIXED_AT_OPTION, false ) ) {
			add_option( self::FIXED_AT_OPTION, gmdate( 'Y-m-d H:i:s' ), '', false );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( isset( $_GET['rwgo_dismiss_wc_goals_notice'] ) && current_user_can( 'manage_options' ) ) {
			check_admin_referer( 'rwgo_dismiss_wc_goals_notice' );
			update_option( self::DISMISSED_OPTION, 1, false );
		}
	}

	/**
	 * Experiments promoted before a time whose config has a WooCommerce goal.
	 * Pure, for tests.
	 *
	 * @param list<array<string, mixed>> $promotions Rows with experiment_post_id, created_at_gmt.
	 * @param callable                   $config_for fn( int $experiment_id ): array.
	 * @param string                     $fixed_at   GMT datetime.
	 * @return list<array{experiment_id:int, promoted_at:string, goal_types:list<string>}>
	 */
	public static function affected( array $promotions, callable $config_for, $fixed_at ) {
		$out = array();
		foreach ( $promotions as $row ) {
			$id   = (int) ( $row['experiment_post_id'] ?? 0 );
			$when = (string) ( $row['created_at_gmt'] ?? '' );
			if ( $id <= 0 || '' === $when || isset( $out[ $id ] ) || strcmp( $when, (string) $fixed_at ) >= 0 ) {
				continue;
			}
			$cfg   = call_user_func( $config_for, $id );
			$types = array();
			foreach ( is_array( $cfg ) && isset( $cfg['goals'] ) && is_array( $cfg['goals'] ) ? $cfg['goals'] : array() as $goal ) {
				$type = is_array( $goal ) ? (string) ( $goal['goal_type'] ?? '' ) : '';
				if ( in_array( $type, self::GOAL_TYPES, true ) ) {
					$types[ $type ] = true;
				}
			}
			if ( array() !== $types ) {
				$out[ $id ] = array(
					'experiment_id' => $id,
					'promoted_at'   => $when,
					'goal_types'    => array_keys( $types ),
				);
			}
		}
		return array_values( $out );
	}

	/**
	 * @return void
	 */
	public static function render() {
		if ( self::$rendered || ! current_user_can( 'manage_options' ) || get_option( self::DISMISSED_OPTION, 0 ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( 0 !== strpos( $page, 'rwgo-' ) || ! class_exists( 'RWGO_Promotion_Log', false ) || ! class_exists( 'RWGO_Experiment_Repository', false ) ) {
			return;
		}
		$fixed_at = (string) get_option( self::FIXED_AT_OPTION, '' );
		if ( '' === $fixed_at ) {
			return;
		}
		$rows = array();
		foreach ( RWGO_Promotion_Log::list_recent( 200 ) as $r ) {
			$rows[] = (array) $r;
		}
		$affected = self::affected(
			$rows,
			static function ( $id ) {
				return RWGO_Experiment_Repository::get_config( $id );
			},
			$fixed_at
		);
		if ( array() === $affected ) {
			return;
		}
		self::$rendered = true;
		$dismiss        = wp_nonce_url( add_query_arg( 'rwgo_dismiss_wc_goals_notice', '1' ), 'rwgo_dismiss_wc_goals_notice' );
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Please review these promoted tests', 'reactwoo-geo-optimise' ) . '</strong></p><p>';
		echo esc_html__( 'Before version 0.5.15, add to cart, begin checkout and purchase goals were not recorded. These tests were promoted while they had one of those goals, so the winner was chosen without it. Check that each result still makes sense, and run the test again if needed.', 'reactwoo-geo-optimise' );
		echo '</p><ul style="list-style:disc;margin-left:1.5em">';
		foreach ( array_slice( $affected, 0, 20 ) as $a ) {
			$title = get_the_title( $a['experiment_id'] );
			$link  = get_edit_post_link( $a['experiment_id'] );
			echo '<li>';
			echo $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( '' !== $title ? $title : '#' . $a['experiment_id'] ) . '</a>' : esc_html( '' !== $title ? $title : '#' . $a['experiment_id'] );
			/* translators: %s: date the test was promoted. */
			echo ' ' . esc_html( sprintf( __( '(promoted %s)', 'reactwoo-geo-optimise' ), substr( $a['promoted_at'], 0, 10 ) ) );
			echo '</li>';
		}
		echo '</ul><p><a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'I have reviewed these', 'reactwoo-geo-optimise' ) . '</a></p></div>';
	}
}
