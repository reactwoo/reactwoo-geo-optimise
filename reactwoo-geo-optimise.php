<?php
/**
 * Plugin Name: ReactWoo Geo Optimise
 * Description: Experiments, CRO, and analytics on top of ReactWoo Geo Core. Requires Geo Core.
 * Version: 0.5.15
 * Requires at least: 6.2
 * Requires PHP: 8.1
 * Author: ReactWoo
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: reactwoo-geo-optimise
 * Requires Plugins: reactwoo-geocore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'RWGO_VERSION' ) ) {
	define( 'RWGO_VERSION', '0.5.15' );
}
if ( ! defined( 'RWGO_TRACKING_DEBUG' ) ) {
	define( 'RWGO_TRACKING_DEBUG', false );
}
if ( ! defined( 'RWGO_REST_GOAL_DEBUG' ) ) {
	define( 'RWGO_REST_GOAL_DEBUG', false );
}
if ( ! defined( 'RWGO_FRONTEND_CONFIG_LOG' ) ) {
	define( 'RWGO_FRONTEND_CONFIG_LOG', false );
}
if ( ! defined( 'RWGO_FILE' ) ) {
	define( 'RWGO_FILE', __FILE__ );
}
if ( ! defined( 'RWGO_PATH' ) ) {
	define( 'RWGO_PATH', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'RWGO_URL' ) ) {
	define( 'RWGO_URL', plugin_dir_url( __FILE__ ) );
}

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'RWGC_I18n', false ) ) {
			RWGC_I18n::bootstrap( RWGO_FILE, 'reactwoo-geo-optimise' );
		}
	},
	6
);

require_once RWGO_PATH . 'includes/class-rwgo-plugin.php';

/**
 * Activation: goal events table + rewrite rules.
 *
 * @return void
 */
function rwgo_activate() {
	require_once RWGO_PATH . 'includes/class-rwgo-event-store.php';
	require_once RWGO_PATH . 'includes/class-rwgo-db-schema.php';
	require_once RWGO_PATH . 'includes/class-rwgo-ai-module.php';
	RWGO_Event_Store::activate();
	RWGO_DB_Schema::activate();
	RWGO_AI_Module::maybe_install_tables();
	flush_rewrite_rules();
}

register_activation_hook( RWGO_FILE, 'rwgo_activate' );

/**
 * Deactivation: clear every cron event this plugin scheduled.
 *
 * @return void
 */
function rwgo_deactivate() {
	require_once RWGO_PATH . 'includes/class-rwgo-deactivation.php';
	RWGO_Deactivation::clear_scheduled_crons();
}

register_deactivation_hook( RWGO_FILE, 'rwgo_deactivate' );

/**
 * Bootstrap after Geo Core.
 *
 * @return void
 */
function rwgo_boot() {
	RWGO_Plugin::instance()->boot();
}

add_action( 'plugins_loaded', 'rwgo_boot', 20 );
