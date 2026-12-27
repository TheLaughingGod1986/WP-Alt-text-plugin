<?php
/**
 * Credit-aware next pass for the logged-in ALT text dashboard.
 *
 * @package BeepBeep_AI
 */

namespace BeepBeepAI\AltTextGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Dashboard_Resume {
	// Match handleGenerateMissing's fetchBulkImageIds('missing', 500) batch cap.
	private const MAX_BATCH = 500;

	/**
	 * Use the current missing attachment count as the durable backlog.
	 * This is a display/selection bound, not a new quota or entitlement check.
	 *
	 * @param int   $missing Current missing image count.
	 * @param mixed $remaining Remaining credits in the dashboard snapshot, or null.
	 * @param string $source Usage snapshot source.
	 * @return array{mode:string,batch:int,deferred:int}
	 */
	public static function for_missing( int $missing, $remaining, string $source ): array {
		$missing = max( 0, $missing );
		if ( 0 === $missing ) {
			return [ 'mode' => 'none', 'batch' => 0, 'deferred' => 0 ];
		}
		if ( ! is_numeric( $remaining ) ) {
			return [ 'mode' => 'unknown', 'batch' => 0, 'deferred' => $missing ];
		}
		$estimated = '' === $source || 0 === strpos( strtolower( $source ), 'local_' );
		$batch = min( $missing, max( 0, (int) $remaining ), self::MAX_BATCH );
		$mode  = $batch > 0
			? ( $estimated ? 'estimate' : 'generate' )
			: ( $estimated ? 'unknown' : 'manual' );
		return [
			'mode'     => $mode,
			'batch'    => $batch,
			'deferred' => $missing - $batch,
		];
	}
}
