<?php
/**
 * First-value usage analytics opt-in prompt: when it asks, when it must not,
 * the two-impression cap, and the hand-off with the other asks.
 */
declare(strict_types=1);

namespace {
	use BeepBeepAI\AltTextGenerator\BBAI_Review_Prompt as RP;
	use BeepBeepAI\AltTextGenerator\BBAI_Telemetry;
	use BeepBeepAI\AltTextGenerator\BBAI_Usage_Analytics_Prompt as UAP;
	use PHPUnit\Framework\TestCase;

	#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
	final class UsageAnalyticsPromptTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();
			require_once __DIR__ . '/stubs-usage-analytics-prompt.php';
			require_once __DIR__ . '/stubs-telemetry-capture.php';
			require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-bbai-telemetry.php';
			require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-bbai-first-run.php';
			require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-bbai-review-prompt.php';
			require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-bbai-usage-analytics-prompt.php';

			$_GET  = array( 'page' => 'bbai-library' );
			$_POST = array();
			$GLOBALS['bbai_test_remote_posts'] = array();
			$GLOBALS['fr']['is_admin'] = true;
			$GLOBALS['fr']['caps']     = array( 'manage_options' => true );
			$GLOBALS['fr']['user_meta'] = array();

			foreach ( array(
				RP::FIRST_SUCCESS_OPTION,
				UAP::SHOWN_COUNT_OPTION,
				UAP::SNOOZED_UNTIL_OPTION,
				BBAI_Telemetry::CONSENT_OPTION,
				BBAI_Telemetry::CONSENT_SOURCE_OPTION,
				BBAI_Telemetry::OPT_IN_LIFECYCLE_SENT_OPTION,
				BBAI_Telemetry::LIFECYCLE_QUEUE_OPTION,
			) as $key ) {
				unset( $GLOBALS['bbai_test_options'][ $key ] );
			}
		}

		/** Value has been delivered on this site. */
		private function given_first_success(): void {
			update_option( RP::FIRST_SUCCESS_OPTION, time() - 60, false );
		}

		private function notice_html(): string {
			ob_start();
			UAP::render_notice();
			return (string) ob_get_clean();
		}

		private function text( string $html ): string {
			return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( strip_tags( $html ), ENT_QUOTES ) ) );
		}

		// ---- 1. Trigger: value first ----

		public function test_not_shown_before_the_first_successful_generation(): void {
			$this->assertFalse( UAP::should_show() );
			$this->assertSame( '', $this->notice_html() );
		}

		public function test_shown_once_value_has_been_delivered(): void {
			$this->given_first_success();
			$this->assertTrue( UAP::should_show() );
			$this->assertStringContainsString( 'Help improve OpptiAI Alt Text?', $this->text( $this->notice_html() ) );
		}

		public function test_the_trigger_does_not_depend_on_telemetry_being_on(): void {
			// first_value_properties() is consent-gated and never writes its own
			// marker without consent; bbai_first_success_at is written regardless.
			$this->given_first_success();
			$this->assertFalse( BBAI_Telemetry::has_telemetry_consent() );
			$this->assertTrue( UAP::should_show() );
		}

		// ---- 2. Who and where ----

		public function test_not_shown_to_users_who_cannot_grant_consent(): void {
			$this->given_first_success();
			$GLOBALS['fr']['caps'] = array( 'upload_files' => true );
			$this->assertFalse( UAP::should_show() );
		}

		public function test_not_shown_outside_the_plugins_own_screens(): void {
			$this->given_first_success();
			foreach ( array( '', 'themes', 'woocommerce' ) as $page ) {
				$_GET = array( 'page' => $page );
				$this->assertFalse( UAP::should_show(), $page );
			}
		}

		public function test_not_shown_on_checkout_onboarding_or_settings(): void {
			$this->given_first_success();
			foreach ( array( 'bbai-checkout', 'bbai-onboarding', 'bbai-settings' ) as $page ) {
				$_GET = array( 'page' => $page );
				$this->assertFalse( UAP::should_show(), $page );
			}
		}

		public function test_stands_down_on_the_dashboard_while_the_guest_card_asks(): void {
			$this->given_first_success();
			$_GET = array( 'page' => 'bbai' );
			$this->assertTrue( \BeepBeepAI\AltTextGenerator\BBAI_First_Run::should_show_consent_card() );
			$this->assertFalse( UAP::should_show() );
			// Same request, any other plugin screen: the card is not there, so the
			// notice is free to ask.
			$_GET = array( 'page' => 'bbai-library' );
			$this->assertTrue( UAP::should_show() );
		}

		// ---- 3. Existing answers are final ----

		public function test_not_shown_when_analytics_were_already_turned_on(): void {
			$this->given_first_success();
			BBAI_Telemetry::set_consent( true, 'settings' );
			$this->assertFalse( UAP::should_show() );
		}

		public function test_not_shown_after_a_decline_and_never_asks_again(): void {
			$this->given_first_success();
			BBAI_Telemetry::set_consent( false, 'settings' );
			$this->assertFalse( UAP::should_show() );
			$this->assertFalse( UAP::is_pending() );
		}

		public function test_shown_to_sites_whose_implied_consent_the_4_6_142_reset_deleted(): void {
			// The exact population this prompt exists for: a pre-4.6.141 build wrote
			// 'yes' on activation, the reset wiped it, nobody has ever been asked.
			$this->given_first_success();
			update_option( BBAI_Telemetry::CONSENT_OPTION, 'yes', false );
			BBAI_Telemetry::maybe_reset_implied_consent();
			$this->assertFalse( BBAI_Telemetry::has_telemetry_consent() );
			$this->assertTrue( UAP::should_show() );
		}

		public function test_not_shown_when_wp_config_forces_the_choice(): void {
			$this->given_first_success();
			define( 'BBAI_TELEMETRY_CONSENT', true );
			$this->assertFalse( UAP::is_pending() );
			$this->assertFalse( UAP::should_show() );
		}

		// ---- 4. Two impressions, a month apart, then retired ----

		public function test_asks_at_most_twice_and_spaces_the_asks_out(): void {
			$this->given_first_success();

			$first = $this->text( $this->notice_html() );
			$this->assertStringContainsString( 'Help improve OpptiAI Alt Text?', $first );
			$this->assertSame( 1, (int) get_option( UAP::SHOWN_COUNT_OPTION, 0 ) );

			// Not again on the next page load.
			$this->assertFalse( UAP::should_show() );
			$this->assertSame( '', $this->notice_html() );

			// A month later, the second and final ask, which says so.
			update_option( UAP::SNOOZED_UNTIL_OPTION, time() - 1, false );
			$second = $this->text( $this->notice_html() );
			$this->assertStringContainsString( 'Usage analytics are still off', $second );
			$this->assertStringContainsString( 'last time', $second );
			$this->assertSame( 2, (int) get_option( UAP::SHOWN_COUNT_OPTION, 0 ) );

			// Retired for good, even once the snooze lapses again.
			update_option( UAP::SNOOZED_UNTIL_OPTION, time() - 1, false );
			$this->assertFalse( UAP::is_pending() );
			$this->assertSame( '', $this->notice_html() );
		}

		public function test_snooze_is_thirty_days(): void {
			$this->given_first_success();
			$this->notice_html();
			$until = (int) get_option( UAP::SNOOZED_UNTIL_OPTION, 0 );
			$this->assertGreaterThan( time() + ( 29 * DAY_IN_SECONDS ), $until );
			$this->assertLessThanOrEqual( time() + ( 30 * DAY_IN_SECONDS ), $until );
		}

		// ---- 5. The ask itself ----

		public function test_offers_a_real_two_way_choice_with_nothing_pre_ticked(): void {
			$this->given_first_success();
			$html = $this->notice_html();
			$this->assertStringContainsString( 'name="bbai_usage_analytics" value="1"', $html );
			$this->assertStringContainsString( 'name="bbai_usage_analytics" value="0"', $html );
			$this->assertStringNotContainsString( 'checked', $html );
			$this->assertStringNotContainsString( 'type="checkbox"', $html );
		}

		public function test_posts_to_the_one_consent_handler_with_its_own_source(): void {
			$this->given_first_success();
			$html = $this->notice_html();
			$this->assertStringContainsString( 'value="' . BBAI_Telemetry::CONSENT_FORM_ACTION . '"', $html );
			$this->assertStringContainsString( 'name="bbai_consent_source" value="first_value_prompt"', $html );
			$this->assertContains( 'first_value_prompt', BBAI_Telemetry::CONSENT_SOURCES );
			$this->assertSame( 'first_value_prompt', BBAI_Telemetry::normalize_consent_source( 'first_value_prompt' ) );
		}

		public function test_discloses_what_is_sent_and_what_never_is(): void {
			$this->given_first_success();
			$text = $this->text( $this->notice_html() );
			$this->assertStringContainsString( 'which screens and buttons are used', $text );
			$this->assertStringContainsString( 'never send alt text, file names, image content, emails or passwords', $text );
			$this->assertStringContainsString( 'turn it off any time in Settings', $text );
		}

		public function test_opting_in_through_the_prompt_actually_grants_consent(): void {
			$this->given_first_success();
			$this->notice_html();
			BBAI_Telemetry::set_consent( true, UAP::CONSENT_SOURCE );
			$this->assertTrue( BBAI_Telemetry::has_telemetry_consent() );
			$this->assertFalse( UAP::is_pending() );
		}

		public function test_the_prompt_sends_nothing_by_itself(): void {
			$this->given_first_success();
			$this->notice_html();
			$this->assertSame( array(), $GLOBALS['bbai_test_remote_posts'] );
		}

		// ---- 6. Never two asks in one request ----

		public function test_the_review_ask_stands_down_while_the_consent_ask_is_live(): void {
			$this->given_first_success();
			$this->assertTrue( UAP::owns_consent_ask() );
			$this->assertFalse( RP::should_show() );
		}

		public function test_the_review_ask_resumes_once_consent_is_answered(): void {
			$this->given_first_success();
			BBAI_Telemetry::set_consent( false, 'settings' );
			$this->assertFalse( UAP::owns_consent_ask() );
			$this->assertTrue( RP::should_show() );
		}

		public function test_the_review_ask_stays_down_for_the_rest_of_a_request_that_asked(): void {
			$this->given_first_success();
			$this->notice_html();
			// The notice has had its impression, so should_show() is now false, but
			// it already asked on this request: the review ask must not follow it.
			$this->assertFalse( UAP::should_show() );
			$this->assertTrue( UAP::owns_consent_ask() );
			$this->assertFalse( RP::should_show() );
		}

		public function test_the_review_ask_resumes_on_a_later_request_during_the_snooze(): void {
			$this->given_first_success();
			update_option( UAP::SHOWN_COUNT_OPTION, 1, false );
			update_option( UAP::SNOOZED_UNTIL_OPTION, time() + ( 30 * DAY_IN_SECONDS ), false );
			$this->assertFalse( UAP::owns_consent_ask() );
			$this->assertTrue( RP::should_show() );
		}
	}
}
