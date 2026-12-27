<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-contract.php';
require_once __DIR__ . '/class-provider-http.php';

/**
 * Provider-specific public-client OAuth adapter.
 * Call only from an authenticated, explicitly opted-in workflow. The controller
 * must store registration and token secrets server-side, bind the attempt to the
 * site/user/session, enforce expiration and atomically consume the attempt.
 */
final class OAuth_Client {
	public const SCOPES = 'generation.create generation.read account.credit.read';
	private Provider_HTTP $http;

	public function __construct( Provider_HTTP $http ) {
		$this->http = $http;
	}

	/** Verify public metadata against the expected provider rather than following arbitrary endpoints. */
	public function discover(): void {
		$resource = Provider_HTTP::json( $this->http->request( 'GET', Provider_HTTP::RESOURCE_METADATA, [ 'Accept' => 'application/json' ] )['body'] );
		$server = Provider_HTTP::json( $this->http->request( 'GET', Provider_HTTP::SERVER_METADATA, [ 'Accept' => 'application/json' ] )['body'] );
		$endpoints = [
			'issuer'                 => Provider_HTTP::ISSUER,
			'authorization_endpoint' => Provider_HTTP::AUTHORIZE,
			'registration_endpoint'  => Provider_HTTP::REGISTER,
			'token_endpoint'         => Provider_HTTP::TOKEN,
			'revocation_endpoint'    => Provider_HTTP::REVOKE,
		];
		foreach ( $endpoints as $key => $value ) {
			if ( $value !== ( $server[ $key ] ?? null ) ) {
				throw new \RuntimeException( 'Unexpected Kling authorization metadata.' );
			}
		}
		if ( Provider_HTTP::RESOURCE !== ( $resource['resource'] ?? null )
			|| ! self::contains( $resource['authorization_servers'] ?? null, Provider_HTTP::ISSUER )
			|| ! self::contains( $resource['bearer_methods_supported'] ?? null, 'header' )
			|| ! self::contains( $server['code_challenge_methods_supported'] ?? null, 'S256' )
			|| ! self::contains( $server['token_endpoint_auth_methods_supported'] ?? null, 'none' )
			|| ! self::contains( $server['grant_types_supported'] ?? null, 'authorization_code' )
			|| ! self::contains( $server['grant_types_supported'] ?? null, 'refresh_token' )
			|| ! self::contains( $server['response_types_supported'] ?? null, 'code' ) ) {
			throw new \RuntimeException( 'Kling OAuth capabilities do not match the required flow.' );
		}
		foreach ( explode( ' ', self::SCOPES ) as $scope ) {
			if ( ! self::contains( $resource['scopes_supported'] ?? null, $scope )
				|| ! self::contains( $server['scopes_supported'] ?? null, $scope ) ) {
				throw new \RuntimeException( 'Required Kling permissions are unavailable.' );
			}
		}
	}

	private static function contains( $array, string $value ): bool {
		return is_array( $array ) && in_array( $value, $array, true );
	}

	private static function validate_redirect( string $uri ): void {
		$parts = parse_url( $uri );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' )
			|| empty( $parts['host'] ) || empty( $parts['path'] ) || isset( $parts['user'] )
			|| isset( $parts['pass'] ) || isset( $parts['fragment'] )
			|| preg_match( '/[\x00-\x20\x7f]/', $uri ) ) {
			throw new \InvalidArgumentException( 'An exact HTTPS callback is required.' );
		}
	}

	/** Register only the trusted server-generated site callback, never an input URL. */
	public function register( string $redirect_uri ): string {
		self::validate_redirect( $redirect_uri );
		$this->discover();
		$data = [
			'client_name'                => 'OpptiAI Image Studio',
			'redirect_uris'              => [ $redirect_uri ],
			'grant_types'                => [ 'authorization_code', 'refresh_token' ],
			'response_types'             => [ 'code' ],
			'token_endpoint_auth_method' => 'none',
			'scope'                      => self::SCOPES,
		];
		$result = Provider_HTTP::json( $this->http->request(
			'POST', Provider_HTTP::REGISTER, [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ], Provider_HTTP::encode( $data )
		)['body'] );
		if ( ! Provider_HTTP::header_value( $result['client_id'] ?? null )
			|| [ $redirect_uri ] !== ( $result['redirect_uris'] ?? null )
			|| 'none' !== ( $result['token_endpoint_auth_method'] ?? null ) ) {
			throw new \RuntimeException( 'Kling returned unexpected registration details.' );
		}
		return $result['client_id'];
	}

	/** Return the URL and server-only attempt data; never send the verifier to the browser. */
	public function begin( string $client_id, string $redirect_uri ): array {
		self::validate_redirect( $redirect_uri );
		if ( ! Provider_HTTP::header_value( $client_id ) ) {
			throw new \InvalidArgumentException( 'Invalid client registration.' );
		}
		$attempt = Contract::oauth_attempt();
		$params = [
			'client_id'             => $client_id,
			'redirect_uri'          => $redirect_uri,
			'response_type'         => 'code',
			'resource'              => Provider_HTTP::RESOURCE,
			'scope'                 => self::SCOPES,
			'state'                 => $attempt['state'],
			'code_challenge'        => $attempt['code_challenge'],
			'code_challenge_method' => 'S256',
		];
		$attempt['url'] = Provider_HTTP::AUTHORIZE . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		return $attempt;
	}

	/** The caller must have atomically consumed the matching user-bound OAuth attempt. */
	public function exchange( string $client_id, string $redirect_uri, string $code, string $expected_state, string $state, string $verifier ): array {
		self::validate_redirect( $redirect_uri );
		if ( ! Contract::state_matches( $expected_state, $state ) || ! Provider_HTTP::header_value( $code )
			|| ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier ) ) {
			throw new \InvalidArgumentException( 'Invalid or expired Kling authorization.' );
		}
		return $this->token_request( $client_id, [
			'grant_type'    => 'authorization_code',
			'redirect_uri'  => $redirect_uri,
			'code'          => $code,
			'code_verifier' => $verifier,
		] );
	}

	/** Serialize refresh operations per user and persist rotated tokens in the caller. */
	public function refresh( string $client_id, string $refresh_token ): array {
		if ( ! Provider_HTTP::header_value( $refresh_token ) ) {
			throw new \InvalidArgumentException( 'Invalid refresh token.' );
		}
		$result = $this->token_request( $client_id, [ 'grant_type' => 'refresh_token', 'refresh_token' => $refresh_token ] );
		$result['refresh_token'] = $result['refresh_token'] ?? $refresh_token;
		return $result;
	}

	private function token_request( string $client_id, array $fields ): array {
		if ( ! Provider_HTTP::header_value( $client_id ) ) {
			throw new \InvalidArgumentException( 'Invalid client registration.' );
		}
		$fields['client_id'] = $client_id;
		$fields['resource'] = Provider_HTTP::RESOURCE;
		$data = Provider_HTTP::json( $this->http->request(
			'POST', Provider_HTTP::TOKEN,
			[ 'Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json' ],
			http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 )
		)['body'] );
		if ( ! Provider_HTTP::header_value( $data['access_token'] ?? null )
			|| ! is_string( $data['token_type'] ?? null ) || 'bearer' !== strtolower( $data['token_type'] )
			|| ! is_int( $data['expires_in'] ?? null ) || $data['expires_in'] < 1 || $data['expires_in'] > 31536000
			|| ( isset( $data['refresh_token'] ) && ! Provider_HTTP::header_value( $data['refresh_token'] ) ) ) {
			throw new \RuntimeException( 'Kling returned an invalid token response.' );
		}
		if ( isset( $data['scope'] ) ) {
			if ( ! is_string( $data['scope'] ) ) {
				throw new \RuntimeException( 'Invalid Kling permissions.' );
			}
			$actual = array_values( array_unique( explode( ' ', trim( $data['scope'] ) ) ) );
			$required = explode( ' ', self::SCOPES );
			sort( $actual );
			sort( $required );
			if ( $actual !== $required ) {
				throw new \RuntimeException( 'Kling permissions do not match the requested permissions.' );
			}
		}
		$result = [
			'access_token' => $data['access_token'],
			'expires_in'   => $data['expires_in'],
		];
		if ( isset( $data['refresh_token'] ) ) {
			$result['refresh_token'] = $data['refresh_token'];
		}
		return $result;
	}

	public function revoke( string $client_id, string $token, string $hint = 'refresh_token' ): void {
		if ( ! Provider_HTTP::header_value( $client_id ) || ! Provider_HTTP::header_value( $token )
			|| ! in_array( $hint, [ 'refresh_token', 'access_token' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid revocation request.' );
		}
		$this->http->request( 'POST', Provider_HTTP::REVOKE, [ 'Content-Type' => 'application/x-www-form-urlencoded' ], http_build_query(
			[ 'client_id' => $client_id, 'token' => $token, 'token_type_hint' => $hint ], '', '&', PHP_QUERY_RFC3986
		) );
	}
}
