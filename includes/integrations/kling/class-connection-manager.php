<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-connection-store.php';
require_once __DIR__ . '/class-oauth-client.php';

/**
 * Server-side connection lifecycle. No hooks or routes are registered here.
 * A future controller must enforce administrator capability, explicit opt-in,
 * HTTPS/same-site callback, CSRF nonces and no-store responses.
 */
final class Connection_Manager {
	private Connection_Store $store;
	private OAuth_Client $oauth;
	private string $callback;
	private string $session;
	private \Closure $clock;

	public function __construct( Connection_Store $store, OAuth_Client $oauth, string $callback, string $session_token, ?\Closure $clock = null ) {
		$this->store = $store;
		$this->oauth = $oauth;
		$this->callback = $callback;
		$this->session = $store->session_binding( $session_token );
		$this->clock = $clock ?? static function (): int { return time(); };
	}

	/** Safe for UI display; never return raw records or bearer tokens to the UI. */
	public function status(): string {
		$record = $this->store->snapshot()['record'];
		if ( 'pending' === $record['status'] && $record['attempt_expires'] <= ( $this->clock )() ) {
			return 'expired';
		}
		return $record['status'];
	}

	private function registration( array $record, string $status ): array {
		$next = [ 'status' => $status ];
		if ( isset( $record['client_id'], $record['redirect_uri'] ) ) {
			$next['client_id'] = $record['client_id'];
			$next['redirect_uri'] = $record['redirect_uri'];
		}
		return $next;
	}

	/** Explicit user action only. Returns the authorization URL, not the verifier. */
	public function begin(): string {
		$snapshot = $this->store->snapshot();
		$record = $snapshot['record'];
		if ( ! in_array( $record['status'], [ 'disconnected', 'pending', 'reconnect_required' ], true ) ) {
			throw new \RuntimeException( 'Disconnect or finish the current Kling connection first.' );
		}
		$base = $this->registration( $record, 'registering' );
		// Changed site callback requires fresh registration.
		if ( ( $base['redirect_uri'] ?? null ) !== $this->callback ) {
			$base = [ 'status' => 'registering' ];
		}
		$reserved = $this->store->commit( $snapshot, $base );
		try {
			if ( ! isset( $base['client_id'] ) ) {
				$base['client_id'] = $this->oauth->register( $this->callback );
				$base['redirect_uri'] = $this->callback;
			}
			$attempt = $this->oauth->begin( $base['client_id'], $this->callback );
		} catch ( \Throwable $e ) {
			$this->store->commit( $reserved, $this->registration( $base, 'disconnected' ) );
			throw new \RuntimeException( 'Kling authorization could not be started.' );
		}
		$pending = $this->registration( $base, 'pending' ) + [
			'state' => $attempt['state'],
			'verifier' => $attempt['code_verifier'],
			'session' => $this->session,
			'attempt_expires' => ( $this->clock )() + 600,
		];
		$this->store->commit( $reserved, $pending );
		return $attempt['url'];
	}

	private function pending( array $snapshot, string $state ): array {
		$record = $snapshot['record'];
		if ( 'pending' !== $record['status'] || $record['attempt_expires'] <= ( $this->clock )()
			|| $record['redirect_uri'] !== $this->callback
			|| ! hash_equals( $record['session'], $this->session )
			|| ! Contract::state_matches( $record['state'], $state ) ) {
			throw new \RuntimeException( 'Invalid or expired Kling authorization.' );
		}
		return $record;
	}

	/** Provider denial is also a one-time callback. */
	public function cancel( string $state ): void {
		$snapshot = $this->store->snapshot();
		$record = $this->pending( $snapshot, $state );
		$this->store->commit( $snapshot, $this->registration( $record, 'disconnected' ) );
	}

	public function complete( string $state, string $code ): void {
		$snapshot = $this->store->snapshot();
		$record = $this->pending( $snapshot, $state );
		if ( ! Provider_HTTP::header_value( $code ) ) {
			throw new \RuntimeException( 'Invalid or expired Kling authorization.' );
		}
		// Consume state and verifier before any network request. Concurrent
		// callbacks cannot exchange the same code, even after a timeout.
		$reserved = $this->store->commit( $snapshot, $this->registration( $record, 'exchanging' ) );
		try {
			$tokens = $this->oauth->exchange( $record['client_id'], $this->callback, $code, $record['state'], $state, $record['verifier'] );
		} catch ( \Throwable $e ) {
			$this->store->commit( $reserved, $this->registration( $record, 'reconnect_required' ) );
			throw new \RuntimeException( 'Kling authorization could not be completed. Reconnect before continuing.' );
		}
		$this->store->commit( $reserved, $this->connected( $record, $tokens ) );
	}

	private function connected( array $record, array $tokens ): array {
		$next = $this->registration( $record, 'connected' ) + [
			'access_token' => $tokens['access_token'],
			'expires_at' => ( $this->clock )() + $tokens['expires_in'],
		];
		if ( isset( $tokens['refresh_token'] ) ) {
			$next['refresh_token'] = $tokens['refresh_token'];
		}
		return $next;
	}

	/** For authenticated server-side API calls only; no automatic replay after failure. */
	public function access_token(): string {
		$snapshot = $this->store->snapshot();
		$record = $snapshot['record'];
		if ( 'connected' !== $record['status'] ) {
			throw new \RuntimeException( 'Connect Kling before continuing.' );
		}
		if ( $record['expires_at'] > ( $this->clock )() + 60 ) {
			return $record['access_token'];
		}
		if ( ! isset( $record['refresh_token'] ) ) {
			$this->store->commit( $snapshot, $this->registration( $record, 'reconnect_required' ) );
			throw new \RuntimeException( 'Reconnect Kling before continuing.' );
		}
		// Do not leave a refresh secret in a busy record that another request
		// could replay. A failed/ambiguous rotation requires a fresh grant.
		$reserved = $this->store->commit( $snapshot, $this->registration( $record, 'refreshing' ) );
		try {
			$tokens = $this->oauth->refresh( $record['client_id'], $record['refresh_token'] );
		} catch ( \Throwable $e ) {
			$this->store->commit( $reserved, $this->registration( $record, 'reconnect_required' ) );
			throw new \RuntimeException( 'Kling refresh could not be confirmed. Reconnect before continuing.' );
		}
		$this->store->commit( $reserved, $this->connected( $record, $tokens ) );
		return $tokens['access_token'];
	}

	/**
	 * Explicit user action. Clears local secrets before revocation. False means
	 * provider revocation could not be confirmed; user must revoke on Kling.
	 */
	public function disconnect(): bool {
		$snapshot = $this->store->snapshot();
		$record = $snapshot['record'];
		if ( ! in_array( $record['status'], [ 'disconnected', 'pending', 'connected', 'reconnect_required' ], true ) ) {
			throw new \RuntimeException( 'Kling connection operation is in progress.' );
		}
		$confirmed = 'reconnect_required' !== $record['status'];
		$reserved = $this->store->commit( $snapshot, $this->registration( $record, 'disconnecting' ) );
		foreach ( [ 'refresh_token', 'access_token' ] as $hint ) {
			if ( isset( $record[ $hint ] ) ) {
				try {
					$this->oauth->revoke( $record['client_id'], $record[ $hint ], $hint );
				} catch ( \Throwable $e ) {
					$confirmed = false;
				}
			}
		}
		$this->store->commit( $reserved, $this->registration( $record, $confirmed ? 'disconnected' : 'reconnect_required' ) );
		return $confirmed;
	}
}
