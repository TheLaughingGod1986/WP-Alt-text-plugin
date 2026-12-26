<?php
declare(strict_types=1);

use BeepBeepAI\AltTextGenerator\Credit_Reset;
use PHPUnit\Framework\TestCase;

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-credit-reset.php';

final class CreditResetTest extends TestCase {
	public function test_unknown_expired_and_untrusted_dates_do_not_create_reminders(): void {
		$now = strtotime( '2026-12-26T12:00:00Z' );
		foreach ( array( null, array(), 123, '', '2027-01-01', '2027-01-01T00:00:00', '2027-02-29T00:00:00Z', '2027-01-01T24:01:00Z', '2026-12-26T12:00:00Z', '2026-12-01T00:00:00Z', "2027-01-01T00:00:00Z\r\nURL:test" ) as $raw ) {
			$this->assertNull( Credit_Reset::from_usage( array( 'confirmed_reset_at' => $raw ), $now ) );
		}
		$this->assertNull( Credit_Reset::from_usage( array( 'reset_timestamp' => $now + 600, 'reset_date' => '2027-01-01T00:00:00Z' ), $now ) );
	}

	public function test_shared_wallet_uses_one_private_utc_reminder(): void {
		$now   = strtotime( '2026-12-26T12:00:00Z' );
		$usage = array( 'confirmed_reset_at' => '2026-12-31T22:00:00.000-02:00', 'email' => 'private@example.test' );
		$reset = Credit_Reset::from_usage( $usage, $now );
		$this->assertSame( strtotime( '2027-01-01T00:00:00Z' ), $reset['timestamp'] );
		$this->assertStringContainsString( "UID:credits-20270101T000000Z@oppti.dev\r\n", $reset['calendar'] );
		$this->assertStringContainsString( "DTSTART:20270101T090000Z\r\n", $reset['calendar'] );
		foreach ( array( 'example', 'RRULE', 'ATTENDEE', 'ORGANIZER', 'URL:' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $reset['calendar'] );
		}
		$this->assertNull( Credit_Reset::from_usage( $usage + array( 'is_trial' => true ), $now ) );
		$this->assertNull( Credit_Reset::from_usage( $usage + array( 'auth_state' => 'anonymous' ), $now ) );
	}

	public function test_late_reset_never_triggers_an_early_alarm(): void {
		$reset = Credit_Reset::from_usage( array( 'confirmed_reset_at' => '2027-01-07T18:27:53.123456Z' ), strtotime( '2026-12-26T12:00:00Z' ) );
		$this->assertStringContainsString( 'DTSTART:20270107T182754Z', $reset['calendar'] );
	}
}
