<?php
/**
 * Geo Optimise — satellite plugin (requires Geo Core).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main controller for ReactWoo Geo Optimise.
 */
class RWGO_Plugin {

	/**
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * @return void
	 */
	public function boot() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;

		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'maybe_admin_notice_missing_core' ) );
		}

		if ( ! $this->is_geo_core_active() ) {
			return;
		}

		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'maybe_admin_notice_missing_tracking_js' ) );
		}

		require_once RWGO_PATH . 'includes/class-rwgo-platform-client.php';
		require_once RWGO_PATH . 'includes/class-rwgo-decision-cloud.php';
		RWGO_Decision_Cloud::migrate_saved_engine();
		require_once RWGO_PATH . 'includes/class-rwgo-self-updater.php';
		require_once RWGO_PATH . 'includes/class-rwgo-settings.php';
		require_once RWGO_PATH . 'includes/class-rwgo-staging-asset-fix.php';
		RWGO_Staging_Asset_Fix::init();
		RWGO_Settings::init();

		require_once RWGO_PATH . 'includes/class-rwgo-stats.php';
		require_once RWGO_PATH . 'includes/class-rwgo-counters.php';
		require_once RWGO_PATH . 'includes/class-rwgo-assignment.php';
		require_once RWGO_PATH . 'includes/class-rwgo-cache-compat.php';
		require_once RWGO_PATH . 'includes/functions-rwgo.php';
		require_once RWGO_PATH . 'includes/class-rwgo-core-event-bridge.php';
		require_once RWGO_PATH . 'includes/class-rwgo-events.php';
		require_once RWGO_PATH . 'includes/class-rwgo-experiment-cpt.php';
		require_once RWGO_PATH . 'includes/class-rwgo-page-binding-resolver.php';
		require_once RWGO_PATH . 'includes/class-rwgo-experiment-repository.php';
		require_once RWGO_PATH . 'includes/class-rwgo-experiment-service.php';
		require_once RWGO_PATH . 'includes/class-rwgo-builder-detector.php';
		require_once RWGO_PATH . 'includes/class-rwgo-goal-service.php';
		/**
		 * Per-variant defined-goal mapping (logical goal id, control/var_b physical pairs).
		 * Must load before {@see RWGO_Goal_Registry} and {@see RWGO_REST_Tracking} — both call
		 * `class_exists( 'RWGO_Goal_Mapping' )` for merge, validation, and REST normalization.
		 */
		require_once RWGO_PATH . 'includes/class-rwgo-goal-mapping.php';
		require_once RWGO_PATH . 'includes/class-rwgo-experiment-measurements.php';
		require_once RWGO_PATH . 'includes/class-rwgo-winner-service.php';
		require_once RWGO_PATH . 'includes/class-rwgo-winner-policy.php';
		require_once RWGO_PATH . 'includes/class-rwgo-woocommerce-goals.php';
		require_once RWGO_PATH . 'includes/class-rwgo-db-schema.php';
		require_once RWGO_PATH . 'includes/class-rwgo-redirect-store.php';
		require_once RWGO_PATH . 'includes/class-rwgo-promotion-log.php';
		require_once RWGO_PATH . 'includes/class-rwgo-wc-goals-notice.php';
		require_once RWGO_PATH . 'includes/class-rwgo-promotion-slug-scaffold.php';
		require_once RWGO_PATH . 'includes/class-rwgo-promotion-service.php';
		require_once RWGO_PATH . 'includes/class-rwgo-promotion-automation.php';
		require_once RWGO_PATH . 'includes/class-rwgo-page-naming-service.php';
		require_once RWGO_PATH . 'includes/class-rwgo-page-duplicator.php';
		require_once RWGO_PATH . 'includes/class-rwgo-variant-lifecycle.php';
		if ( class_exists( 'RWGO_DB_Schema', false ) ) {
			$v = get_option( RWGO_DB_Schema::VERSION_OPTION, '' );
			if ( version_compare( (string) $v, RWGO_DB_Schema::VERSION, '<' ) ) {
				RWGO_DB_Schema::activate();
			}
		}
		RWGO_Redirect_Store::init();
		require_once RWGO_PATH . 'includes/class-rwgo-admin-content-catalog.php';
		require_once RWGO_PATH . 'includes/class-rwgo-suite-features.php';
		require_once RWGO_PATH . 'includes/class-rwgo-test-rule-adapter.php';
		require_once RWGO_PATH . 'includes/class-rwgo-targeting.php';
		require_once RWGO_PATH . 'includes/class-rwgo-event-payload.php';
		require_once RWGO_PATH . 'includes/class-rwgo-element-key.php';
		require_once RWGO_PATH . 'includes/class-rwgo-exposure.php';
		require_once RWGO_PATH . 'includes/class-rwgo-delivery.php';
		require_once RWGO_PATH . 'includes/class-rwgo-layers.php';
		require_once RWGO_PATH . 'includes/class-rwgo-stacking.php';
		require_once RWGO_PATH . 'includes/class-rwgo-stacking-admin.php';
		require_once RWGO_PATH . 'includes/class-rwgo-interaction.php';
		require_once RWGO_PATH . 'includes/class-rwgo-measurement-epochs.php';
		require_once RWGO_PATH . 'includes/class-rwgo-tracking-manifest.php';
		require_once RWGO_PATH . 'includes/class-rwgo-measurement-stamper.php';
		require_once RWGO_PATH . 'includes/class-rwgo-blueprint-page-writer.php';
		require_once RWGO_PATH . 'includes/class-rwgo-gtm-handoff.php';
		require_once RWGO_PATH . 'includes/class-rwgo-tracking-preflight.php';
		require_once RWGO_PATH . 'includes/class-rwgo-tracking-setup.php';
		require_once RWGO_PATH . 'includes/class-rwgo-gtm-provisioner.php';
		require_once RWGO_PATH . 'includes/class-rwgo-cloud-client.php';
		require_once RWGO_PATH . 'includes/class-rwgo-gtm-live.php';
		require_once RWGO_PATH . 'includes/class-rwgo-event-store.php';
		require_once RWGO_PATH . 'includes/class-rwgo-goal-registry.php';
		require_once RWGO_PATH . 'includes/class-rwgo-defined-goal-service.php';
		require_once RWGO_PATH . 'includes/class-rwgo-rest-tracking.php';
		require_once RWGO_PATH . 'includes/class-rwgo-rest-defined-goals.php';
		require_once RWGO_PATH . 'includes/class-rwgo-elementor-goals.php';
		require_once RWGO_PATH . 'includes/class-rwgo-gutenberg-goals.php';
		require_once RWGO_PATH . 'includes/class-rwgo-page-goal-meta.php';
		require_once RWGO_PATH . 'includes/class-rwgo-elementor-page-goal.php';
		require_once RWGO_PATH . 'includes/class-rwgo-page-swapper.php';
		require_once RWGO_PATH . 'includes/class-rwgo-theme-context.php';
		require_once RWGO_PATH . 'includes/class-rwgo-sitewide-proposal.php';
		require_once RWGO_PATH . 'includes/class-rwgo-sitewide-screen.php';
		require_once RWGO_PATH . 'includes/class-rwgo-sitewide.php';
		require_once RWGO_PATH . 'includes/class-rwgo-runtime.php';
		require_once RWGO_PATH . 'includes/class-rwgo-admin-wizard.php';
		require_once RWGO_PATH . 'includes/class-rwgo-admin.php';
		require_once RWGO_PATH . 'includes/class-rwgo-optimise-hub.php';
		require_once RWGO_PATH . 'includes/class-rwgo-ai-module.php';
		require_once RWGO_PATH . 'includes/class-rwgo-ai-hub-views.php';
		require_once RWGO_PATH . 'includes/class-rwgo-optimise-history.php';
		RWGO_AI_Module::boot();
		require_once RWGO_PATH . 'includes/class-rwgo-ai-connector-diagnostics.php';
		RWGO_AI_Connector_Diagnostics::init();
		require_once RWGO_PATH . 'includes/class-rwgo-legacy-redirects.php';
		require_once RWGO_PATH . 'includes/class-rwgo-merge-bridge.php';
		RWGO_Legacy_Redirects::init();
		RWGO_Merge_Bridge::init();
		require_once RWGO_PATH . 'includes/class-rwgo-ai-snapshot.php';
		RWGO_AI_Snapshot::init();
		require_once RWGO_PATH . 'includes/class-rwgo-insights-provider.php';
		RWGO_Insights_Provider::init();
		RWGO_Experiment_CPT::init();
		RWGO_Event_Store::init();
		RWGO_Measurement_Epochs::init();
		if ( is_admin() ) {
			RWGO_Stacking_Admin::init();
		}
		RWGO_REST_Tracking::init();
		RWGO_REST_Defined_Goals::init();
		RWGO_Elementor_Goals::init();
		RWGO_Gutenberg_Goals::init();
		RWGO_Page_Goal_Meta::init();
		RWGO_Elementor_Page_Goal::init();
		RWGO_Runtime::init();
		RWGO_Sitewide::init();
		require_once RWGO_PATH . 'includes/class-rwgo-sitewide-ability.php';
		RWGO_Sitewide_Ability::init();
		RWGO_Cache_Compat::init();
		if ( class_exists( 'RWGO_Measurement_Stamper', false ) ) {
			add_action( 'rwgo_post_duplicate_variant', array( 'RWGO_Measurement_Stamper', 'on_post_duplicate_variant' ), 20, 2 );
		}
		RWGO_Admin_Wizard::init();
		RWGO_Core_Event_Bridge::init();
		RWGO_Events::init();
		RWGO_Promotion_Automation::init();
		RWGO_GTM_Live::init();
		require_once RWGO_PATH . 'includes/class-rwgo-platform-capabilities.php';
		RWGO_Platform_Capabilities::init();
		RWGO_Admin::init();

		// WC21-6: this boot runs inside plugins_loaded priority 20, so a
		// callback added to that same priority is never called (since 0.2.0
		// server-side WooCommerce goals were never hooked). Register directly;
		// the hooks attach on woocommerce_init and do nothing without WooCommerce.
		RWGO_WooCommerce_Goals::register();
		if ( is_admin() ) {
			RWGO_WC_Goals_Notice::init(); // WC21-6: review promotions decided without WooCommerce goals.
		}

		add_action( 'init', array( __CLASS__, 'register_satellite_updater' ), 1 );

		/**
		 * Fires when Geo Optimise is ready (Geo Core is active).
		 */
		do_action( 'rwgo_loaded' );
	}

	/**
	 * @return void
	 */
	public static function register_satellite_updater() {
		if ( class_exists( 'RWGC_Satellite_Updater', false ) ) {
			RWGC_Satellite_Updater::register(
				array(
					'basename'              => plugin_basename( RWGO_FILE ),
					'version'               => RWGO_VERSION,
					'catalog_slug'          => 'reactwoo-geo-optimise',
					'name'                  => __( 'ReactWoo Geo Optimise', 'reactwoo-geo-optimise' ),
					'description'           => __( 'Experiments and optimisation on top of ReactWoo Geo Core.', 'reactwoo-geo-optimise' ),
					'get_bearer_callback'   => array( 'RWGO_Platform_Client', 'get_bearer_for_updates' ),
					'get_api_base_callback' => array( 'RWGO_Platform_Client', 'get_api_base' ),
				)
			);
		}
		if ( class_exists( 'RWGO_Self_Updater', false ) ) {
			RWGO_Self_Updater::register_fallback();
		}
	}

	/**
	 * @return bool
	 */
	private function is_geo_core_active() {
		if ( function_exists( 'rwgc_is_geo_core_active' ) ) {
			return (bool) rwgc_is_geo_core_active();
		}
		return class_exists( 'RWGC_Plugin', false )
			|| ( defined( 'RWGC_VERSION' ) && defined( 'RWGC_FILE' ) );
	}

	/**
	 * @return void
	 */
	public function maybe_admin_notice_missing_core() {
		if ( $this->is_geo_core_active() ) {
			return;
		}
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'ReactWoo Geo Optimise requires ReactWoo Geo Core to be installed and active.', 'reactwoo-geo-optimise' );
		echo '</p></div>';
	}

	/**
	 * Deployments that omit `assets/js/` leave experiments inert; surface a clear admin error.
	 *
	 * @return void
	 */
	public function maybe_admin_notice_missing_tracking_js() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$path = RWGO_PATH . 'assets/js/rwgo-tracking.js';
		if ( is_readable( $path ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'ReactWoo Geo Optimise: the front-end tracking script is missing from this install (assets/js/rwgo-tracking.js). Upload the complete plugin from the release package — goal clicks and experiments will not run until the file exists.', 'reactwoo-geo-optimise' );
		echo '</p></div>';
	}
}
