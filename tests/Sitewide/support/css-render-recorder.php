<?php
/**
 * Stands in for Elementor's CSS render in unit tests.
 *
 * Optimise's render step calls the `rwgo_enqueue_document_css` filter before it
 * touches Elementor. The recorder hooks that filter, so it runs at exactly the
 * point Elementor's Post CSS enqueue would, inside the same try/finally and with
 * the same global $post. Defining Elementor's own class here is avoided because
 * other test classes use its presence to detect Elementor.
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! class_exists( 'RWGO_Test_Css_Recorder', false ) ) {
	/**
	 * Records each render, the global $post it saw, and the sheet handle
	 * Elementor would register (elementor-post-{id}).
	 */
	class RWGO_Test_Css_Recorder {

		/** @var array<int, int> Template IDs in render order. */
		public static $enqueued = array();

		/** @var array<int, int|null> Global $post ID seen at each render. */
		public static $post_seen = array();

		/** @var array<int, string> Sheet handles. */
		public static $handles = array();

		/** @var \Throwable|null Thrown from every render when set. */
		public static $throw = null;

		/** @var bool Throw ACPT's getCurrentPostId() TypeError when there is no global $post. */
		public static $acpt_like = false;

		/**
		 * Hook the recorder in as the render step.
		 *
		 * @return void
		 */
		public static function install() {
			add_filter(
				'rwgo_enqueue_document_css',
				static function ( $handled, $post_id ) {
					self::render( (int) $post_id );
					return true;
				},
				10,
				2
			);
		}

		/**
		 * @param int $post_id Template ID.
		 * @return void
		 */
		public static function render( $post_id ) {
			$post = isset( $GLOBALS['post'] ) && is_object( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
			if ( null !== self::$throw ) {
				throw self::$throw;
			}
			if ( self::$acpt_like && ( null === $post || empty( $post->ID ) ) ) {
				throw new \TypeError( 'ACPT getCurrentPostId(): Argument #1 ($post) must be of type WP_Post, null given' );
			}
			self::$enqueued[]  = $post_id;
			self::$post_seen[] = null === $post ? null : (int) $post->ID;
			self::$handles[]   = 'elementor-post-' . $post_id;
		}

		/**
		 * @return void
		 */
		public static function reset() {
			self::$enqueued  = array();
			self::$post_seen = array();
			self::$handles   = array();
			self::$throw     = null;
			self::$acpt_like = false;
		}
	}
}

if ( ! isset( $GLOBALS['rwgo_test_posts'] ) ) {
	$GLOBALS['rwgo_test_posts'] = array();
}
