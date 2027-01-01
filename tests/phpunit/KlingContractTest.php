<?php
declare(strict_types=1);

use BeepBeepAI\AltText\Integrations\Kling\Contract;
use PHPUnit\Framework\TestCase;

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/integrations/kling/class-contract.php';

final class KlingContractTest extends TestCase {
	public function test_pkce_and_state(): void {
		$a = Contract::oauth_attempt();
		$b = Contract::oauth_attempt();
		$this->assertNotSame( $a['state'], $b['state'] );
		$this->assertNotSame( $a['code_verifier'], $b['code_verifier'] );
		$this->assertSame( 'S256', $a['method'] );
		$this->assertSame( rtrim( strtr( base64_encode( hash( 'sha256', $a['code_verifier'], true ) ), '+/', '-_' ), '=' ), $a['code_challenge'] );
		$this->assertTrue( Contract::state_matches( $a['state'], $a['state'] ) );
		$this->assertFalse( Contract::state_matches( $a['state'], $b['state'] ) );
		$this->assertFalse( Contract::state_matches( '', '' ) );
	}

	public function test_request_and_poll_reuse_trace(): void {
		$trace = Contract::trace_id();
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{8}-[a-f0-9]{4}-7[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $trace );
		$this->assertNotSame( $trace, Contract::trace_id() );
		$out = Contract::generation_arguments( 'fixture-model', [ 'prompt' => 'A blue vase', 'count' => '1' ], [ 'fixture-model' ], [ 'prompt', 'count' ], [ 'prompt' ], 'One test image', $trace );
		$this->assertSame( [ [ 'name' => 'prompt', 'value' => 'A blue vase' ], [ 'name' => 'count', 'value' => '1' ] ], $out['arguments'] );
		$this->assertSame( $trace, $out['taskTraceId'] );
		$this->assertSame( [ 'generationId' => 'fixture-task', 'taskTraceId' => $trace ], Contract::poll_arguments( 'fixture-task', $trace ) );
	}

	public function test_invalid_model_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		Contract::generation_arguments( 'unknown', [], [ 'known' ], [], [], 'test', Contract::trace_id() );
	}

	public function test_undeclared_argument_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		Contract::generation_arguments( 'known', [ 'unexpected' => '1' ], [ 'known' ], [ 'prompt' ], [], 'test', Contract::trace_id() );
	}

	public function test_missing_required_argument_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		Contract::generation_arguments( 'known', [], [ 'known' ], [ 'prompt' ], [ 'prompt' ], 'test', Contract::trace_id() );
	}

	public function test_invalid_poll_trace_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		Contract::poll_arguments( 'fixture', 'invalid' );
	}

	public function test_no_automatic_resubmission(): void {
		$this->assertTrue( Contract::may_submit( 'new', true, true ) );
		$this->assertFalse( Contract::may_submit( 'new', false, true ) );
		$this->assertFalse( Contract::may_submit( 'new', true, false ) );
		foreach ( [ 'dispatching', 'unknown', 'accepted', 'pending', 'failed', 'completed' ] as $state ) {
			$this->assertFalse( Contract::may_submit( $state, true, true ) );
		}
	}

	public function test_asset_host_policy(): void {
		$hosts = [ 'assets.example.invalid' ];
		$this->assertTrue( Contract::allowed_asset_url( 'https://assets.example.invalid/file.png?signature=fixture', $hosts ) );
		foreach ( [
			'http://assets.example.invalid/file.png',
			'https://assets.example.invalid.evil.invalid/file.png',
			'https://evil.invalid@assets.example.invalid/file.png',
			'https://assets.example.invalid:444/file.png',
			'https://127.0.0.1/file.png',
			'https://assets.example.invalid/file.png#fragment',
		] as $url ) {
			$this->assertFalse( Contract::allowed_asset_url( $url, $hosts ) );
		}
		$this->assertFalse( Contract::allowed_asset_url( 'https://assets.example.invalid/file.png', [] ) );
	}
}
