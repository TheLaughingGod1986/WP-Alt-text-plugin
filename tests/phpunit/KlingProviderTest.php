<?php
declare(strict_types=1);

use BeepBeepAI\AltText\Integrations\Kling\Contract;
use BeepBeepAI\AltText\Integrations\Kling\MCP_Client;
use BeepBeepAI\AltText\Integrations\Kling\OAuth_Client;
use BeepBeepAI\AltText\Integrations\Kling\Provider_HTTP;
use PHPUnit\Framework\TestCase;

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/integrations/kling/class-oauth-client.php';
require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/integrations/kling/class-mcp-client.php';

final class KlingProviderTest extends TestCase {
	private const CALLBACK = 'https://example.invalid/wp-admin/admin-post.php?action=bbai_kling_callback';
	private array $requests = [];

	private function transport( array $responses ): Provider_HTTP {
		$this->requests = [];
		return new Provider_HTTP( function ( string $url, array $options ) use ( &$responses ): array {
			$this->requests[] = [ 'url' => $url, 'options' => $options ];
			if ( [] === $responses ) {
				throw new RuntimeException( 'Unexpected request.' );
			}
			return array_shift( $responses );
		} );
	}

	private function response( array $data, int $status = 200, array $headers = [] ): array {
		return [ 'status' => $status, 'body' => json_encode( $data ), 'headers' => $headers + [ 'content-type' => 'application/json' ] ];
	}

	private function metadata( array $server_changes = [] ): array {
		$scopes = explode( ' ', OAuth_Client::SCOPES );
		return [
			$this->response( [
				'resource' => Provider_HTTP::RESOURCE, 'authorization_servers' => [ Provider_HTTP::ISSUER ],
				'scopes_supported' => $scopes, 'bearer_methods_supported' => [ 'header' ],
			] ),
			$this->response( $server_changes + [
				'issuer' => Provider_HTTP::ISSUER, 'authorization_endpoint' => Provider_HTTP::AUTHORIZE,
				'registration_endpoint' => Provider_HTTP::REGISTER, 'token_endpoint' => Provider_HTTP::TOKEN,
				'revocation_endpoint' => Provider_HTTP::REVOKE, 'code_challenge_methods_supported' => [ 'S256' ],
				'token_endpoint_auth_methods_supported' => [ 'none' ],
				'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
				'response_types_supported' => [ 'code' ], 'scopes_supported' => $scopes,
			] ),
		];
	}

	public function test_registration_pins_endpoints_and_callback(): void {
		$http = $this->transport( array_merge( $this->metadata(), [ $this->response( [
			'client_id' => 'fixture-client', 'redirect_uris' => [ self::CALLBACK ],
			'token_endpoint_auth_method' => 'none',
		], 201 ) ] ) );
		$oauth = new OAuth_Client( $http );
		$this->assertSame( 'fixture-client', $oauth->register( self::CALLBACK ) );
		$this->assertSame( [ Provider_HTTP::RESOURCE_METADATA, Provider_HTTP::SERVER_METADATA, Provider_HTTP::REGISTER ], array_column( $this->requests, 'url' ) );
		$body = json_decode( $this->requests[2]['options']['body'], true );
		$this->assertSame( [ self::CALLBACK ], $body['redirect_uris'] );
		$this->assertSame( 'none', $body['token_endpoint_auth_method'] );
		$this->assertSame( 0, $this->requests[2]['options']['redirection'] );
		$this->assertTrue( $this->requests[2]['options']['sslverify'] );
		$this->assertTrue( $this->requests[2]['options']['reject_unsafe_urls'] );
	}

	public function test_malicious_metadata_is_not_followed(): void {
		$oauth = new OAuth_Client( $this->transport( $this->metadata( [ 'token_endpoint' => 'https://attacker.invalid/token' ] ) ) );
		try {
			$oauth->register( self::CALLBACK );
			$this->fail( 'Expected endpoint rejection.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Unexpected Kling authorization metadata.', $e->getMessage() );
			$this->assertCount( 2, $this->requests );
		}
	}

	public function test_authorization_url_does_not_expose_verifier(): void {
		$oauth = new OAuth_Client( $this->transport( [] ) );
		$result = $oauth->begin( 'fixture-client', self::CALLBACK );
		parse_str( parse_url( $result['url'], PHP_URL_QUERY ), $params );
		$this->assertSame( Provider_HTTP::RESOURCE, $params['resource'] );
		$this->assertSame( 'S256', $params['code_challenge_method'] );
		$this->assertSame( $result['state'], $params['state'] );
		$this->assertSame( $result['code_challenge'], $params['code_challenge'] );
		$this->assertSame( self::CALLBACK, $params['redirect_uri'] );
		$this->assertSame( OAuth_Client::SCOPES, $params['scope'] );
		$this->assertArrayNotHasKey( 'code_verifier', $params );
		$this->assertStringNotContainsString( $result['code_verifier'], $result['url'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_insecure_callback_is_rejected(): void {
		$oauth = new OAuth_Client( $this->transport( [] ) );
		$this->expectException( InvalidArgumentException::class );
		$oauth->begin( 'fixture-client', 'http://example.invalid/callback' );
	}

	public function test_state_mismatch_never_exchanges_code(): void {
		$oauth = new OAuth_Client( $this->transport( [] ) );
		$attempt = $oauth->begin( 'fixture-client', self::CALLBACK );
		try {
			$oauth->exchange( 'fixture-client', self::CALLBACK, 'code', $attempt['state'], 'wrong', $attempt['code_verifier'] );
			$this->fail( 'Expected state mismatch.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertCount( 0, $this->requests );
		}
	}

	public function test_exchange_refresh_rotation_and_revoke(): void {
		$oauth = new OAuth_Client( $this->transport( [
			$this->response( [ 'access_token' => 'fixture-access', 'refresh_token' => 'fixture-refresh', 'token_type' => 'Bearer', 'expires_in' => 600 ] ),
			$this->response( [ 'access_token' => 'fixture-next-access', 'refresh_token' => 'fixture-next-refresh', 'token_type' => 'bearer', 'expires_in' => 600 ] ),
			$this->response( [ 'access_token' => 'fixture-third-access', 'token_type' => 'Bearer', 'expires_in' => 600 ] ),
			[ 'status' => 200, 'body' => '', 'headers' => [] ],
		] ) );
		$attempt = $oauth->begin( 'fixture-client', self::CALLBACK );
		$tokens = $oauth->exchange( 'fixture-client', self::CALLBACK, 'fixture-code', $attempt['state'], $attempt['state'], $attempt['code_verifier'] );
		$this->assertSame( 'fixture-refresh', $tokens['refresh_token'] );
		parse_str( $this->requests[0]['options']['body'], $body );
		$this->assertSame( $attempt['code_verifier'], $body['code_verifier'] );
		$this->assertSame( Provider_HTTP::RESOURCE, $body['resource'] );
		$this->assertSame( 'fixture-code', $body['code'] );
		$this->assertArrayNotHasKey( 'client_secret', $body );
		$rotated = $oauth->refresh( 'fixture-client', $tokens['refresh_token'] );
		$this->assertSame( 'fixture-next-refresh', $rotated['refresh_token'] );
		$preserved = $oauth->refresh( 'fixture-client', $rotated['refresh_token'] );
		$this->assertSame( 'fixture-next-refresh', $preserved['refresh_token'] );
		$oauth->revoke( 'fixture-client', $preserved['refresh_token'] );
		$this->assertSame( Provider_HTTP::REVOKE, $this->requests[3]['url'] );
		parse_str( $this->requests[3]['options']['body'], $revocation );
		$this->assertSame( 'refresh_token', $revocation['token_type_hint'] );
	}

	public function test_missing_permissions_are_rejected(): void {
		$oauth = new OAuth_Client( $this->transport( [ $this->response( [
			'access_token' => 'fixture-access', 'token_type' => 'Bearer', 'expires_in' => 600,
			'scope' => 'generation.read',
		] ) ] ) );
		$this->expectException( RuntimeException::class );
		$oauth->refresh( 'fixture-client', 'fixture-refresh' );
	}

	private function init_responses( string $version = '2025-06-18' ): array {
		return [
			$this->response( [ 'jsonrpc' => '2.0', 'id' => 1, 'result' => [
				'protocolVersion' => $version, 'capabilities' => [], 'serverInfo' => [ 'name' => 'fixture' ],
			] ], 200, [ 'mcp-session-id' => 'fixture-session' ] ),
			[ 'status' => 202, 'body' => '', 'headers' => [] ],
		];
	}

	public function test_mcp_handshake_json_and_sse_discovery(): void {
		$sse = "id: 1\r\ndata:\r\n\r\n"
			. "event: message\r\ndata: {\"jsonrpc\":\"2.0\",\"method\":\"notifications/message\"}\r\n\r\n"
			. "event: message\r\ndata: {\"jsonrpc\":\"2.0\",\"id\":3,\r\ndata: \"result\":{\"structuredContent\":{\"balance\":7}}}\r\n\r\n";
		$mcp = new MCP_Client( $this->transport( array_merge( $this->init_responses(), [
			$this->response( [ 'jsonrpc' => '2.0', 'id' => 2, 'result' => [ 'tools' => [ [ 'name' => 'who_am_i' ] ] ] ] ),
			[ 'status' => 200, 'headers' => [ 'content-type' => 'text/event-stream; charset=utf-8' ], 'body' => $sse ],
			$this->response( [ 'jsonrpc' => '2.0', 'id' => 4, 'result' => [ 'structuredContent' => [ 'status' => 'pending' ] ] ] ),
		] ) ), 'fixture-access' );
		$mcp->initialize();
		$this->assertSame( [ [ 'name' => 'who_am_i' ] ], $mcp->tools()['tools'] );
		$this->assertSame( 7, $mcp->read_tool( 'query_membership_and_credits' )['structuredContent']['balance'] );
		$trace = Contract::trace_id();
		$this->assertSame( 'pending', $mcp->read_tool( 'query_tasks', [ 'generationId' => 'fixture-task', 'taskTraceId' => $trace ] )['structuredContent']['status'] );
		$sent = json_decode( $this->requests[4]['options']['body'], true );
		$this->assertSame( $trace, $sent['params']['arguments']['taskTraceId'] );
		$this->assertSame( 'fixture-task', $sent['params']['arguments']['generationId'] );
		$headers = $this->requests[2]['options']['headers'];
		$this->assertSame( 'fixture-session', $headers['Mcp-Session-Id'] );
		$this->assertSame( '2025-06-18', $headers['MCP-Protocol-Version'] );
		$this->assertSame( 'Bearer fixture-access', $headers['Authorization'] );
	}

	public function test_chargeable_tools_blocked_even_when_connected(): void {
		$mcp = new MCP_Client( $this->transport( $this->init_responses() ), 'fixture-access' );
		$mcp->initialize();
		try {
			$mcp->read_tool( 'text_to_image' );
			$this->fail( 'Expected read-only guard.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertCount( 2, $this->requests );
		}
	}

	public function test_unknown_mcp_version_fails_closed(): void {
		$mcp = new MCP_Client( $this->transport( $this->init_responses( 'unknown-version' ) ), 'fixture-access' );
		try {
			$mcp->initialize();
			$this->fail( 'Expected version rejection.' );
		} catch ( RuntimeException $e ) {
			$this->assertCount( 1, $this->requests );
		}
	}

	public function test_interrupted_sse_is_not_replayed(): void {
		$mcp = new MCP_Client( $this->transport( array_merge( $this->init_responses(), [
			[ 'status' => 200, 'headers' => [ 'content-type' => 'text/event-stream' ], 'body' => "data: {\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{}}" ],
		] ) ), 'fixture-access' );
		$mcp->initialize();
		try {
			$mcp->read_tool( 'who_am_i' );
			$this->fail( 'Expected incomplete stream rejection.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Kling stream ended before a complete response.', $e->getMessage() );
			$this->assertCount( 3, $this->requests );
		}
	}

	public function test_transport_rejects_redirect_without_leaking_body(): void {
		$http = $this->transport( [ [ 'status' => 302, 'body' => 'fixture-sensitive', 'headers' => [ 'location' => 'https://attacker.invalid' ] ] ] );
		try {
			$http->request( 'POST', Provider_HTTP::TOKEN );
			$this->fail( 'Expected redirect rejection.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringNotContainsString( 'fixture-sensitive', $e->getMessage() );
			$this->assertCount( 1, $this->requests );
		}
	}

	public function test_transport_rejects_unknown_host(): void {
		$http = $this->transport( [] );
		$this->expectException( InvalidArgumentException::class );
		$http->request( 'POST', 'https://attacker.invalid/token' );
	}
}
