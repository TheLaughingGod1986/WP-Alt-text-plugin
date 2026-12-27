<?php
/**
 * Synthetic attachment and credit fixtures for isolated Smart Resume QA.
 * Invoked only through WP-CLI in the ephemeral CI installation.
 */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'BBAI_QA_ISOLATED' ) || ! BBAI_QA_ISOLATED
	|| 'local' !== wp_get_environment_type() || 'yes' !== get_option( 'bbai_smart_resume_qa_instance' )
	|| 'http://127.0.0.1:8888' !== home_url() ) {
	throw new RuntimeException( 'Smart Resume fixture requires the isolated CI WordPress instance.' );
}

$missing = (int) ( $args[0] ?? -1 );
$remaining = (int) ( $args[1] ?? -1 );
$source = (string) ( $args[2] ?? '' );
if ( $missing < 0 || $missing > 10 || $remaining < 0 || $remaining > 25 || ! in_array( $source, [ 'remote_usage', 'local_snapshot' ], true ) ) {
	throw new RuntimeException( 'Unexpected fixture inputs.' );
}

$ids = get_option( 'bbai_smart_resume_qa_attachments', [] );
if ( ! is_array( $ids ) || count( $ids ) !== 10 ) {
	$ids = [];
	// Real local image files, no remote requests or customer media.
	$upload = wp_upload_dir();
	wp_mkdir_p( $upload['path'] );
	for ( $i = 1; $i <= 10; $i++ ) {
		$name = 'qa-smart-resume-' . $i . '.png';
		$path = trailingslashit( $upload['path'] ) . $name;
		$image = imagecreatetruecolor( 320, 200 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 60, 90, 130 ) );
		imagepng( $image, $path );
		imagedestroy( $image );
		$id = wp_insert_attachment(
			[
				'post_mime_type' => 'image/png',
				'post_title' => 'QA only image ' . $i,
				'post_status' => 'inherit',
				'guid' => trailingslashit( $upload['url'] ) . $name,
			],
			$path,
			0,
			true
		);
		if ( is_wp_error( $id ) || ! $id ) {
			throw new RuntimeException( 'Could not create synthetic attachment.' );
		}
		update_attached_file( $id, $path );
		wp_update_attachment_metadata( $id, [ 'width' => 320, 'height' => 200, 'file' => _wp_relative_upload_path( $path ), 'sizes' => [] ] );
		$ids[] = $id;
	}
	update_option( 'bbai_smart_resume_qa_attachments', $ids );
}
foreach ( $ids as $i => $id ) {
	if ( $i < $missing ) {
		delete_post_meta( $id, '_wp_attachment_image_alt' );
	} else {
		update_post_meta( $id, '_wp_attachment_image_alt', 'Blue test illustration with a solid rectangular colour area' );
	}
}

// The account and usage records below are wholly synthetic. WordPress external
// HTTP is disabled in the test installation; no real account is contacted.
update_option( 'beepbeepai_jwt_token', 'isolated-qa-not-an-authentication-token' );
update_option( 'beepbeepai_user_data', [ 'email' => 'qa@example.invalid', 'name' => 'QA fixture', 'plan' => 'free' ] );
update_option( 'beepbeepai_free_credits_allocated', true );
set_transient( 'bbai_token_last_check', time(), HOUR_IN_SECONDS );
$used = 25 - $remaining;
$usage = [
	'used' => $used, 'limit' => 25, 'remaining' => $remaining,
	'credits_used' => $used, 'credits_total' => 25, 'credits_remaining' => $remaining,
	'plan' => 'free', 'plan_type' => 'free', 'auth_state' => 'authenticated',
	'quota_type' => 'monthly_account', 'source' => $source,
	'reset_date' => gmdate( 'Y-m-d', strtotime( '+1 month' ) ),
];
set_transient( 'bbai_usage_cache', $usage, HOUR_IN_SECONDS );
set_transient( 'opptibbai_usage_cache', $usage, HOUR_IN_SECONDS );
delete_transient( 'bbai_quota_cache' );

$coverage = [
	'total_images' => 10, 'images_missing_alt' => $missing,
	'images_with_alt' => 10 - $missing, 'needs_review_count' => 0,
	'optimized_count' => 10 - $missing, 'coverage_percent' => ( 10 - $missing ) * 10,
	'scanned_at' => time(),
];
set_transient( 'bbai_alt_coverage_scan_v4', $coverage, HOUR_IN_SECONDS );
set_transient( 'bbai_stats_v3', array_merge( $coverage, [ 'total' => 10, 'missing' => $missing, 'with_alt' => 10 - $missing ] ), HOUR_IN_SECONDS );
update_option(
	'bbai_e2e_dashboard_state_truth_fixture',
	[
		'state' => $remaining > 0 ? 'MISSING_ALT' : 'QUOTA_EXHAUSTED',
		'counts' => [ 'missing' => $missing, 'review' => 0, 'complete' => 10 - $missing, 'failed' => 0, 'total' => 10 ],
		'credits' => [ 'used' => $used, 'total' => 25, 'remaining' => $remaining, 'plan' => 'free', 'plan_slug' => 'free', 'is_pro' => false ],
		'job' => null,
		'site' => [ 'site_hash' => 'isolated-qa-fixture', 'has_connected_account' => true ],
		'resolution_sources' => [ 'state' => 'fixture', 'counts' => 'fixture', 'credits' => 'fixture', 'site' => 'fixture' ],
	],
	false
);
WP_CLI::success( 'Synthetic media and usage fixture ready.' );
