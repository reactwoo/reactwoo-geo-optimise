<?php
/**
 * RG-4: which experiments may run together, and why not.
 *
 * Rules (approved, ChatGPT 24 Dec / Paul):
 * - Different pages: independent.
 * - A page test on the body + a site-wide header/footer split: run together
 *   (stacked), each assigned independently; reported with a cross-tab.
 *   Paid Optimise. Without it the page test stands aside while the
 *   site-wide test runs (0.5.15 behaviour).
 * - Two page tests on the same page: mutually exclusive, in one layer, with
 *   an allocation the admin confirms. Never silently reallocated.
 * - A page test on a page the site-wide test swaps (page map): blocked.
 * - A page test whose pages overlap another test's pages: blocked.
 *
 * Integrity and conflict prevention apply on every plan; stacking, layers and
 * interaction analysis need paid Optimise (`cloud.optimise`).
 *
 * @package ReactWoo_Geo_Optimise
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stacking rules.
 */
final class RWGO_Stacking {

	/** Severity: activation refused. */
	const BLOCK = 'block';

	/** Severity: allowed, but something the admin must know. */
	const WARN = 'warn';

	/** Severity: allowed together. */
	const OK = 'ok';

	/**
	 * Paid feature: stacking, layers, interaction analysis.
	 *
	 * @return bool
	 */
	public static function stacking_allowed() {
		$allowed = false;
		if ( class_exists( 'RWGC_Entitlements', false ) && is_callable( array( 'RWGC_Entitlements', 'allows' ) ) ) {
			$allowed = (bool) RWGC_Entitlements::allows( 'cloud.optimise' );
		} elseif ( class_exists( 'RWGO_Platform_Client', false ) ) {
			$allowed = RWGO_Platform_Client::is_configured() && ! RWGO_Platform_Client::license_rejected_for_product();
		}
		return function_exists( 'apply_filters' ) ? (bool) apply_filters( 'rwgo_stacking_allowed', $allowed ) : $allowed;
	}

	/**
	 * What a test changes.
	 *
	 * @param array<string, mixed> $cfg Config.
	 * @return array{kind:string, key:string, header_footer:bool, pages:list<int>, source:int, layer:string}
	 */
	public static function surfaces( array $cfg ) {
		$key = isset( $cfg['experiment_key'] ) ? sanitize_key( (string) $cfg['experiment_key'] ) : '';
		if ( class_exists( 'RWGO_Sitewide', false ) && RWGO_Sitewide::is_sitewide_config( $cfg ) ) {
			$s = RWGO_Sitewide::surfaces( $cfg );
			return array( 'kind' => 'sitewide', 'key' => $key, 'header_footer' => $s['header_footer'], 'pages' => $s['pages'], 'source' => 0, 'layer' => '' );
		}
		$source = isset( $cfg['source_page_id'] ) ? (int) $cfg['source_page_id'] : 0;
		$pages  = $source > 0 ? array( $source ) : array();
		foreach ( isset( $cfg['variants'] ) && is_array( $cfg['variants'] ) ? $cfg['variants'] : array() as $v ) {
			$pid = is_array( $v ) && isset( $v['page_id'] ) ? (int) $v['page_id'] : 0;
			if ( $pid > 0 ) {
				$pages[] = $pid;
			}
		}
		return array(
			'kind'          => 'page',
			'key'           => $key,
			'header_footer' => false,
			'pages'         => array_values( array_unique( $pages ) ),
			'source'        => $source,
			'layer'         => isset( $cfg['layer'] ) ? sanitize_key( (string) $cfg['layer'] ) : '',
		);
	}

	/**
	 * Relationship between two tests.
	 *
	 * @param array<string, mixed>                       $a        Surfaces of the test being checked.
	 * @param array<string, mixed>                       $b        Surfaces of another active test.
	 * @param bool                                       $stacking Paid stacking available.
	 * @param array<string, array<string, mixed>>|null   $layers   Layers (null: read them).
	 * @return array{severity:string, code:string}|null Null when they never meet.
	 */
	public static function relation( array $a, array $b, $stacking, $layers = null ) {
		if ( $a['key'] === $b['key'] ) {
			return null;
		}
		if ( 'sitewide' === $a['kind'] && 'page' === $b['kind'] ) {
			// Same rule, described from the site-wide test's side.
			$r    = self::relation( $b, $a, $stacking, $layers );
			$flip = array(
				'sitewide_body_overlap'      => 'mapped_page_has_test',
				'stacked_with_header_footer' => 'stacked_with_page_test',
				'paused_by_sitewide'         => 'pauses_page_test',
			);
			if ( null !== $r && isset( $flip[ $r['code'] ] ) ) {
				$r['code'] = $flip[ $r['code'] ];
			}
			return $r;
		}
		if ( 'sitewide' === $a['kind'] && 'sitewide' === $b['kind'] ) {
			return array( 'severity' => self::BLOCK, 'code' => 'one_sitewide_only' );
		}
		$shared = array_values( array_intersect( $a['pages'], $b['pages'] ) );
		if ( 'sitewide' === $b['kind'] ) {
			if ( array() !== $shared ) {
				return array( 'severity' => self::BLOCK, 'code' => 'sitewide_body_overlap' );
			}
			if ( $b['header_footer'] ) {
				return $stacking
					? array( 'severity' => self::OK, 'code' => 'stacked_with_header_footer' )
					: array( 'severity' => self::WARN, 'code' => 'paused_by_sitewide' );
			}
			return null;
		}
		// Two page tests.
		if ( array() === $shared ) {
			return null;
		}
		if ( $a['source'] > 0 && $a['source'] === $b['source'] ) {
			if ( '' !== $a['layer'] && $a['layer'] === $b['layer'] && self::both_allocated( $a, $b, $layers ) ) {
				return array( 'severity' => self::OK, 'code' => 'exclusive_in_layer' );
			}
			return array( 'severity' => self::BLOCK, 'code' => $stacking ? 'same_page_needs_layer' : 'same_page_needs_plan' );
		}
		return array( 'severity' => self::BLOCK, 'code' => 'page_overlap' );
	}

	/**
	 * Every relationship for one test against a set of active tests.
	 *
	 * @param array<string, mixed>                     $cfg    Test being checked.
	 * @param list<array{cfg:array, title:string}>     $others Other active tests.
	 * @param bool|null                                $stacking Paid stacking (null: check).
	 * @param array<string, array<string, mixed>>|null $layers Layers (null: read).
	 * @return list<array{severity:string, code:string, key:string, title:string, message:string}>
	 */
	public static function check( array $cfg, array $others, $stacking = null, $layers = null ) {
		$stacking = null === $stacking ? self::stacking_allowed() : (bool) $stacking;
		$me       = self::surfaces( $cfg );
		$out      = array();
		if ( '' !== $me['layer'] ) {
			$layer = self::layer( $me['layer'], $layers );
			if ( null === $layer || ! self::allocated_in( $me['key'], $layer ) ) {
				$out[] = self::row( self::BLOCK, 'layer_unallocated', '', '' );
			}
		}
		foreach ( $others as $o ) {
			$rel = self::relation( $me, self::surfaces( $o['cfg'] ), $stacking, $layers );
			if ( null !== $rel ) {
				$s     = self::surfaces( $o['cfg'] );
				$out[] = self::row( $rel['severity'], $rel['code'], $s['key'], (string) $o['title'] );
			}
		}
		return $out;
	}

	/**
	 * @param list<array<string, mixed>> $rows check() rows.
	 * @return bool
	 */
	public static function blocks( array $rows ) {
		foreach ( $rows as $r ) {
			if ( self::BLOCK === $r['severity'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Plain-language explanation for a code.
	 *
	 * @param string $code  Code.
	 * @param string $other Other test's title.
	 * @return string
	 */
	public static function message( $code, $other = '' ) {
		$o = '' !== $other ? $other : __( 'another test', 'reactwoo-geo-optimise' );
		switch ( $code ) {
			case 'stacked_with_header_footer':
				/* translators: %s: test name */
				return sprintf( __( 'Runs together with "%s". That test changes the header and footer; this one changes the page. Each visitor gets a version of both, chosen separately, and the report shows how they combine.', 'reactwoo-geo-optimise' ), $o );
			case 'paused_by_sitewide':
				/* translators: %s: test name */
				return sprintf( __( 'Stands aside while "%s" is running. Running a page test alongside a site-wide header and footer test needs a paid Geo Optimise plan. Until then this test shows the original page and records nothing while the site-wide test is active.', 'reactwoo-geo-optimise' ), $o );
			case 'exclusive_in_layer':
				/* translators: %s: test name */
				return sprintf( __( 'Never shown to the same visitor as "%s". Both test the same page, so each visitor is placed in one of them, using the traffic split you confirmed.', 'reactwoo-geo-optimise' ), $o );
			case 'same_page_needs_layer':
				/* translators: %s: test name */
				return sprintf( __( '"%s" already tests this page. Two tests on one page would mix their results, so choose how to split visitors between them before starting this one.', 'reactwoo-geo-optimise' ), $o );
			case 'same_page_needs_plan':
				/* translators: %s: test name */
				return sprintf( __( '"%s" already tests this page. Running two tests on one page needs a paid Geo Optimise plan. End or pause the other test first.', 'reactwoo-geo-optimise' ), $o );
			case 'sitewide_body_overlap':
				/* translators: %s: test name */
				return sprintf( __( '"%s" replaces this page for its visitors, so a page test here would never be seen as built. Remove the page from the site-wide test, or test it there.', 'reactwoo-geo-optimise' ), $o );
			case 'page_overlap':
				/* translators: %s: test name */
				return sprintf( __( 'This test uses a page that "%s" also uses. A page can belong to one test at a time.', 'reactwoo-geo-optimise' ), $o );
			case 'mapped_page_has_test':
				/* translators: %s: test name */
				return sprintf( __( 'The page test "%s" is running on a page this site-wide test would replace. End or pause that test, or leave its page out of this site-wide test.', 'reactwoo-geo-optimise' ), $o );
			case 'stacked_with_page_test':
				/* translators: %s: test name */
				return sprintf( __( 'Runs together with the page test "%s". This test changes the header and footer; that one changes its page. Each visitor gets a version of both, chosen separately.', 'reactwoo-geo-optimise' ), $o );
			case 'pauses_page_test':
				/* translators: %s: test name */
				return sprintf( __( 'While this test runs, the page test "%s" stands aside and records nothing. Running both together needs a paid Geo Optimise plan.', 'reactwoo-geo-optimise' ), $o );
			case 'one_sitewide_only':
				return __( 'Only one site-wide test can run at a time.', 'reactwoo-geo-optimise' );
			case 'layer_unallocated':
				return __( 'This test is set to share traffic with other tests on its page, but has no confirmed share. Confirm the traffic split before starting it.', 'reactwoo-geo-optimise' );
		}
		return __( 'This test cannot run with another active test.', 'reactwoo-geo-optimise' );
	}

	/**
	 * @param string $severity Severity.
	 * @param string $code     Code.
	 * @param string $key      Other key.
	 * @param string $title    Other title.
	 * @return array{severity:string, code:string, key:string, title:string, message:string}
	 */
	private static function row( $severity, $code, $key, $title ) {
		return array(
			'severity' => $severity,
			'code'     => $code,
			'key'      => $key,
			'title'    => $title,
			'message'  => self::message( $code, $title ),
		);
	}

	/**
	 * @param string                                   $id     Layer id.
	 * @param array<string, array<string, mixed>>|null $layers Layers.
	 * @return array<string, mixed>|null
	 */
	private static function layer( $id, $layers ) {
		if ( is_array( $layers ) ) {
			return isset( $layers[ $id ] ) ? $layers[ $id ] : null;
		}
		return class_exists( 'RWGO_Layers', false ) ? RWGO_Layers::get( $id ) : null;
	}

	/**
	 * @param string               $key   Key.
	 * @param array<string, mixed> $layer Layer.
	 * @return bool
	 */
	private static function allocated_in( $key, array $layer ) {
		foreach ( $layer['allocations'] as $a ) {
			if ( $a['key'] === $key ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string, mixed>                     $a      Surfaces.
	 * @param array<string, mixed>                     $b      Surfaces.
	 * @param array<string, array<string, mixed>>|null $layers Layers.
	 * @return bool
	 */
	private static function both_allocated( array $a, array $b, $layers ) {
		$layer = self::layer( $a['layer'], $layers );
		return null !== $layer && self::allocated_in( $a['key'], $layer ) && self::allocated_in( $b['key'], $layer );
	}
}
