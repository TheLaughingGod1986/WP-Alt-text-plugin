<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Fixed-origin, bounded transport; never follows redirects or logs provider responses. */
final class Provider_HTTP {
	public const RESOURCE = 'https://kling.ai/mcp/plugin';
	public const ISSUER = 'https://kling.ai/auth';
	public const RESOURCE_METADATA = 'https://kling.ai/.well-known/oauth-protected-resource/mcp/plugin';
	public const SERVER_METADATA = 'https://kling.ai/auth/.well-known/oauth-authorization-server';
	public const AUTHORIZE = 'https://kling.ai/auth/authorize';
	public const REGISTER = 'https://kling.ai/auth/register';
	public const TOKEN = 'https://kling.ai/auth/token';
	public const REVOKE = 'https://kling.ai/auth/revoke';
	private const MAX_BODY = 2 * 1024 * 1024;

	/**
	 * Transport injection is for isolated tests. Responses use status/body/headers fields.
	 * The production adapter always uses WordPress safe HTTP and verified TLS.
	 */
	private \Closure $transport;

	public function __construct( ?callable $transport = null ) {
		$this->transport = $transport ? \Closure::fromCallable( $transport ) : static function ( string $url, array $args ): array {
			$response = wp_safe_remote_request( $url, $args );
			if ( is_wp_error( $response ) ) {
				throw new \RuntimeException( 'Kling request could not be completed.' );
			}
			return [
				'status'  => (int) wp_remote_retrieve_response_code( $response ),
				'body'    => (string) wp_remote_retrieve_body( $response ),
				'headers' => [
					'content-type'   => wp_remote_retrieve_header( $response, 'content-type' ),
					'mcp-session-id' => wp_remote_retrieve_header( $response, 'mcp-session-id' ),
				],
			];
		};
	}

	public function request( string $method, string $url, array $headers = [], ?string $body = null ): array {
		$allowed = [
			'GET'  => [ self::RESOURCE_METADATA, self::SERVER_METADATA ],
			'POST' => [ self::REGISTER, self::TOKEN, self::REVOKE, self::RESOURCE ],
		];
		if ( ! in_array( $url, $allowed[ $method ] ?? [], true ) ) {
			throw new \InvalidArgumentException( 'Unexpected Kling endpoint.' );
		}
		$args = [
			'method'              => $method,
			'timeout'             => 25,
			'redirection'         => 0,
			'sslverify'           => true,
			'reject_unsafe_urls'  => true,
			'limit_response_size' => self::MAX_BODY + 1,
			'headers'             => $headers,
			'cookies'             => [],
		];
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		try {
			$response = ( $this->transport )( $url, $args );
		} catch ( \Throwable $e ) {
			// Do not include previous exceptions, URL queries, response text or token data.
			throw new \RuntimeException( 'Kling request could not be completed.' );
		}
		if ( ! is_array( $response ) || ! is_int( $response['status'] ?? null )
			|| ! is_string( $response['body'] ?? null ) || ! is_array( $response['headers'] ?? null )
			|| strlen( $response['body'] ) > self::MAX_BODY ) {
			throw new \RuntimeException( 'Kling response is invalid or too large.' );
		}
		if ( $response['status'] < 200 || $response['status'] >= 300 ) {
			throw new \RuntimeException( 'Kling request failed (HTTP ' . $response['status'] . ').', $response['status'] );
		}
		return $response;
	}

	public static function json( string $body ): array {
		$data = json_decode( $body, true, 64 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			throw new \RuntimeException( 'Invalid Kling JSON response.' );
		}
		return $data;
	}

	public static function encode( array $data ): string {
		$result = json_encode( $data, JSON_UNESCAPED_SLASHES );
		if ( false === $result ) {
			throw new \InvalidArgumentException( 'Unable to encode request.' );
		}
		return $result;
	}

	/** Validate opaque values used in HTTP headers (including bearer and session IDs). */
	public static function header_value( $value ): bool {
		return is_string( $value ) && strlen( $value ) <= 16384
			&& 1 === preg_match( '/^[\x21-\x7e]+$/D', $value );
	}
}
