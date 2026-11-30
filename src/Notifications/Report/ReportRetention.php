<?php

namespace Durabl\Plugin\Notifications\Report;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a scheduled report figure can be compared with the period before it.
 *
 * A report compares its calendar period with the previous calendar period of the same length
 * ({@see \Durabl\Plugin\Notifications\Events\Reports\ReportPeriod::previous()}): the day, the
 * Monday–Sunday week or the calendar month before. Each figure is read from one source, and each
 * source keeps its rows for a fixed time: the sign-in history
 * ({@see \Durabl\Plugin\Service\LoginAttemptsService::MAX_AGE_DAYS}), a traffic aggregate tier
 * ({@see \Durabl\Plugin\Tools\Analytics\AnalyticsTier::retention_seconds()}). A range that starts
 * before `now - retention` has lost rows, so its count is too low and a change computed from it
 * is wrong. When the report period or the comparison period starts before that limit, the
 * figure carries no `previous`, and neither copy of the email shows an arrow or a percentage
 * for it. The figure itself is still reported. The limit is inclusive: a range that starts
 * exactly at `now - retention` is complete.
 *
 * Retention periods are not changed for the reports; a figure whose source keeps its rows
 * without a time limit is always compared.
 */
final class ReportRetention {

	/**
	 * Whether a source that keeps rows for `$retention_seconds` still holds every row of the
	 * report period and of the comparison period at `$now`.
	 *
	 * @param int $since             Start of the report period (Unix time, inclusive).
	 * @param int $previous_since    Start of the comparison period (Unix time, inclusive).
	 * @param int $retention_seconds How long the source keeps a row.
	 * @param int $now               The time of the read (Unix time).
	 */
	public static function compares( int $since, int $previous_since, int $retention_seconds, int $now ): bool {
		return min( $since, $previous_since ) >= $now - $retention_seconds;
	}
}
