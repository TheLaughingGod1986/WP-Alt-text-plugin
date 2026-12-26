<?php
/**
 * Date and optional local calendar reminder for a shared credit reset.
 *
 * @package BeepBeep_AI
 */

namespace BeepBeepAI\AltTextGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Credit_Reset {
	/**
	 * Only the original, zoned API instant can support a dated reminder.
	 * Legacy reset_date and reset_timestamp may be local estimates.
	 */
	public static function from_usage( array $usage, int $now ): ?array {
		$raw = $usage['confirmed_reset_at'] ?? null;
		if ( ! empty( $usage['is_trial'] ) || 'trial' === ( $usage['plan'] ?? '' )
			|| 'anonymous' === ( $usage['auth_state'] ?? '' ) || ! is_string( $raw )
			|| ! preg_match( '/^\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-3]):[0-5]\d|[+-]14:00)$/D', $raw ) ) {
			return null;
		}

		try {
			$date   = new \DateTimeImmutable( $raw );
			$errors = \DateTimeImmutable::getLastErrors();
		} catch ( \Exception $e ) {
			return null;
		}
		$reset = $date->getTimestamp();
		if ( $reset <= $now || ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) ) {
			return null;
		}

		// One display alarm at 09:00 UTC or the reset itself if later.
		$morning = $date->setTimezone( new \DateTimeZone( 'UTC' ) )->setTime( 9, 0 )->getTimestamp();
		$start   = max( $morning, $reset + ( (int) $date->format( 'u' ) > 0 ? 1 : 0 ) );
		$format  = 'Ymd\THis\Z';
		$event   = implode(
			"\r\n",
			array(
				'BEGIN:VCALENDAR',
				'VERSION:2.0',
				'PRODID:-//OpptiAI//Credits//EN',
				'BEGIN:VEVENT',
				'UID:credits-' . gmdate( $format, $reset ) . '@oppti.dev',
				'DTSTAMP:' . gmdate( $format, $now ),
				'DTSTART:' . gmdate( $format, $start ),
				'DURATION:PT5M',
				'TRANSP:TRANSPARENT',
				'SUMMARY:Check OpptiAI credits',
				'BEGIN:VALARM',
				'ACTION:DISPLAY',
				'TRIGGER:PT0S',
				'DESCRIPTION:Check OpptiAI credits',
				'END:VALARM',
				'END:VEVENT',
				'END:VCALENDAR',
				'',
			)
		);

		return array(
			'timestamp' => $reset,
			'calendar'  => $event,
		);
	}
}
