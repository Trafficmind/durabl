<?php
namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes user-supplied date filters into the form upstream services parse.
 *
 * The frontend date pickers emit a bare `Y-m-d`, but the platform parses
 * range bounds with Go's `time.Parse(time.RFC3339, …)`, which rejects a date
 * without a time/zone. This helper expands a bare date into a full UTC instant
 * at a day boundary so the range stays inclusive.
 */
class DateHelper {

	/**
	 * Expand a date filter into an RFC3339 UTC instant.
	 *
	 * A bare `Y-m-d` becomes the start of that day (`…T00:00:00Z`) or, when
	 * `$end_of_day` is true, the end of it (`…T23:59:59Z`) so a `[from, to]`
	 * range covers both endpoints in full. An already-complete timestamp is
	 * re-emitted in UTC; anything unparseable yields null so callers can drop
	 * the filter instead of letting the upstream reject the whole request.
	 */
	public static function to_rfc3339( string $value, bool $end_of_day = false ): ?string {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		$utc = new \DateTimeZone( 'UTC' );

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $utc );
		// PHP 8.2+ returns false from getLastErrors() when the parse was clean;
		// earlier versions return an array with zeroed counts. Treat both as clean.
		$errs  = \DateTimeImmutable::getLastErrors();
		$clean = false === $errs || ( empty( $errs['warning_count'] ) && empty( $errs['error_count'] ) );
		if ( false !== $date && $clean ) {
			$date = $end_of_day ? $date->setTime( 23, 59, 59 ) : $date->setTime( 0, 0, 0 );
			return $date->format( 'Y-m-d\TH:i:s\Z' );
		}

		try {
			return ( new \DateTimeImmutable( $value ) )->setTimezone( $utc )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( \Exception $e ) {
			return null;
		}
	}
}
