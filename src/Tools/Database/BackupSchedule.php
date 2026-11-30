<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The backup schedule (TM-3009): when scheduled backups are taken and how many are kept.
 * Pure: the slots are computed in the time zone handed in — the site's.
 *
 * `day` is a weekday 0–6 (Sunday first) for a weekly schedule and a day 1–28 for a monthly
 * one — 28 so the day exists in every month — and is null for a daily one; `time` is the
 * hour, 0–23. A schedule is off until it is saved: backups appearing unasked would fill a
 * disk nobody was watching.
 */
final class BackupSchedule {

	public const FREQUENCIES = array( 'daily', 'weekly', 'monthly' );

	public const KEEP_COUNTS = array( 3, 5, 10, 20 );

	/**
	 * The schedule nothing has been saved over: the design's Weekly, Sunday, 3 am, last 5 —
	 * and off.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'enabled'   => false,
			'frequency' => 'weekly',
			'day'       => 0,
			'time'      => 3,
			'keep'      => 5,
			'tables'    => 'all',
			'compress'  => true,
			'skip_logs' => false,
			'last_run'  => 0,
		);
	}

	/**
	 * A stored or submitted schedule, every field brought into range; what cannot be read
	 * takes the default.
	 *
	 * @param mixed $value
	 * @return array<string,mixed>
	 */
	public static function normalize( $value ): array {
		$schedule = self::defaults();
		if ( ! is_array( $value ) ) {
			return $schedule;
		}

		$schedule['enabled'] = ! empty( $value['enabled'] );
		if ( in_array( $value['frequency'] ?? null, self::FREQUENCIES, true ) ) {
			$schedule['frequency'] = $value['frequency'];
		}
		$schedule['time'] = self::bounded( $value['time'] ?? null, 0, 23, 3 );
		$schedule['keep'] = in_array( (int) ( $value['keep'] ?? 0 ), self::KEEP_COUNTS, true ) ? (int) $value['keep'] : 5;

		if ( 'weekly' === $schedule['frequency'] ) {
			$schedule['day'] = self::bounded( $value['day'] ?? null, 0, 6, 0 );
		} elseif ( 'monthly' === $schedule['frequency'] ) {
			$schedule['day'] = self::bounded( $value['day'] ?? null, 1, 28, 1 );
		} else {
			$schedule['day'] = null;
		}

		$tables = $value['tables'] ?? 'all';
		if ( is_array( $tables ) ) {
			$non_empty = static function ( string $table ): bool {
				return '' !== $table;
			};
			$tables    = array_values( array_unique( array_filter( array_map( 'strval', $tables ), $non_empty ) ) );
		}
		$schedule['tables']    = is_array( $tables ) && array() !== $tables ? $tables : 'all';
		$schedule['compress']  = ! array_key_exists( 'compress', $value ) || ! empty( $value['compress'] );
		$schedule['skip_logs'] = ! empty( $value['skip_logs'] );
		$schedule['last_run']  = max( 0, (int) ( $value['last_run'] ?? 0 ) );

		return $schedule;
	}

	/**
	 * The first slot after `$now`, as a Unix time; null while the schedule is off.
	 *
	 * @param array<string,mixed> $schedule {@see self::normalize()}
	 */
	public static function next( array $schedule, int $now, \DateTimeZone $zone ): ?int {
		if ( ! (bool) $schedule['enabled'] ) {
			return null;
		}

		$slot = self::slot_on_or_before( $schedule, $now, $zone );

		return self::following( $schedule, $slot, $zone );
	}

	/**
	 * The latest slot at or before `$now`, as a Unix time — the one a tick decides whether
	 * it still owes.
	 *
	 * @param array<string,mixed> $schedule {@see self::normalize()}
	 */
	public static function slot_on_or_before( array $schedule, int $now, \DateTimeZone $zone ): int {
		$local = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		$slot  = $local->setTime( (int) $schedule['time'], 0, 0 );

		if ( 'weekly' === $schedule['frequency'] ) {
			$back = ( (int) $local->format( 'w' ) - (int) $schedule['day'] + 7 ) % 7;
			$slot = $slot->modify( '-' . $back . ' days' );
			if ( $slot->getTimestamp() > $now ) {
				$slot = $slot->modify( '-7 days' );
			}
		} elseif ( 'monthly' === $schedule['frequency'] ) {
			$slot = $slot->setDate( (int) $local->format( 'Y' ), (int) $local->format( 'n' ), (int) $schedule['day'] );
			if ( $slot->getTimestamp() > $now ) {
				$previous = $slot->modify( 'first day of last month' );
				$slot     = $previous->setDate( (int) $previous->format( 'Y' ), (int) $previous->format( 'n' ), (int) $schedule['day'] );
			}
		} elseif ( $slot->getTimestamp() > $now ) {
			$slot = $slot->modify( '-1 day' );
		}

		return $slot->getTimestamp();
	}

	/**
	 * The slot after `$slot`.
	 *
	 * @param array<string,mixed> $schedule {@see self::normalize()}
	 */
	private static function following( array $schedule, int $slot, \DateTimeZone $zone ): int {
		$local = ( new \DateTimeImmutable( '@' . $slot ) )->setTimezone( $zone );
		if ( 'weekly' === $schedule['frequency'] ) {
			$next = $local->modify( '+7 days' );
		} elseif ( 'monthly' === $schedule['frequency'] ) {
			$first = $local->modify( 'first day of next month' );
			$next  = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), (int) $schedule['day'] );
		} else {
			$next = $local->modify( '+1 day' );
		}

		return $next->setTime( (int) $schedule['time'], 0, 0 )->getTimestamp();
	}

	/**
	 * An integer within [`$min`, `$max`], or the fallback.
	 *
	 * @param mixed $value
	 */
	private static function bounded( $value, int $min, int $max, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		$value = (int) $value;

		return $value < $min || $value > $max ? $fallback : $value;
	}
}
