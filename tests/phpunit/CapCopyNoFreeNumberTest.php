<?php
/**
 * 4.6.147 copy (Marketing, Chief-approved): "free" no longer sits next to a
 * number in the dashboard cap note and the limit-reached reset line, in the
 * PHP template, the JS source and the shipped .min.js.
 */
declare(strict_types=1);

namespace {
	use PHPUnit\Framework\TestCase;

	final class CapCopyNoFreeNumberTest extends TestCase {
		private function src( string $rel ): string {
			return (string) file_get_contents( BEEPBEEP_AI_PLUGIN_DIR . $rel );
		}

		public function test_dashboard_cap_note(): void {
			foreach ( array( 'admin/partials/dashboard-logged-in-page.php', 'assets/js/bbai-admin.js', 'assets/js/bbai-admin.min.js' ) as $rel ) {
				$s = $this->src( $rel );
				// The dashboard knows the monthly balance. A daily error can lack that balance.
				$expected = 'admin/partials/dashboard-logged-in-page.php' === $rel
					? 'You’ve used your monthly credits. You can still review and edit ALT text manually.'
					: 'You’ve reached a generation limit. You can still review and edit ALT text manually.';
				$this->assertStringContainsString( $expected, $s, $rel );
				$this->assertStringNotContainsString( 'used all 25 generations', $s, $rel );
				$this->assertStringNotContainsString( '5 generations a day, out of your 25 credits', $s, $rel );
				$this->assertStringNotContainsString( '25 free generations', $s, $rel );
				$this->assertStringNotContainsString( 'generations a month on your current plan', $s, $rel );
				$this->assertStringNotContainsString( 'wait for the monthly reset', $s, $rel );
				$this->assertStringNotContainsString( 'Upgrade for more, or wait', $s, $rel );
				$this->assertStringNotContainsString( 'wait for your credits to refill', $s, $rel );
			}
		}

		public function test_limit_reached_reset_line(): void {
			foreach ( array( 'assets/js/bbai-admin.js', 'assets/js/bbai-admin.min.js' ) as $rel ) {
				$s = $this->src( $rel );
				$this->assertStringContainsString( 'Your next %d credits will be available at the next monthly reset.', $s, $rel );
				$this->assertStringNotContainsString( 'free credits will be available', $s, $rel );
				$this->assertStringNotContainsString( 'free credits should be available', $s, $rel );
				$this->assertStringNotContainsString( 'next %d free credits', $s, $rel );
			}
		}
	}
}
