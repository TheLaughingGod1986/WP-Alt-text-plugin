<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** A single site/user row. Implementations must compare and replace atomically. */
interface Connection_Row {
	public function read(): ?string;
	public function replace( ?string $expected, string $next ): bool;
}

/** Internal storage only. No WordPress option API or object cache reads of this row. */
final class WP_Connection_Row implements Connection_Row {
	private \wpdb $db;
	private string $table;
	private string $name;

	public function __construct( \wpdb $db, int $user_id ) {
		if ( $user_id < 1 ) {
			throw new \InvalidArgumentException( 'Authentication is required.' );
		}
		$this->db = $db;
		$this->table = $db->options;
		$this->name = 'bbai_kling_connection_v1_' . $user_id;
	}

	public function read(): ?string {
		$value = $this->db->get_var( $this->db->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s', $this->table, $this->name
		) );
		if ( '' !== $this->db->last_error ) {
			throw new \RuntimeException( 'Kling connection storage is unavailable.' );
		}
		return null === $value ? null : (string) $value;
	}

	public function replace( ?string $expected, string $next ): bool {
		// The unique option_name index arbitrates simultaneous first writes.
		// Duplicate keys are a no-op, never an overwrite.
		$sql = null === $expected
			? $this->db->prepare(
				"INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$this->table, $this->name, $next
			)
			: $this->db->prepare(
				"UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = BINARY %s",
				$this->table, $next, $this->name, $expected
			);
		$result = $this->db->query( $sql );
		if ( false === $result ) {
			throw new \RuntimeException( 'Kling connection storage is unavailable.' );
		}
		return 1 === $result;
	}
}

/** Authenticated encryption with independent site/user context and fresh nonces. */
final class Connection_Store {
	private Connection_Row $row;
	private string $key;
	private string $session_key;

	public function __construct( Connection_Row $row, string $master_key, string $site_context, int $user_id ) {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) || strlen( $master_key ) !== 32
			|| '' === $site_context || $user_id < 1 ) {
			throw new \RuntimeException( 'Secure Kling connection storage is unavailable.' );
		}
		$context = hash( 'sha256', $site_context ) . ':' . $user_id;
		$this->row = $row;
		$this->key = hash_hmac( 'sha256', 'opptiai/kling/connection/v1:' . $context, $master_key, true );
		$this->session_key = hash_hmac( 'sha256', 'opptiai/kling/session/v1:' . $context, $master_key, true );
	}

	/** The key is supplied by the site operator, never generated into the database. */
	public static function for_current_user(): self {
		global $wpdb;
		$user_id = get_current_user_id();
		if ( $user_id < 1 || ! current_user_can( 'manage_options' ) || ! is_ssl()
			|| ! defined( 'BBAI_KLING_STORAGE_KEY' ) || ! is_string( BBAI_KLING_STORAGE_KEY ) ) {
			throw new \RuntimeException( 'Secure Kling connection storage is unavailable.' );
		}
		$key = base64_decode( BBAI_KLING_STORAGE_KEY, true );
		if ( false === $key ) {
			throw new \RuntimeException( 'Secure Kling connection storage is unavailable.' );
		}
		return new self(
			new WP_Connection_Row( $wpdb, $user_id ),
			$key,
			$wpdb->options . ':' . get_current_blog_id(),
			$user_id
		);
	}

	public function session_binding( string $session_token ): string {
		if ( '' === $session_token ) {
			throw new \InvalidArgumentException( 'A logged-in session is required.' );
		}
		return hash_hmac( 'sha256', $session_token, $this->session_key );
	}

	/** The opaque revision is used for compare-and-swap, not exposed to a browser. */
	public function snapshot(): array {
		$raw = $this->row->read();
		if ( null === $raw ) {
			return [ 'revision' => null, 'record' => [ 'status' => 'disconnected' ] ];
		}
		if ( 0 !== strpos( $raw, 'v1:' ) || strlen( $raw ) > 65536 ) {
			throw new \RuntimeException( 'Kling connection could not be decrypted.' );
		}
		$bytes = base64_decode( substr( $raw, 3 ), true );
		if ( false === $bytes || strlen( $bytes ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			throw new \RuntimeException( 'Kling connection could not be decrypted.' );
		}
		$plaintext = sodium_crypto_secretbox_open(
			substr( $bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$this->key
		);
		$record = false === $plaintext ? null : json_decode( $plaintext, true, 16 );
		if ( ! is_array( $record ) || ! in_array( $record['status'] ?? null, [
			'disconnected', 'registering', 'pending', 'exchanging', 'connected', 'refreshing', 'disconnecting', 'reconnect_required',
		], true ) ) {
			throw new \RuntimeException( 'Kling connection could not be decrypted.' );
		}
		return [ 'revision' => $raw, 'record' => $record ];
	}

	public function commit( array $snapshot, array $record ): array {
		$json = json_encode( $record, JSON_UNESCAPED_SLASHES );
		if ( false === $json || strlen( $json ) > 47000 ) {
			throw new \RuntimeException( 'Kling connection could not be stored.' );
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$raw = 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $json, $nonce, $this->key ) );
		if ( ! $this->row->replace( $snapshot['revision'], $raw ) ) {
			throw new \RuntimeException( 'Kling connection changed; reload before continuing.' );
		}
		return [ 'revision' => $raw, 'record' => $record ];
	}
}
