<?php
/**
 * RG-4: admin side of running tests together.
 *
 * - Every way a test becomes active goes through guard(): conflicts are
 *   explained in plain language and blocking ones stop the activation.
 * - Two tests on one page: the admin chooses and confirms a traffic split on
 *   the "Split traffic" screen. Nothing is reallocated silently; confirming a
 *   new split restarts measurement for the tests involved.
 * - The edit screen shows which tests run together, which share traffic and
 *   which cannot run together.
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stacking admin.
 */
final class RWGO_Stacking_Admin {

	const PAGE    = 'rwgo-traffic-split';
	const NONCE   = 'rwgo_traffic_split';
	const NOTICE  = 'rwgo_stacking_notice_';

	/**
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_rwgo_traffic_split', array( __CLASS__, 'handle_split' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ) );
	}

	/**
	 * Other active tests (page tests and the site-wide test), with titles.
	 *
	 * @param string $exclude_key Key to leave out.
	 * @return list<array{cfg:array<string,mixed>, title:string, post_id:int}>
	 */
	public static function others( $exclude_key ) {
		$exclude_key = sanitize_key( (string) $exclude_key );
		$out         = array();
		$seen        = array();
		if ( class_exists( 'RWGO_Experiment_Repository', false ) ) {
			foreach ( RWGO_Experiment_Repository::query_experiments( array( 'posts_per_page' => 500 ) ) as $post ) {
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$cfg = RWGO_Experiment_Repository::get_config( $post->ID );
				$key = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
				if ( '' === $key || $key === $exclude_key || 'active' !== ( $cfg['status'] ?? '' ) ) {
					continue;
				}
				$cfg          = RWGO_Experiment_Repository::normalize_page_bindings( $cfg, $post->ID, false );
				$seen[ $key ] = true;
				$out[]        = array( 'cfg' => $cfg, 'title' => get_the_title( $post ), 'post_id' => (int) $post->ID );
			}
		}
		if ( class_exists( 'RWGO_Sitewide', false ) ) {
			$sw  = RWGO_Sitewide::active_config();
			$key = is_array( $sw ) && isset( $sw['experiment_key'] ) ? sanitize_key( (string) $sw['experiment_key'] ) : '';
			if ( '' !== $key && $key !== $exclude_key && ! isset( $seen[ $key ] ) ) {
				$out[] = array(
					'cfg'     => $sw,
					'title'   => isset( $sw['name'] ) ? (string) $sw['name'] : __( 'Site-wide test', 'reactwoo-geo-optimise' ),
					'post_id' => 0,
				);
			}
		}
		return $out;
	}

	/**
	 * Check a test that is about to become active.
	 *
	 * @param array<string, mixed> $cfg Config (as it will be when active).
	 * @return list<array<string, mixed>>
	 */
	public static function guard( array $cfg ) {
		return RWGO_Stacking::check( $cfg, self::others( isset( $cfg['experiment_key'] ) ? (string) $cfg['experiment_key'] : '' ) );
	}

	/**
	 * Remember conflicts to show after the redirect.
	 *
	 * @param int                        $post_id Test.
	 * @param list<array<string, mixed>> $rows    check() rows.
	 * @return void
	 */
	public static function remember( $post_id, array $rows ) {
		set_transient( self::NOTICE . get_current_user_id(), array( 'post_id' => (int) $post_id, 'rows' => $rows ), 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Where to send the admin after a blocked activation.
	 *
	 * @param int                        $post_id Test.
	 * @param list<array<string, mixed>> $rows    check() rows.
	 * @return string
	 */
	public static function blocked_redirect( $post_id, array $rows ) {
		foreach ( $rows as $r ) {
			if ( RWGO_Stacking::BLOCK === $r['severity'] && in_array( $r['code'], array( 'same_page_needs_layer', 'layer_unallocated' ), true ) ) {
				return admin_url( 'admin.php?page=' . self::PAGE . '&rwgo_experiment_id=' . (int) $post_id );
			}
		}
		return admin_url( 'admin.php?page=rwgo-edit-test&rwgo_experiment_id=' . (int) $post_id . '&rwgo_conflict=1' );
	}

	/**
	 * @return void
	 */
	public static function render_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'rwgo' ) ) {
			return;
		}
		$data = get_transient( self::NOTICE . get_current_user_id() );
		if ( ! is_array( $data ) || empty( $data['rows'] ) ) {
			return;
		}
		delete_transient( self::NOTICE . get_current_user_id() );
		$blocked = RWGO_Stacking::blocks( $data['rows'] );
		echo '<div class="notice ' . ( $blocked ? 'notice-error' : 'notice-warning' ) . '"><p><strong>';
		echo esc_html( $blocked ? __( 'This test was not started.', 'reactwoo-geo-optimise' ) : __( 'This test is running, with a note.', 'reactwoo-geo-optimise' ) );
		echo '</strong></p><ul class="ul-disc">';
		foreach ( $data['rows'] as $r ) {
			if ( RWGO_Stacking::OK !== $r['severity'] ) {
				echo '<li>' . esc_html( $r['message'] ) . '</li>';
			}
		}
		echo '</ul></div>';
	}

	/**
	 * "Runs together with" panel for the edit screen.
	 *
	 * @param array<string, mixed> $cfg Config.
	 * @return void
	 */
	public static function render_panel( array $cfg ) {
		$rows = RWGO_Stacking::check( $cfg, self::others( (string) ( $cfg['experiment_key'] ?? '' ) ) );
		echo '<div class="rwgo-card rwgo-section rwgo-stacking-panel"><h2 class="rwgo-section__title">' . esc_html__( 'Other tests on these pages', 'reactwoo-geo-optimise' ) . '</h2>';
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No other active test uses these pages. This test runs on its own.', 'reactwoo-geo-optimise' ) . '</p></div>';
			return;
		}
		$groups = array(
			RWGO_Stacking::OK    => __( 'Can run together', 'reactwoo-geo-optimise' ),
			RWGO_Stacking::WARN  => __( 'Worth knowing', 'reactwoo-geo-optimise' ),
			RWGO_Stacking::BLOCK => __( 'Cannot run together', 'reactwoo-geo-optimise' ),
		);
		foreach ( $groups as $sev => $label ) {
			$in = array_filter(
				$rows,
				static function ( $r ) use ( $sev ) {
					return $r['severity'] === $sev;
				}
			);
			if ( array() === $in ) {
				continue;
			}
			echo '<h3>' . esc_html( $label ) . '</h3><ul class="ul-disc">';
			foreach ( $in as $r ) {
				echo '<li>' . esc_html( $r['message'] ) . '</li>';
			}
			echo '</ul>';
		}
		$layer   = isset( $cfg['layer'] ) ? RWGO_Layers::get( (string) $cfg['layer'] ) : null;
		$post_id = class_exists( 'RWGO_Experiment_Repository', false ) ? RWGO_Experiment_Repository::find_by_experiment_key( (string) ( $cfg['experiment_key'] ?? '' ) ) : null;
		$split   = $post_id instanceof \WP_Post ? admin_url( 'admin.php?page=' . self::PAGE . '&rwgo_experiment_id=' . (int) $post_id->ID ) : '';
		if ( null !== $layer ) {
			self::render_split_summary( $layer );
			if ( '' !== $split && RWGO_Stacking::stacking_allowed() ) {
				echo '<p><a class="button" href="' . esc_url( $split ) . '">' . esc_html__( 'Change the split', 'reactwoo-geo-optimise' ) . '</a> <span class="description">' . esc_html__( 'Changing it restarts results for the tests on this page.', 'reactwoo-geo-optimise' ) . '</span></p>';
			}
		} elseif ( '' !== $split && RWGO_Stacking::stacking_allowed() ) {
			foreach ( $rows as $r ) {
				if ( in_array( $r['code'], array( 'same_page_needs_layer', 'layer_unallocated' ), true ) ) {
					echo '<p><a class="button button-primary" href="' . esc_url( $split ) . '">' . esc_html__( 'Split visitors between these tests', 'reactwoo-geo-optimise' ) . '</a></p>';
					break;
				}
			}
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $layer Layer.
	 * @return void
	 */
	private static function render_split_summary( array $layer ) {
		$titles = self::titles();
		$total  = 0;
		echo '<p><strong>' . esc_html__( 'Traffic split on this page', 'reactwoo-geo-optimise' ) . '</strong></p><ul class="ul-disc">';
		foreach ( $layer['allocations'] as $a ) {
			if ( 0 === strpos( $a['key'], '_released_' ) ) {
				continue;
			}
			$total += (int) $a['share'];
			/* translators: 1: test name, 2: percent */
			echo '<li>' . esc_html( sprintf( __( '%1$s: %2$d%% of visitors', 'reactwoo-geo-optimise' ), $titles[ $a['key'] ] ?? $a['key'], (int) $a['share'] ) ) . '</li>';
		}
		if ( $total < 100 ) {
			/* translators: %d: percent */
			echo '<li>' . esc_html( sprintf( __( 'Not in any test: %d%% (they see the original page)', 'reactwoo-geo-optimise' ), 100 - $total ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Experiment key => title.
	 *
	 * @return array<string, string>
	 */
	private static function titles() {
		$out = array();
		if ( class_exists( 'RWGO_Experiment_Repository', false ) ) {
			foreach ( RWGO_Experiment_Repository::query_experiments( array( 'posts_per_page' => 500 ) ) as $post ) {
				$cfg = RWGO_Experiment_Repository::get_config( $post->ID );
				if ( ! empty( $cfg['experiment_key'] ) ) {
					$out[ sanitize_key( (string) $cfg['experiment_key'] ) ] = get_the_title( $post );
				}
			}
		}
		return $out;
	}

	/**
	 * Tests that would share the page with this one: the active tests on the
	 * same original page, plus this one.
	 *
	 * @param int                  $post_id Test.
	 * @param array<string, mixed> $cfg     Config.
	 * @return list<array{post_id:int, key:string, title:string, cfg:array<string,mixed>}>
	 */
	public static function page_group( $post_id, array $cfg ) {
		$source = (int) ( $cfg['source_page_id'] ?? 0 );
		$group  = array(
			array( 'post_id' => (int) $post_id, 'key' => sanitize_key( (string) $cfg['experiment_key'] ), 'title' => get_the_title( $post_id ), 'cfg' => $cfg ),
		);
		foreach ( self::others( (string) $cfg['experiment_key'] ) as $o ) {
			if ( $o['post_id'] > 0 && (int) ( $o['cfg']['source_page_id'] ?? 0 ) === $source && $source > 0 ) {
				$group[] = array( 'post_id' => $o['post_id'], 'key' => sanitize_key( (string) $o['cfg']['experiment_key'] ), 'title' => $o['title'], 'cfg' => $o['cfg'] );
			}
		}
		return $group;
	}

	/**
	 * Render the "Split traffic" screen.
	 *
	 * @return void
	 */
	public static function render_split() {
		if ( ! RWGO_Admin::can_manage() ) {
			return;
		}
		$post_id = isset( $_GET['rwgo_experiment_id'] ) ? absint( wp_unslash( $_GET['rwgo_experiment_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$cfg     = $post_id > 0 ? RWGO_Experiment_Repository::get_config( $post_id ) : array();
		$error   = isset( $_GET['rwgo_split_error'] ) ? sanitize_key( wp_unslash( $_GET['rwgo_split_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rwgc_nav_current = 'rwgo-tests';
		include RWGO_PATH . 'admin/views/traffic-split.php';
	}

	/**
	 * Save a confirmed split and start the test.
	 *
	 * @return void
	 */
	public static function handle_split() {
		if ( ! RWGO_Admin::can_manage() ) {
			wp_die( esc_html__( 'Forbidden.', 'reactwoo-geo-optimise' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		$post_id = isset( $_POST['rwgo_experiment_id'] ) ? absint( $_POST['rwgo_experiment_id'] ) : 0;
		$back    = admin_url( 'admin.php?page=' . self::PAGE . '&rwgo_experiment_id=' . $post_id );
		$cfg     = $post_id > 0 ? RWGO_Experiment_Repository::get_config( $post_id ) : array();
		if ( empty( $cfg['experiment_key'] ) || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-tests&rwgo_error=1' ) );
			exit;
		}
		if ( ! RWGO_Stacking::stacking_allowed() ) {
			wp_safe_redirect( add_query_arg( 'rwgo_split_error', 'plan', $back ) );
			exit;
		}
		$group  = self::page_group( $post_id, $cfg );
		$shares = isset( $_POST['rwgo_share'] ) && is_array( $_POST['rwgo_share'] ) ? wp_unslash( $_POST['rwgo_share'] ) : array();
		$alloc  = array();
		foreach ( $group as $g ) {
			$share = isset( $shares[ $g['key'] ] ) ? (int) $shares[ $g['key'] ] : 0;
			if ( $share > 0 ) {
				$alloc[] = array( 'key' => $g['key'], 'share' => $share );
			}
		}
		$layer_id = '';
		foreach ( $group as $g ) {
			if ( ! empty( $g['cfg']['layer'] ) ) {
				$layer_id = sanitize_key( (string) $g['cfg']['layer'] );
				break;
			}
		}
		if ( '' === $layer_id ) {
			$layer_id = 'page_' . (int) ( $cfg['source_page_id'] ?? 0 ) . '_' . strtolower( wp_generate_password( 6, false, false ) );
		}
		$res = RWGO_Layers::save(
			array(
				'id'          => $layer_id,
				'label'       => get_the_title( (int) ( $cfg['source_page_id'] ?? 0 ) ),
				'surface'     => 'page:' . (int) ( $cfg['source_page_id'] ?? 0 ),
				'allocations' => $alloc,
			),
			isset( $_POST['rwgo_confirm_split'] ) && '1' === (string) $_POST['rwgo_confirm_split'],
			get_current_user_id(),
			gmdate( 'Y-m-d H:i:s' )
		);
		if ( ! $res['ok'] ) {
			wp_safe_redirect( add_query_arg( 'rwgo_split_error', $res['error'], $back ) );
			exit;
		}
		// Every test in the group joins the layer; those with no share stay
		// out of it and are paused (they cannot run beside it on this page).
		$in = array();
		foreach ( $alloc as $a ) {
			$in[ $a['key'] ] = true;
		}
		foreach ( $group as $g ) {
			if ( isset( $in[ $g['key'] ] ) ) {
				RWGO_Experiment_Repository::save_config( $g['post_id'], array( 'layer' => $layer_id ) );
			} elseif ( 'active' === ( $g['cfg']['status'] ?? '' ) ) {
				RWGO_Experiment_Repository::save_config( $g['post_id'], array( 'status' => 'paused' ) );
			}
		}
		// Results restart for every test whose share changed.
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( $group as $g ) {
			if ( in_array( $g['key'], $res['restart'], true ) && class_exists( 'RWGO_Measurement_Epochs', false ) ) {
				RWGO_Measurement_Epochs::start_new_epoch( $g['post_id'], 'allocation_changed', $now );
			}
		}
		// Start this test if nothing else blocks it now.
		$fresh = RWGO_Experiment_Repository::get_config( $post_id );
		$fresh['status'] = 'active';
		$rows  = self::guard( $fresh );
		if ( RWGO_Stacking::blocks( $rows ) || ! isset( $in[ $fresh['experiment_key'] ] ) ) {
			self::remember( $post_id, $rows );
			wp_safe_redirect( admin_url( 'admin.php?page=rwgo-edit-test&rwgo_experiment_id=' . $post_id . '&rwgo_conflict=1' ) );
			exit;
		}
		RWGO_Experiment_Repository::save_config( $post_id, array( 'status' => 'active' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=rwgo-tests&rwgo_split_saved=1' ) );
		exit;
	}

	/**
	 * Report section: how this page test combines with each test it runs
	 * alongside. Counts, rates with 95% intervals and the interaction check.
	 * Never a combined winner.
	 *
	 * @param array<string, mixed> $cfg Page test config.
	 * @return void
	 */
	public static function render_cross_tabs( array $cfg ) {
		if ( ! class_exists( 'RWGO_Interaction', false ) || ! RWGO_Stacking::stacking_allowed() ) {
			return;
		}
		$pairs = self::cross_tab_pairs(
			$cfg,
			self::report_partners( isset( $cfg['experiment_key'] ) ? (string) $cfg['experiment_key'] : '' ),
			static function ( array $a, array $b ) {
				return RWGO_Interaction::report( $a, $b );
			}
		);
		foreach ( $pairs as $pair ) {
			self::render_cross_tab( $pair['res'], $pair['title'] );
		}
	}

	/**
	 * P22-2: site-wide tests a page test could have run alongside, whatever
	 * their status now (running, paused or finished), so a finished pair keeps
	 * its report.
	 *
	 * @param string $exclude_key This test.
	 * @return list<array{cfg:array<string,mixed>, title:string, post_id:int}>
	 */
	public static function report_partners( $exclude_key ) {
		$exclude_key = sanitize_key( (string) $exclude_key );
		$out         = array();
		$seen        = array();
		if ( class_exists( 'RWGO_Sitewide', false ) ) {
			$sw  = RWGO_Sitewide::get_config();
			$key = isset( $sw['experiment_key'] ) ? sanitize_key( (string) $sw['experiment_key'] ) : '';
			if ( '' !== $key && $key !== $exclude_key && RWGO_Sitewide::is_sitewide_config( $sw ) ) {
				$seen[ $key ] = true;
				$out[]        = array( 'cfg' => $sw, 'title' => isset( $sw['name'] ) ? (string) $sw['name'] : __( 'Site-wide test', 'reactwoo-geo-optimise' ), 'post_id' => 0 );
			}
		}
		if ( class_exists( 'RWGO_Experiment_Repository', false ) && class_exists( 'RWGO_Sitewide', false ) ) {
			foreach ( RWGO_Experiment_Repository::query_experiments( array( 'posts_per_page' => 500 ) ) as $post ) {
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$cfg = RWGO_Experiment_Repository::get_config( $post->ID );
				$key = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
				if ( '' === $key || $key === $exclude_key || isset( $seen[ $key ] ) || ! RWGO_Sitewide::is_sitewide_config( $cfg ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$out[]        = array( 'cfg' => $cfg, 'title' => get_the_title( $post ), 'post_id' => (int) $post->ID );
			}
		}
		return $out;
	}

	/**
	 * P22-2: the header/footer partners this page test actually ran with,
	 * that is, with visitors measured in both tests' valid periods. A partner
	 * with no shared visitors gets no table. Pure apart from $report.
	 *
	 * @param array<string, mixed>                                            $cfg      Page test.
	 * @param list<array{cfg:array<string,mixed>, title:string, post_id:int}> $partners Candidates.
	 * @param callable                                                        $report   fn( array $a, array $b ): array (RWGO_Interaction::report()).
	 * @return list<array{title:string, res:array<string,mixed>}>
	 */
	public static function cross_tab_pairs( array $cfg, array $partners, callable $report ) {
		$me = RWGO_Stacking::surfaces( $cfg );
		if ( 'page' !== $me['kind'] ) {
			return array();
		}
		$out = array();
		foreach ( $partners as $o ) {
			$rel = RWGO_Stacking::relation( $me, RWGO_Stacking::surfaces( $o['cfg'] ), true );
			if ( null === $rel || 'stacked_with_header_footer' !== $rel['code'] ) {
				continue;
			}
			$res      = call_user_func( $report, $cfg, $o['cfg'] );
			$measured = 0;
			foreach ( isset( $res['current']['cells'] ) && is_array( $res['current']['cells'] ) ? $res['current']['cells'] : array() as $row ) {
				foreach ( is_array( $row ) ? $row : array() as $cell ) {
					$measured += (int) ( $cell['visitors'] ?? 0 );
				}
			}
			if ( $measured <= 0 ) {
				continue;
			}
			$title  = (string) $o['title'];
			$status = sanitize_key( (string) ( $o['cfg']['status'] ?? '' ) );
			if ( 'active' !== $status ) {
				/* translators: %s: test name */
				$title = sprintf( __( '%s (no longer running)', 'reactwoo-geo-optimise' ), $title );
			}
			$out[] = array( 'title' => $title, 'res' => $res );
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $res     RWGO_Interaction::report() result.
	 * @param string               $b_title Other test name.
	 * @return void
	 */
	private static function render_cross_tab( array $res, $b_title ) {
		$cur     = $res['current'];
		$verdict = $res['verdict'];
		$label   = static function ( $arm ) {
			return 'control' === $arm ? __( 'Original', 'reactwoo-geo-optimise' ) : __( 'Variant B', 'reactwoo-geo-optimise' );
		};
		$pct     = static function ( $x ) {
			return null === $x ? '—' : number_format_i18n( 100 * (float) $x, 1 ) . '%';
		};
		echo '<h3 class="rwgo-report-diagnostics-title">';
		/* translators: %s: other test name */
		echo esc_html( sprintf( __( 'Together with "%s"', 'reactwoo-geo-optimise' ), $b_title ) );
		echo '</h3><p class="description">' . esc_html__( 'Visitors saw a version of this page and, separately, a version of the site-wide header and footer. This shows each combination: visitors measured, visitors who converted, and the conversion rate with its likely range (95%). There is no combined winner: each test is judged on its own above.', 'reactwoo-geo-optimise' ) . '</p>';
		echo '<table class="widefat striped rwgo-table-comfortable rwgo-report-crosstab"><thead><tr><th scope="col">' . esc_html__( 'This page', 'reactwoo-geo-optimise' ) . '</th>';
		foreach ( array( 'control', 'var_b' ) as $b ) {
			/* translators: %s: version name */
			echo '<th scope="col">' . esc_html( sprintf( __( 'Header and footer: %s', 'reactwoo-geo-optimise' ), $label( $b ) ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array( 'control', 'var_b' ) as $a ) {
			echo '<tr><th scope="row">' . esc_html( $label( $a ) ) . '</th>';
			foreach ( array( 'control', 'var_b' ) as $b ) {
				$c = $cur['cells'][ $a ][ $b ];
				echo '<td>';
				/* translators: 1: converted, 2: measured visitors */
				echo esc_html( sprintf( __( '%1$s of %2$s converted', 'reactwoo-geo-optimise' ), number_format_i18n( $c['conversions'] ), number_format_i18n( $c['visitors'] ) ) );
				if ( $c['visitors'] > 0 ) {
					echo '<br>' . esc_html( $pct( $c['rate'] ) . ' (' . $pct( $c['ci']['low'] ) . '–' . $pct( $c['ci']['high'] ) . ')' );
				}
				echo '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		if ( null === $verdict ) {
			$need_v = 0;
			$need_c = 0;
			foreach ( $cur['missing'] as $m ) {
				$need_v = max( $need_v, $m['visitors_needed'] );
				$need_c = max( $need_c, $m['conversions_needed'] );
			}
			echo '<p><strong>' . esc_html__( 'Not enough reliable data yet to say whether these two tests affect each other.', 'reactwoo-geo-optimise' ) . '</strong> ';
			/* translators: 1: visitors, 2: conversions */
			echo esc_html( sprintf( __( 'Each combination needs at least %1$d measured visitors and %2$d who converted.', 'reactwoo-geo-optimise' ), RWGO_Interaction::MIN_VISITORS, RWGO_Interaction::MIN_CONVERSIONS ) );
			if ( $need_v > 0 || $need_c > 0 ) {
				echo ' ';
				/* translators: 1: visitors, 2: conversions */
				echo esc_html( sprintf( __( 'The smallest combination still needs up to %1$s more visitors and %2$s more conversions.', 'reactwoo-geo-optimise' ), number_format_i18n( $need_v ), number_format_i18n( $need_c ) ) );
			}
			echo '</p>';
			return;
		}
		$at = substr( (string) $res['checkpoint_at'], 0, 10 );
		switch ( $verdict['status'] ) {
			case 'interaction':
				$msg = __( 'The data suggests these tests interact: the difference this page change made was not the same for visitors who saw each header and footer version. The gap is larger than the practical threshold (20% of the baseline rate) and its 95% range does not include zero. Read this test\'s result with that in mind; it may be safer to wait for the site-wide test to finish before promoting a winner.', 'reactwoo-geo-optimise' );
				$cls = 'notice-warning';
				break;
			case 'small_interaction':
				$msg = __( 'There is a measurable but small difference in how the two tests combine, below the practical threshold. Each result can reasonably be read on its own.', 'reactwoo-geo-optimise' );
				$cls = 'notice-info';
				break;
			default:
				$msg = __( 'The data shows no clear sign that these tests interact; this does not prove they don\'t. Each result can reasonably be read on its own.', 'reactwoo-geo-optimise' );
				$cls = 'notice-info';
		}
		echo '<div class="notice inline ' . esc_attr( $cls ) . '"><p>' . esc_html( $msg ) . ' ';
		/* translators: %s: date */
		echo esc_html( sprintf( __( '(Checked once, on %s, when every combination first had enough data. Later visits are shown above but not re-checked, so the answer does not flip back and forth.)', 'reactwoo-geo-optimise' ), $at ) );
		echo '</p></div>';
	}
}
