<?php
declare(strict_types=1);

namespace BeepBeepAI\AltText\Integrations\Kling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once __DIR__ . '/class-contract.php';

/**
 * Explicit, opt-in import of a generated image. No hooks or endpoints are registered.
 * Caller must resolve the signed URL server-side from the user's completed provider task,
 * verify task ownership, and persist an import lock/result to prevent duplicate attachments.
 */
final class Media_Import {
	private const MAX_BYTES = 20 * 1024 * 1024;
	private const IMAGE_TYPES = [
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	];

	/** @return int|\WP_Error Attachment ID or a sanitized failure. */
	public static function import( string $url, array $allowed_hosts ) {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'upload_files' ) ) {
			return new \WP_Error( 'bbai_kling_forbidden', 'You cannot import images.' );
		}
		if ( ! Contract::allowed_asset_url( $url, $allowed_hosts ) || ! wp_http_validate_url( $url ) ) {
			return new \WP_Error( 'bbai_kling_asset_url', 'The image URL is not approved.' );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$tmp = wp_tempnam( 'oppti-generated-image' );
		if ( ! $tmp ) {
			return new \WP_Error( 'bbai_kling_temp', 'Could not prepare an image download.' );
		}
		try {
			// No bearer token, cookies, redirects or raw URL in errors.
			$response = wp_safe_remote_get( $url, [
				'timeout'             => 30,
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_BYTES + 1,
			] );
			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				return new \WP_Error( 'bbai_kling_download', 'Image download failed. Refresh the task result before retrying.' );
			}
			clearstatcache( true, $tmp );
			$size = filesize( $tmp );
			if ( ! $size || $size > self::MAX_BYTES ) {
				return new \WP_Error( 'bbai_kling_size', 'The image is empty or exceeds the import limit.' );
			}
			$type = wp_get_image_mime( $tmp );
			if ( ! isset( self::IMAGE_TYPES[ $type ] ) ) {
				return new \WP_Error( 'bbai_kling_type', 'Unsupported image format.' );
			}
			$dimensions = wp_getimagesize( $tmp );
			if ( ! $dimensions || $dimensions[0] < 1 || $dimensions[1] < 1
				|| $dimensions[0] > 8192 || $dimensions[1] > 8192
				|| $dimensions[0] * $dimensions[1] > 40000000 ) {
				return new \WP_Error( 'bbai_kling_dimensions', 'Unsupported image dimensions.' );
			}
			$name = 'oppti-generated-' . wp_generate_uuid4() . '.' . self::IMAGE_TYPES[ $type ];
			$checked = wp_check_filetype_and_ext( $tmp, $name );
			if ( ( $checked['type'] ?? '' ) !== $type || empty( $checked['ext'] ) ) {
				return new \WP_Error( 'bbai_kling_type', 'The image type could not be verified.' );
			}
			$id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0 );
			if ( is_wp_error( $id ) || ! $id ) {
				return new \WP_Error( 'bbai_kling_import', 'WordPress could not import the image.' );
			}
			// Do not automatically call the Alt Text API or change user credit settings.
			return (int) $id;
		} finally {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}
}
