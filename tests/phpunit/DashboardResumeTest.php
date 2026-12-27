<?php
/**
 * The next pass respects the remaining shared credits and existing bulk limit.
 */
declare(strict_types=1);

use BeepBeepAI\AltTextGenerator\Dashboard_Resume;
use PHPUnit\Framework\TestCase;

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-dashboard-resume.php';

final class DashboardResumeTest extends TestCase {

	public function test_partial_credits_leave_unfinished_images_for_next_visit(): void {
		$this->assertSame(
			[ 'mode' => 'generate', 'batch' => 5, 'deferred' => 25 ],
			Dashboard_Resume::for_missing( 30, 5, 'remote_usage' )
		);
		// A later visit uses the current missing count, not the original batch.
		$this->assertSame(
			[ 'mode' => 'generate', 'batch' => 25, 'deferred' => 0 ],
			Dashboard_Resume::for_missing( 25, 50, 'remote_usage' )
		);
	}

	public function test_batch_is_bounded_by_missing_count_and_existing_bulk_cap(): void {
		$this->assertSame(
			[ 'mode' => 'generate', 'batch' => 1, 'deferred' => 0 ],
			Dashboard_Resume::for_missing( 1, 50, 'remote_usage' )
		);
		$this->assertSame(
			[ 'mode' => 'generate', 'batch' => 500, 'deferred' => 300 ],
			Dashboard_Resume::for_missing( 800, 1000, 'remote_usage' )
		);
	}

	public function test_exhausted_credits_do_not_offer_generation(): void {
		$this->assertSame(
			[ 'mode' => 'manual', 'batch' => 0, 'deferred' => 30 ],
			Dashboard_Resume::for_missing( 30, 0, 'remote_usage' )
		);
		$this->assertSame(
			[ 'mode' => 'manual', 'batch' => 0, 'deferred' => 30 ],
			Dashboard_Resume::for_missing( 30, -1, 'remote_usage' )
		);
	}

	public function test_unconfirmed_credit_snapshot_does_not_promise_generation(): void {
		foreach ( [ [ null, '' ], [ 'unknown', 'remote_usage' ], [ 0, 'local_snapshot' ], [ 0, 'local_generation_history' ] ] as $input ) {
			$this->assertSame(
				[ 'mode' => 'unknown', 'batch' => 0, 'deferred' => 30 ],
				Dashboard_Resume::for_missing( 30, $input[0], $input[1] )
			);
		}
	}

	public function test_positive_local_fallback_keeps_generation_available_without_promising_a_count(): void {
		$this->assertSame(
			[ 'mode' => 'estimate', 'batch' => 25, 'deferred' => 5 ],
			Dashboard_Resume::for_missing( 30, 25, 'local_snapshot' )
		);
		$this->assertSame(
			[ 'mode' => 'estimate', 'batch' => 5, 'deferred' => 25 ],
			Dashboard_Resume::for_missing( 30, 5, '' )
		);
	}

	public function test_no_missing_images_does_not_offer_generation(): void {
		$this->assertSame(
			[ 'mode' => 'none', 'batch' => 0, 'deferred' => 0 ],
			Dashboard_Resume::for_missing( 0, 0, 'remote_usage' )
		);
	}

	public function test_dashboard_wires_batch_bound_and_manual_navigation(): void {
		$template = file_get_contents( BEEPBEEP_AI_PLUGIN_DIR . 'admin/partials/dashboard-logged-in-page.php' );
		$this->assertStringContainsString( 'Dashboard_Resume::for_missing(', $template );
		$this->assertStringContainsString( "'bulk_limit'  => \$bbai_daily_resume['batch']", $template );
		$this->assertStringContainsString( 'data-bbai-bulk-limit=', $template );
		$this->assertStringContainsString( "if ( \$bbai_daily_missing > 0 && ! \$bbai_daily_can_generate )", $template );
		$this->assertStringContainsString( "'href'   => \$bbai_daily_missing_library_url,\n\t\t'action' => 'navigate',", $template );
		$this->assertStringNotContainsString( 'Clear the queue in one focused pass.', $template );
	}
}
