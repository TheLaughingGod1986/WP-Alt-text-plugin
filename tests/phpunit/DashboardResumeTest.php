<?php
/**
 * The next pass respects the remaining shared credits and existing bulk limit.
 */
declare(strict_types=1);

use BeepBeepAI\AltTextGenerator\Dashboard_Resume;
use PHPUnit\Framework\TestCase;

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-dashboard-resume.php';
require_once __DIR__ . '/stubs-template-snippets.php';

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

	/**
	 * Exercise the actual template's CTA selection with the existing WP snippet stubs.
	 */
	private function dashboard_actions( int $missing, int $review, $remaining, string $source ): array {
		$template = Bbai_Template_Snippet::src( 'admin/partials/dashboard-logged-in-page.php' );
		$from = strpos( $template, '$bbai_daily_resume_note =' );
		$to = strpos( $template, '$bbai_daily_rescan =' );
		$this->assertNotFalse( $from );
		$this->assertNotFalse( $to );
		$resume = Dashboard_Resume::for_missing( $missing, $remaining, $source );
		return Bbai_Template_Snippet::run(
			[ substr( $template, $from, $to - $from ) ],
			[
				'bbai_daily_resume'             => $resume,
				'bbai_daily_can_generate'       => $resume['batch'] > 0,
				'bbai_daily_complete'           => 0 === $missing && 0 === $review,
				'bbai_daily_missing'            => $missing,
				'bbai_daily_review'             => $review,
				'bbai_daily_upload_url'         => '/upload.php',
				'bbai_daily_missing_library_url' => '/library?status=missing',
				'bbai_daily_review_library_url'  => '/library?status=weak',
				'bbai_needs_review_library_url'   => '/library?status=weak',
				'bbai_daily_library_url'        => '/library',
				'bbai_daily_status_library_url' => '/library',
			]
		);
	}

	public function test_template_renders_bounded_generation_and_credit_free_edits(): void {
		$out = $this->dashboard_actions( 30, 3, 5, 'remote_usage' );
		$this->assertSame( 'Generate ALT text for up to 5 images', $out['bbai_daily_primary']['label'] );
		$this->assertSame( 5, $out['bbai_daily_primary']['bulk_limit'] );
		$this->assertSame( 'generate-missing', $out['bbai_daily_primary']['action'] );
		$this->assertSame( 'navigate', $out['bbai_daily_secondary']['action'] );
		$this->assertSame( '/library?status=missing', $out['bbai_daily_secondary']['href'] );
	}

	public function test_template_preserves_manual_and_review_paths_when_out_of_credits(): void {
		$out = $this->dashboard_actions( 30, 3, 0, 'remote_usage' );
		$this->assertSame( 'Edit missing ALT text', $out['bbai_daily_primary']['label'] );
		$this->assertSame( 'navigate', $out['bbai_daily_primary']['action'] );
		$this->assertSame( '/library?status=missing', $out['bbai_daily_primary']['href'] );
		$this->assertArrayNotHasKey( 'bbai_action', $out['bbai_daily_primary'] );
		$this->assertArrayNotHasKey( 'bulk_limit', $out['bbai_daily_primary'] );
		$this->assertSame( '/library?status=weak', $out['bbai_daily_secondary']['href'] );

		$unknown = $this->dashboard_actions( 30, 0, 0, 'local_snapshot' );
		$this->assertSame( 'navigate', $unknown['bbai_daily_primary']['action'] );
		$this->assertStringContainsString( 'could not be confirmed', $unknown['bbai_daily_resume_note'] );
		$this->assertSame( '/library', $unknown['bbai_daily_secondary']['href'] );
	}

	public function test_template_uses_non_numeric_label_for_estimates_and_keeps_review_flow(): void {
		$out = $this->dashboard_actions( 30, 3, 25, 'local_snapshot' );
		$this->assertSame( 'Generate next batch', $out['bbai_daily_primary']['label'] );
		$this->assertSame( 25, $out['bbai_daily_primary']['bulk_limit'] );
		$review = $this->dashboard_actions( 0, 3, 0, 'remote_usage' );
		$this->assertSame( 'Review 3 images', $review['bbai_daily_primary']['label'] );
		$this->assertSame( 'navigate', $review['bbai_daily_primary']['action'] );
		$this->assertSame( '/library?status=weak', $review['bbai_daily_primary']['href'] );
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
