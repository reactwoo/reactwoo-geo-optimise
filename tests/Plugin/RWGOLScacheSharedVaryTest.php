<?php
/**
 * Opt-in shared LiteSpeed vary, exercised as real HTTP requests so that
 * response headers and the final header callback are observable.
 *
 * @package ReactWoo_Geo_Optimise
 */

/**
 * @covers RWGO_Cache_Compat
 */
class RWGOLScacheSharedVaryTest extends PHPUnit\Framework\TestCase {

	/** @var resource|null */
	private static $server = null;

	/** @var int */
	private static $port = 0;

	/** @var string */
	private static $log = '';

	/**
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		$socket = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
		self::assertIsResource( $socket, (string) $error );
		$name = stream_socket_get_name( $socket, false );
		fclose( $socket );
		self::$port = (int) substr( (string) $name, strrpos( (string) $name, ':' ) + 1 );
		self::$log  = (string) tempnam( sys_get_temp_dir(), 'rwgo-lscache-' );
		$command    = 'exec ' . escapeshellarg( PHP_BINARY ) . ' -S 127.0.0.1:' . self::$port . ' ' . escapeshellarg( __DIR__ . '/support/lscache-vary-router.php' );
		$pipes      = array();
		self::$server = proc_open(
			$command,
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'file', self::$log, 'a' ),
				2 => array( 'file', self::$log, 'a' ),
			),
			$pipes
		);
		self::assertIsResource( self::$server );
		fclose( $pipes[0] );
		for ( $i = 0; $i < 100; $i++ ) {
			$conn = @fsockopen( '127.0.0.1', self::$port, $errno, $error, 0.1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- server may not be listening yet.
			if ( is_resource( $conn ) ) {
				fclose( $conn );
				return;
			}
			usleep( 20000 );
		}
		self::fail( 'Local PHP test server did not start.' );
	}

	/**
	 * @return void
	 */
	public static function tearDownAfterClass(): void {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
			self::$server = null;
		}
		if ( '' !== self::$log && file_exists( self::$log ) ) {
			unlink( self::$log );
		}
		parent::tearDownAfterClass();
	}

	/**
	 * @param array<string, mixed> $scenario Scenario.
	 * @return array<string, mixed>
	 */
	private function request( array $scenario ) {
		$context = stream_context_create(
			array(
				'http' => array(
					'method'        => 'POST',
					'header'        => "Content-Type: application/json\r\n",
					'content'       => json_encode( (object) $scenario ),
					'ignore_errors' => true,
					'timeout'       => 10,
				),
			)
		);
		$body    = file_get_contents( 'http://127.0.0.1:' . self::$port . '/', false, $context );
		$data    = json_decode( (string) $body, true );
		$this->assertIsArray( $data, (string) $body . (string) file_get_contents( self::$log ) );
		$data['vary']     = array();
		$data['sentinel'] = false;
		$data['other']    = array();
		foreach ( $http_response_header as $line ) {
			if ( 1 === preg_match( '/^X-LiteSpeed-Vary:\s*(.*)$/i', $line, $m ) ) {
				$data['vary'][] = $m[1];
			} elseif ( 0 === stripos( $line, 'X-Test-Sentinel:' ) ) {
				$data['sentinel'] = true;
			} elseif ( 0 === stripos( $line, 'X-Other:' ) ) {
				$data['other'][] = $line;
			}
		}
		return $data;
	}

	/**
	 * @param array<string, mixed> $extra Extra scenario fields.
	 * @return array<string, mixed>
	 */
	private function enabled( array $extra = array() ) {
		return array_merge(
			array(
				'options' => array(
					'rwgo_settings' => array( 'enable_lscache_shared_vary' => true ),
				),
			),
			$extra
		);
	}

	/**
	 * @param array<string, mixed> $data Result.
	 * @return array<string, mixed>
	 */
	private function shared_hooks( array $data ) {
		$found = array();
		$names = array(
			'RWGO_Cache_Compat::drop_lscache_site_cookie',
			'RWGO_Cache_Compat::fix_lscache_shared_vary_header',
		);
		foreach ( $data['hooks'] as $hook => $list ) {
			foreach ( $list as $h ) {
				if ( in_array( $h['callback'], $names, true ) ) {
					$found[ $hook ][] = $h['priority'];
				}
			}
		}
		return $found;
	}

	/**
	 * Disabled configurations.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function disabled_cases() {
		$cases = array(
			'no stored settings' => array( array() ),
			'existing settings'  => array(
				array(
					'options' => array(
						'rwgo_settings' => array( 'strict_binding_mode' => true ),
					),
				),
			),
			'filter disables stored setting' => array( $this->enabled( array( 'filter' => false ) ) ),
		);
		$i = 0;
		foreach ( array( false, 0, '0', '', 'false', null, array( true ) ) as $value ) {
			$cases[ 'disabled value ' . ++$i ] = array(
				array(
					'options' => array(
						'rwgo_settings' => array( 'enable_lscache_shared_vary' => $value ),
					),
				),
			);
		}
		$cases['malformed settings'] = array(
			array(
				'options' => array( 'rwgo_settings' => 'invalid' ),
			),
		);
		return $cases;
	}

	/**
	 * @dataProvider disabled_cases
	 * @param array<string, mixed> $scenario Scenario.
	 * @return void
	 */
	public function test_disabled_by_default( array $scenario ): void {
		$headers = array(
			'X-LiteSpeed-Vary: cookie=rwgo_ab, cookie=rwgo_site',
			'X-LiteSpeed-Vary: https',
		);
		foreach ( array( 'template', 'final' ) as $stage ) {
			$data = $this->request(
				array_merge(
					$scenario,
					array(
						'headers' => $headers,
						'stage'   => $stage,
					)
				)
			);
			$this->assertSame( array(), $this->shared_hooks( $data ) );
			$this->assertArrayNotHasKey( 'litespeed_vary_curr_cookies', $data['hooks'] );
			$this->assertSame(
				array(
					array(
						'callback' => 'RWGO_Cache_Compat::filter_litespeed_vary_cookies',
						'priority' => 10,
					),
				),
				$data['hooks']['litespeed_vary_cookies']
			);
			$this->assertSame( array( 'cookie=rwgo_ab, cookie=rwgo_site', 'https' ), $data['vary'] );
			$this->assertTrue( $data['sentinel'], 'An existing final header callback must be left in place.' );
			$this->assertSame( array( 'rwgo_ab', 'rwgo_site' ), $data['combined'][0] );
			$this->assertSame( array(), $data['current'][0] );
			$this->assertSame( array( 'rwgo_ab', 'rwgo_site' ), $data['current'][1] );
			$this->assertSame( 0, $data['writes'] );
		}

		$data = $this->request( array_merge( $scenario, array( 'litespeed' => true ) ) );
		$this->assertSame( array( 'cookie=rwgo_ab,cookie=rwgo_site' ), $data['vary'] );
	}

	/**
	 * @return void
	 */
	public function test_setting_defaults_to_false_and_preserves_explicit_opt_in(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/class-rwgo-settings.php';
		$previous = $GLOBALS['rwga_test_options'];
		try {
			unset( $GLOBALS['rwga_test_options']['rwgo_settings'] );
			$this->assertFalse( RWGO_Settings::get_defaults()['enable_lscache_shared_vary'] );
			$this->assertFalse( RWGO_Settings::get_settings()['enable_lscache_shared_vary'] );

			$GLOBALS['rwga_test_options']['rwgo_settings'] = array( 'enable_lscache_shared_vary' => true );
			$saved = RWGO_Settings::sanitize_settings( array( 'rwgo_form_scope' => 'optimisation' ) );
			$this->assertTrue( $saved['enable_lscache_shared_vary'] );
		} finally {
			$GLOBALS['rwga_test_options'] = $previous;
		}
	}

	/**
	 * Enabled configurations.
	 *
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	public function enabled_cases() {
		return array(
			'setting true'   => array( $this->enabled() ),
			'setting 1'      => array(
				array(
					'options' => array(
						'rwgo_settings' => array( 'enable_lscache_shared_vary' => '1' ),
					),
				),
			),
			'filter enables' => array( array( 'filter' => true ) ),
		);
	}

	/**
	 * @dataProvider enabled_cases
	 * @param array<string, mixed> $scenario Scenario.
	 * @return void
	 */
	public function test_opt_in_matches_legacy_cookie_and_header_behavior( array $scenario ): void {
		$headers  = array(
			'X-LiteSpeed-Vary: cookie=rwgo_ab, cookie=rwgo_site, , HTTPS',
			'X-Other: keep',
			'x-litespeed-vary: COOKIE=RWGO_SITE, https, Cookie=RWGO_AB, cookie=rwgo_site_extra, country=za',
		);
		$legacy   = $this->request(
			array(
				'legacy'            => 'before',
				'use_legacy_direct' => true,
				'headers'           => $headers,
				'stage'             => 'template',
			)
		);
		$data     = $this->request(
			array_merge(
				$scenario,
				array(
					'headers' => $headers,
					'stage'   => 'template',
					'repeat'  => true,
				)
			)
		);
		$this->assertSame(
			array(
				'litespeed_vary_cookies'      => array( 9999 ),
				'template_redirect'           => array( PHP_INT_MAX ),
				'litespeed_vary_curr_cookies' => array( 9999 ),
			),
			$this->shared_hooks( $data )
		);
		$this->assertSame( array( 'rwgo_ab' ), $data['direct'][1] );
		$this->assertSame( array( ' woocommerce_cart_hash ', 'rwgo_site_extra', 'rwgo_ab' ), $data['direct'][2] );
		$this->assertNull( $data['direct'][5] );
		$this->assertFalse( $data['direct'][6] );
		$this->assertSame( 'rwgo_site', $data['direct'][7] );
		foreach ( array( 'direct', 'combined', 'current', 'vary', 'other', 'after_template', 'sentinel' ) as $key ) {
			$this->assertSame( $legacy[ $key ], $data[ $key ], $key );
		}
		$this->assertSame( array( 'Cookie=RWGO_AB,https,cookie=rwgo_site_extra,country=za' ), $data['vary'] );
		$this->assertFalse( $data['sentinel'] );
		$this->assertSame( 0, $data['writes'] );
	}

	/**
	 * Header cases.
	 *
	 * @return array<string, array<int, array<int, string>, array<int, string>>>
	 */
	public function header_cases() {
		return array(
			'no vary header'   => array( array( 'X-Other: keep' ), array() ),
			'empty vary'       => array( array( 'X-LiteSpeed-Vary: ' ), array() ),
			'only site cookie' => array( array( 'X-LiteSpeed-Vary: cookie=rwgo_site', 'X-Other: keep' ), array() ),
			'final rewrite'    => array(
				array( 'X-LiteSpeed-Vary: cookie=rwgo_ab', 'X-LiteSpeed-Vary: cookie=rwgo_site,cookie=rwgo_ab,https' ),
				array( 'cookie=rwgo_ab,https' ),
			),
		);
	}

	/**
	 * @dataProvider header_cases
	 * @param array<int, string> $headers  Initial headers.
	 * @param array<int, string> $expected Expected vary headers.
	 * @return void
	 */
	public function test_final_header_callback_matches_legacy( array $headers, array $expected ): void {
		foreach ( array( 'final', 'template' ) as $stage ) {
			$data   = $this->request(
				$this->enabled(
					array(
						'headers' => $headers,
						'stage'   => $stage,
					)
				)
			);
			$legacy = $this->request(
				array(
					'legacy'            => 'before',
					'use_legacy_direct' => true,
					'headers'           => $headers,
					'stage'             => $stage,
				)
			);
			$this->assertSame( $expected, $data['vary'] );
			$this->assertSame( $legacy['vary'], $data['vary'] );
			$this->assertSame( $legacy['other'], $data['other'] );
			if ( 'template' === $stage ) {
				$this->assertSame( $legacy['after_template'], $data['after_template'] );
			}
		}
	}

	/**
	 * @return void
	 */
	public function test_enabled_feature_rewrites_headers_generated_by_existing_cache_hooks(): void {
		$data = $this->request( $this->enabled( array( 'litespeed' => true ) ) );
		$this->assertSame( array( 'cookie=rwgo_ab' ), $data['vary'] );
		$this->assertSame( array( 'rwgo_ab' ), $data['combined'][0] );
	}

	/**
	 * Legacy coexistence cases.
	 *
	 * @return array<string, array<int, array<string, mixed>, string>>
	 */
	public function legacy_cases() {
		return array(
			'legacy only, default'  => array( array(), 'before' ),
			'legacy and setting'    => array( $this->enabled(), 'before' ),
			'legacy and filter'     => array( array( 'filter' => true ), 'before' ),
			'late legacy and setting' => array( $this->enabled(), 'after' ),
			'late legacy and filter'  => array( array( 'filter' => true ), 'after' ),
		);
	}

	/**
	 * @dataProvider legacy_cases
	 * @param array<string, mixed> $scenario Scenario.
	 * @param string               $order    Load order.
	 * @return void
	 */
	public function test_existing_mu_plugin_keeps_control( array $scenario, $order ): void {
		$base = array(
			'headers' => array( 'X-LiteSpeed-Vary: cookie=rwgo_ab,cookie=rwgo_site', 'X-LiteSpeed-Vary: https' ),
		);
		foreach ( array( 'template', 'final' ) as $stage ) {
			$data     = $this->request(
				array_merge(
					$scenario,
					$base,
					array(
						'legacy' => $order,
						'stage'  => $stage,
						'repeat' => true,
					)
				)
			);
			$expected = $this->request(
				array_merge(
					$base,
					array(
						'legacy'            => 'before',
						'use_legacy_direct' => true,
						'stage'             => $stage,
					)
				)
			);
			if ( 'before' === $order ) {
				$this->assertSame( array(), $this->shared_hooks( $data ) );
			} else {
				// Already registered callbacks defer to the legacy implementation.
				$this->assertSame( array( 'rwgo_ab', 'rwgo_site' ), $data['direct'][1] );
			}
			foreach ( array( 'combined', 'current', 'vary', 'sentinel' ) as $key ) {
				$this->assertSame( $expected[ $key ], $data[ $key ], $key );
			}
			$this->assertSame( array( 'cookie=rwgo_ab,https' ), $data['vary'] );

			foreach ( array(
				'litespeed_vary_cookies'      => 'rw_lscv_drop',
				'litespeed_vary_curr_cookies' => 'rw_lscv_drop',
				'template_redirect'           => 'rw_lscv_fix_header',
			) as $hook => $callback ) {
				$callbacks = array_column( $data['hooks'][ $hook ], 'callback' );
				$this->assertCount( 1, array_keys( $callbacks, $callback, true ) );
			}
		}

		$data = $this->request(
			array_merge(
				$scenario,
				array(
					'legacy'    => $order,
					'litespeed' => true,
				)
			)
		);
		$this->assertSame( array( 'cookie=rwgo_ab' ), $data['vary'] );
	}
}
