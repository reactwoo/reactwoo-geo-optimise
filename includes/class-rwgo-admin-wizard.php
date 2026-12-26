<?php
/**
 * Create Test wizard — admin POST handler.
 *
 * @package ReactWooGeoOptimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wizard / create flows.
 */
class RWGO_Admin_Wizard {

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_rwgo_create_test', array( __CLASS__, 'handle_create_test' ) );
		add_action( 'admin_post_rwgo_update_test', array( __CLASS__, 'handle_update_test' ) );
		add_action( 'admin_post_rwgo_save_audience_rule_copy', array( __CLASS__, 'handle_save_audience_rule_copy' ) );
	}

	/**
	 * Quick create: source page → duplicate variant B → active experiment with auto key.
	 *
	 * @return void
	 */
	public static function handle_create_test() {
		if ( ! class_exists( 'RWGO_Admin', false ) || ! RWGO_Admin::can_manage() ) {
			wp_die( esc_html__( 'Forbidden.', 'reactwoo-geo-optimise' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'rwgo_create_test' );

		$title  = isset( $_POST['rwgo_test_name'] ) ? sanitize_text_field( wp_unslash( $_POST['rwgo_test_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$source = isset( $_POST['rwgo_source_page'] ) ? (int) $_POST['rwgo_source_page'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( '' === $title || $source <= 0 ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=missing' ) );
			exit;
		}

		$post = get_post( $source );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=perm' ) );
			exit;
		}

		if ( class_exists( 'RWGO_Page_Binding_Resolver', false ) ) {
			$canon = RWGO_Page_Binding_Resolver::canonical_source_page_id_for_new_test( $source );
			if ( $canon > 0 && $canon !== $source ) {
				$source = $canon;
				$post   = get_post( $source );
				if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
					wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=perm' ) );
					exit;
				}
			}
		}

		$test_type     = isset( $_POST['rwgo_test_type'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_test_type'] ) ) : 'page_ab'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$allowed_types = array( 'page_ab', 'elementor_page', 'gutenberg_page', 'woo_product', 'custom_php' );
		if ( ! in_array( $test_type, $allowed_types, true ) ) {
			$test_type = 'page_ab';
		}
		if ( ! class_exists( 'RWGO_Admin_Content_Catalog', false ) || ! RWGO_Admin_Content_Catalog::is_valid_for_test_type( $source, $test_type ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=source_type' ) );
			exit;
		}

		$winner_mode_early = isset( $_POST['rwgo_winner_mode'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_winner_mode'] ) ) : 'goal'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $winner_mode_early, array( 'goal', 'traffic_only' ), true ) ) {
			$winner_mode_early = 'goal';
		}

		if ( class_exists( 'RWGO_Settings', false ) && RWGO_Settings::require_goal_confirm_publish() && 'traffic_only' !== $winner_mode_early ) {
			$confirmed = isset( $_POST['rwgo_confirm_publish'] ) && '1' === (string) wp_unslash( $_POST['rwgo_confirm_publish'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! $confirmed ) {
				wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=confirm' ) );
				exit;
			}
		}

		$winner_mode = $winner_mode_early;

		$goal_type = isset( $_POST['rwgo_goal_type'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_goal_type'] ) ) : 'page_view'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$allowed_goals = array( 'page_view', 'cta_click', 'button_click', 'form_submit', 'add_to_cart', 'begin_checkout', 'purchase', 'custom_event' );
		if ( 'goal' === $winner_mode && ! in_array( $goal_type, $allowed_goals, true ) ) {
			$goal_type = 'page_view';
		}

		$variant_mode = isset( $_POST['rwgo_variant_mode'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_variant_mode'] ) ) : 'duplicate'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$allowed_vm   = self::allowed_variant_modes();
		if ( ! in_array( $variant_mode, $allowed_vm, true ) ) {
			if ( 'ai_adapt' === $variant_mode ) {
				wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=ai_unlicensed' ) );
				exit;
			}
			$variant_mode = 'duplicate';
		}

		$targeting = self::build_targeting_from_post();
		if ( is_wp_error( $targeting ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=' . rawurlencode( $targeting->get_error_code() ) ) );
			exit;
		}

		$dup = 0;
		if ( 'existing' === $variant_mode ) {
			$dup = isset( $_POST['rwgo_variant_b_page'] ) ? (int) $_POST['rwgo_variant_b_page'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $dup <= 0 || $dup === $source ) {
				wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=variant_b' ) );
				exit;
			}
			if ( ! class_exists( 'RWGO_Admin_Content_Catalog', false ) || ! RWGO_Admin_Content_Catalog::is_valid_for_test_type( $dup, $test_type ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=variant_b' ) );
				exit;
			}
		} elseif ( 'blank' === $variant_mode ) {
			$blank = RWGO_Page_Duplicator::create_blank_variant( $source, $title );
			if ( is_wp_error( $blank ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=dup' ) );
				exit;
			}
			$dup = (int) $blank;
		} else {
			$dup_res = RWGO_Page_Duplicator::duplicate_page( $source );
			if ( is_wp_error( $dup_res ) ) {
				$dup_err = class_exists( 'RWGO_Page_Duplicator', false )
					? RWGO_Page_Duplicator::duplicate_redirect_error_arg( $dup_res )
					: 'dup';
				wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=' . rawurlencode( $dup_err ) ) );
				exit;
			}
			$dup = (int) $dup_res;
		}

		$ai_handoff_url = '';
		if ( 'ai_adapt' === $variant_mode && $dup > 0 ) {
			$ai_handoff_url = self::maybe_run_ai_adapt_after_duplicate( $source, $dup, $targeting );
		}

		$detection = class_exists( 'RWGO_Builder_Detector', false )
			? RWGO_Builder_Detector::detect( $source )
			: array();

		$goal_selection_mode = isset( $_POST['rwgo_goal_selection_mode'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_goal_selection_mode'] ) ) : 'automatic'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $goal_selection_mode, array( 'automatic', 'defined' ), true ) ) {
			$goal_selection_mode = 'automatic';
		}

		$goals                 = array();
		$primary_goal_id       = '';
		$assignment_only       = ( 'traffic_only' === $winner_mode );
		$defined_goal_pending  = false;
		$defined_goal_mapping  = array();

		if ( $assignment_only ) {
			$goals               = array();
			$goal_selection_mode = 'traffic_only';
		} elseif ( 'defined' === $goal_selection_mode ) {
			$raw    = isset( $_POST['rwgo_defined_goal'] ) ? wp_unslash( $_POST['rwgo_defined_goal'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$parsed = self::parse_defined_goal_post_payload( $raw );
			if ( is_array( $parsed ) && isset( $parsed['version'] ) && 2 === (int) $parsed['version'] ) {
				$control_def = isset( $parsed['control'] ) && is_array( $parsed['control'] ) ? $parsed['control'] : array();
				$var_b_def   = isset( $parsed['var_b'] ) && is_array( $parsed['var_b'] ) ? $parsed['var_b'] : array();
				$c_ok = ! empty( $control_def['goal_id'] ) && ! empty( $control_def['handler_id'] );
				$v_ok = ! empty( $var_b_def['goal_id'] ) && ! empty( $var_b_def['handler_id'] );
				if ( ! $c_ok ) {
					$defined_goal_pending = true;
					$built                = self::build_goals_from_goal_type( $goal_type );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
				} else {
					if ( $dup > 0 && ! $v_ok ) {
						$auto_v = self::match_defined_goal_on_variant_page( $control_def, $dup );
						if ( is_array( $auto_v ) && ! empty( $auto_v['goal_id'] ) && ! empty( $auto_v['handler_id'] ) ) {
							$var_b_def = array_merge( $var_b_def, $auto_v );
							$v_ok      = true;
						}
					}
					$built                = self::build_goals_from_variant_mapping( $control_def, $var_b_def, '' );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
					$defined_goal_mapping = $built['defined_goal_mapping'];
					if ( $dup > 0 && ! $v_ok ) {
						$defined_goal_pending = true;
					}
				}
			} elseif ( is_array( $parsed ) && isset( $parsed['version'] ) && 1 === (int) $parsed['version'] ) {
				$def = isset( $parsed['single'] ) && is_array( $parsed['single'] ) ? $parsed['single'] : array();
				if ( ! empty( $def['goal_id'] ) && ! empty( $def['handler_id'] ) ) {
					$built           = self::build_goals_from_defined_selection( $def );
					$goals           = $built['goals'];
					$primary_goal_id = $built['primary_goal_id'];
				} else {
					$defined_goal_pending = true;
					$built                = self::build_goals_from_goal_type( $goal_type );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
				}
			} else {
				$defined_goal_pending = true;
				$built                = self::build_goals_from_goal_type( $goal_type );
				$goals                = $built['goals'];
				$primary_goal_id      = $built['primary_goal_id'];
			}
		} else {
			$built           = self::build_goals_from_goal_type( $goal_type );
			$goals           = $built['goals'];
			$primary_goal_id = $built['primary_goal_id'];
		}

		$key = RWGO_Experiment_Service::generate_experiment_key( $source );

		$config = array(
			'experiment_key'       => $key,
			'status'               => 'active',
			'test_type'            => $test_type,
			'variant_creation'     => $variant_mode,
			'source_page_id'       => $source,
			'builder_type'         => isset( $detection['builder'] ) ? (string) $detection['builder'] : self::legacy_detect_builder_string( $source ),
			'builder_detection'    => $detection,
			'variants'             => RWGO_Experiment_Service::default_variants( $source, $dup ),
			'targeting'            => $targeting,
			'traffic_weights'      => array( 'control' => 0.5, 'var_b' => 0.5 ),
			'goals'                => $goals,
			'winner_mode'          => $assignment_only ? 'traffic_only' : 'goal',
			'assignment_only'      => $assignment_only,
			'primary_goal_id'       => $primary_goal_id,
			'goal_selection_mode'   => $goal_selection_mode,
			'defined_goal_pending'  => $defined_goal_pending,
			'defined_goal_mapping'  => $defined_goal_mapping,
		);
		if ( class_exists( 'RWGO_Experiment_Repository', false ) ) {
			$config = RWGO_Experiment_Repository::enrich_config_with_page_snapshots( $config );
		}

		// RG-4: check other running tests before this one goes live. A blocked
		// test is saved paused from the start, never briefly active.
		$rwgo_stack_rows = array();
		if ( class_exists( 'RWGO_Stacking_Admin', false ) && 'active' === ( $config['status'] ?? '' ) ) {
			$rwgo_stack_rows = RWGO_Stacking_Admin::guard( $config );
			if ( RWGO_Stacking::blocks( $rwgo_stack_rows ) ) {
				$config['status'] = 'paused';
			}
		}
		$exp_post = wp_insert_post(
			array(
				'post_type'   => RWGO_Experiment_CPT::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => $title,
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $exp_post ) || ! $exp_post ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-create-test&rwgo_error=save' ) );
			exit;
		}
		RWGO_Experiment_Repository::save_config( (int) $exp_post, $config );
		// S21-4: a new test gets its measurement record at once.
		if ( class_exists( 'RWGO_Measurement_Epochs', false ) ) {
			RWGO_Measurement_Epochs::ensure_record_for( (int) $exp_post );
		}
		if ( class_exists( 'RWGO_Experiment_Repository', false ) ) {
			RWGO_Experiment_Repository::normalize_page_bindings(
				RWGO_Experiment_Repository::get_config( (int) $exp_post ),
				(int) $exp_post,
				true
			);
			$fresh = RWGO_Experiment_Repository::get_config( (int) $exp_post );
			RWGO_Experiment_Repository::save_config(
				(int) $exp_post,
				array(
					'binding_warnings' => RWGO_Experiment_Repository::binding_health_warnings( $fresh ),
				)
			);
		}

		$redirect_url = admin_url(
			'admin.php?page=rwgo-tests&rwgo_test_created=1&rwgo_experiment_id=' . (int) $exp_post
		);
		if ( $defined_goal_pending ) {
			$redirect_url = add_query_arg( 'rwgo_needs_defined_goal', '1', $redirect_url );
		}
		if ( class_exists( 'RWGO_Experiment_Repository', false ) ) {
			$warn = RWGO_Experiment_Repository::binding_health_warnings( RWGO_Experiment_Repository::get_config( (int) $exp_post ) );
			if ( ! empty( $warn ) ) {
				$redirect_url = add_query_arg( 'rwgo_binding_warn', '1', $redirect_url );
			}
		}
		if ( array() !== $rwgo_stack_rows ) {
			RWGO_Stacking_Admin::remember( (int) $exp_post, $rwgo_stack_rows );
			if ( RWGO_Stacking::blocks( $rwgo_stack_rows ) ) {
				wp_safe_redirect( RWGO_Stacking_Admin::blocked_redirect( (int) $exp_post, $rwgo_stack_rows ) );
				exit;
			}
		}
		if ( '' !== $ai_handoff_url ) {
			wp_safe_redirect( $ai_handoff_url );
			exit;
		}
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Update an existing managed test (experiment config + post title).
	 *
	 * @return void
	 */
	public static function handle_update_test() {
		if ( ! class_exists( 'RWGO_Admin', false ) || ! RWGO_Admin::can_manage() ) {
			wp_die( esc_html__( 'Forbidden.', 'reactwoo-geo-optimise' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'rwgo_update_test' );

		$exp_id = isset( $_POST['rwgo_experiment_id'] ) ? (int) $_POST['rwgo_experiment_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $exp_id <= 0 ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-tests' ) );
			exit;
		}

		$exp_post = get_post( $exp_id );
		if ( ! $exp_post instanceof \WP_Post || RWGO_Experiment_CPT::POST_TYPE !== $exp_post->post_type ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-tests' ) );
			exit;
		}

		if ( ! current_user_can( 'edit_post', $exp_id ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-tests&rwgo_error=perm' ) );
			exit;
		}

		$prev = RWGO_Experiment_Repository::get_config( $exp_id );
		if ( empty( $prev['experiment_key'] ) ) {
			wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => 'config' ) ) );
			exit;
		}

		$title = isset( $_POST['rwgo_test_name'] ) ? sanitize_text_field( wp_unslash( $_POST['rwgo_test_name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( '' === $title ) {
			wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => 'missing' ) ) );
			exit;
		}

		$test_type = isset( $prev['test_type'] ) ? sanitize_key( (string) $prev['test_type'] ) : 'page_ab';
		$source    = (int) ( $prev['source_page_id'] ?? 0 );
		if ( $source <= 0 ) {
			wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => 'config' ) ) );
			exit;
		}

		$winner_mode = isset( $_POST['rwgo_winner_mode'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_winner_mode'] ) ) : 'goal'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $winner_mode, array( 'goal', 'traffic_only' ), true ) ) {
			$winner_mode = 'goal';
		}

		$goal_type = isset( $_POST['rwgo_goal_type'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_goal_type'] ) ) : 'page_view'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$allowed_goals = array( 'page_view', 'cta_click', 'button_click', 'form_submit', 'add_to_cart', 'begin_checkout', 'purchase', 'custom_event' );
		if ( 'goal' === $winner_mode && ! in_array( $goal_type, $allowed_goals, true ) ) {
			$goal_type = 'page_view';
		}

		$targeting = self::build_targeting_from_post();
		if ( is_wp_error( $targeting ) ) {
			wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => $targeting->get_error_code() ) ) );
			exit;
		}

		$goal_selection_mode = isset( $_POST['rwgo_goal_selection_mode'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_goal_selection_mode'] ) ) : 'automatic'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $goal_selection_mode, array( 'automatic', 'defined' ), true ) ) {
			$goal_selection_mode = 'automatic';
		}

		$assignment_only       = ( 'traffic_only' === $winner_mode );
		$goals                   = array();
		$primary_goal_id         = isset( $prev['primary_goal_id'] ) ? (string) $prev['primary_goal_id'] : '';
		$defined_goal_pending    = false;
		$defined_goal_mapping    = isset( $prev['defined_goal_mapping'] ) && is_array( $prev['defined_goal_mapping'] ) ? $prev['defined_goal_mapping'] : array();

		$prev_traffic  = ! empty( $prev['assignment_only'] ) || ( isset( $prev['winner_mode'] ) && 'traffic_only' === $prev['winner_mode'] );
		$prev_goal_inf = self::infer_goal_type_from_config( $prev );
		$prev_mode     = isset( $prev['goal_selection_mode'] ) ? sanitize_key( (string) $prev['goal_selection_mode'] ) : 'automatic';

		if ( $assignment_only ) {
			$goals                  = array();
			$primary_goal_id        = '';
			$goal_selection_mode    = 'traffic_only';
			$defined_goal_pending   = false;
			$defined_goal_mapping   = array();
		} elseif ( 'defined' === $goal_selection_mode ) {
			$raw              = isset( $_POST['rwgo_defined_goal'] ) ? wp_unslash( $_POST['rwgo_defined_goal'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$parsed           = self::parse_defined_goal_post_payload( $raw );
			$preserve_logical = '';
			if ( ! empty( $prev['defined_goal_mapping']['logical_goal_id'] ) ) {
				$preserve_logical = (string) $prev['defined_goal_mapping']['logical_goal_id'];
			}
			$var_b_page = self::variant_b_page_id_from_variants( isset( $prev['variants'] ) && is_array( $prev['variants'] ) ? $prev['variants'] : array() );
			if ( is_array( $parsed ) && isset( $parsed['version'] ) && 2 === (int) $parsed['version'] ) {
				$control_def = isset( $parsed['control'] ) && is_array( $parsed['control'] ) ? $parsed['control'] : array();
				$var_b_def   = isset( $parsed['var_b'] ) && is_array( $parsed['var_b'] ) ? $parsed['var_b'] : array();
				$c_ok        = ! empty( $control_def['goal_id'] ) && ! empty( $control_def['handler_id'] );
				$v_ok        = ! empty( $var_b_def['goal_id'] ) && ! empty( $var_b_def['handler_id'] );
				if ( ! $c_ok ) {
					$defined_goal_pending = true;
					$built                = self::build_goals_from_goal_type( $goal_type );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
					$defined_goal_mapping = array();
				} else {
					$built                = self::build_goals_from_variant_mapping( $control_def, $var_b_def, $preserve_logical );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
					$defined_goal_mapping = $built['defined_goal_mapping'];
					$defined_goal_pending = false;
					if ( $var_b_page > 0 && ! $v_ok ) {
						$defined_goal_pending = true;
					}
				}
			} elseif ( is_array( $parsed ) && isset( $parsed['version'] ) && 1 === (int) $parsed['version'] ) {
				$def = isset( $parsed['single'] ) && is_array( $parsed['single'] ) ? $parsed['single'] : array();
				if ( ! empty( $def['goal_id'] ) && ! empty( $def['handler_id'] ) ) {
					$built                = self::build_goals_from_defined_selection( $def );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
					$defined_goal_pending = false;
					$defined_goal_mapping = array();
				} else {
					$defined_goal_pending = true;
					$built                = self::build_goals_from_goal_type( $goal_type );
					$goals                = $built['goals'];
					$primary_goal_id      = $built['primary_goal_id'];
					$defined_goal_mapping = array();
				}
			} else {
				$defined_goal_pending = true;
				$built                = self::build_goals_from_goal_type( $goal_type );
				$goals                = $built['goals'];
				$primary_goal_id      = $built['primary_goal_id'];
				$defined_goal_mapping = array();
			}
		} elseif ( ! $prev_traffic && ! $assignment_only && $prev_goal_inf === $goal_type && 'automatic' === $prev_mode && 'automatic' === $goal_selection_mode ) {
			$goals                  = isset( $prev['goals'] ) && is_array( $prev['goals'] ) ? $prev['goals'] : array();
			$primary_goal_id        = isset( $prev['primary_goal_id'] ) ? (string) $prev['primary_goal_id'] : '';
			$defined_goal_pending   = false;
			$defined_goal_mapping   = isset( $prev['defined_goal_mapping'] ) && is_array( $prev['defined_goal_mapping'] ) ? $prev['defined_goal_mapping'] : array();
		} else {
			$built               = self::build_goals_from_goal_type( $goal_type );
			$goals               = $built['goals'];
			$primary_goal_id     = $built['primary_goal_id'];
			$goal_selection_mode = 'automatic';
			$defined_goal_pending = false;
			$defined_goal_mapping = array();
		}

		$variants = isset( $prev['variants'] ) && is_array( $prev['variants'] ) ? $prev['variants'] : RWGO_Experiment_Service::default_variants( $source, 0 );

		$var_action = isset( $_POST['rwgo_variant_edit_action'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_variant_edit_action'] ) ) : 'keep'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $var_action, array( 'keep', 'replace_existing', 'duplicate_source' ), true ) ) {
			$var_action = 'keep';
		}

		$var_b_new = (int) self::variant_b_page_id_from_variants( $variants );
		$variant_creation = isset( $prev['variant_creation'] ) ? sanitize_key( (string) $prev['variant_creation'] ) : 'duplicate';

		if ( 'replace_existing' === $var_action ) {
			$new_id = isset( $_POST['rwgo_variant_b_page'] ) ? (int) $_POST['rwgo_variant_b_page'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $new_id <= 0 || $new_id === $source ) {
				wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => 'variant_b' ) ) );
				exit;
			}
			if ( ! class_exists( 'RWGO_Admin_Content_Catalog', false ) || ! RWGO_Admin_Content_Catalog::is_valid_for_test_type( $new_id, $test_type ) ) {
				wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => 'variant_b' ) ) );
				exit;
			}
			$variants         = self::patch_variants_var_b( $variants, $new_id );
			$var_b_new        = $new_id;
			$variant_creation = 'existing';
		} elseif ( 'duplicate_source' === $var_action ) {
			$dup_res = RWGO_Page_Duplicator::duplicate_page( $source );
			if ( is_wp_error( $dup_res ) ) {
				$dup_err = class_exists( 'RWGO_Page_Duplicator', false )
					? RWGO_Page_Duplicator::duplicate_redirect_error_arg( $dup_res )
					: 'dup';
				wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => $dup_err ) ) );
				exit;
			}
			$variants         = self::patch_variants_var_b( $variants, (int) $dup_res );
			$var_b_new        = (int) $dup_res;
			$variant_creation = 'duplicate';
		} else {
			if ( $var_b_new <= 0 || ! get_post( $var_b_new ) ) {
				wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_error' => 'variant_missing' ) ) );
				exit;
			}
		}

		$config = array(
			'targeting'              => $targeting,
			'goals'                  => $goals,
			'winner_mode'            => $assignment_only ? 'traffic_only' : 'goal',
			'assignment_only'        => $assignment_only,
			'primary_goal_id'        => $primary_goal_id,
			'goal_selection_mode'    => $goal_selection_mode,
			'defined_goal_pending'   => $defined_goal_pending,
			'defined_goal_mapping'   => $defined_goal_mapping,
			'variants'               => $variants,
			'variant_creation'       => $variant_creation,
		);

		wp_update_post(
			array(
				'ID'         => $exp_id,
				'post_title' => $title,
			)
		);

		$merged = array_merge( RWGO_Experiment_Repository::get_config( $exp_id ), $config );
		if ( class_exists( 'RWGO_Experiment_Repository', false ) ) {
			$merged = RWGO_Experiment_Repository::enrich_config_with_page_snapshots( $merged );
		}
		// RG-4: an edit to a running test (new pages) must not create a
		// conflict; if it would, the test is paused and the admin told why.
		$rwgo_stack_rows = array();
		if ( class_exists( 'RWGO_Stacking_Admin', false ) && 'active' === ( $merged['status'] ?? '' ) ) {
			$rwgo_stack_rows = RWGO_Stacking_Admin::guard( $merged );
			if ( RWGO_Stacking::blocks( $rwgo_stack_rows ) ) {
				$merged['status'] = 'paused';
			}
		}
		RWGO_Experiment_Repository::save_config( $exp_id, $merged );
		if ( class_exists( 'RWGO_Stacking', false ) && RWGO_Stacking::blocks( $rwgo_stack_rows ) ) {
			RWGO_Stacking_Admin::remember( $exp_id, $rwgo_stack_rows );
			wp_safe_redirect( RWGO_Stacking_Admin::blocked_redirect( $exp_id, $rwgo_stack_rows ) );
			exit;
		}

		wp_safe_redirect( RWGO_Admin::edit_test_redirect_after_save( $exp_id, array( 'rwgo_saved' => '1' ) ) );
		exit;
	}

	/**
	 * Variant B page ID from variants array.
	 *
	 * @param array<int, array<string, mixed>> $variants Variants.
	 * @return int
	 */
	private static function variant_b_page_id_from_variants( array $variants ) {
		foreach ( $variants as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['variant_id'] ) && 'var_b' === sanitize_key( (string) $row['variant_id'] ) ) {
				return (int) ( $row['page_id'] ?? 0 );
			}
		}
		return 0;
	}

	/**
	 * Set variant B page_id in variants list.
	 *
	 * @param array<int, array<string, mixed>> $variants Variants.
	 * @param int                              $page_id  New Variant B post ID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function patch_variants_var_b( array $variants, $page_id ) {
		$page_id = (int) $page_id;
		foreach ( $variants as $i => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['variant_id'] ) && 'var_b' === sanitize_key( (string) $row['variant_id'] ) ) {
				$variants[ $i ]['page_id'] = $page_id;
				return $variants;
			}
		}
		$control_id = 0;
		foreach ( $variants as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( isset( $row['variant_id'] ) && 'control' === sanitize_key( (string) $row['variant_id'] ) ) {
				$control_id = (int) ( $row['page_id'] ?? 0 );
				break;
			}
		}
		if ( $control_id <= 0 ) {
			return $variants;
		}
		return RWGO_Experiment_Service::default_variants( $control_id, $page_id );
	}

	/**
	 * Infer wizard goal type key from saved experiment config.
	 *
	 * @param array<string, mixed> $cfg Config.
	 * @return string traffic_only|page_view|cta_click|…
	 */
	public static function infer_goal_type_from_config( array $cfg ) {
		if ( ! empty( $cfg['assignment_only'] ) || ( isset( $cfg['winner_mode'] ) && 'traffic_only' === $cfg['winner_mode'] ) ) {
			return 'traffic_only';
		}
		if ( ! empty( $cfg['goal_selection_mode'] ) && 'defined' === sanitize_key( (string) $cfg['goal_selection_mode'] ) ) {
			return 'defined';
		}
		$goals = isset( $cfg['goals'] ) && is_array( $cfg['goals'] ) ? $cfg['goals'] : array();
		foreach ( $goals as $g ) {
			if ( ! is_array( $g ) || empty( $g['is_primary'] ) ) {
				continue;
			}
			$gt = isset( $g['goal_type'] ) ? sanitize_key( (string) $g['goal_type'] ) : '';
			if ( 'click' === $gt ) {
				return 'cta_click';
			}
			if ( in_array( $gt, array( 'page_view', 'form_submit', 'add_to_cart', 'begin_checkout', 'purchase', 'custom_event' ), true ) ) {
				return $gt;
			}
			return 'cta_click';
		}
		return 'page_view';
	}

	/**
	 * Legacy string for configs without builder_detection.
	 *
	 * @param int $post_id Page ID.
	 * @return string
	 */
	private static function legacy_detect_builder_string( $post_id ) {
		$post_id = (int) $post_id;
		$el      = get_post_meta( $post_id, '_elementor_edit_mode', true );
		if ( 'builder' === $el ) {
			return 'elementor';
		}
		$content = get_post_field( 'post_content', $post_id );
		if ( is_string( $content ) && function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			return 'gutenberg';
		}
		return 'classic';
	}

	/**
	 * JSON payload for Edit Test form (restores defined goal picker).
	 *
	 * @param array<string, mixed> $cfg Experiment config.
	 * @return string JSON or empty.
	 */
	public static function defined_goal_json_from_config( array $cfg ) {
		if ( class_exists( 'RWGO_Goal_Mapping', false ) && RWGO_Goal_Mapping::is_active( $cfg ) ) {
			$goals = isset( $cfg['goals'] ) && is_array( $cfg['goals'] ) ? $cfg['goals'] : array();
			$ctrl  = array();
			$varb  = array();
			foreach ( $goals as $g ) {
				if ( ! is_array( $g ) || empty( $g['mapping_variant'] ) ) {
					continue;
				}
				$mv = sanitize_key( (string) $g['mapping_variant'] );
				if ( 'control' === $mv ) {
					$ctrl = self::goal_row_to_defined_payload( $g );
				} elseif ( 'var_b' === $mv ) {
					$varb = self::goal_row_to_defined_payload( $g );
				}
			}
			return (string) wp_json_encode(
				array(
					'version' => 2,
					'control' => $ctrl,
					'var_b'   => $varb,
				)
			);
		}

		$goals      = isset( $cfg['goals'] ) && is_array( $cfg['goals'] ) ? $cfg['goals'] : array();
		$primary_id = isset( $cfg['primary_goal_id'] ) ? sanitize_key( (string) $cfg['primary_goal_id'] ) : '';
		$pick       = null;
		foreach ( $goals as $g ) {
			if ( ! is_array( $g ) || empty( $g['goal_id'] ) ) {
				continue;
			}
			if ( '' !== $primary_id && sanitize_key( (string) $g['goal_id'] ) === $primary_id ) {
				$pick = $g;
				break;
			}
			if ( '' !== $primary_id && ! empty( $g['logical_goal_id'] ) && sanitize_key( (string) $g['logical_goal_id'] ) === $primary_id ) {
				$pick = $g;
				break;
			}
			if ( null === $pick && ! empty( $g['is_primary'] ) ) {
				$pick = $g;
			}
		}
		if ( null === $pick && ! empty( $goals[0] ) && is_array( $goals[0] ) ) {
			$pick = $goals[0];
		}
		if ( ! is_array( $pick ) ) {
			return '';
		}
		$handlers = isset( $pick['handlers'] ) && is_array( $pick['handlers'] ) ? $pick['handlers'] : array();
		$h        = isset( $handlers[0] ) && is_array( $handlers[0] ) ? $handlers[0] : array();
		$payload  = array(
			'goal_id'               => (string) ( $pick['goal_id'] ?? '' ),
			'handler_id'            => (string) ( $h['handler_id'] ?? '' ),
			'goal_label'            => (string) ( $pick['label'] ?? '' ),
			'source_type'           => (string) ( $pick['source_type'] ?? '' ),
			'destination_page_id'   => (int) ( $pick['destination_page_id'] ?? $h['destination_page_id'] ?? 0 ),
			'source_post_id'        => (int) ( $pick['source_post_id'] ?? 0 ),
			'builder'               => (string) ( $pick['builder'] ?? '' ),
			'ui_goal_type'          => (string) ( $pick['ui_goal_type'] ?? '' ),
			'elementor_id'          => (string) ( $pick['elementor_id'] ?? '' ),
		);
		return (string) wp_json_encode( $payload );
	}

	/**
	 * Single goal row → API payload shape (for defined goal JSON v2 / v1).
	 *
	 * @param array<string, mixed> $pick Goal row from config.
	 * @return array<string, mixed>
	 */
	private static function goal_row_to_defined_payload( array $pick ) {
		$handlers = isset( $pick['handlers'] ) && is_array( $pick['handlers'] ) ? $pick['handlers'] : array();
		$h        = isset( $handlers[0] ) && is_array( $handlers[0] ) ? $handlers[0] : array();
		return array(
			'goal_id'             => (string) ( $pick['goal_id'] ?? '' ),
			'handler_id'          => (string) ( $h['handler_id'] ?? '' ),
			'goal_label'          => (string) ( $pick['label'] ?? '' ),
			'source_type'         => (string) ( $pick['source_type'] ?? '' ),
			'destination_page_id' => (int) ( $pick['destination_page_id'] ?? $h['destination_page_id'] ?? 0 ),
			'source_post_id'      => (int) ( $pick['source_post_id'] ?? 0 ),
			'builder'             => (string) ( $pick['builder'] ?? '' ),
			'ui_goal_type'        => (string) ( $pick['ui_goal_type'] ?? '' ),
			'elementor_id'        => (string) ( $pick['elementor_id'] ?? '' ),
		);
	}

	/**
	 * Parse rwgo_defined_goal hidden field: v2 per-variant mapping or legacy v1 single.
	 *
	 * @param string $raw JSON.
	 * @return array{version: int, control?: array<string, mixed>, var_b?: array<string, mixed>, single?: array<string, mixed>}|null
	 */
	public static function parse_defined_goal_post_payload( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$def = json_decode( $raw, true );
		if ( ! is_array( $def ) ) {
			return null;
		}
		if ( isset( $def['control'] ) || isset( $def['var_b'] ) ) {
			return array(
				'version' => 2,
				'control' => isset( $def['control'] ) && is_array( $def['control'] ) ? $def['control'] : array(),
				'var_b'   => isset( $def['var_b'] ) && is_array( $def['var_b'] ) ? $def['var_b'] : array(),
			);
		}
		if ( isset( $def['version'] ) && 1 === (int) $def['version'] && isset( $def['single'] ) ) {
			return array(
				'version' => 1,
				'single'  => is_array( $def['single'] ) ? $def['single'] : array(),
			);
		}
		return array(
			'version' => 1,
			'single'  => $def,
		);
	}

	/**
	 * Explicit Control + Variant B builder-defined targets sharing one logical primary goal id.
	 *
	 * @param array<string, mixed> $control_def Goal payload from Control page markers.
	 * @param array<string, mixed> $var_b_def   Goal payload from Variant B markers.
	 * @param string                 $preserve_logical_id Reuse when editing (stable reporting).
	 * @return array{goals: array<int, array<string, mixed>>, primary_goal_id: string, defined_goal_mapping: array<string, mixed>}
	 */
	public static function build_goals_from_variant_mapping( array $control_def, array $var_b_def, $preserve_logical_id = '' ) {
		$logical = '' !== (string) $preserve_logical_id
			? sanitize_key( (string) $preserve_logical_id )
			: RWGO_Experiment_Service::generate_uid( 'goal_' );

		$goals   = array();
		$targets = array(
			'control' => array(),
			'var_b'   => array(),
		);

		$sequence = array(
			array( 'key' => 'control', 'def' => $control_def ),
			array( 'key' => 'var_b', 'def' => $var_b_def ),
		);

		$is_first = true;
		foreach ( $sequence as $slot ) {
			$def  = $slot['def'];
			$vkey = $slot['key'];
			if ( empty( $def['goal_id'] ) || empty( $def['handler_id'] ) ) {
				continue;
			}
			$built = self::build_goals_from_defined_selection( $def );
			if ( empty( $built['goals'][0] ) || ! is_array( $built['goals'][0] ) ) {
				continue;
			}
			$g                      = $built['goals'][0];
			$g['logical_goal_id']   = $logical;
			$g['mapping_variant']   = $vkey;
			$g['is_primary']        = $is_first;
			$is_first               = false;
			$goals[]                = $g;
			$h0                     = isset( $g['handlers'][0] ) && is_array( $g['handlers'][0] ) ? $g['handlers'][0] : array();
			$targets[ $vkey ][]     = array(
				'goal_id'    => sanitize_key( (string) $g['goal_id'] ),
				'handler_id' => sanitize_key( (string) ( $h0['handler_id'] ?? '' ) ),
			);
		}

		return array(
			'goals'                => $goals,
			'primary_goal_id'      => $logical,
			'defined_goal_mapping' => array(
				'logical_goal_id' => $logical,
				'targets'         => $targets,
			),
		);
	}

	/**
	 * Build goals from a builder-defined goal payload (REST / form JSON).
	 *
	 * @param array<string, mixed> $def Normalized goal payload.
	 * @return array{goals: array<int, array<string, mixed>>, primary_goal_id: string}
	 */
	public static function build_goals_from_defined_selection( array $def ) {
		$goal_id    = sanitize_key( (string) ( $def['goal_id'] ?? '' ) );
		$handler_id = sanitize_key( (string) ( $def['handler_id'] ?? '' ) );
		$label      = sanitize_text_field( (string) ( $def['goal_label'] ?? '' ) );
		$source_type = sanitize_key( (string) ( $def['source_type'] ?? '' ) );
		if ( '' === $goal_id || '' === $handler_id ) {
			return self::build_goals_from_goal_type( 'page_view' );
		}
		if ( '' === $label ) {
			$label = __( 'Conversion goal', 'reactwoo-geo-optimise' );
		}
		if ( 'page_destination' === $source_type ) {
			$dest = (int) ( $def['destination_page_id'] ?? $def['source_post_id'] ?? 0 );
			$ui   = isset( $def['ui_goal_type'] ) ? sanitize_key( (string) $def['ui_goal_type'] ) : 'page_visit';
			return array(
				'goals'           => array(
					array(
						'goal_id'             => $goal_id,
						'goal_type'           => 'page_view',
						'label'               => $label,
						'is_primary'          => true,
						'is_defined'          => true,
						'source_type'         => 'page_destination',
						'goal_origin'         => 'page_destination',
						'ui_goal_type'        => $ui,
						'destination_page_id' => $dest,
						'handlers'            => array(
							array(
								'handler_id'            => $handler_id,
								'handler_type'          => 'page_view',
								'destination_page_id'   => $dest,
								'label'                 => $label,
								'dedupe'                => 'once_per_session',
							),
						),
					),
				),
				'primary_goal_id' => $goal_id,
			);
		}
		$b  = isset( $def['builder'] ) ? sanitize_key( (string) $def['builder'] ) : '';
		$o  = '' !== $source_type ? $source_type : 'defined';
		$ui = isset( $def['ui_goal_type'] ) ? sanitize_key( (string) $def['ui_goal_type'] ) : '';
		$elementor_id = isset( $def['elementor_id'] ) ? sanitize_key( (string) $def['elementor_id'] ) : '';
		if ( 'form_submit' === $ui || 'form_submit' === RWGO_Defined_Goal_Service::map_ui_goal_type_to_experiment( $ui ) ) {
			return array(
				'goals'           => array(
					array(
						'goal_id'      => $goal_id,
						'goal_type'    => 'form_submit',
						'label'        => $label,
						'is_primary'   => true,
						'is_defined'   => true,
						'source_type'  => $o,
						'goal_origin'  => $o,
						'ui_goal_type' => $ui ? $ui : 'form_submit',
						'builder'      => $b,
						'elementor_id' => $elementor_id,
						'handlers'     => array(
							array(
								'handler_id'   => $handler_id,
								'handler_type' => 'form_submit',
								'label'        => $label,
								'selector'     => '',
								'dedupe'       => 'once_per_page_view',
								'event_name'   => 'rwgo_goal_fired',
							),
						),
					),
				),
				'primary_goal_id' => $goal_id,
			);
		}
		return array(
			'goals'           => array(
				array(
					'goal_id'      => $goal_id,
					'goal_type'    => 'click',
					'label'        => $label,
					'is_primary'   => true,
					'is_defined'   => true,
					'source_type'  => $o,
					'goal_origin'  => $o,
					'ui_goal_type' => $ui,
					'builder'      => $b,
					'elementor_id' => $elementor_id,
					'handlers'     => array(
						array(
							'handler_id'   => $handler_id,
							'handler_type' => 'click',
							'label'        => $label,
							'selector'     => '',
							'dedupe'       => 'allow_multiple',
							'event_name'   => 'rwgo_goal_fired',
						),
					),
				),
			),
			'primary_goal_id' => $goal_id,
		);
	}

	/**
	 * Build goal + handler structures from wizard goal type.
	 *
	 * @param string $goal_type Sanitized key.
	 * @return array{goals: array<int, array<string, mixed>>, primary_goal_id: string}
	 */
	private static function build_goals_from_goal_type( $goal_type ) {
		$goal_id    = RWGO_Experiment_Service::generate_uid( 'goal_' );
		$handler_id = RWGO_Experiment_Service::generate_uid( 'hdl_' );

		$mk = static function ( $type, $label, $handlers ) use ( $goal_id ) {
			return array(
				'goal_id'    => $goal_id,
				'goal_type'  => $type,
				'label'      => $label,
				'is_primary' => true,
				'handlers'   => $handlers,
			);
		};

		switch ( $goal_type ) {
			case 'page_view':
				return array(
					'goals'           => array(
						$mk(
							'page_view',
							__( 'Page view', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'page_view',
									'label'        => __( 'Default', 'reactwoo-geo-optimise' ),
									'dedupe'       => 'once_per_page_view',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);

			case 'form_submit':
				return array(
					'goals'           => array(
						$mk(
							'form_submit',
							__( 'Form submission', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'form_submit',
									'label'        => __( 'Primary form', 'reactwoo-geo-optimise' ),
									'selector'     => '',
									'dedupe'       => 'once_per_page_view',
									'event_name'   => 'rwgo_goal_fired',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);

			case 'add_to_cart':
				return array(
					'goals'           => array(
						$mk(
							'add_to_cart',
							__( 'Add to cart', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'woocommerce',
									'label'        => __( 'WooCommerce cart', 'reactwoo-geo-optimise' ),
									'dedupe'       => 'allow_multiple',
									'hook_strategy'=> 'add_to_cart',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);

			case 'begin_checkout':
				return array(
					'goals'           => array(
						$mk(
							'begin_checkout',
							__( 'Begin checkout', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'woocommerce',
									'label'        => __( 'Checkout', 'reactwoo-geo-optimise' ),
									'dedupe'       => 'once_per_assignment',
									'hook_strategy'=> 'begin_checkout',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);

			case 'purchase':
				return array(
					'goals'           => array(
						$mk(
							'purchase',
							__( 'Purchase', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'woocommerce',
									'label'        => __( 'Order complete', 'reactwoo-geo-optimise' ),
									'dedupe'       => 'once_per_order',
									'hook_strategy'=> 'purchase',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);

			case 'custom_event':
				return array(
					'goals'           => array(
						$mk(
							'custom_event',
							__( 'Custom event', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'custom_event',
									'label'        => __( 'Custom', 'reactwoo-geo-optimise' ),
									'dedupe'       => 'once_per_session',
									'event_name'   => 'rwgo_goal_fired',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);

			case 'button_click':
			case 'cta_click':
			default:
				return array(
					'goals'           => array(
						$mk(
							'click',
							__( 'CTA click', 'reactwoo-geo-optimise' ),
							array(
								array(
									'handler_id'   => $handler_id,
									'handler_type' => 'click',
									'label'        => __( 'Primary CTA', 'reactwoo-geo-optimise' ),
									'selector'     => '',
									'dedupe'       => 'allow_multiple',
									'event_name'   => 'rwgo_goal_fired',
								),
							)
						),
					),
					'primary_goal_id' => $goal_id,
				);
		}
	}

	/**
	 * After duplicating Control, find the Elementor (or block) defined goal on Variant B that matches Control (label + UI type).
	 *
	 * @param array<string, mixed> $control_def Parsed v2 control payload.
	 * @param int                  $variant_post_id Variant B post ID.
	 * @return array<string, mixed>|null
	 */
	private static function match_defined_goal_on_variant_page( array $control_def, $variant_post_id ) {
		$variant_post_id = (int) $variant_post_id;
		if ( $variant_post_id <= 0 || ! class_exists( 'RWGO_Defined_Goal_Service', false ) ) {
			return null;
		}
		$want_label = isset( $control_def['goal_label'] ) ? sanitize_text_field( (string) $control_def['goal_label'] ) : '';
		$want_ui    = isset( $control_def['ui_goal_type'] ) ? sanitize_key( (string) $control_def['ui_goal_type'] ) : '';
		$want_b     = isset( $control_def['builder'] ) ? sanitize_key( (string) $control_def['builder'] ) : '';

		$candidates = array();
		foreach ( RWGO_Defined_Goal_Service::collect_for_post( $variant_post_id ) as $row ) {
			if ( ! is_array( $row ) || empty( $row['goal_id'] ) || empty( $row['handler_id'] ) ) {
				continue;
			}
			$bl = isset( $row['goal_label'] ) ? sanitize_text_field( (string) $row['goal_label'] ) : '';
			$ui = isset( $row['ui_goal_type'] ) ? sanitize_key( (string) $row['ui_goal_type'] ) : '';
			$b  = isset( $row['builder'] ) ? sanitize_key( (string) $row['builder'] ) : '';
			if ( '' !== $want_ui && $ui !== $want_ui ) {
				continue;
			}
			if ( '' !== $want_b && 'elementor' === $want_b && 'elementor' !== $b ) {
				continue;
			}
			if ( '' !== $want_label && $bl !== $want_label ) {
				continue;
			}
			$score = 0;
			if ( '' !== $want_label && $bl === $want_label ) {
				$score += 10;
			}
			if ( '' !== $want_ui && $ui === $want_ui ) {
				$score += 5;
			}
			$candidates[] = array(
				'score' => $score,
				'row'   => $row,
			);
		}
		if ( empty( $candidates ) ) {
			return null;
		}
		usort(
			$candidates,
			static function ( $a, $b ) {
				return (int) ( $b['score'] ?? 0 ) <=> (int) ( $a['score'] ?? 0 );
			}
		);
		$pick = $candidates[0]['row'];
		return array(
			'goal_id'             => (string) $pick['goal_id'],
			'handler_id'          => (string) $pick['handler_id'],
			'goal_label'          => isset( $pick['goal_label'] ) ? (string) $pick['goal_label'] : '',
			'ui_goal_type'        => isset( $pick['ui_goal_type'] ) ? sanitize_key( (string) $pick['ui_goal_type'] ) : '',
			'builder'             => isset( $pick['builder'] ) ? sanitize_key( (string) $pick['builder'] ) : '',
			'source_type'         => isset( $pick['source_type'] ) ? sanitize_key( (string) $pick['source_type'] ) : '',
			'destination_page_id' => (int) ( $pick['destination_page_id'] ?? 0 ),
			'source_post_id'      => (int) ( $pick['source_post_id'] ?? 0 ),
		);
	}

	/**
	 * Variant modes allowed for the current site licenses.
	 *
	 * @return string[]
	 */
	public static function allowed_variant_modes() {
		$modes = array( 'duplicate', 'existing', 'blank' );
		if ( class_exists( 'RWGO_Suite_Features', false ) && RWGO_Suite_Features::can_use_ai_adapt_variant() ) {
			$modes[] = 'ai_adapt';
		}
		return $modes;
	}

	/**
	 * Build experiment targeting config from POST (with license gates).
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function build_targeting_from_post() {
		$mode = isset( $_POST['rwgo_targeting_mode'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_targeting_mode'] ) ) : 'everyone'; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		if ( 'create_rule' === $mode ) {
			return new WP_Error( 'create_rule', __( 'Create a targeting rule first, then select it under “Use saved rule”.', 'reactwoo-geo-optimise' ) );
		}

		if ( 'saved_rule' === $mode ) {
			if ( ! class_exists( 'RWGO_Suite_Features', false ) || ! RWGO_Suite_Features::can_use_saved_rule_targeting() ) {
				return new WP_Error( 'targeting_rule', __( 'Saved targeting rules are not available on this site.', 'reactwoo-geo-optimise' ) );
			}
			$rule_id = isset( $_POST['rwgo_saved_rule_id'] ) ? absint( wp_unslash( $_POST['rwgo_saved_rule_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $rule_id <= 0 || ! class_exists( 'RWGC_Visibility_Rule_Repository', false ) || ! RWGC_Visibility_Rule_Repository::get_post( $rule_id ) ) {
				return new WP_Error( 'targeting_rule', __( 'Choose a saved targeting rule.', 'reactwoo-geo-optimise' ) );
			}
			$audience_only = ! isset( $_POST['rwgo_saved_rule_audience_only'] ) || '1' === (string) wp_unslash( $_POST['rwgo_saved_rule_audience_only'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( class_exists( 'RWGO_Test_Rule_Adapter', false ) ) {
				$analysis = RWGO_Test_Rule_Adapter::analyze_rule( $rule_id );
				if ( ! $audience_only && ! empty( $analysis['has_page_bound'] ) ) {
					return new WP_Error(
						'targeting_rule_page_bound',
						__( 'Page URL conditions do not apply to A/B test entry. Use visitor conditions only, or save an audience-only copy of this rule.', 'reactwoo-geo-optimise' )
					);
				}
				if ( $audience_only && empty( $analysis['has_audience'] ) && ! empty( $analysis['has_page_bound'] ) ) {
					return new WP_Error(
						'targeting_rule_empty_audience',
						__( 'This rule only contains page URL conditions. Create an audience rule (country, campaign, device, etc.) for this test.', 'reactwoo-geo-optimise' )
					);
				}
			}
			return array(
				'mode'               => 'saved_rule',
				'visibility_rule_id' => $rule_id,
				'audience_only'      => $audience_only,
			);
		}

		if ( 'countries' === $mode ) {
			$codes = self::parse_countries_from_post();
			if ( empty( $codes ) ) {
				return new WP_Error( 'targeting_countries', __( 'Enter at least one country code for country targeting.', 'reactwoo-geo-optimise' ) );
			}
			return array(
				'mode'      => 'countries',
				'countries' => $codes,
			);
		}

		if ( 'weather_facets' === $mode ) {
			if ( ! class_exists( 'RWGO_Suite_Features', false ) || ! RWGO_Suite_Features::can_use_weather_facet_targeting() ) {
				return new WP_Error( 'targeting_weather', __( 'Shopping weather targeting requires Geo Commerce and GeoCore Pro weather.', 'reactwoo-geo-optimise' ) );
			}
			$facets = self::parse_weather_facets_from_post();
			if ( empty( $facets ) ) {
				return new WP_Error( 'targeting_weather', __( 'Choose at least one shopping weather facet for weather targeting.', 'reactwoo-geo-optimise' ) );
			}
			$match = isset( $_POST['rwgo_weather_match'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_weather_match'] ) ) : 'any'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! in_array( $match, array( 'any', 'all' ), true ) ) {
				$match = 'any';
			}
			return array(
				'mode'           => 'weather_facets',
				'weather_facets' => $facets,
				'weather_match'  => $match,
			);
		}

		return array( 'mode' => 'everyone' );
	}

	/**
	 * @return string[]
	 */
	private static function parse_weather_facets_from_post() {
		if ( ! class_exists( 'RWGCM_Weather_Affinity', false ) ) {
			return array();
		}
		$raw = isset( $_POST['rwgo_weather_facets'] ) ? wp_unslash( $_POST['rwgo_weather_facets'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return RWGCM_Weather_Affinity::sanitize_facet_list( is_array( $raw ) ? $raw : array() );
	}

	/**
	 * @return string[]
	 */
	private static function parse_countries_from_post() {
		$codes = array();
		if ( isset( $_POST['rwgo_countries'] ) && is_array( $_POST['rwgo_countries'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			foreach ( wp_unslash( $_POST['rwgo_countries'] ) as $raw ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$iso = strtoupper( substr( sanitize_text_field( (string) $raw ), 0, 2 ) );
				if ( preg_match( '/^[A-Z]{2}$/', $iso ) ) {
					$codes[] = $iso;
				}
			}
		} else {
			$raw   = isset( $_POST['rwgo_countries'] ) ? sanitize_text_field( wp_unslash( $_POST['rwgo_countries'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$parts = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
			foreach ( $parts as $part ) {
				$iso = strtoupper( substr( sanitize_text_field( (string) $part ), 0, 2 ) );
				if ( preg_match( '/^[A-Z]{2}$/', $iso ) ) {
					$codes[] = $iso;
				}
			}
		}
		return array_values( array_unique( $codes ) );
	}

	/**
	 * Run Geo AI copy drafts after duplicating Variant B.
	 *
	 * @param int                  $source_page_id Control page ID.
	 * @param int                  $variant_page_id Variant B page ID.
	 * @param array<string, mixed> $targeting Targeting config.
	 * @return string Handoff URL or empty.
	 */
	private static function maybe_run_ai_adapt_after_duplicate( $source_page_id, $variant_page_id, array $targeting ) {
		if ( ! class_exists( 'RWGC_Experience_Workflow', false ) || ! class_exists( 'RWGO_Suite_Features', false ) ) {
			return '';
		}
		if ( ! RWGO_Suite_Features::can_use_ai_adapt_variant() ) {
			return '';
		}
		$visibility_rule_id = isset( $targeting['visibility_rule_id'] ) ? absint( $targeting['visibility_rule_id'] ) : 0;
		$countries          = isset( $targeting['countries'] ) && is_array( $targeting['countries'] ) ? $targeting['countries'] : array();
		$country_iso2       = '';
		if ( $visibility_rule_id > 0 ) {
			$country_iso2 = RWGC_Experience_Workflow::extract_primary_country_from_rule( $visibility_rule_id );
		} elseif ( ! empty( $countries ) ) {
			$country_iso2 = (string) $countries[0];
		}

		$copy_context_filter = null;
		if (
			$visibility_rule_id > 0
			&& ! empty( $targeting['audience_only'] )
			&& class_exists( 'RWGO_Test_Rule_Adapter', false )
			&& class_exists( 'RWGC_Visibility_Rule_Copy_Context', false )
			&& class_exists( 'RWGC_Visibility_Rule_Repository', false )
		) {
			$source_set = RWGC_Visibility_Rule_Repository::get_rule_set( $visibility_rule_id );
			if ( RWGO_Test_Rule_Adapter::rule_set_has_page_bound( $source_set ) ) {
				$copy_context_filter = static function ( $out, $set ) use ( $visibility_rule_id ) {
					if ( ! is_array( $out ) || ! is_array( $set ) ) {
						return $out;
					}
					if ( (int) ( $out['rule_id'] ?? 0 ) !== $visibility_rule_id ) {
						return $out;
					}
					$audience = RWGO_Test_Rule_Adapter::to_audience_rule_set( $set );
					return RWGC_Visibility_Rule_Copy_Context::from_rule_set( $audience );
				};
				add_filter( 'rwgc_visibility_rule_copy_context', $copy_context_filter, 10, 2 );
			}
		}

		$copy_result = RWGC_Experience_Workflow::run_ai_adapt_copy_drafts(
			(int) $variant_page_id,
			$visibility_rule_id,
			$country_iso2,
			$countries
		);
		if ( is_callable( $copy_context_filter ) ) {
			remove_filter( 'rwgc_visibility_rule_copy_context', $copy_context_filter, 10 );
		}
		$draft_ids = array();
		if ( is_array( $copy_result ) && ! empty( $copy_result['draft_ids'] ) && is_array( $copy_result['draft_ids'] ) ) {
			$draft_ids = $copy_result['draft_ids'];
		}
		return RWGC_Experience_Workflow::build_ai_adapt_handoff_url(
			(int) $source_page_id,
			(int) $variant_page_id,
			$country_iso2,
			$visibility_rule_id,
			$draft_ids
		);
	}

	/**
	 * Save an audience-only copy of a library rule and return to the test wizard.
	 *
	 * @return void
	 */
	public static function handle_save_audience_rule_copy() {
		if ( ! class_exists( 'RWGO_Admin', false ) || ! RWGO_Admin::can_manage() ) {
			wp_die( esc_html__( 'Forbidden.', 'reactwoo-geo-optimise' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'rwgo_save_audience_rule_copy' );

		$source_rule_id = isset( $_POST['rwgo_source_rule_id'] ) ? absint( wp_unslash( $_POST['rwgo_source_rule_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$return_page    = isset( $_POST['rwgo_return_page'] ) ? sanitize_key( wp_unslash( $_POST['rwgo_return_page'] ) ) : 'create'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$exp_id         = isset( $_POST['rwgo_experiment_id'] ) ? absint( wp_unslash( $_POST['rwgo_experiment_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$redirect = admin_url( 'admin.php?page=rwgo-create-test' );
		if ( 'edit' === $return_page && $exp_id > 0 ) {
			$redirect = admin_url( 'admin.php?page=rwgo-edit-test&rwgo_experiment_id=' . $exp_id );
		}

		if ( $source_rule_id <= 0 || ! class_exists( 'RWGO_Test_Rule_Adapter', false ) ) {
			wp_safe_redirect( add_query_arg( 'rwgo_error', 'targeting_rule', $redirect ) );
			exit;
		}

		$result = RWGO_Test_Rule_Adapter::save_audience_copy( $source_rule_id );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'rwgo_error', $result->get_error_code(), $redirect ) );
			exit;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'rwgo_audience_rule_created' => '1',
					'rwgo_prefill_saved_rule'    => (int) $result,
				),
				$redirect
			)
		);
		exit;
	}
}
