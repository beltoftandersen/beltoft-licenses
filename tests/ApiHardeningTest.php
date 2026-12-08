<?php
/**
 * API hardening: database failures, rate limit keys, headers, unknown codes, odd parameters.
 *
 * @package BeltoftLicenses
 */

namespace BeltoftLicenses\Tests;

use BeltoftLicenses\Api\RateLimit;
use BeltoftLicenses\Api\Responses;
use BeltoftLicenses\Api\Router;

class ApiHardeningTest extends TestCase {

	public function test_a_database_failure_answers_503_not_not_found(): void {
		$l      = $this->license();
		$break  = static function ( $sql ) {
			return false !== strpos( $sql, 'license_key =' ) ? 'SELECT * FROM zz_no_such_table_x' : $sql;
		};
		add_filter( 'query', $break );
		$suppress = $GLOBALS['wpdb']->suppress_errors( true );

		foreach ( array( 'validate', 'activate', 'deactivate', 'download' ) as $route ) {
			$r = $this->api( 'POST', $route, array( 'license_key' => $l['license_key'], 'domain' => 'a.example' ) );
			$this->assertSame( 503, $r->get_status(), $route );
			$this->assertSame( 'temporarily_unavailable', $this->body( $r )['code'], $route );
			$this->assertSame( '60', $r->get_headers()['Retry-After'], $route );
		}

		$GLOBALS['wpdb']->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$r = $this->api( 'POST', 'validate', array( 'license_key' => $l['license_key'] ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertTrue( $this->body( $r )['valid'] );

		$r = $this->api( 'POST', 'validate', array( 'license_key' => 'NOPE' ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( 'not_found', $this->body( $r )['status'] );
	}

	public function test_the_rate_limit_counts_per_route_not_per_raw_path(): void {
		$this->settings( array( 'aliases' => '/license/{route}', 'rate_limit_requests' => 2 ) );
		$codes = array();
		foreach ( array( '/license/validate', '/license/validate/', '/license/validate//', '/license/validate' ) as $path ) {
			$codes[] = $this->api( 'POST', 'validate', array( 'license_key' => 'x' ), array(), 0, $path )->get_status();
		}
		$this->assertSame( array( 200, 200, 429, 429 ), $codes );
	}

	public function test_ipv6_is_counted_by_its_64_prefix(): void {
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa:bbbb:cccc:dddd';
		$a                      = RateLimit::client_ip();
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:1::9';
		$this->assertSame( $a, RateLimit::client_ip() );
		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
		$this->assertNotSame( $a, RateLimit::client_ip() );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$this->assertSame( '203.0.113.7', RateLimit::client_ip() );
		$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.7';
		$this->assertSame( '203.0.113.7', RateLimit::client_ip() );
	}

	public function test_429_carries_retry_after(): void {
		$this->settings( array( 'rate_limit_requests' => 1, 'rate_limit_window' => 60 ) );
		$this->api( 'POST', 'validate', array( 'license_key' => 'x' ) );
		$r = $this->api( 'POST', 'validate', array( 'license_key' => 'x' ) );
		$this->assertSame( 429, $r->get_status() );
		$retry = (int) $r->get_headers()['Retry-After'];
		$this->assertGreaterThanOrEqual( 1, $retry );
		$this->assertLessThanOrEqual( 60, $retry );
	}

	public function test_answers_of_the_namespace_are_not_cached(): void {
		$request  = new \WP_REST_Request( 'POST', '/beltoft-licenses/v1/validate' );
		$response = apply_filters( 'rest_post_dispatch', new \WP_REST_Response( array() ), rest_get_server(), $request );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );

		$other    = new \WP_REST_Request( 'GET', '/wp/v2/posts' );
		$response = apply_filters( 'rest_post_dispatch', new \WP_REST_Response( array() ), rest_get_server(), $other );
		$this->assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
	}

	public function test_an_unknown_error_code_is_a_generic_500(): void {
		$r = Responses::error( 'no_such_code' );
		$this->assertSame( 500, $r->get_status() );
		$this->assertSame( 'internal_error', $r->get_data()['code'] );
	}

	public function test_every_code_the_api_can_return_is_in_the_table(): void {
		$table = Responses::errors();
		$codes = array( 'license_not_active', 'license_expired', 'activation_limit', 'invalid_domain', 'error', 'not_activated', 'temporarily_unavailable', 'internal_error' );

		// The codes Licenses and the controller name in source.
		foreach ( array( 'src/Licenses.php', 'src/Api/Controller.php', 'src/Api/Router.php' ) as $file ) {
			$source = (string) file_get_contents( dirname( __DIR__ ) . '/' . $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own source.
			preg_match_all( "/Responses::error\( '([a-z_]+)'/", $source, $m );
			$codes = array_merge( $codes, $m[1] );
		}

		foreach ( array_unique( $codes ) as $code ) {
			$this->assertArrayHasKey( $code, $table, $code );
		}

		$gate = new \ReflectionMethod( \BeltoftLicenses\Licenses::class, 'gate' );
		$gate->setAccessible( true );
		$lic = $this->license( array( 'max_activations' => 1 ) );
		\BeltoftLicenses\Licenses::activate( $lic, 'one.example' );
		foreach ( array( array( 'status' => 'revoked' ), array( 'expires_at' => '2000-01-01 00:00:00' ), array() ) as $change ) {
			$res = $gate->invoke( null, array_merge( $lic, $change ), false, 'x' );
			$this->assertArrayHasKey( $res['code'], $table );
		}
	}

	public function test_array_parameters_count_as_missing(): void {
		$this->software( 'my-plugin', '2.0.0' );
		$l = $this->license();
		set_error_handler( static function ( $no, $str ) {
			throw new \ErrorException( $str, 0, $no ); // A PHP warning fails the test.
		} );

		try {
			$r = $this->api( 'POST', 'validate', array( 'license_key' => $l['license_key'], 'plugin_slug' => array( 'x' ), 'version' => array( '1' ) ) );
			$this->assertSame( 200, $r->get_status() );
			$this->assertTrue( $this->body( $r )['valid'] );

			$r = $this->api( 'GET', 'versions', array( 'slug' => array( 'x' ) ) );
			$this->assertSame( 400, $r->get_status() );
			$this->assertSame( 'slug_required', $this->body( $r )['code'] );
		} finally {
			restore_error_handler();
		}
	}
}
