<?php
/**
 * 4.6.149: a timeout is retried for generation requests only.
 * /auth/me, billing plans and every other endpoint make exactly one request on timeout.
 * Generation still retries exactly once (2 requests).
 */
declare(strict_types=1);

use BeepBeepAI\AltTextGenerator\API_Client_V2;
use PHPUnit\Framework\TestCase;

final class TimeoutFailFastTest extends TestCase {
	private API_Client_V2 $api;

	private $saved_options;

	protected function setUp(): void {
		$this->saved_options = $GLOBALS['bbai_test_options'] ?? array();
		$GLOBALS['bbai_test_options']['beepbeepai_site_fingerprint'] = 'test-fingerprint';
		$reflection = new ReflectionClass( API_Client_V2::class );
		$this->api  = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'api_url' )->setValue( $this->api, 'https://example.test/' );
		$GLOBALS['bbai_test_http_calls']    = 0;
		$GLOBALS['bbai_test_http_response'] = new WP_Error(
			'http_request_failed',
			'cURL error 28: Operation timed out after 45001 milliseconds with 0 bytes received'
		);
	}

	protected function tearDown(): void {
		$GLOBALS['bbai_test_options'] = $this->saved_options;
		unset( $GLOBALS['bbai_test_http_response'], $GLOBALS['bbai_test_http_calls'] );
	}

	public function test_auth_me_makes_one_request_on_timeout(): void {
		$result = $this->api->get_user_info();
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'api_timeout', $result->get_error_code() );
		$this->assertSame( 1, $GLOBALS['bbai_test_http_calls'] );
	}

	public function test_plans_makes_one_request_on_timeout(): void {
		$result = $this->api->get_plans();
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'api_timeout', $result->get_error_code() );
		$this->assertSame( 1, $GLOBALS['bbai_test_http_calls'] );
	}

	public function test_other_endpoints_through_the_retry_helper_make_one_request_on_timeout(): void {
		$method = new ReflectionMethod( API_Client_V2::class, 'request_with_retry' );
		foreach ( array( '/api/dashboard/state-truth', '/api/media-inventory/sync' ) as $endpoint ) {
			$GLOBALS['bbai_test_http_calls'] = 0;
			$result                          = $method->invoke( $this->api, $endpoint, 'GET', null, 3 );
			$this->assertTrue( is_wp_error( $result ), $endpoint );
			$this->assertSame( 'api_timeout', $result->get_error_code(), $endpoint );
			$this->assertSame( 1, $GLOBALS['bbai_test_http_calls'], $endpoint );
		}
	}

	public function test_generation_still_retries_exactly_once_on_timeout(): void {
		$method = new ReflectionMethod( API_Client_V2::class, 'request_with_retry' );
		$result = $method->invoke( $this->api, 'api/alt-text', 'POST', array( 'image' => 'x' ), 3 );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'api_timeout', $result->get_error_code() );
		$this->assertSame( 2, $GLOBALS['bbai_test_http_calls'] );
	}
}
