<?php
/**
 * 4.6.148: generation requests (POST /api/alt-text).
 * - A backend/provider 5xx (e.g. 503 provider_rate_limited) is sent once, never retried.
 * - A transient network error is retried at most once (2 requests).
 * - The generation 5xx message is the calm Marketing body.
 *
 * Run offline: unshare -rn vendor/bin/phpunit --filter ProviderUnavailableRetryTest
 */
declare(strict_types=1);

use BeepBeepAI\AltTextGenerator\API_Client_V2;
use PHPUnit\Framework\TestCase;

final class ProviderUnavailableRetryTest extends TestCase {
	private API_Client_V2 $api;

	private $saved_options;

	protected function setUp(): void {
		$this->saved_options = $GLOBALS['bbai_test_options'] ?? array();
		// Avoid Site_Fingerprint::generate() reading $wpdb->prefix in this harness.
		$GLOBALS['bbai_test_options']['beepbeepai_site_fingerprint'] = 'test-fingerprint';
		$reflection = new ReflectionClass( API_Client_V2::class );
		$this->api  = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty( 'api_url' )->setValue( $this->api, 'https://example.test/' );
		$GLOBALS['bbai_test_http_calls']    = 0;
		$GLOBALS['bbai_test_http_response'] = null;
	}

	protected function tearDown(): void {
		$GLOBALS['bbai_test_options'] = $this->saved_options;
		unset( $GLOBALS['bbai_test_http_response'], $GLOBALS['bbai_test_http_calls'] );
	}

	private function call_with_retry( string $endpoint ) {
		$method = new ReflectionMethod( API_Client_V2::class, 'request_with_retry' );
		return $method->invoke( $this->api, $endpoint, 'POST', array( 'image' => 'x' ), 3 );
	}

	private function provider_503(): array {
		return array(
			'status' => 503,
			'body'   => array(
				'error'      => 'UPSTREAM_RATE_LIMITED',
				'code'       => 'UPSTREAM_RATE_LIMITED',
				'error_code' => 'provider_rate_limited',
				'message'    => 'The AI provider is rate limiting requests. Please retry shortly.',
				'retryable'  => true,
			),
		);
	}

	public function test_provider_503_is_not_retried_for_generation(): void {
		$GLOBALS['bbai_test_http_response'] = $this->provider_503();
		$error = $this->call_with_retry( 'api/alt-text' );
		$this->assertTrue( is_wp_error( $error ) );
		$this->assertSame( 1, $GLOBALS['bbai_test_http_calls'] );
		$this->assertSame( 'server_error', $error->get_error_code() );
		$this->assertSame( API_Client_V2::get_generation_unavailable_message(), $error->get_error_message() );
		$this->assertSame( 'provider_rate_limited', $error->get_error_data()['backend_error_code'] );
		$this->assertTrue( API_Client_V2::is_provider_side_generation_error( $error ) );
	}

	public function test_generic_generation_5xx_is_not_retried(): void {
		$GLOBALS['bbai_test_http_response'] = array( 'status' => 502, 'body' => array( 'message' => 'Bad gateway' ) );
		$error = $this->call_with_retry( 'api/alt-text' );
		$this->assertTrue( is_wp_error( $error ) );
		$this->assertSame( 1, $GLOBALS['bbai_test_http_calls'] );
		$this->assertTrue( API_Client_V2::is_provider_side_generation_error( $error ) );
	}

	public function test_transient_network_error_is_retried_once_for_generation(): void {
		$GLOBALS['bbai_test_http_response'] = new WP_Error(
			'http_request_failed',
			'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received'
		);
		$error = $this->call_with_retry( 'api/alt-text' );
		$this->assertTrue( is_wp_error( $error ) );
		$this->assertSame( 2, $GLOBALS['bbai_test_http_calls'] );
		$this->assertSame( 'api_timeout', $error->get_error_code() );
		$this->assertFalse( API_Client_V2::is_provider_side_generation_error( $error ) );
	}

	public function test_quota_errors_are_not_provider_side(): void {
		$quota = new WP_Error( 'quota_exhausted', 'Monthly quota exhausted.', array( 'status_code' => 402 ) );
		$this->assertFalse( API_Client_V2::is_provider_side_generation_error( $quota ) );
		$daily = new WP_Error( 'server_error', 'x', array( 'status_code' => 429 ) );
		$this->assertFalse( API_Client_V2::is_provider_side_generation_error( $daily ) );
	}

	public function test_calm_body_is_marketing_copy(): void {
		$this->assertSame(
			'This is a problem on our side, not your site. No tries or credits were used. Please try again later.',
			API_Client_V2::get_generation_unavailable_message()
		);
	}
}
