<?php
declare(strict_types=1);

use BeepBeepAI\AltText\Integrations\Kling\Connection_Manager;
use BeepBeepAI\AltText\Integrations\Kling\Connection_Row;
use BeepBeepAI\AltText\Integrations\Kling\Connection_Store;
use BeepBeepAI\AltText\Integrations\Kling\OAuth_Client;
use BeepBeepAI\AltText\Integrations\Kling\Provider_HTTP;
use PHPUnit\Framework\TestCase;

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/integrations/kling/class-connection-manager.php';

final class KlingFixtureRow implements Connection_Row {
	public ?string $value = null;
	public bool $reject_next = false;

	public function read(): ?string {
		return $this->value;
	}

	public function replace( ?string $expected, string $next ): bool {
		if ( $this->reject_next ) {
			$this->reject_next = false;
			return false;
		}
		if ( $expected !== $this->value ) {
			return false;
		}
		$this->value = $next;
		return true;
	}
}

final class KlingConnectionTest extends TestCase {
	private const CALLBACK = 'https://example.invalid/wp-admin/admin-post.php?action=bbai_kling_callback';
	private const SITE = 'fixture-site';
	private KlingFixtureRow $row;
	private Connection_Store $store;
	private OAuth_Client $oauth;
	private array $requests;
	private array $responses;
	private int $now;
	private string $key;
	private ?Closure $on_request = null;

	protected function setUp(): void {
		parent::setUp();
		// The implementation requires libsodium; do not silently skip coverage.
		$this->assertTrue( function_exists( 'sodium_crypto_secretbox' ), 'Connection tests require libsodium.' );
		$this->now = 1000;
		$this->key = str_repeat( 'k', 32 ); // Synthetic unit-test key only.
		$this->row = new KlingFixtureRow();
		$this->store = new Connection_Store( $this->row, $this->key, self::SITE, 1 );
		$this->requests = [];
		$this->responses = [];
		$this->on_request = null;
		$this->oauth = new OAuth_Client( new Provider_HTTP( function ( string $url, array $options ): array {
			$this->requests[] = [ 'url' => $url, 'options' => $options ];
			if ( null !== $this->on_request ) {
				( $this->on_request )( $url );
			}
			if ( [] === $this->responses ) {
				throw new RuntimeException( 'Unexpected fixture request.' );
			}
			return array_shift( $this->responses );
		} ) );
	}

	private function manager( string $session = 'fixture-session', string $callback = self::CALLBACK, ?Connection_Store $store = null ): Connection_Manager {
		return new Connection_Manager( $store ?? $this->store, $this->oauth, $callback, $session, function (): int { return $this->now; } );
	}

	private function response( array $data, int $status = 200 ): array {
		return [ 'status' => $status, 'body' => json_encode( $data ), 'headers' => [ 'content-type' => 'application/json' ] ];
	}

	private function registration(): void {
		$scopes = explode( ' ', OAuth_Client::SCOPES );
		$this->responses[] = $this->response( [
			'resource' => Provider_HTTP::RESOURCE, 'authorization_servers' => [ Provider_HTTP::ISSUER ],
			'scopes_supported' => $scopes, 'bearer_methods_supported' => [ 'header' ],
		] );
		$this->responses[] = $this->response( [
			'issuer' => Provider_HTTP::ISSUER, 'authorization_endpoint' => Provider_HTTP::AUTHORIZE,
			'registration_endpoint' => Provider_HTTP::REGISTER, 'token_endpoint' => Provider_HTTP::TOKEN,
			'revocation_endpoint' => Provider_HTTP::REVOKE, 'code_challenge_methods_supported' => [ 'S256' ],
			'token_endpoint_auth_methods_supported' => [ 'none' ], 'grant_types_supported' => [ 'authorization_code', 'refresh_token' ],
			'response_types_supported' => [ 'code' ], 'scopes_supported' => $scopes,
		] );
		$this->responses[] = $this->response( [
			'client_id' => 'fixture-client', 'redirect_uris' => [ self::CALLBACK ], 'token_endpoint_auth_method' => 'none',
		], 201 );
	}

	private function state( string $url ): string {
		parse_str( parse_url( $url, PHP_URL_QUERY ), $params );
		$this->assertArrayNotHasKey( 'code_verifier', $params );
		return $params['state'];
	}

	private function token_response( string $suffix = 'first' ): array {
		return $this->response( [
			'access_token' => 'fixture-access-' . $suffix, 'refresh_token' => 'fixture-refresh-' . $suffix,
			'token_type' => 'Bearer', 'expires_in' => 300,
		] );
	}

	private function connected(): Connection_Manager {
		$this->registration();
		$manager = $this->manager();
		$state = $this->state( $manager->begin() );
		$this->responses[] = $this->token_response();
		$manager->complete( $state, 'fixture-code' );
		return $manager;
	}

	private function rejected( callable $action ): void {
		try {
			$action();
			$this->fail( 'Expected connection rejection.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringNotContainsString( 'fixture-access', $e->getMessage() );
			$this->assertStringNotContainsString( 'fixture-refresh', $e->getMessage() );
		}
	}

	public function test_tokens_and_attempt_are_encrypted_and_context_bound(): void {
		$this->registration();
		$manager = $this->manager();
		$state = $this->state( $manager->begin() );
		$pending = $this->store->snapshot()['record'];
		$this->assertStringNotContainsString( $state, $this->row->value );
		$this->assertStringNotContainsString( $pending['verifier'], $this->row->value );
		$this->assertStringNotContainsString( 'fixture-session', $this->row->value );
		$this->responses[] = $this->token_response();
		$manager->complete( $state, 'fixture-code' );
		$this->assertSame( 'connected', $manager->status() );
		$this->assertSame( 'fixture-access-first', $manager->access_token() );
		$this->assertStringNotContainsString( 'fixture-access', $this->row->value );
		$this->assertStringNotContainsString( 'fixture-refresh', $this->row->value );
		$this->assertArrayNotHasKey( 'verifier', $this->store->snapshot()['record'] );
		$this->rejected( fn() => ( new Connection_Store( $this->row, $this->key, self::SITE, 2 ) )->snapshot() );
		$this->rejected( fn() => ( new Connection_Store( $this->row, $this->key, 'other-site', 1 ) )->snapshot() );
		$this->rejected( fn() => ( new Connection_Store( $this->row, str_repeat( 'x', 32 ), self::SITE, 1 ) )->snapshot() );
		$this->assertCount( 4, $this->requests );
	}

	public function test_wrong_session_state_callback_and_expired_attempt_never_exchange(): void {
		$this->registration();
		$manager = $this->manager();
		$state = $this->state( $manager->begin() );
		$this->rejected( fn() => $manager->complete( 'wrong-state', 'fixture-code' ) );
		$this->rejected( fn() => $this->manager( 'different-session' )->complete( $state, 'fixture-code' ) );
		$this->rejected( fn() => $this->manager( 'fixture-session', 'https://other.invalid/callback' )->complete( $state, 'fixture-code' ) );
		$this->now += 600;
		$this->assertSame( 'expired', $manager->status() );
		$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		$this->assertCount( 3, $this->requests );
		// Starting again reuses the registration, invalidates the earlier state.
		$new = $this->state( $manager->begin() );
		$this->assertNotSame( $state, $new );
		$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		$manager->cancel( $new );
		$this->assertSame( 'disconnected', $manager->status() );
		$this->rejected( fn() => $manager->complete( $new, 'fixture-code' ) );
		$this->assertCount( 3, $this->requests );
	}

	public function test_compare_and_swap_rejects_races_before_provider_dispatch(): void {
		$this->registration();
		$manager = $this->manager();
		$state = $this->state( $manager->begin() );
		$this->row->reject_next = true;
		$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		$this->assertCount( 3, $this->requests );
		$this->responses[] = $this->token_response();
		$this->on_request = function ( string $url ) use ( $manager, $state ): void {
			$this->assertSame( Provider_HTTP::TOKEN, $url );
			$this->assertSame( 'exchanging', $manager->status() );
			$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		};
		$manager->complete( $state, 'fixture-code' );
		$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		$this->assertCount( 4, $this->requests );
	}

	public function test_ambiguous_exchange_cannot_be_replayed(): void {
		$this->registration();
		$manager = $this->manager();
		$state = $this->state( $manager->begin() );
		$this->responses[] = $this->response( [], 503 );
		$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		$this->assertSame( 'reconnect_required', $manager->status() );
		$this->rejected( fn() => $manager->complete( $state, 'fixture-code' ) );
		$this->assertCount( 4, $this->requests );
	}

	public function test_refresh_rotation_is_atomic_and_only_one_request_occurs(): void {
		$manager = $this->connected();
		$this->now += 250;
		$this->responses[] = $this->token_response( 'rotated' );
		$this->on_request = function () use ( $manager ): void {
			$this->assertSame( 'refreshing', $manager->status() );
			$this->rejected( fn() => $manager->access_token() );
			$this->rejected( fn() => $manager->disconnect() );
		};
		$this->assertSame( 'fixture-access-rotated', $manager->access_token() );
		$this->assertSame( 'fixture-refresh-rotated', $this->store->snapshot()['record']['refresh_token'] );
		$this->assertSame( 'fixture-access-rotated', $manager->access_token() );
		$this->assertCount( 5, $this->requests );
	}

	public function test_ambiguous_refresh_requires_new_authorization(): void {
		$manager = $this->connected();
		$this->now += 300;
		$this->responses[] = $this->response( [], 503 );
		$this->rejected( fn() => $manager->access_token() );
		$this->assertSame( 'reconnect_required', $manager->status() );
		$this->assertArrayNotHasKey( 'refresh_token', $this->store->snapshot()['record'] );
		$this->rejected( fn() => $manager->access_token() );
		$this->assertCount( 5, $this->requests );
	}

	public function test_disconnect_clears_local_tokens_and_revokes_both(): void {
		$manager = $this->connected();
		$this->responses[] = [ 'status' => 200, 'body' => '', 'headers' => [] ];
		$this->responses[] = [ 'status' => 200, 'body' => '', 'headers' => [] ];
		$this->on_request = function ( string $url ) use ( $manager ): void {
			$this->assertSame( Provider_HTTP::REVOKE, $url );
			$this->assertSame( 'disconnecting', $manager->status() );
			$this->assertArrayNotHasKey( 'access_token', $this->store->snapshot()['record'] );
		};
		$this->assertTrue( $manager->disconnect() );
		$this->assertSame( 'disconnected', $manager->status() );
		$this->assertArrayNotHasKey( 'refresh_token', $this->store->snapshot()['record'] );
		$this->rejected( fn() => $manager->access_token() );
		$this->assertCount( 6, $this->requests );
	}

	public function test_revocation_failure_is_visible_and_local_tokens_are_removed(): void {
		$manager = $this->connected();
		$this->responses[] = $this->response( [], 503 );
		$this->responses[] = [ 'status' => 200, 'body' => '', 'headers' => [] ];
		$this->assertFalse( $manager->disconnect() );
		$this->assertSame( 'reconnect_required', $manager->status() );
		$this->assertArrayNotHasKey( 'access_token', $this->store->snapshot()['record'] );
		$this->assertArrayNotHasKey( 'refresh_token', $this->store->snapshot()['record'] );
		$this->assertCount( 6, $this->requests );
	}

	public function test_tampered_ciphertext_and_stale_revisions_are_rejected(): void {
		$snapshot = $this->store->snapshot();
		$one = $this->store->commit( $snapshot, [ 'status' => 'disconnected' ] );
		$two = $this->store->commit( $one, [ 'status' => 'disconnected' ] );
		$this->assertNotSame( $one['revision'], $two['revision'] );
		$this->rejected( fn() => $this->store->commit( $one, [ 'status' => 'connected' ] ) );
		$bytes = base64_decode( substr( $this->row->value, 3 ), true );
		$bytes[30] = chr( ord( $bytes[30] ) ^ 1 );
		$this->row->value = 'v1:' . base64_encode( $bytes );
		$this->rejected( fn() => $this->store->snapshot() );
		$this->assertCount( 0, $this->requests );
	}
}
