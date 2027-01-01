<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Experimental helpers for the opt-in Kling image workflow.
 * Not registered in WordPress; no external requests or credential storage.
 */
final class Contract {
	private static function base64url( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	/** Generate independent, unpredictable state and S256 PKCE values. */
	public static function oauth_attempt(): array {
		$verifier = self::base64url( random_bytes( 32 ) );
		return [
			'state'          => self::base64url( random_bytes( 32 ) ),
			'code_verifier'  => $verifier,
			'code_challenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
			'method'         => 'S256',
		];
	}

	/** The caller must also bind state to the current user, site and expiry, and consume it atomically. */
	public static function state_matches( string $expected, string $actual ): bool {
		return '' !== $expected && '' !== $actual && hash_equals( $expected, $actual );
	}

	public static function trace_id(): string {
		$time = str_pad( dechex( (int) floor( microtime( true ) * 1000 ) ), 12, '0', STR_PAD_LEFT );
		$random = bin2hex( random_bytes( 10 ) );
		return substr( $time, 0, 8 ) . '-' . substr( $time, 8, 4 )
			. '-7' . substr( $random, 0, 3 )
			. '-' . dechex( 8 | ( hexdec( $random[3] ) & 3 ) ) . substr( $random, 4, 3 )
			. '-' . substr( $random, 7, 12 );
	}

	private static function validate_trace( string $trace ): void {
		if ( ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $trace ) ) {
			throw new \InvalidArgumentException( 'Invalid task trace.' );
		}
	}

	/**
	 * Build a request only after capability discovery and an explicit user action.
	 * $models, $declared, and $required must be obtained from the current provider schema.
	 * Enum and conditional constraints must be checked against that schema by the caller.
	 */
	public static function generation_arguments(
		string $model, array $values, array $models, array $declared, array $required,
		string $rationale, string $trace
	): array {
		self::validate_trace( $trace );
		if ( '' === trim( $model ) || ! in_array( $model, $models, true ) || '' === trim( $rationale ) ) {
			throw new \InvalidArgumentException( 'Model or rationale is not valid.' );
		}
		foreach ( $required as $name ) {
			if ( ! array_key_exists( $name, $values ) ) {
				throw new \InvalidArgumentException( 'Required argument missing.' );
			}
		}
		$args = [];
		foreach ( $values as $name => $value ) {
			if ( ! is_string( $name ) || ! in_array( $name, $declared, true ) || ! is_string( $value ) ) {
				throw new \InvalidArgumentException( 'Undeclared or invalid argument.' );
			}
			if ( 'prompt' === $name && '' === trim( $value ) ) {
				throw new \InvalidArgumentException( 'Prompt is empty.' );
			}
			$args[] = [ 'name' => $name, 'value' => $value ];
		}
		return [ 'model' => $model, 'arguments' => $args, 'rationale' => $rationale, 'taskTraceId' => $trace ];
	}

	public static function poll_arguments( string $generation_id, string $trace ): array {
		self::validate_trace( $trace );
		if ( '' === trim( $generation_id ) || strlen( $generation_id ) > 256 ) {
			throw new \InvalidArgumentException( 'Missing or invalid generation ID.' );
		}
		return [ 'generationId' => $generation_id, 'taskTraceId' => $trace ];
	}

	/** Never retry a submission after any dispatch, including ambiguous transport failures. */
	public static function may_submit( string $state, bool $confirmed, bool $credits_verified ): bool {
		return 'new' === $state && $confirmed && $credits_verified;
	}

	/** HTTPS only, exact configured asset hosts, no user info or nonstandard port. */
	public static function allowed_asset_url( string $url, array $allowed_hosts ): bool {
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' )
			|| isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['fragment'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] )
			|| empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return false;
		}
		return in_array( strtolower( $parts['host'] ), $allowed_hosts, true );
	}
}
