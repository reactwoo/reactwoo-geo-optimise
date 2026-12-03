<?php
/**
 * Location template CSS sync skips safely when there is no current post.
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
		foreach ( array( 'rwgo_location_template_has_current_post', 'rwgo_enqueue_document_css', 'rwgo_before_enqueue_document_css' ) as $hook ) {
			$GLOBALS['rwga_test_filters'][ $hook ] = array();
		}
		$GLOBALS['rwgo_test_css_renders'] = 0;
		RWGO_Theme_Context::set_request_plan( null );
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		RWGO_Theme_Context::set_request_plan( null );
		$GLOBALS['rwga_test_transients'] = array();
		foreach ( array( 'rwgo_location_template_has_current_post', 'rwgo_enqueue_document_css', 'rwgo_before_enqueue_document_css' ) as $hook ) {
			$GLOBALS['rwga_test_filters'][ $hook ] = array();
		}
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

	public function test_no_current_post_skips_sync_with_message_and_does_not_render(): void {
		$this->force_current_post( false );
		add_filter( 'rwgo_enqueue_document_css', $this->count_renders() );
		add_filter( 'rwgo_before_enqueue_document_css', $this->count_renders() );

		RWGO_Theme_Context::set_request_plan(
			array(
				'header'                   => 3123,
				'footer'                   => 0,
				'allow_variant_templates'  => true,
				'owned_variant_template_ids' => array( 3123 ),
				'suppress_template_ids'    => array( 40 ),
				'assigned'                 => 'variant',
				'template_map'             => array(),
				'usable_template_ids'      => array( 3123 ),
			)
		);

		$this->assertSame( 0, RWGO_Theme_Context::filter_location_template( 40, 'header' ) );
		$this->assertSame( 3123, RWGO_Theme_Context::filter_location_template( 3123, 'header' ) );
		$this->assertSame( 0, (int) $GLOBALS['rwgo_test_css_renders'] );
		$expected = 'Geo Optimise skipped location template sync for template 3123: no current post (archive/author context)';
		$this->assertSame( $expected, RWGO_Theme_Context::skipped_location_template_sync_message( 3123, RWGO_Theme_Context::no_current_post_skip_reason() ) );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( $expected, $note['message'] );
		$this->assertSame( 3123, $note['template_id'] );
		$this->assertSame( 'no current post (archive/author context)', $note['reason'] );
		$this->assertStringContainsString( $expected, RWGO_Theme_Context::last_skipped_template_sync_message() );
		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 3123, false ) );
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

		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 3123, false ) );
		$this->assertSame( 1, (int) $GLOBALS['rwgo_test_css_renders'] );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( 3123, $note['template_id'] );
		$this->assertSame( 'render-failed', $note['context'] );
		$this->assertStringContainsString( 'Geo Optimise skipped location template sync for template 3123: render failed (TypeError:', $note['message'] );
		$this->assertStringContainsString( 'getCurrentPostId()', $note['message'] );
		$this->assertStringStartsWith( 'render failed (TypeError:', $note['reason'] );
	}
}
