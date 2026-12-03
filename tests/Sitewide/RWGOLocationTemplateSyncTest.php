<?php
/**
 * Location template CSS sync on archive/author requests.
 *
 * @package ReactWoo_Geo_Optimise
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-theme-context.php';

/**
 * @covers RWGO_Theme_Context
 */
class RWGOLocationTemplateSyncTest extends PHPUnit\Framework\TestCase {

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['rwga_test_transients'] = array();
		foreach ( array(
			'rwgo_location_template_has_current_post',
			'rwgo_enqueue_document_css',
			'rwgo_before_enqueue_document_css',
			'rwgo_enqueue_atomic_document_styles',
			'rwgo_document_css_context_post',
		) as $hook ) {
			$GLOBALS['rwga_test_filters'][ $hook ] = array();
		}
		$GLOBALS['rwgo_test_css_renders'] = 0;
		$GLOBALS['rwgo_test_atomic']      = array();
		$GLOBALS['rwgo_test_acpt_post']   = null;
		unset( $GLOBALS['post'] );
		RWGO_Theme_Context::set_request_plan( null );
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		RWGO_Theme_Context::set_request_plan( null );
		$GLOBALS['rwga_test_transients'] = array();
		foreach ( array(
			'rwgo_location_template_has_current_post',
			'rwgo_enqueue_document_css',
			'rwgo_before_enqueue_document_css',
			'rwgo_enqueue_atomic_document_styles',
			'rwgo_document_css_context_post',
		) as $hook ) {
			$GLOBALS['rwga_test_filters'][ $hook ] = array();
		}
		unset( $GLOBALS['post'] );
		parent::tearDown();
	}

	/**
	 * @return callable
	 */
	private function count_renders() {
		return static function ( $value ) {
			$GLOBALS['rwgo_test_css_renders'] = (int) $GLOBALS['rwgo_test_css_renders'] + 1;
			return $value;
		};
	}

	/**
	 * @param bool $has Whether a current post exists.
	 * @return void
	 */
	private function force_current_post( $has ) {
		add_filter(
			'rwgo_location_template_has_current_post',
			static function () use ( $has ) {
				return $has;
			}
		);
	}

	/**
	 * Template post used as $post while header/footer CSS is enqueued.
	 *
	 * @param int $template_id Template ID.
	 * @return void
	 */
	private function provide_template_context_post( $template_id ) {
		$template_id = (int) $template_id;
		add_filter(
			'rwgo_document_css_context_post',
			static function ( $post, $post_id = 0 ) use ( $template_id ) {
				if ( (int) $post_id !== $template_id ) {
					return $post;
				}
				$object     = new stdClass();
				$object->ID = $template_id;
				return $object;
			},
			10,
			2
		);
	}

	/**
	 * ACPT-like stub: TypeError when $post is missing, otherwise record its ID.
	 *
	 * @return void
	 */
	private function hook_acpt_like_get_current_post_id() {
		add_filter(
			'rwgo_before_enqueue_document_css',
			static function ( $post_id ) {
				$GLOBALS['rwgo_test_css_renders'] = (int) $GLOBALS['rwgo_test_css_renders'] + 1;
				$post = $GLOBALS['post'] ?? null;
				if ( ! is_object( $post ) || empty( $post->ID ) ) {
					throw new TypeError( 'getCurrentPostId(): Argument #1 ($post) must be of type WP_Post, null given' );
				}
				$GLOBALS['rwgo_test_acpt_post'] = (int) $post->ID;
				return $post_id;
			}
		);
	}

	public function test_header_and_footer_on_archive_enqueue_css_and_do_not_skip(): void {
		$this->force_current_post( false );
		$this->provide_template_context_post( 4040 );
		$this->provide_template_context_post( 4041 );
		$this->hook_acpt_like_get_current_post_id();
		$atomic = array();
		add_filter(
			'rwgo_enqueue_atomic_document_styles',
			static function ( $post_id ) use ( &$atomic ) {
				$atomic[] = (int) $post_id;
				$GLOBALS['rwgo_test_atomic'][] = (int) $post_id;
				return $post_id;
			}
		);
		add_filter(
			'rwgo_enqueue_document_css',
			static function ( $handled, $post_id = 0 ) {
				$GLOBALS['rwgo_test_css_renders'] = (int) $GLOBALS['rwgo_test_css_renders'] + 0;
				return true;
			},
			10,
			2
		);

		RWGO_Theme_Context::set_request_plan(
			array(
				'header'                     => 4040,
				'footer'                     => 4041,
				'allow_variant_templates'    => true,
				'owned_variant_template_ids' => array( 4040, 4041 ),
				'suppress_template_ids'      => array( 40, 59 ),
				'assigned'                   => 'variant',
				'template_map'               => array(),
				'usable_template_ids'        => array( 4040, 4041 ),
			)
		);

		$this->assertFalse( RWGO_Theme_Context::template_sync_requires_current_post( 4040, 'header' ) );
		$this->assertFalse( RWGO_Theme_Context::template_sync_requires_current_post( 4041, 'footer' ) );
		$this->assertSame( 0, RWGO_Theme_Context::filter_location_template( 40, 'header' ) );
		$this->assertSame( 4040, RWGO_Theme_Context::filter_location_template( 4040, 'header' ) );
		$this->assertSame( 4041, RWGO_Theme_Context::filter_location_template( 4041, 'footer' ) );
		$this->assertContains( 4040, $atomic );
		$this->assertContains( 4041, $atomic );
		$this->assertSame( array(), RWGO_Theme_Context::last_skipped_template_sync() );
		$this->assertSame( '', RWGO_Theme_Context::last_skipped_template_sync_message() );
		$this->assertSame( 4041, $GLOBALS['rwgo_test_acpt_post'] );
		$this->assertContains( 'local-4040-frontend-desktop', RWGO_Theme_Context::atomic_style_handles( 4040 ) );
		$this->assertContains( 'global-4041-frontend-mobile', RWGO_Theme_Context::atomic_style_handles( 4041 ) );
		$this->assertTrue( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$this->assertSame( array(), RWGO_Theme_Context::last_skipped_template_sync() );
	}

	public function test_content_template_without_post_is_still_skipped_with_message(): void {
		$this->force_current_post( false );
		add_filter( 'rwgo_enqueue_document_css', $this->count_renders() );
		add_filter( 'rwgo_before_enqueue_document_css', $this->count_renders() );
		add_filter( 'rwgo_enqueue_atomic_document_styles', $this->count_renders() );

		RWGO_Theme_Context::set_request_plan(
			array(
				'header'                     => 4040,
				'footer'                     => 4041,
				'allow_variant_templates'    => true,
				'owned_variant_template_ids' => array( 4040, 4041 ),
				'suppress_template_ids'      => array(),
				'assigned'                   => 'variant',
				'template_map'               => array(
					array(
						'location'            => 'single',
						'source_template_id'  => 70,
						'variant_template_id' => 3123,
					),
				),
				'usable_template_ids'        => array( 70, 3123 ),
			)
		);

		$this->assertTrue( RWGO_Theme_Context::template_sync_requires_current_post( 3123, 'single' ) );
		$this->assertSame( 3123, RWGO_Theme_Context::filter_location_template( 70, 'single' ) );
		$this->assertSame( 0, (int) $GLOBALS['rwgo_test_css_renders'] );
		$expected = 'Geo Optimise skipped location template sync for template 3123: no current post (archive/author context)';
		$this->assertSame( $expected, RWGO_Theme_Context::skipped_location_template_sync_message( 3123, RWGO_Theme_Context::no_current_post_skip_reason() ) );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( $expected, $note['message'] );
		$this->assertSame( 3123, $note['template_id'] );
		$this->assertSame( 'no current post (archive/author context)', $note['reason'] );
		$this->assertStringContainsString( $expected, RWGO_Theme_Context::last_skipped_template_sync_message() );
		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 3123, false, 'single' ) );
		$this->assertSame( 0, (int) $GLOBALS['rwgo_test_css_renders'] );
	}

	public function test_current_post_still_swaps_templates_and_renders_css(): void {
		$this->force_current_post( true );
		$enqueued = array();
		add_filter(
			'rwgo_enqueue_document_css',
			static function ( $handled, $post_id = 0 ) use ( &$enqueued ) {
				$enqueued[] = (int) $post_id;
				$GLOBALS['rwgo_test_css_renders'] = (int) $GLOBALS['rwgo_test_css_renders'] + 1;
				return true;
			},
			10,
			2
		);

		$plan = array(
			'header'                     => 21,
			'footer'                     => 22,
			'allow_variant_templates'    => true,
			'owned_variant_template_ids' => array( 21, 22 ),
			'suppress_template_ids'      => array( 11 ),
			'assigned'                   => 'variant',
			'template_map'               => array(),
			'usable_template_ids'        => array( 21, 22 ),
		);
		RWGO_Theme_Context::set_request_plan( $plan );
		$this->assertSame( 0, RWGO_Theme_Context::filter_location_template( 11, 'header' ) );
		$this->assertSame( 21, RWGO_Theme_Context::filter_location_template( 21, 'header' ) );
		$this->assertSame( array( 21 ), $enqueued );
		$this->assertSame( 1, (int) $GLOBALS['rwgo_test_css_renders'] );
		$this->assertSame( array(), RWGO_Theme_Context::last_skipped_template_sync() );
		$this->assertSame( '', RWGO_Theme_Context::last_skipped_template_sync_message() );
	}

	public function test_render_throwable_is_caught_and_skipped(): void {
		$this->force_current_post( true );
		add_filter(
			'rwgo_before_enqueue_document_css',
			static function () {
				$GLOBALS['rwgo_test_css_renders'] = (int) $GLOBALS['rwgo_test_css_renders'] + 1;
				throw new TypeError( 'getCurrentPostId(): Argument #1 ($post) must be of type WP_Post, null given' );
			}
		);

		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 3123, false, 'single' ) );
		$this->assertSame( 1, (int) $GLOBALS['rwgo_test_css_renders'] );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( 3123, $note['template_id'] );
		$this->assertSame( 'render-failed', $note['context'] );
		$this->assertStringContainsString( 'Geo Optimise skipped location template sync for template 3123: render failed (TypeError:', $note['message'] );
		$this->assertStringContainsString( 'getCurrentPostId()', $note['message'] );
		$this->assertStringStartsWith( 'render failed (TypeError:', $note['reason'] );
	}

	public function test_header_enqueue_without_template_context_still_catches_acpt_typeerror(): void {
		$this->force_current_post( false );
		$this->hook_acpt_like_get_current_post_id();
		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( 4040, $note['template_id'] );
		$this->assertSame( 'render-failed', $note['context'] );
		$this->assertStringContainsString( 'TypeError', $note['message'] );
	}
}
