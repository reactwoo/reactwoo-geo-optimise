<?php
/**
 * Location template CSS on requests that have no current post.
 *
 * Elementor Pro passes every candidate template of every location through
 * `elementor/theme/get_location_templates/template_id`, so the sync sees body
 * templates the response never prints as well as the header and footer it does.
 *
 * @package ReactWoo_Geo_Optimise
 */

require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-theme-context.php';
require_once __DIR__ . '/support/css-render-recorder.php';

use RWGO_Test_Css_Recorder as Css_Post;

/**
 * @covers RWGO_Theme_Context
 */
class RWGOLocationTemplateSyncTest extends PHPUnit\Framework\TestCase {

	const EXPECTED_SKIP = 'Geo Optimise skipped location template sync for template %d: no current post (archive/author context)';

	/**
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->reset_state();
		Css_Post::install();
		// Stand-in for get_post(): this process has no WordPress, and defining
		// get_post() globally would change other test classes.
		add_filter(
			'rwgo_document_css_context_post',
			static function ( $post, $id ) {
				return $GLOBALS['rwgo_test_posts'][ (int) $id ] ?? $post;
			},
			10,
			2
		);
	}

	/**
	 * @return void
	 */
	protected function tearDown(): void {
		$this->reset_state();
		parent::tearDown();
	}

	/**
	 * @return void
	 */
	private function reset_state() {
		$GLOBALS['rwga_test_transients'] = array();
		foreach ( array( 'rwgo_location_template_has_current_post', 'rwgo_enqueue_document_css', 'rwgo_document_css_context_post' ) as $hook ) {
			$GLOBALS['rwga_test_filters'][ $hook ] = array();
		}
		$GLOBALS['rwgo_test_posts']   = array();
		unset( $GLOBALS['post'] );
		Css_Post::reset();
		RWGO_Theme_Context::set_request_plan( null );
	}

	/**
	 * @param bool $has Whether the request has a current post.
	 * @return void
	 */
	private function request_has_post( $has ) {
		add_filter(
			'rwgo_location_template_has_current_post',
			static function () use ( $has ) {
				return $has;
			}
		);
	}

	/**
	 * Header and footer documents known to the site, loadable through get_post().
	 *
	 * @param array<int, int> $ids Template IDs.
	 * @return void
	 */
	private function register_template_posts( array $ids ) {
		foreach ( $ids as $id ) {
			$GLOBALS['rwgo_test_posts'][ $id ] = (object) array(
				'ID'        => $id,
				'post_type' => 'elementor_library',
			);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function control_plan() {
		return array(
			'header'                     => 0,
			'footer'                     => 0,
			'allow_variant_templates'    => false,
			'owned_variant_template_ids' => array( 4040, 4041 ),
			'suppress_template_ids'      => array(),
			'assigned'                   => 'control',
			'template_map'               => array(),
			'usable_template_ids'        => array( 40, 59, 4040, 4041 ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function variant_plan() {
		return array(
			'header'                     => 4040,
			'footer'                     => 4041,
			'allow_variant_templates'    => true,
			'owned_variant_template_ids' => array( 4040, 4041 ),
			'suppress_template_ids'      => array( 40, 59 ),
			'assigned'                   => 'variant',
			'template_map'               => array(),
			'usable_template_ids'        => array( 40, 59, 4040, 4041 ),
		);
	}

	/**
	 * What Elementor Pro asks the filter on a live site: header and footer
	 * candidates of both arms, then body templates for other post types.
	 *
	 * @return array<int, array{0:int,1:string}>
	 */
	private function candidates() {
		return array(
			array( 40, 'header' ),
			array( 4040, 'header' ),
			array( 59, 'footer' ),
			array( 4041, 'footer' ),
			array( 3123, 'single' ),
			array( 1209, 'single' ),
		);
	}

	/**
	 * @return array<int, int> Template ID returned for each candidate.
	 */
	private function run_candidates() {
		$out = array();
		foreach ( $this->candidates() as $row ) {
			$out[ $row[0] ] = RWGO_Theme_Context::filter_location_template( $row[0], $row[1] );
		}
		return $out;
	}

	public function test_control_arm_on_a_request_with_a_post_is_the_0_5_10_path(): void {
		$this->request_has_post( true );
		$this->register_template_posts( array( 40, 59, 3123, 1209 ) );
		RWGO_Theme_Context::set_request_plan( $this->control_plan() );

		$returned = $this->run_candidates();

		$this->assertSame(
			array(
				40   => 40,
				4040 => 0,
				59   => 59,
				4041 => 0,
				3123 => 3123,
				1209 => 1209,
			),
			$returned
		);
		// Every candidate Elementor evaluated, as before, and nothing is swapped in.
		$this->assertSame( array( 40, 59, 3123, 1209 ), Css_Post::$enqueued );
		$this->assertSame( array( null, null, null, null ), Css_Post::$post_seen );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
		$this->assertSame( array(), RWGO_Theme_Context::last_skipped_template_sync() );
	}

	public function test_control_arm_without_a_post_renders_only_header_and_footer(): void {
		$this->request_has_post( false );
		$this->register_template_posts( array( 40, 59, 3123, 1209 ) );
		RWGO_Theme_Context::set_request_plan( $this->control_plan() );

		$returned = $this->run_candidates();

		// Same IDs returned as with a post: assignment is untouched.
		$this->assertSame( 40, $returned[40] );
		$this->assertSame( 0, $returned[4040] );
		$this->assertSame( 59, $returned[59] );
		$this->assertSame( 3123, $returned[3123] );
		// Header and footer render, each as its own post. Body templates do not.
		$this->assertSame( array( 40, 59 ), Css_Post::$enqueued );
		$this->assertSame( array( 40, 59 ), Css_Post::$post_seen );
		$this->assertSame( array( 'elementor-post-40', 'elementor-post-59' ), Css_Post::$handles );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	public function test_variant_arm_without_a_post_enqueues_only_its_own_header_and_footer_sheets(): void {
		$this->request_has_post( false );
		$this->register_template_posts( array( 40, 59, 4040, 4041, 3123, 1209, 2859 ) );
		RWGO_Theme_Context::set_request_plan( $this->variant_plan() );

		$returned = $this->run_candidates();
		RWGO_Theme_Context::enqueue_plan_documents();

		$this->assertSame( 0, $returned[40] );
		$this->assertSame( 4040, $returned[4040] );
		$this->assertSame( 0, $returned[59] );
		$this->assertSame( 4041, $returned[4041] );
		$handles = array_values( array_unique( Css_Post::$handles ) );
		sort( $handles );
		// Exactly the two documents this arm prints. Not the control chrome and
		// not any body template that merely shares a location with them.
		$this->assertSame( array( 'elementor-post-4040', 'elementor-post-4041' ), $handles );
		foreach ( Css_Post::$post_seen as $index => $seen ) {
			$this->assertSame( Css_Post::$enqueued[ $index ], $seen, 'each document is rendered as its own post' );
		}
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	/**
	 * 0.5.12 re-fired these for every template Elementor Pro asked about, which
	 * printed the local- and global- sheets of every template on the site.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_atomic_styles_are_not_registered_for_other_templates(): void {
		$GLOBALS['rwgo_test_actions'] = array();
		eval( 'function do_action( $hook ) { $GLOBALS["rwgo_test_actions"][] = (string) $hook; }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- recording stub, separate process only.
		foreach ( array( true, false ) as $has_post ) {
			$this->setUp();
			$GLOBALS['rwgo_test_actions'] = array();
			$this->request_has_post( $has_post );
			$this->register_template_posts( array( 40, 59, 4040, 4041, 3123, 1209 ) );
			RWGO_Theme_Context::set_request_plan( $this->variant_plan() );
			$this->run_candidates();
			RWGO_Theme_Context::enqueue_plan_documents();
			$this->assertNotEmpty( Css_Post::$enqueued, 'the stub saw renders' );
			$this->assertNotContains( 'elementor/post/render', $GLOBALS['rwgo_test_actions'] );
			$this->assertNotContains( 'elementor/frontend/after_enqueue_post_styles', $GLOBALS['rwgo_test_actions'] );
		}
	}

	public function test_body_template_without_a_post_is_skipped_with_the_message_and_not_rendered(): void {
		$this->request_has_post( false );
		$this->register_template_posts( array( 3123 ) );
		RWGO_Theme_Context::set_request_plan( $this->control_plan() );

		$this->assertTrue( RWGO_Theme_Context::template_sync_requires_current_post( 3123, 'single' ) );
		$this->assertSame( 3123, RWGO_Theme_Context::filter_location_template( 3123, 'single' ) );
		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 3123, false, 'single' ) );

		$this->assertSame( array(), Css_Post::$enqueued );
		$expected = sprintf( self::EXPECTED_SKIP, 3123 );
		$this->assertSame( $expected, RWGO_Theme_Context::skipped_location_template_sync_message( 3123, RWGO_Theme_Context::no_current_post_skip_reason() ) );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( $expected, $note['message'] );
		$this->assertSame( 3123, $note['template_id'] );
		$this->assertSame( 'no current post (archive/author context)', $note['reason'] );
		$this->assertStringContainsString( $expected, RWGO_Theme_Context::last_skipped_template_sync_message() );
	}

	public function test_header_and_footer_never_record_a_skip(): void {
		$this->request_has_post( false );
		$this->register_template_posts( array( 40, 59, 4040, 4041 ) );
		RWGO_Theme_Context::set_request_plan( $this->variant_plan() );

		$this->assertFalse( RWGO_Theme_Context::template_sync_requires_current_post( 4040, 'header' ) );
		$this->assertFalse( RWGO_Theme_Context::template_sync_requires_current_post( 4041, 'footer' ) );
		// A header or footer named by the plan is chrome even when the location is not passed (Elementor Pro before 3.9).
		$this->assertFalse( RWGO_Theme_Context::template_sync_requires_current_post( 4040, '' ) );
		$this->assertTrue( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$this->assertTrue( RWGO_Theme_Context::enqueue_printed_document( 4041, false, 'footer' ) );
		$this->assertSame( array(), RWGO_Theme_Context::last_skipped_template_sync() );
	}

	public function test_acpt_like_type_error_is_avoided_for_chrome_by_rendering_it_as_its_own_post(): void {
		$this->request_has_post( false );
		$this->register_template_posts( array( 4040 ) );
		Css_Post::$acpt_like = true;
		RWGO_Theme_Context::set_request_plan( $this->variant_plan() );

		$this->assertTrue( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$this->assertSame( array( 4040 ), Css_Post::$enqueued );
		$this->assertSame( array(), RWGO_Theme_Context::last_skipped_template_sync() );
	}

	public function test_render_type_error_is_caught_skipped_and_noted(): void {
		$this->request_has_post( false );
		$this->register_template_posts( array( 4040 ) );
		Css_Post::$throw = new TypeError( 'getCurrentPostId(): Argument #1 ($post) must be of type WP_Post, null given' );

		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$note = RWGO_Theme_Context::last_skipped_template_sync();
		$this->assertSame( 4040, $note['template_id'] );
		$this->assertSame( 'render-failed', $note['context'] );
		$this->assertStringStartsWith( 'Geo Optimise skipped location template sync for template 4040: render failed (TypeError:', $note['message'] );
		$this->assertStringContainsString( 'getCurrentPostId()', $note['message'] );

		// The same error on a request with a post is caught as well.
		$this->setUp();
		$this->request_has_post( true );
		Css_Post::$throw = new TypeError( 'third party fatal' );
		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 3123, false, 'single' ) );
		$this->assertSame( 'render-failed', RWGO_Theme_Context::last_skipped_template_sync()['context'] );
	}

	public function test_global_post_is_restored_after_a_render_and_after_a_failed_render(): void {
		$sentinel = (object) array( 'ID' => 0, 'marker' => 'before' );
		$this->request_has_post( false );
		$this->register_template_posts( array( 4040 ) );

		$GLOBALS['post'] = $sentinel;
		$this->assertTrue( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$this->assertSame( 4040, Css_Post::$post_seen[0] );
		$this->assertSame( $sentinel, $GLOBALS['post'] );

		Css_Post::$throw = new RuntimeException( 'boom' );
		$this->assertFalse( RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' ) );
		$this->assertSame( $sentinel, $GLOBALS['post'] );

		unset( $GLOBALS['post'] );
		Css_Post::$throw = new RuntimeException( 'boom' );
		RWGO_Theme_Context::enqueue_printed_document( 4040, false, 'header' );
		$this->assertArrayNotHasKey( 'post', $GLOBALS );
	}

	public function test_a_request_with_a_post_never_touches_the_global_post(): void {
		$sentinel = (object) array( 'ID' => 77 );
		$this->request_has_post( true );
		$this->register_template_posts( array( 40 ) );
		$GLOBALS['post'] = $sentinel;

		$this->assertTrue( RWGO_Theme_Context::enqueue_printed_document( 40, false, 'header' ) );
		$this->assertSame( array( 77 ), Css_Post::$post_seen );
		$this->assertSame( $sentinel, $GLOBALS['post'] );
	}

	/**
	 * A swapped-in variant template on a request with a post: same render, same sheet set.
	 */
	public function test_variant_arm_on_a_request_with_a_post_enqueues_the_swapped_chrome(): void {
		$this->request_has_post( true );
		RWGO_Theme_Context::set_request_plan( $this->variant_plan() );
		$returned = $this->run_candidates();
		RWGO_Theme_Context::enqueue_plan_documents();

		$this->assertSame( 4040, $returned[4040] );
		$this->assertSame( 4041, $returned[4041] );
		// 4040 and 4041 from the plan, then the candidates that print as themselves (3123, 1209 are body templates and are not swapped).
		$this->assertContains( 4040, Css_Post::$enqueued );
		$this->assertContains( 4041, Css_Post::$enqueued );
		$this->assertContains( 3123, Css_Post::$enqueued );
		$this->assertNotContains( 40, Css_Post::$enqueued );
		$this->assertNotContains( 59, Css_Post::$enqueued );
	}

	public function test_skip_is_noted_for_admins_without_logging_when_debug_log_is_off(): void {
		// WP_DEBUG_LOG is not defined in the unit bootstrap.
		$this->assertFalse( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG );
		RWGO_Theme_Context::record_skipped_location_template_sync( 3123, RWGO_Theme_Context::no_current_post_skip_reason(), 'author' );
		RWGO_Theme_Context::record_skipped_location_template_sync( 3593, RWGO_Theme_Context::no_current_post_skip_reason(), 'author' );
		$this->assertArrayNotHasKey( 'rwgo_location_template_skip_log_author', $GLOBALS['rwga_test_transients'] );
		$this->assertSame( 3593, RWGO_Theme_Context::last_skipped_template_sync()['template_id'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_skip_log_is_written_once_per_context_per_hour_when_debug_log_is_on(): void {
		define( 'WP_DEBUG_LOG', true );
		$log = tempnam( sys_get_temp_dir(), 'rwgo-skip-log' );
		$this->assertNotFalse( $log );
		ini_set( 'log_errors', '1' );
		ini_set( 'error_log', $log );

		$reason = RWGO_Theme_Context::no_current_post_skip_reason();
		RWGO_Theme_Context::record_skipped_location_template_sync( 3123, $reason, 'author' );
		RWGO_Theme_Context::record_skipped_location_template_sync( 3593, $reason, 'author' );
		RWGO_Theme_Context::record_skipped_location_template_sync( 1209, $reason, 'post-type-archive' );

		$lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) );
		unlink( $log );
		$this->assertCount( 2, $lines, 'one line per context type, not one per skip' );
		$this->assertStringContainsString( sprintf( self::EXPECTED_SKIP, 3123 ), $lines[0] );
		$this->assertStringContainsString( sprintf( self::EXPECTED_SKIP, 1209 ), $lines[1] );
		$this->assertSame( 1, $GLOBALS['rwga_test_transients']['rwgo_location_template_skip_log_author'] );
		// The admin note is not rate limited.
		$this->assertSame( 1209, RWGO_Theme_Context::last_skipped_template_sync()['template_id'] );
	}
}
