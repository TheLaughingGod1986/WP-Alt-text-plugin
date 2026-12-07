<?php
/**
 * First-value usage analytics opt-in prompt.
 *
 * Usage analytics are opt-in only (4.6.142). Until 4.6.147 the only ask that
 * reached a site with a connected account was the toggle in Settings, which
 * defaults to off and which nobody goes looking for; the guest consent card in
 * BBAI_First_Run renders below the hero on the no-account dashboard only. This
 * notice closes that gap: it asks once the plugin has actually delivered value,
 * on the plugin's own screens, for every admin who can grant consent.
 *
 * Everything here is local. Nothing is sent before the answer, by definition,
 * so the prompt cannot report on itself — opt-ins are attributed afterwards by
 * the `consent_source` property on the opt-in lifecycle events.
 *
 * The buttons post to BBAI_Telemetry::CONSENT_FORM_ACTION, the same handler the
 * Settings card and the guest card use, so exactly one place writes consent.
 *
 * @package BeepBeep_AI
 */

namespace BeepBeepAI\AltTextGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Usage analytics opt-in prompt controller.
 */
class BBAI_Usage_Analytics_Prompt {

	/** Site option: how many times the notice has rendered. Capped at MAX_SHOWS. */
	public const SHOWN_COUNT_OPTION = 'bbai_analytics_prompt_shown_count';

	/** Site option: unix time before which the notice must not render again. */
	public const SNOOZED_UNTIL_OPTION = 'bbai_analytics_prompt_snoozed_until';

	/** Consent source recorded for opt-ins that came from this prompt. */
	public const CONSENT_SOURCE = 'first_value_prompt';

	/** Hard cap on impressions, for the lifetime of the install. */
	public const MAX_SHOWS = 2;

	/** Days between the first ask and the second, final one. */
	public const SNOOZE_DAYS = 30;

	/** Plugin page that owns its own consent surface (the Settings toggle). */
	public const SETTINGS_PAGE = 'bbai-settings';

	/** Plugin page where the guest consent card renders below the hero. */
	public const DASHBOARD_PAGE = 'bbai';

	/**
	 * Whether this request has already rendered the notice.
	 *
	 * @var bool
	 */
	private static $rendered = false;

	/**
	 * Register hooks. Priority 9 so this runs before the review ask at 10 and
	 * the ownership check below is decided in a fixed order.
	 */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render_notice' ), 9 );
	}

	/**
	 * Whether the current user can grant consent. Consent is site-wide, so this
	 * matches the capability the Settings card and the guest card check.
	 */
	private static function user_can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * The `page` query var for this request.
	 */
	private static function current_page(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page routing check.
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
	}

	/**
	 * Whether this request is one of the plugin's own admin pages, excluding the
	 * screens that either run a flow of their own or already carry the control.
	 */
	private static function is_plugin_screen(): bool {
		$page = self::current_page();
		if ( '' === $page || 0 !== strpos( $page, 'bbai' ) ) {
			return false;
		}
		return ! in_array(
			$page,
			array( 'bbai-checkout', 'bbai-onboarding', self::SETTINGS_PAGE ),
			true
		);
	}

	/**
	 * Whether an admin has already answered the question, either way. A 'no' is
	 * as final as a 'yes': the ask is never repeated after a decline.
	 *
	 * Mirrors BBAI_First_Run::consent_answered(). Sites whose activation-implied
	 * 'yes' the 4.6.142 reset deleted read as unanswered, which is correct —
	 * they were never actually asked.
	 */
	public static function consent_answered(): bool {
		return 'settings' === get_option( BBAI_Telemetry::CONSENT_SOURCE_OPTION, '' )
			&& in_array(
				get_option( BBAI_Telemetry::CONSENT_OPTION, false ),
				array( 'yes', 'no', '1', '0', 1, 0, true ),
				true
			);
	}

	/**
	 * Whether the ask is still live: value delivered, no answer on record, and
	 * impressions left. Screen-independent, and free of side effects.
	 */
	public static function is_pending(): bool {
		if ( ! class_exists( BBAI_Telemetry::class ) || defined( 'BBAI_TELEMETRY_CONSENT' ) ) {
			return false;
		}
		if ( self::consent_answered() ) {
			return false;
		}
		if ( ! class_exists( BBAI_Review_Prompt::class ) || ! get_option( BBAI_Review_Prompt::FIRST_SUCCESS_OPTION ) ) {
			return false;
		}
		return (int) get_option( self::SHOWN_COUNT_OPTION, 0 ) < self::MAX_SHOWS;
	}

	/**
	 * Whether the guest consent card is already asking this question on this
	 * screen. It renders below the hero on the no-account dashboard only, so the
	 * two surfaces never appear together.
	 */
	private static function another_surface_owns_ask(): bool {
		if ( self::DASHBOARD_PAGE !== self::current_page() ) {
			return false;
		}
		return class_exists( BBAI_First_Run::class ) && BBAI_First_Run::should_show_consent_card();
	}

	/**
	 * Whether the notice renders for the current user, screen and state.
	 *
	 * Free of side effects: the impression is recorded in render_notice().
	 */
	public static function should_show(): bool {
		if ( ! is_admin() || ! self::user_can_manage() || ! self::is_plugin_screen() ) {
			return false;
		}
		if ( ! self::is_pending() ) {
			return false;
		}
		if ( self::another_surface_owns_ask() ) {
			return false;
		}
		return time() >= (int) get_option( self::SNOOZED_UNTIL_OPTION, 0 );
	}

	/**
	 * Whether this prompt owns the one ask this request is allowed to make. The
	 * WordPress.org review ask stands down while it does, so the two never stack.
	 *
	 * True once the notice has rendered, so an ask registered at a later priority
	 * still stands down after the fact.
	 */
	public static function owns_consent_ask(): bool {
		return self::$rendered || self::should_show();
	}

	/**
	 * Record one impression and schedule the next one.
	 *
	 * Each render pushes the next possible ask SNOOZE_DAYS out, so the two
	 * impressions are a month apart rather than on consecutive page loads. Once
	 * MAX_SHOWS is reached the ask is retired for good by is_pending().
	 */
	private static function record_impression(): void {
		$shown = (int) get_option( self::SHOWN_COUNT_OPTION, 0 ) + 1;
		update_option( self::SHOWN_COUNT_OPTION, $shown, false );
		update_option( self::SNOOZED_UNTIL_OPTION, time() + ( self::SNOOZE_DAYS * DAY_IN_SECONDS ), false );
	}

	/**
	 * Render the inline notice.
	 */
	public static function render_notice(): void {
		if ( ! self::should_show() ) {
			return;
		}

		$final  = ( (int) get_option( self::SHOWN_COUNT_OPTION, 0 ) + 1 ) >= self::MAX_SHOWS;
		$action = BBAI_Telemetry::CONSENT_FORM_ACTION;

		self::$rendered = true;
		self::record_impression();
		?>
		<div class="notice notice-info is-dismissible bbai-usage-analytics-prompt bbai-preserve-notice" data-bbai-usage-analytics-prompt="1">
			<?php if ( $final ) : ?>
			<p>
				<strong><?php esc_html_e( 'Usage analytics are still off', 'beepbeep-ai-alt-text-generator' ); ?></strong>
				<?php esc_html_e( 'Turning them on helps us decide what to fix next. We never send alt text, file names, image content, emails or passwords. This is the last time we\'ll ask.', 'beepbeep-ai-alt-text-generator' ); ?>
			</p>
			<?php else : ?>
			<p>
				<strong><?php esc_html_e( 'Help improve OpptiAI Alt Text?', 'beepbeep-ai-alt-text-generator' ); ?></strong>
				<?php esc_html_e( 'That\'s your first alt text generated. If you turn on usage analytics, we can see which screens and buttons are used and whether actions succeed — that\'s how we decide what to fix next. We never send alt text, file names, image content, emails or passwords.', 'beepbeep-ai-alt-text-generator' ); ?>
			</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
				<?php wp_nonce_field( $action ); ?>
				<input type="hidden" name="bbai_consent_source" value="<?php echo esc_attr( self::CONSENT_SOURCE ); ?>">
				<p>
					<button type="submit" name="bbai_usage_analytics" value="1" class="button button-primary"><?php esc_html_e( 'Turn on usage analytics', 'beepbeep-ai-alt-text-generator' ); ?></button>
					<button type="submit" name="bbai_usage_analytics" value="0" class="button button-link"><?php esc_html_e( 'No thanks', 'beepbeep-ai-alt-text-generator' ); ?></button>
				</p>
			</form>
			<p class="description">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the PostHog privacy policy. */
						esc_html__( 'Sent to PostHog (%s). You can turn it off any time in Settings.', 'beepbeep-ai-alt-text-generator' ),
						'<a href="https://posthog.com/privacy" target="_blank" rel="noopener noreferrer">' . esc_html__( 'privacy policy', 'beepbeep-ai-alt-text-generator' ) . '</a>'
					),
					array(
						'a' => array(
							'href'   => array(),
							'target' => array(),
							'rel'    => array(),
						),
					)
				);
				?>
			</p>
		</div>
		<?php
	}
}
