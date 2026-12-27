<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-provider-http.php';
require_once __DIR__ . '/class-contract.php';

/**
 * Limited experimental read-only client for the 2025 handshake-based MCP protocol.
 * No generation submission, automatic retry, stream resume, elicitation or callback handling.
 * Actual provider version and response schema must be verified before enabling.
 */
final class MCP_Client {
	private const VERSIONS = [ '2025-11-25', '2025-06-18', '2025-03-26' ];
	private Provider_HTTP $http;
	private string $token;
	private ?string $version = null;
	private ?string $session = null;
	private int $id = 0;
	private bool $ready = false;

	public function __construct( Provider_HTTP $http, string $access_token ) {
		if ( ! Provider_HTTP::header_value( $access_token ) ) {
			throw new \InvalidArgumentException( 'Invalid Kling access token.' );
		}
		$this->http = $http;
		$this->token = $access_token;
	}

	public function initialize(): void {
		if ( $this->ready || null !== $this->version ) {
			throw new \LogicException( 'Use a new MCP client for a new session.' );
		}
		$result = $this->rpc( 'initialize', [
			'protocolVersion' => self::VERSIONS[0],
			'capabilities'    => (object) [],
			'clientInfo'      => [ 'name' => 'OpptiAI Image Studio QA', 'version' => '0.1.0' ],
		] );
		if ( ! in_array( $result['protocolVersion'] ?? null, self::VERSIONS, true ) ) {
			throw new \RuntimeException( 'Unsupported Kling protocol version.' );
		}
		$this->version = $result['protocolVersion'];
		$response = $this->http->request( 'POST', Provider_HTTP::RESOURCE, $this->headers(), Provider_HTTP::encode(
			[ 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ]
		) );
		if ( 202 !== $response['status'] || '' !== trim( $response['body'] ) ) {
			throw new \RuntimeException( 'Kling did not acknowledge initialization.' );
		}
		$this->ready = true;
	}

	public function tools( ?string $cursor = null ): array {
		$this->assert_ready();
		if ( null !== $cursor && ! Provider_HTTP::header_value( $cursor ) ) {
			throw new \InvalidArgumentException( 'Invalid discovery cursor.' );
		}
		return $this->rpc( 'tools/list', null === $cursor ? [] : [ 'cursor' => $cursor ] );
	}

	/** Deliberately allow only discovery, balance and task status operations. */
	public function read_tool( string $name, array $arguments = [] ): array {
		$this->assert_ready();
		if ( in_array( $name, [ 'who_am_i', 'query_membership_and_credits' ], true ) ) {
			if ( [] !== $arguments ) {
				throw new \InvalidArgumentException( 'Unexpected discovery arguments.' );
			}
		} elseif ( 'query_tasks' === $name ) {
			if ( 2 !== count( $arguments ) || ! is_string( $arguments['generationId'] ?? null )
				|| ! is_string( $arguments['taskTraceId'] ?? null ) ) {
				throw new \InvalidArgumentException( 'Invalid task query.' );
			}
			$arguments = Contract::poll_arguments( $arguments['generationId'], $arguments['taskTraceId'] );
		} else {
			throw new \InvalidArgumentException( 'This client only permits read-only Kling tools.' );
		}
		$result = $this->rpc( 'tools/call', [ 'name' => $name, 'arguments' => (object) $arguments ] );
		if ( ! empty( $result['isError'] ) ) {
			throw new \RuntimeException( 'Kling tool returned an error.' );
		}
		return $result;
	}

	private function assert_ready(): void {
		if ( ! $this->ready ) {
			throw new \LogicException( 'Initialize the Kling connection first.' );
		}
	}

	private function headers(): array {
		$headers = [
			'Authorization' => 'Bearer ' . $this->token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json, text/event-stream',
		];
		if ( null !== $this->version ) {
			$headers['MCP-Protocol-Version'] = $this->version;
		}
		if ( null !== $this->session ) {
			$headers['Mcp-Session-Id'] = $this->session;
		}
		return $headers;
	}

	private function rpc( string $method, array $params ): array {
		$id = ++$this->id;
		$response = $this->http->request( 'POST', Provider_HTTP::RESOURCE, $this->headers(), Provider_HTTP::encode( [
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => $method,
			'params'  => (object) $params,
		] ) );
		$session = $response['headers']['mcp-session-id'] ?? '';
		if ( '' !== $session ) {
			if ( ! Provider_HTTP::header_value( $session ) || ( null !== $this->session && $session !== $this->session ) ) {
				throw new \RuntimeException( 'Unexpected Kling session identifier.' );
			}
			if ( 'initialize' !== $method && null === $this->session ) {
				throw new \RuntimeException( 'Unexpected new Kling session.' );
			}
			$this->session = $session;
		}
		$type = $response['headers']['content-type'] ?? '';
		if ( ! is_string( $type ) ) {
			throw new \RuntimeException( 'Invalid Kling response type.' );
		}
		$type = strtolower( trim( explode( ';', $type )[0] ) );
		if ( 'application/json' === $type ) {
			$message = Provider_HTTP::json( $response['body'] );
		} elseif ( 'text/event-stream' === $type ) {
			$message = self::event_response( $response['body'], $id );
		} else {
			throw new \RuntimeException( 'Unexpected Kling response type.' );
		}
		if ( '2.0' !== ( $message['jsonrpc'] ?? null ) || $id !== ( $message['id'] ?? null )
			|| isset( $message['error'] ) || ! is_array( $message['result'] ?? null ) ) {
			throw new \RuntimeException( 'Kling RPC response is invalid or failed.' );
		}
		return $message['result'];
	}

	/** Parse complete SSE events only; do not replay a request on an interrupted stream. */
	private static function event_response( string $body, int $id ): array {
		$body = str_replace( [ "\r\n", "\r" ], "\n", $body );
		$events = explode( "\n\n", $body );
		array_pop( $events ); // An unterminated event is incomplete.
		foreach ( $events as $event ) {
			$lines = [];
			foreach ( explode( "\n", $event ) as $line ) {
				if ( 0 === strpos( $line, 'data:' ) ) {
					$data = substr( $line, 5 );
					$lines[] = 0 === strpos( $data, ' ' ) ? substr( $data, 1 ) : $data;
				}
			}
			if ( [] === $lines || '' === trim( implode( "\n", $lines ) ) ) {
				continue;
			}
			$message = Provider_HTTP::json( implode( "\n", $lines ) );
			// Server requests need an interaction this limited client cannot perform.
			if ( isset( $message['method'], $message['id'] ) ) {
				throw new \RuntimeException( 'Unsupported server interaction.' );
			}
			if ( $id === ( $message['id'] ?? null ) ) {
				return $message;
			}
		}
		throw new \RuntimeException( 'Kling stream ended before a complete response.' );
	}
}
