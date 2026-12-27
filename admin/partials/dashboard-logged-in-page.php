<?php
/**
 * Logged-in dashboard daily-pass surface.
 *
 * Expects parent scope from dashboard-body.php:
 *   $bbai_li_state  array  Full output from Logged_In_Dashboard_Resolver::resolve().
 *   $this           Core   Plugin core (used by legacy runtime partial only).
 *
 * @package BeepBeep_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-credit-reset.php';
require_once BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-dashboard-resume.php';
$bbai_credit_reset = \BeepBeepAI\AltTextGenerator\Credit_Reset::from_usage( (array) ( $bbai_usage_stats ?? array() ), time() );

$bbai_li_state         = is_array( $bbai_li_state ?? null ) ? $bbai_li_state : [];
$bbai_li_state_raw     = (string) ( $bbai_li_state['state'] ?? '' );
$bbai_li_initial_json  = (string) wp_json_encode( $bbai_li_state );
$bbai_daily_segments   = is_array( $bbai_li_state['donut']['segments'] ?? null ) ? $bbai_li_state['donut']['segments'] : [];
$bbai_daily_missing    = max( 0, (int) ( $bbai_dashboard_root_missing_count ?? ( $bbai_daily_segments['missing'] ?? 0 ) ) );
$bbai_daily_review     = max( 0, (int) ( $bbai_dashboard_root_weak_count ?? ( $bbai_daily_segments['weak'] ?? 0 ) ) );
$bbai_daily_optimised  = max( 0, (int) ( $bbai_dashboard_root_optimized_count ?? ( $bbai_daily_segments['optimized'] ?? 0 ) ) );
$bbai_daily_total      = max( 0, (int) ( $bbai_dashboard_root_total_count ?? ( $bbai_li_state['meta']['total_images'] ?? 0 ) ) );
$bbai_daily_total      = max( $bbai_daily_total, $bbai_daily_missing + $bbai_daily_review + $bbai_daily_optimised );
$bbai_daily_covered    = max( 0, $bbai_daily_total - $bbai_daily_missing );
$bbai_daily_pct        = $bbai_daily_total > 0 ? (int) min( 100, round( ( 100 * $bbai_daily_covered ) / $bbai_daily_total ) ) : 0;
$bbai_daily_complete   = $bbai_daily_total > 0 && 0 === $bbai_daily_missing && 0 === $bbai_daily_review;
$bbai_daily_actionable = max( 0, $bbai_daily_missing + $bbai_daily_review );
$bbai_daily_focus      = $bbai_daily_complete ? 'complete' : ( $bbai_daily_missing > 0 ? 'missing' : 'review' );
$bbai_daily_ring_count = 'complete' === $bbai_daily_focus ? '✓' : number_format_i18n( 'missing' === $bbai_daily_focus ? $bbai_daily_missing : $bbai_daily_review );
$bbai_daily_ring_label = 'complete' === $bbai_daily_focus
	? __( 'Optimised', 'beepbeep-ai-alt-text-generator' )
	: ( 'missing' === $bbai_daily_focus ? __( 'Missing ALT', 'beepbeep-ai-alt-text-generator' ) : __( 'Needs review', 'beepbeep-ai-alt-text-generator' ) );
$bbai_daily_card_mod   = 'complete' === $bbai_daily_focus ? 'bbai-daily-hero-card--complete' : ( 'review' === $bbai_daily_focus ? 'bbai-daily-hero-card--review' : 'bbai-daily-hero-card--incomplete' );
$bbai_daily_strip_mod  = 'complete' === $bbai_daily_focus ? 'bbai-daily-optimised-strip--complete' : ( 'review' === $bbai_daily_focus ? 'bbai-daily-optimised-strip--review' : 'bbai-daily-optimised-strip--incomplete' );
	$bbai_daily_used       = max( 0, (int) ( $bbai_dashboard_root_credits_used ?? 0 ) );
	$bbai_daily_limit      = max( 1, (int) ( $bbai_dashboard_root_credits_total ?? 25 ) );
	$bbai_daily_remaining  = max( 0, (int) ( $bbai_dashboard_root_credits_left ?? max( 0, $bbai_daily_limit - $bbai_daily_used ) ) );
	$bbai_daily_usage_pct  = (int) min( 100, round( ( 100 * $bbai_daily_used ) / $bbai_daily_limit ) );
	$bbai_daily_remaining_pct = (int) min( 100, round( ( 100 * $bbai_daily_remaining ) / $bbai_daily_limit ) );
	$bbai_daily_credit_state = 'healthy';
	if ( $bbai_daily_remaining <= 0 || $bbai_daily_usage_pct >= 90 ) {
		$bbai_daily_credit_state = 'empty';
	} elseif ( $bbai_daily_usage_pct >= 70 || $bbai_daily_remaining_pct <= 30 ) {
		$bbai_daily_credit_state = 'low';
	}
// A local fallback is not proof of the shared account balance. Use a conservative
// batch bound without promising a specific quantity; the existing server gates still apply.
$bbai_daily_resume = \BeepBeepAI\AltTextGenerator\Dashboard_Resume::for_missing(
	$bbai_daily_missing,
	$bbai_dashboard_root_credits_left ?? null,
	(string) ( $bbai_usage_stats['source'] ?? '' )
);
$bbai_daily_can_generate = $bbai_daily_resume['batch'] > 0;
$bbai_daily_autopilot_label = __( 'Enable Autopilot', 'beepbeep-ai-alt-text-generator' );
$bbai_daily_library_url = $bbai_library_url ?? admin_url( 'admin.php?page=bbai-library' );
$bbai_daily_anchor_url = static function ( string $url ): string {
	return false === strpos( $url, '#' ) ? $url . '#bbai-review-filter-tabs' : $url;
};
$bbai_daily_missing_library_url = isset( $bbai_missing_library_url )
	? $bbai_daily_anchor_url( (string) $bbai_missing_library_url )
	: add_query_arg(
		[
			'page'     => 'bbai-library',
			'status'   => 'missing',
			'alt_page' => 1,
		],
		admin_url( 'admin.php' )
	) . '#bbai-review-filter-tabs';
$bbai_daily_review_library_url = isset( $bbai_needs_review_library_url )
	? $bbai_daily_anchor_url( (string) $bbai_needs_review_library_url )
	: add_query_arg(
		[
			'page'     => 'bbai-library',
			'status'   => 'weak',
			'alt_page' => 1,
		],
		admin_url( 'admin.php' )
	) . '#bbai-review-filter-tabs';
$bbai_daily_optimized_library_url = isset( $bbai_optimized_library_url )
	? $bbai_daily_anchor_url( (string) $bbai_optimized_library_url )
	: add_query_arg(
		[
			'page'     => 'bbai-library',
			'status'   => 'optimized',
			'filter'   => 'optimized',
			'alt_page' => 1,
		],
		admin_url( 'admin.php' )
	) . '#bbai-review-filter-tabs';
$bbai_daily_status_library_url = $bbai_daily_missing > 0 ? $bbai_daily_missing_library_url : ( $bbai_daily_review > 0 ? $bbai_daily_review_library_url : $bbai_daily_library_url );
$bbai_daily_optimised_pct = $bbai_daily_total > 0 ? (int) min( 100, round( ( 100 * $bbai_daily_optimised ) / $bbai_daily_total ) ) : 0;
$bbai_daily_optimised_meter_state = $bbai_daily_optimised_pct >= 90 ? 'healthy' : ( $bbai_daily_optimised_pct >= 50 ? 'low' : 'empty' );
$bbai_daily_segment_pct = static function ( int $count ) use ( $bbai_daily_total ): string {
	return $bbai_daily_total > 0 ? (string) round( min( 100, max( 0, ( 100 * $count ) / $bbai_daily_total ) ), 4 ) : '0';
};
$bbai_daily_optimised_angle = min( 360, (float) $bbai_daily_segment_pct( $bbai_daily_optimised ) * 3.6 );
$bbai_daily_review_angle    = min( 360, $bbai_daily_optimised_angle + ( (float) $bbai_daily_segment_pct( $bbai_daily_review ) * 3.6 ) );
$bbai_daily_donut_background = $bbai_daily_total > 0
	? sprintf(
		'conic-gradient(#16a34a 0deg %.4Fdeg, #dc2626 %.4Fdeg %.4Fdeg, #d97706 %.4Fdeg 360deg)',
		$bbai_daily_optimised_angle,
		$bbai_daily_optimised_angle,
		$bbai_daily_review_angle,
		$bbai_daily_review_angle
	)
	: 'conic-gradient(#e2e8f0 0deg 360deg)';
$bbai_daily_upload_url  = admin_url( 'upload.php' );
$bbai_daily_settings_autopilot_url = admin_url( 'admin.php?page=bbai-settings#bbai-enable-on-upload' );
$bbai_daily_live_can_autopilot = ! empty( $bbai_usage_can_autopilot )
	|| ! empty( $bbai_usage_stats['can_autopilot'] )
	|| ! empty( $bbai_li_state['usage']['can_autopilot'] )
	|| ! empty( $bbai_li_state['entitlement']['can_autopilot'] );
$bbai_daily_live_quota_limit = max(
	0,
	(int) ( $bbai_usage_stats['token_limit'] ?? 0 ),
	(int) ( $bbai_usage_stats['limit'] ?? 0 ),
	(int) ( $bbai_usage_stats['credits_total'] ?? 0 ),
	(int) ( $bbai_dashboard_root_credits_total ?? 0 ),
	(int) ( $bbai_li_state['usage']['limit'] ?? 0 ),
	(int) ( $bbai_li_state['usage']['credits_total'] ?? 0 )
);
$bbai_daily_is_pro_plan = ! empty( $bbai_state_is_pro_plan )
	|| ! empty( $bbai_is_premium )
	|| $bbai_daily_live_can_autopilot
	|| $bbai_daily_live_quota_limit >= 1000
	|| \BeepBeepAI\AltTextGenerator\Plan_Tier::is_paid( $bbai_plan_slug_ladder ?? '' );
// Autopilot CTAs have their own gate: a paid plan without upload generation (Starter) never gets them.
$bbai_daily_plan_slug_ladder = (string) ( $bbai_plan_slug_ladder ?? '' );
$bbai_daily_plan_lacks_autopilot = \BeepBeepAI\AltTextGenerator\Plan_Tier::is_paid( $bbai_daily_plan_slug_ladder )
	&& ! \BeepBeepAI\AltTextGenerator\Plan_Tier::can_use_upload_generation( $bbai_daily_plan_slug_ladder );
$bbai_daily_can_autopilot = ! $bbai_daily_plan_lacks_autopilot
	&& (
		! empty( $bbai_has_upload_generation )
		|| \BeepBeepAI\AltTextGenerator\Plan_Tier::can_use_upload_generation( $bbai_daily_plan_slug_ladder )
		|| $bbai_daily_live_can_autopilot
		|| $bbai_daily_live_quota_limit >= 1000
	);
$bbai_daily_autopilot_action = $bbai_daily_can_autopilot
	? [
		'label'  => __( 'Enable Autopilot', 'beepbeep-ai-alt-text-generator' ),
		'href'   => $bbai_daily_settings_autopilot_url,
		'action' => 'navigate',
	]
	: [
		'label'  => __( 'Enable Autopilot', 'beepbeep-ai-alt-text-generator' ),
		'href'   => '#',
		'action' => 'show-upgrade-modal',
	];
$bbai_daily_time_saved  = max( 0, $bbai_daily_optimised * 2 );
$bbai_daily_review_phrase = sprintf(
	/* translators: %s: review count. */
	_n( '%s image needs review', '%s images need review', $bbai_daily_review, 'beepbeep-ai-alt-text-generator' ),
	number_format_i18n( $bbai_daily_review )
);
if ( $bbai_daily_missing > 0 && $bbai_daily_review > 0 ) {
	$bbai_daily_queue_sentence = sprintf(
		/* translators: 1: missing count, 2: ready-for-review phrase. */
		_n( '%1$s image needs ALT text and %2$s.', '%1$s images need ALT text and %2$s.', $bbai_daily_missing, 'beepbeep-ai-alt-text-generator' ),
		number_format_i18n( $bbai_daily_missing ),
		$bbai_daily_review_phrase
	);
} elseif ( $bbai_daily_missing > 0 ) {
	$bbai_daily_queue_sentence = sprintf(
		/* translators: %s: missing image count. */
		_n( '%s image needs ALT text.', '%s images need ALT text.', $bbai_daily_missing, 'beepbeep-ai-alt-text-generator' ),
		number_format_i18n( $bbai_daily_missing )
	);
} else {
	$bbai_daily_queue_sentence = sprintf(
		/* translators: %s: review count. */
		_n( '%s image needs review.', '%s images need review.', $bbai_daily_review, 'beepbeep-ai-alt-text-generator' ),
		number_format_i18n( $bbai_daily_review )
	);
}
$bbai_daily_strip_title = $bbai_daily_complete
	? __( "You're 100% optimised", 'beepbeep-ai-alt-text-generator' )
	: ( 'review' === $bbai_daily_focus ? __( 'Review queue ready', 'beepbeep-ai-alt-text-generator' ) : __( 'Today’s pass needs attention', 'beepbeep-ai-alt-text-generator' ) );
$bbai_daily_strip_body  = $bbai_daily_complete
	? __( 'All images are done.', 'beepbeep-ai-alt-text-generator' )
	: $bbai_daily_queue_sentence;
$bbai_daily_coverage_pill = $bbai_daily_complete
	? __( 'All images optimised 🎉', 'beepbeep-ai-alt-text-generator' )
	: sprintf(
		/* translators: %s: percentage of images covered. */
		__( '%s%% images covered', 'beepbeep-ai-alt-text-generator' ),
		(string) $bbai_daily_pct
	);

$bbai_daily_resume_note = __( 'Generate ALT text, then review the suggestions.', 'beepbeep-ai-alt-text-generator' );
if ( 'manual' === $bbai_daily_resume['mode'] ) {
	$bbai_daily_resume_note = __( 'Your current credits are used up. Edit ALT text manually, or return when credits renew.', 'beepbeep-ai-alt-text-generator' );
} elseif ( 'unknown' === $bbai_daily_resume['mode'] ) {
	$bbai_daily_resume_note = __( 'Your credit balance could not be confirmed. Edit ALT text manually, or refresh the dashboard before generating.', 'beepbeep-ai-alt-text-generator' );
} elseif ( 'estimate' === $bbai_daily_resume['mode'] ) {
	$bbai_daily_resume_note = __( 'Your credit balance may be out of date. Generation is limited by available credits; unfinished images stay in your library.', 'beepbeep-ai-alt-text-generator' );
} elseif ( $bbai_daily_resume['deferred'] > 0 ) {
	$bbai_daily_resume_note = __( 'Unfinished images stay in your library for your next pass.', 'beepbeep-ai-alt-text-generator' );
}
$bbai_daily_primary = $bbai_daily_complete
	? [
		'label'  => __( 'Add new images', 'beepbeep-ai-alt-text-generator' ),
		'href'   => $bbai_daily_upload_url,
		'action' => 'navigate',
	]
	: [
		'label'       => $bbai_daily_missing > 0
			? ( 'estimate' === $bbai_daily_resume['mode']
				? __( 'Generate next batch', 'beepbeep-ai-alt-text-generator' )
				: sprintf(
					/* translators: %s: maximum number of images in the next generation batch. */
					_n( 'Generate ALT text for up to %s image', 'Generate ALT text for up to %s images', $bbai_daily_resume['batch'], 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_resume['batch'] )
				) )
			: sprintf(
				/* translators: %s: review image count */
				_n( 'Review %s image', 'Review %s images', $bbai_daily_review, 'beepbeep-ai-alt-text-generator' ),
				number_format_i18n( $bbai_daily_review )
			),
		'href'        => $bbai_daily_missing > 0 ? '#' : ( $bbai_needs_review_library_url ?? $bbai_daily_library_url ),
		'action'      => $bbai_daily_missing > 0 ? 'generate-missing' : 'navigate',
		'bbai_action' => $bbai_daily_missing > 0 ? 'generate_missing' : '',
		'busy_label'  => $bbai_daily_missing > 0 ? __( 'Generating ALT text…', 'beepbeep-ai-alt-text-generator' ) : '',
		'bulk_limit'  => $bbai_daily_resume['batch'],
	];

if ( $bbai_daily_missing > 0 && ! $bbai_daily_can_generate ) {
	$bbai_daily_primary = [
		'label'  => __( 'Edit missing ALT text', 'beepbeep-ai-alt-text-generator' ),
		'href'   => $bbai_daily_missing_library_url,
		'action' => 'navigate',
	];
}

$bbai_daily_secondary = [
	'label'  => __( 'View library status', 'beepbeep-ai-alt-text-generator' ),
	'href'   => $bbai_daily_status_library_url,
	'action' => 'navigate',
];
if ( $bbai_daily_missing > 0 ) {
	// Keep a credit-free route accessible even if the live generation CTA becomes locked.
	$bbai_daily_secondary = $bbai_daily_can_generate
		? [
			'label'  => __( 'Edit missing ALT text', 'beepbeep-ai-alt-text-generator' ),
			'href'   => $bbai_daily_missing_library_url,
			'action' => 'navigate',
		]
		: [
			'label'  => $bbai_daily_review > 0 ? __( 'Review AI suggestions', 'beepbeep-ai-alt-text-generator' ) : __( 'View all images', 'beepbeep-ai-alt-text-generator' ),
			'href'   => $bbai_daily_review > 0 ? $bbai_daily_review_library_url : $bbai_daily_library_url,
			'action' => 'navigate',
		];
}

$bbai_daily_rescan = [
	'label'      => __( 'Re-scan library', 'beepbeep-ai-alt-text-generator' ),
	'href'       => '#',
	'action'     => 'rescan-media-library',
	'busy_label' => __( 'Scanning library…', 'beepbeep-ai-alt-text-generator' ),
];

$bbai_daily_upgrade = [
	'label'  => $bbai_daily_can_autopilot ? __( 'Manage Autopilot', 'beepbeep-ai-alt-text-generator' ) : __( 'Upgrade plan', 'beepbeep-ai-alt-text-generator' ),
	'href'   => $bbai_daily_can_autopilot ? $bbai_daily_settings_autopilot_url : '#',
	'action' => $bbai_daily_can_autopilot ? 'navigate' : 'show-upgrade-modal',
];

$bbai_daily_button_attrs = static function ( array $action ): string {
	$attrs = [ 'href="' . esc_url( (string) ( $action['href'] ?? '#' ) ) . '"' ];
	if ( ! empty( $action['action'] ) ) {
		$attrs[] = 'data-action="' . esc_attr( (string) $action['action'] ) . '"';
		$attrs[] = 'data-bbai-li-action="' . esc_attr( (string) $action['action'] ) . '"';
	}
	if ( ! empty( $action['bbai_action'] ) ) {
		$attrs[] = 'data-bbai-action="' . esc_attr( (string) $action['bbai_action'] ) . '"';
		$attrs[] = 'data-bbai-generation-action="1"';
	}
	if ( ! empty( $action['bulk_limit'] ) && 'generate-missing' === ( $action['action'] ?? '' ) ) {
		$attrs[] = 'data-bbai-bulk-limit="' . esc_attr( (string) $action['bulk_limit'] ) . '"';
	}
	if ( ! empty( $action['busy_label'] ) ) {
		$attrs[] = 'data-busy-label="' . esc_attr( (string) $action['busy_label'] ) . '"';
	}
	return implode( ' ', $attrs );
};
?>

<section
	class="bbai-logged-in-dashboard bbai-logged-in-dashboard--daily-pass"
	data-bbai-logged-in-dashboard
	data-bbai-li-ssr="1"
	data-state="<?php echo esc_attr( $bbai_li_state_raw ); ?>"
	data-bbai-li-initial-state="<?php echo esc_attr( $bbai_li_initial_json ); ?>"
	data-bbai-li-state-truth-url="<?php echo esc_url( rest_url( 'bbai/v1/dashboard/state-truth' ) ); ?>"
	data-bbai-counts-hash="<?php echo esc_attr( (string) ( $bbai_dashboard_root_counts_hash ?? '' ) ); ?>"
	aria-label="<?php echo esc_attr__( 'Logged-in dashboard', 'beepbeep-ai-alt-text-generator' ); ?>"
>
	<?php
	$bbai_dashboard_header_partial = BEEPBEEP_AI_PLUGIN_DIR . 'admin/partials/dashboard-header.php';
	if ( is_readable( $bbai_dashboard_header_partial ) ) {
		require $bbai_dashboard_header_partial;
	}
	?>

	<div class="bbai-daily-top-grid">
		<section class="bbai-daily-hero-card bbai-daily-card <?php echo esc_attr( $bbai_daily_card_mod ); ?>" aria-labelledby="bbai-daily-hero-title" data-bbai-daily-hero-card="1">
			<div class="bbai-daily-hero-main">
				<div
					class="bbai-daily-donut"
					data-bbai-daily-donut="1"
					data-bbai-daily-donut-focus="<?php echo esc_attr( $bbai_daily_focus ); ?>"
					data-bbai-daily-generated="<?php echo esc_attr( (string) $bbai_daily_optimised ); ?>"
					data-bbai-daily-review="<?php echo esc_attr( (string) $bbai_daily_review ); ?>"
					data-bbai-daily-missing="<?php echo esc_attr( (string) $bbai_daily_missing ); ?>"
					data-bbai-daily-total="<?php echo esc_attr( (string) $bbai_daily_total ); ?>"
					style="--bbai-daily-donut-background: <?php echo esc_attr( $bbai_daily_donut_background ); ?>"
					aria-hidden="true"
				>
					<span class="bbai-daily-donut-value" data-bbai-daily-donut-value="1"><?php echo esc_html( $bbai_daily_ring_count ); ?></span>
					<span class="bbai-daily-donut-label" data-bbai-daily-donut-label="1"><?php echo esc_html( $bbai_daily_ring_label ); ?></span>
				</div>
				<div class="bbai-daily-hero-copy">
					<p class="bbai-daily-badge" data-bbai-daily-badge="1"><?php echo esc_html( $bbai_daily_complete ? __( 'All optimised', 'beepbeep-ai-alt-text-generator' ) : __( 'Today’s pass', 'beepbeep-ai-alt-text-generator' ) ); ?></p>
					<h2 id="bbai-daily-hero-title" class="bbai-daily-hero-title" data-bbai-daily-title="1">
						<?php echo esc_html( $bbai_daily_complete ? __( 'Your media library is fully optimised', 'beepbeep-ai-alt-text-generator' ) : ( 'review' === $bbai_daily_focus ? __( 'Review AI suggestions', 'beepbeep-ai-alt-text-generator' ) : __( 'Continue your ALT text pass', 'beepbeep-ai-alt-text-generator' ) ) ); ?>
					</h2>
					<p class="bbai-daily-hero-text" data-bbai-daily-copy="1">
						<?php
						echo esc_html(
							$bbai_daily_complete
								? __( 'Everything is accessible, SEO-ready, and performing at its best.', 'beepbeep-ai-alt-text-generator' )
								: ( $bbai_daily_missing > 0 ? $bbai_daily_queue_sentence . ' ' . $bbai_daily_resume_note : $bbai_daily_queue_sentence )
						);
						?>
					</p>
						<div class="bbai-daily-mini-stats">
							<span><i aria-hidden="true">▧</i><strong data-bbai-daily-optimised="1"><?php echo esc_html( number_format_i18n( $bbai_daily_optimised ) ); ?></strong><?php esc_html_e( 'Images optimised', 'beepbeep-ai-alt-text-generator' ); ?></span>
							<span><i aria-hidden="true">⚚</i><strong data-bbai-daily-accessible="1"><?php echo esc_html( sprintf(
								/* translators: %s: percentage of accessible images. */
								__( '%s%%', 'beepbeep-ai-alt-text-generator' ),
								(string) $bbai_daily_pct
							) ); ?></strong><?php esc_html_e( 'Accessible', 'beepbeep-ai-alt-text-generator' ); ?></span>
					</div>
				</div>
			</div>

			<div class="bbai-daily-hero-actions">
				<a class="bbai-daily-btn bbai-daily-btn--primary" data-bbai-daily-primary-cta="1" <?php echo $bbai_daily_button_attrs( $bbai_daily_primary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<span aria-hidden="true"><?php echo esc_html( $bbai_daily_can_generate ? '☁' : '✓' ); ?></span><?php echo esc_html( $bbai_daily_primary['label'] ); ?>
				</a>
				<a class="bbai-daily-btn bbai-daily-btn--secondary" data-bbai-daily-secondary-cta="1" <?php echo $bbai_daily_button_attrs( $bbai_daily_secondary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<span aria-hidden="true">□</span><?php echo esc_html( $bbai_daily_secondary['label'] ); ?>
				</a>
			</div>

			<div class="bbai-daily-generation-progress" data-bbai-daily-generation-progress="1" aria-live="polite" hidden>
				<div class="bbai-daily-generation-progress__meta">
					<span data-bbai-daily-generation-progress-label><?php esc_html_e( 'Preparing image generation…', 'beepbeep-ai-alt-text-generator' ); ?></span>
					<strong data-bbai-daily-generation-progress-percent><?php esc_html_e( 'Starting', 'beepbeep-ai-alt-text-generator' ); ?></strong>
				</div>
				<div
					class="bbai-daily-generation-progress__track"
					data-bbai-daily-generation-progress-track
					role="progressbar"
					aria-valuemin="0"
					aria-valuemax="100"
					aria-valuenow="0"
					aria-label="<?php esc_attr_e( 'ALT text generation progress', 'beepbeep-ai-alt-text-generator' ); ?>"
				>
					<span class="bbai-daily-generation-progress__fill" data-bbai-daily-generation-progress-fill></span>
				</div>
			</div>

			<div class="bbai-daily-queue-row">
				<a class="bbai-daily-queue-link<?php echo $bbai_daily_missing <= 0 ? ' bbai-daily-queue-link--disabled' : ''; ?>" href="<?php echo esc_url( $bbai_daily_missing > 0 ? $bbai_daily_missing_library_url : $bbai_daily_library_url ); ?>" data-action="navigate" data-bbai-dashboard-status-filter="missing" <?php echo $bbai_daily_missing <= 0 ? 'aria-disabled="true"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<i class="bbai-daily-dot bbai-daily-dot--amber" aria-hidden="true"></i><strong data-bbai-daily-queue-missing="1"><?php echo esc_html( number_format_i18n( $bbai_daily_missing ) ); ?></strong> <span data-bbai-daily-queue-missing-label="1"><?php esc_html_e( 'Missing ALT', 'beepbeep-ai-alt-text-generator' ); ?></span>
				</a>
				<a class="bbai-daily-queue-link" href="<?php echo esc_url( $bbai_daily_review_library_url ); ?>" data-action="navigate" data-bbai-dashboard-status-filter="weak">
					<i class="bbai-daily-dot bbai-daily-dot--red" aria-hidden="true"></i><strong data-bbai-daily-queue-review="1"><?php echo esc_html( number_format_i18n( $bbai_daily_review ) ); ?></strong> <span data-bbai-daily-queue-review-label="1"><?php esc_html_e( 'Needs review', 'beepbeep-ai-alt-text-generator' ); ?></span>
				</a>
				<a class="bbai-daily-queue-link" href="<?php echo esc_url( $bbai_daily_optimized_library_url ); ?>" data-action="navigate" data-bbai-dashboard-status-filter="optimized">
					<i class="bbai-daily-dot bbai-daily-dot--green" aria-hidden="true"></i><strong data-bbai-daily-queue-optimised="1"><?php echo esc_html( number_format_i18n( $bbai_daily_optimised ) ); ?></strong> <span data-bbai-daily-queue-optimised-label="1"><?php esc_html_e( 'Optimised', 'beepbeep-ai-alt-text-generator' ); ?></span>
				</a>
			</div>

			<div class="bbai-daily-flow-row" aria-label="<?php esc_attr_e( 'ALT text workflow', 'beepbeep-ai-alt-text-generator' ); ?>">
				<span data-bbai-daily-flow-step="generate" class="<?php echo esc_attr( ! $bbai_daily_complete && $bbai_daily_missing > 0 ? 'is-active' : '' ); ?>"><?php esc_html_e( 'Generate', 'beepbeep-ai-alt-text-generator' ); ?></span>
				<i aria-hidden="true">→</i>
				<span data-bbai-daily-flow-step="review" class="<?php echo esc_attr( ! $bbai_daily_complete && 0 === $bbai_daily_missing && $bbai_daily_review > 0 ? 'is-active' : '' ); ?>"><?php esc_html_e( 'Review', 'beepbeep-ai-alt-text-generator' ); ?></span>
				<i aria-hidden="true">→</i>
				<span data-bbai-daily-flow-step="done" class="<?php echo esc_attr( $bbai_daily_complete ? 'is-active' : '' ); ?>"><?php esc_html_e( 'Done', 'beepbeep-ai-alt-text-generator' ); ?></span>
			</div>
		</section>

		<section class="bbai-daily-usage-panel bbai-daily-card" aria-label="<?php esc_attr_e( 'Usage and automation', 'beepbeep-ai-alt-text-generator' ); ?>">
			<div class="bbai-daily-usage-head">
				<p class="bbai-daily-eyebrow"><?php esc_html_e( 'Usage this month', 'beepbeep-ai-alt-text-generator' ); ?></p>
					<strong data-bbai-daily-usage-used="1"><?php echo esc_html( sprintf(
						/* translators: 1: used credit count, 2: monthly credit limit. */
						__( '%1$s / %2$s used', 'beepbeep-ai-alt-text-generator' ),
						number_format_i18n( $bbai_daily_used ),
						number_format_i18n( $bbai_daily_limit )
					) ); ?></strong>
					<div class="bbai-daily-usage-meta">
						<span>
							<?php
							if ( $bbai_credit_reset ) {
								echo esc_html( sprintf(
									/* translators: %s: date and time of the next monthly credit reset in UTC. */
									__( 'Resets on %s UTC', 'beepbeep-ai-alt-text-generator' ),
									wp_date( 'j M Y H:i', $bbai_credit_reset['timestamp'], new \DateTimeZone( 'UTC' ) )
								) );
							} else {
								esc_html_e( 'Resets monthly', 'beepbeep-ai-alt-text-generator' );
							}
							?>
						</span>
						<span data-bbai-daily-usage-remaining="1"><?php echo esc_html( sprintf(
							/* translators: %s: remaining monthly credit count. */
							__( '%s remaining', 'beepbeep-ai-alt-text-generator' ),
							number_format_i18n( $bbai_daily_remaining )
						) ); ?></span>
				</div>
				<div class="bbai-daily-meter bbai-daily-meter--<?php echo esc_attr( $bbai_daily_credit_state ); ?>"><span data-bbai-daily-usage-meter="1" style="width: <?php echo esc_attr( (string) $bbai_daily_usage_pct ); ?>%;"></span></div>
				<?php if ( $bbai_credit_reset ) : ?>
					<p class="bbai-daily-limit-note">
						<a download="opptiai-credits.ics" href="data:text/calendar;charset=utf-8,<?php echo esc_attr( rawurlencode( $bbai_credit_reset['calendar'] ) ); ?>"><?php esc_html_e( 'Download calendar reminder (.ics)', 'beepbeep-ai-alt-text-generator' ); ?></a>
					</p>
				<?php endif; ?>
				<?php
				$bbai_reminder = \BeepBeepAI\AltTextGenerator\Credit_Reminder::controls();
				if ( $bbai_reminder && ( $bbai_reminder['pending'] || $bbai_credit_reset ) ) :
					?>
					<form method="post" action="<?php echo esc_url( $bbai_reminder['url'] ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( $bbai_reminder['action'] ); ?>">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $bbai_reminder['nonce'] ); ?>">
						<input type="hidden" name="reset" value="<?php echo esc_attr( (string) ( $bbai_credit_reset['timestamp'] ?? 0 ) ); ?>">
						<?php if ( $bbai_reminder['pending'] ) : ?>
							<button type="submit" class="button" name="choice" value="cancel"><?php esc_html_e( 'Cancel email reminder', 'beepbeep-ai-alt-text-generator' ); ?></button>
							<p class="description"><?php esc_html_e( 'One reminder is scheduled for your WordPress profile email.', 'beepbeep-ai-alt-text-generator' ); ?></p>
						<?php else : ?>
							<button type="submit" class="button" name="choice" value="schedule"><?php esc_html_e( 'Email me once at the next reset', 'beepbeep-ai-alt-text-generator' ); ?></button>
							<p class="description"><?php esc_html_e( 'This site will send one reminder to your WordPress profile email using WP-Cron. Delivery may be delayed on quiet sites.', 'beepbeep-ai-alt-text-generator' ); ?></p>
						<?php endif; ?>
					</form>
				<?php endif; ?>
				<?php if ( ! $bbai_daily_is_pro_plan ) : ?>
					<?php
					$bbai_free_limit_note = $bbai_daily_remaining <= 0
						? __( 'You’ve used your monthly credits. You can still review and edit ALT text manually.', 'beepbeep-ai-alt-text-generator' )
						: __( 'You can review and edit ALT text manually without using credits.', 'beepbeep-ai-alt-text-generator' );
					?>
					<p class="bbai-daily-limit-note" data-bbai-daily-limit-note="1" data-bbai-monthly-remaining="<?php echo esc_attr( (string) $bbai_daily_remaining ); ?>">
						<?php echo esc_html( $bbai_free_limit_note ); ?>
					</p>
				<?php else : ?>
					<p class="bbai-daily-limit-note" data-bbai-daily-limit-note="1" hidden></p>
				<?php endif; ?>
				<p class="bbai-daily-usage-clarify" data-bbai-daily-usage-clarify="1">
					<?php esc_html_e( 'Credits count generations, including retries and titles. Images count what you saved.', 'beepbeep-ai-alt-text-generator' ); ?>
				</p>
			</div>

				<div class="bbai-daily-automation-box">
					<div>
						<h3><span aria-hidden="true">⚡</span><?php echo esc_html( $bbai_daily_autopilot_label ); ?></h3>
						<p><?php esc_html_e( 'Automatically generate ALT text for new media uploads.', 'beepbeep-ai-alt-text-generator' ); ?></p>
					</div>
				<a class="bbai-daily-switch" <?php echo $bbai_daily_button_attrs( $bbai_daily_autopilot_action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> role="button" aria-pressed="false"><span></span></a>
			</div>

			<div class="bbai-daily-side-actions">
				<a class="bbai-daily-btn bbai-daily-btn--secondary" <?php echo $bbai_daily_button_attrs( $bbai_daily_rescan ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<span aria-hidden="true">↻</span><?php echo esc_html( $bbai_daily_rescan['label'] ); ?>
				</a>
				<a class="bbai-daily-btn bbai-daily-btn--upgrade"<?php echo $bbai_daily_can_autopilot ? '' : ' data-bbai-free-only-prompt="1"'; ?> <?php echo $bbai_daily_button_attrs( $bbai_daily_upgrade ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
					<span aria-hidden="true">♛</span><?php echo esc_html( $bbai_daily_upgrade['label'] ); ?>
				</a>
			</div>

			<div class="bbai-daily-credit-box">
					<strong data-bbai-daily-credit-copy="1"><?php
					if ( $bbai_daily_remaining <= 0 ) {
						echo esc_html__( 'No credits remaining this month', 'beepbeep-ai-alt-text-generator' );
					} elseif ( $bbai_daily_remaining <= 5 ) {
						echo esc_html( sprintf(
							/* translators: %s: remaining monthly credit count. */
							_n( 'Only %s credit left this month', 'Only %s credits left this month', $bbai_daily_remaining, 'beepbeep-ai-alt-text-generator' ),
							number_format_i18n( $bbai_daily_remaining )
						) );
					} else {
						echo esc_html( sprintf(
							/* translators: 1: used credit count, 2: monthly credit limit. */
							__( '%1$s / %2$s', 'beepbeep-ai-alt-text-generator' ),
							number_format_i18n( $bbai_daily_used ),
							number_format_i18n( $bbai_daily_limit )
						) );
					}
					?></strong>
				<a <?php echo $bbai_daily_button_attrs( $bbai_daily_autopilot_action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php echo esc_html( $bbai_daily_autopilot_label ); ?><br><?php echo esc_html( $bbai_daily_can_autopilot ? __( 'Manage automatic generation', 'beepbeep-ai-alt-text-generator' ) : __( '(up to 1,000 images/month)', 'beepbeep-ai-alt-text-generator' ) ); ?></a>
			</div>
		</section>
	</div>

	<section class="bbai-daily-optimised-strip bbai-daily-card <?php echo esc_attr( $bbai_daily_strip_mod ); ?>" aria-label="<?php esc_attr_e( 'Optimisation summary', 'beepbeep-ai-alt-text-generator' ); ?>" data-bbai-daily-strip="1">
		<div class="bbai-daily-strip-check" aria-hidden="true" data-bbai-daily-strip-icon="1"><?php echo esc_html( $bbai_daily_complete ? '✓' : ( 'review' === $bbai_daily_focus ? '✓' : '!' ) ); ?></div>
		<div>
			<strong data-bbai-daily-strip-title="1"><?php echo esc_html( $bbai_daily_strip_title ); ?></strong>
			<p data-bbai-daily-strip-body="1"><?php echo esc_html( $bbai_daily_strip_body ); ?></p>
			</div>
			<div class="bbai-daily-strip-progress">
				<span data-bbai-daily-strip-progress-text="1"><?php echo esc_html( sprintf(
					/* translators: 1: optimised image count, 2: total image count. */
					__( '%1$s / %2$s images optimised', 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_optimised ),
					number_format_i18n( $bbai_daily_total )
				) ); ?></span>
			<div
				class="bbai-daily-meter bbai-daily-meter--segmented bbai-daily-meter--<?php echo esc_attr( $bbai_daily_optimised_meter_state ); ?>"
				data-bbai-daily-strip-meter="1"
				role="img"
				aria-label="<?php echo esc_attr( sprintf(
					/* translators: 1: optimised count, 2: review count, 3: missing count. */
					__( '%1$s images optimised, %2$s need review, %3$s missing ALT text', 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_optimised ),
					number_format_i18n( $bbai_daily_review ),
					number_format_i18n( $bbai_daily_missing )
				) ); ?>"
			>
				<span class="bbai-daily-meter__segment bbai-daily-meter__segment--optimised" data-bbai-daily-strip-segment="optimised" style="width: <?php echo esc_attr( $bbai_daily_segment_pct( $bbai_daily_optimised ) ); ?>%;"></span>
				<span class="bbai-daily-meter__segment bbai-daily-meter__segment--review" data-bbai-daily-strip-segment="review" style="width: <?php echo esc_attr( $bbai_daily_segment_pct( $bbai_daily_review ) ); ?>%;"></span>
				<span class="bbai-daily-meter__segment bbai-daily-meter__segment--missing" data-bbai-daily-strip-segment="missing" style="width: <?php echo esc_attr( $bbai_daily_segment_pct( $bbai_daily_missing ) ); ?>%;"></span>
			</div>
		</div>
		<a class="bbai-daily-btn bbai-daily-btn--primary" <?php echo $bbai_daily_button_attrs( $bbai_daily_autopilot_action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><span aria-hidden="true">⚡</span><?php echo esc_html( $bbai_daily_autopilot_label ); ?></a>
		<a class="bbai-daily-btn bbai-daily-btn--secondary" href="<?php echo esc_url( $bbai_daily_status_library_url ); ?>" data-action="navigate"><?php esc_html_e( 'View library status', 'beepbeep-ai-alt-text-generator' ); ?></a>
	</section>

	<section class="bbai-daily-insights" aria-label="<?php echo esc_attr__( 'Library insights', 'beepbeep-ai-alt-text-generator' ); ?>">
		<article class="bbai-daily-insight bbai-daily-insight--accessibility bbai-daily-card">
			<div class="bbai-daily-insight-head">
				<div class="bbai-daily-insight-icon" aria-hidden="true">⚚</div>
				<div>
					<p class="bbai-daily-eyebrow"><?php esc_html_e( 'Accessibility', 'beepbeep-ai-alt-text-generator' ); ?></p>
					<span class="bbai-daily-pill"><?php echo esc_html( $bbai_daily_coverage_pill ); ?></span>
				</div>
			</div>
				<h3><?php echo esc_html( sprintf(
					/* translators: %s: percentage of accessible images. */
					__( '%s%% of images accessible', 'beepbeep-ai-alt-text-generator' ),
					(string) $bbai_daily_pct
				) ); ?></h3>
				<p><?php esc_html_e( 'Every image has useful ALT text.', 'beepbeep-ai-alt-text-generator' ); ?></p>
				<strong><?php echo esc_html( sprintf(
					/* translators: 1: covered image count, 2: total image count. */
					__( '%1$s of %2$s images covered', 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_covered ),
					number_format_i18n( $bbai_daily_total )
				) ); ?></strong>
			<p><?php esc_html_e( 'Keep coverage at 100% as you upload.', 'beepbeep-ai-alt-text-generator' ); ?></p>
			<a class="bbai-daily-btn bbai-daily-btn--secondary" <?php echo $bbai_daily_button_attrs( $bbai_daily_autopilot_action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><span aria-hidden="true">⚡</span><?php echo esc_html( $bbai_daily_autopilot_label ); ?></a>
		</article>

		<article class="bbai-daily-insight bbai-daily-insight--time bbai-daily-card">
			<div class="bbai-daily-insight-head">
				<div class="bbai-daily-insight-icon" aria-hidden="true">◷</div>
				<div>
					<p class="bbai-daily-eyebrow"><?php esc_html_e( 'Time saved', 'beepbeep-ai-alt-text-generator' ); ?></p>
				</div>
			</div>
				<h3><?php echo esc_html( sprintf(
					/* translators: %s: estimated minutes saved. */
					_n( '%s min saved', '%s mins saved', $bbai_daily_time_saved, 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_time_saved )
				) ); ?></h3>
			<p><?php esc_html_e( 'Manual ALT writing avoided.', 'beepbeep-ai-alt-text-generator' ); ?></p>
			<strong><?php esc_html_e( 'Estimated from 2 mins per image.', 'beepbeep-ai-alt-text-generator' ); ?></strong>
				<p><?php esc_html_e( 'Use Autopilot to keep saving time.', 'beepbeep-ai-alt-text-generator' ); ?></p>
				<a class="bbai-daily-btn bbai-daily-btn--secondary" <?php echo $bbai_daily_button_attrs( $bbai_daily_autopilot_action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><span aria-hidden="true">⚡</span><?php echo esc_html( $bbai_daily_autopilot_label ); ?></a>
		</article>

		<article class="bbai-daily-insight bbai-daily-insight--seo bbai-daily-card">
			<div class="bbai-daily-insight-head">
				<div class="bbai-daily-insight-icon" aria-hidden="true">▟</div>
				<div>
					<p class="bbai-daily-eyebrow"><?php esc_html_e( 'SEO', 'beepbeep-ai-alt-text-generator' ); ?></p>
				</div>
			</div>
				<h3><?php echo esc_html( sprintf(
					/* translators: %s: optimised image count. */
					_n( '%s image optimised', '%s images optimised', $bbai_daily_optimised, 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_optimised )
				) ); ?></h3>
				<p><?php esc_html_e( 'Search engines can understand more of your media.', 'beepbeep-ai-alt-text-generator' ); ?></p>
				<strong><?php echo esc_html( sprintf(
					/* translators: %s: search-ready image count. */
					_n( '%s search-ready image', '%s search-ready images', $bbai_daily_optimised, 'beepbeep-ai-alt-text-generator' ),
					number_format_i18n( $bbai_daily_optimised )
				) ); ?></strong>
			<p><?php esc_html_e( 'Keep future uploads SEO-ready with Autopilot.', 'beepbeep-ai-alt-text-generator' ); ?></p>
			<a class="bbai-daily-btn bbai-daily-btn--secondary" <?php echo $bbai_daily_button_attrs( $bbai_daily_autopilot_action ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><span aria-hidden="true">⚡</span><?php echo esc_html( $bbai_daily_autopilot_label ); ?></a>
		</article>
	</section>

	<?php
	$bbai_titles_cross_sell_partial = BEEPBEEP_AI_PLUGIN_DIR . 'admin/partials/dashboard-titles-cross-sell.php';
	if ( is_readable( $bbai_titles_cross_sell_partial ) ) {
		require $bbai_titles_cross_sell_partial;
	}
	?>

	<div class="bbai-legacy-dashboard-runtime" hidden aria-hidden="true">
		<?php
		$bbai_logged_in_hero_partial = BEEPBEEP_AI_PLUGIN_DIR . 'admin/partials/dashboard-logged-in-hero.php';
		if ( is_readable( $bbai_logged_in_hero_partial ) ) {
			require $bbai_logged_in_hero_partial;
		}
		?>
	</div>
</section>
