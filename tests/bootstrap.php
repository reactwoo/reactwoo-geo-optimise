<?php
/**
 * PHPUnit bootstrap for Geo Optimise generation transport tests.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'RWGA_PATH', dirname( __DIR__ ) . '/merged-geo-ai/' );
define( 'RWGA_VERSION', '0.4.68' );
define( 'RWGO_VERSION', '0.5.15' );

$GLOBALS['rwga_test_options'] = array();
$GLOBALS['rwga_test_filters'] = array();

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Minimal WP_Error stub.
	 */
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		/** @var mixed */
		private $data;

		/**
		 * @param string $code    Code.
		 * @param string $message Message.
		 * @param mixed  $data    Data.
		 */
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
			$this->data    = $data;
		}

		/** @return string */
		public function get_error_code() {
			return $this->code;
		}

		/** @return string */
		public function get_error_message() {
			return $this->message;
		}

		/** @return mixed */
		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing Value.
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * @param mixed $str Value.
	 * @return string
	 */
	function sanitize_text_field( $str ) {
		return is_scalar( $str ) ? (string) $str : '';
	}
}

// WordPress time constants, so cookie code paths do not depend on whether
// test output has already started (headers_sent()).
foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800 ) as $rwgo_c => $rwgo_v ) {
	if ( ! defined( $rwgo_c ) ) {
		define( $rwgo_c, $rwgo_v );
	}
}
foreach ( array( 'COOKIEPATH' => '/', 'SITECOOKIEPATH' => '/', 'COOKIE_DOMAIN' => '' ) as $rwgo_c => $rwgo_v ) {
	if ( ! defined( $rwgo_c ) ) {
		define( $rwgo_c, $rwgo_v );
	}
}
unset( $rwgo_c, $rwgo_v );

if ( ! function_exists( 'is_ssl' ) ) {
	/**
	 * @return bool
	 */
	function is_ssl() {
		return false;
	}
}

if ( ! function_exists( 'is_post_publicly_viewable' ) ) {
	/**
	 * Test stub (P21-3): like WordPress, a post is publicly viewable when its
	 * status is "publish". Tests set statuses in
	 * $GLOBALS['rwgo_test_post_status'][ id ]; unknown posts count as published.
	 *
	 * @param int|WP_Post|null $post Post.
	 * @return bool
	 */
	function is_post_publicly_viewable( $post = null ) {
		$id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : (int) $post;
		if ( $id <= 0 ) {
			return false;
		}
		$status = $GLOBALS['rwgo_test_post_status'][ $id ] ?? 'publish';
		return 'publish' === $status;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	/**
	 * @param mixed $value Value.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * @param mixed $key Key.
	 * @return string
	 */
	function sanitize_key( $key ) {
		$key = strtolower( (string) $key );
		return preg_replace( '/[^a-z0-9_\-]/', '', $key );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * @param mixed $value Value.
	 * @param int   $flags Flags.
	 * @return string|false
	 */
	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * @param string $text   Text.
	 * @param string $domain Domain.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return (string) $text;
	}
}

if ( ! isset( $GLOBALS['rwga_test_transients'] ) || ! is_array( $GLOBALS['rwga_test_transients'] ) ) {
	$GLOBALS['rwga_test_transients'] = array();
}

if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * @param string $key Key.
	 * @return mixed
	 */
	function get_transient( $key ) {
		return $GLOBALS['rwga_test_transients'][ $key ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @param int    $ttl   TTL.
	 * @return bool
	 */
	function set_transient( $key, $value, $ttl = 0 ) {
		unset( $ttl );
		$GLOBALS['rwga_test_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	/**
	 * @param string $key Key.
	 * @return bool
	 */
	function delete_transient( $key ) {
		unset( $GLOBALS['rwga_test_transients'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	/**
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @param int      $args     Accepted args.
	 * @return true
	 */
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		unset( $priority, $args );
		if ( ! isset( $GLOBALS['rwga_test_filters'][ $hook ] ) || ! is_array( $GLOBALS['rwga_test_filters'][ $hook ] ) ) {
			$GLOBALS['rwga_test_filters'][ $hook ] = array();
		}
		$GLOBALS['rwga_test_filters'][ $hook ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	/**
	 * @param string   $hook     Hook.
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 * @return bool
	 */
	function remove_filter( $hook, $callback, $priority = 10 ) {
		unset( $priority );
		if ( empty( $GLOBALS['rwga_test_filters'][ $hook ] ) || ! is_array( $GLOBALS['rwga_test_filters'][ $hook ] ) ) {
			return false;
		}
		$GLOBALS['rwga_test_filters'][ $hook ] = array_values(
			array_filter(
				$GLOBALS['rwga_test_filters'][ $hook ],
				static function ( $candidate ) use ( $callback ) {
					return $candidate !== $callback;
				}
			)
		);
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * @param string $hook  Hook.
	 * @param mixed  $value Value.
	 * @param mixed  ...$args Args.
	 * @return mixed
	 */
	function apply_filters( $hook, $value, ...$args ) {
		if ( empty( $GLOBALS['rwga_test_filters'][ $hook ] ) ) {
			return $value;
		}
		foreach ( $GLOBALS['rwga_test_filters'][ $hook ] as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * @param string $option  Option.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	function get_option( $option, $default = false ) {
		return $GLOBALS['rwga_test_options'][ $option ] ?? $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 * @return bool
	 */
	function update_option( $option, $value ) {
		$GLOBALS['rwga_test_options'][ $option ] = $value;
		return true;
	}
}

if ( ! class_exists( 'RWGA_Settings', false ) ) {
	/**
	 * Minimal settings stub for engine mode tests.
	 */
	class RWGA_Settings {
		const OPTION_KEY = 'rwga_settings';

		/**
		 * @return array<string, mixed>
		 */
		public static function get_settings() {
			$stored = get_option( self::OPTION_KEY, array() );
			if ( ! is_array( $stored ) ) {
				$stored = array();
			}
			return array_merge(
				array( 'workflow_engine' => 'automatic' ),
				$stored
			);
		}
	}
}

require_once RWGA_PATH . 'includes/services/class-rwga-engine.php';
require_once RWGA_PATH . 'includes/services/generation/interface-rwga-generation-transport.php';
require_once RWGA_PATH . 'includes/services/generation/class-rwga-workflow-prompt-spec-registry.php';
require_once RWGA_PATH . 'includes/services/generation/class-rwga-prompt-context-formatter.php';
require_once RWGA_PATH . 'includes/services/generation/class-rwga-local-ai-transport.php';
require_once RWGA_PATH . 'includes/services/generation/class-rwga-managed-ai-transport.php';
require_once RWGA_PATH . 'includes/services/generation/class-rwga-wordpress-ai-transport.php';
require_once RWGA_PATH . 'includes/services/generation/class-rwga-generation-router.php';
