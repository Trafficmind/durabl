<?php
namespace Durabl\Plugin\Scanner\Settings;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Schedule settings — wp_options read/write.
 * All keys stored under OPTION_PREFIX . $key.
 */
class ScanSchedule {

	use ScanOptionSection;

	const OPTION_PREFIX = DURABL_PREFIX . 'scan_schedule_';

	// `enabled` defaults to true intentionally: existing sites that upgrade
	// and have no stored value will start scanning automatically.
	const DEFAULTS = array(
		'enabled'         => true,
		'mode'            => 'auto',
		'shortcut'        => 'once_daily',
		'start_time'      => self::START_AUTO,
		'custom_schedule' => array(),
	);

	/**
	 * `auto`: Durabl scans on the schedule below (frequency and start time, free on every
	 * plan). `manual`: no scan is ever booked — the operator starts every one.
	 */
	const MODES = array( 'auto', 'manual' );

	/**
	 * The id the mode is stored under. Not `mode`: that one holds the two modes of the
	 * earlier builds, whose `manual` booked the operator's own schedule, and the
	 * same word with two meanings cannot be told apart in the database. See {@see self::legacy_timing()}.
	 */
	const MODE_ID = 'scan_mode';

	/** The id of the old two modes; read only, until the first save under {@see self::MODE_ID}. */
	const LEGACY_MODE_ID = 'mode';

	/** The start time the old `manual` mode used when none was stored. */
	const LEGACY_START_TIME = '6:00 PM';

	/** Start time meaning "the off-peak hour Durabl picked for this site", see {@see ScanScheduler}. */
	const START_AUTO = 'auto';

	const SHORTCUTS = array(
		'once_daily',
		'twice_daily',
		'every_other_day',
		'weekdays',
		'weekends',
		'odd_days_weekends',
		'custom',
	);

	/**
	 * Valid start-time labels from 0:00 AM to 11:00 PM (24 entries).
	 *
	 * @return string[]
	 */
	public static function start_times(): array {
		$times = array();
		for ( $h = 0; $h < 24; $h++ ) {
			$period  = $h < 12 ? 'AM' : 'PM';
			$mod     = $h % 12;
			$display = 0 === $h ? 0 : ( 0 !== $mod ? $mod : 12 );
			$times[] = $display . ':00 ' . $period;
		}
		return $times;
	}

	/**
	 * What a start time may be: the automatic off-peak hour or one of the labelled hours.
	 *
	 * @return string[]
	 */
	public static function valid_start_times(): array {
		return array_merge( array( self::START_AUTO ), self::start_times() );
	}

	/**
	 * Whether the schedule books scans at all: switched on, and in the mode that schedules.
	 * Manual books none, whatever the switch says.
	 *
	 * @param array{enabled: bool, mode: string} $schedule {@see self::get()}.
	 */
	public static function runs_scans( array $schedule ): bool {
		return ! empty( $schedule['enabled'] ) && 'auto' === $schedule['mode'];
	}

	/**
	 * No descriptor list here, so DEFAULTS is the source; its `mode` is also the old
	 * mode's id, still read. The current mode's id and `auto_hour` (picked rather than
	 * defaulted) live outside it.
	 *
	 * @return string[]
	 */
	public static function option_ids(): array {
		$ids   = array_keys( self::DEFAULTS );
		$ids[] = self::MODE_ID;
		$ids[] = 'auto_hour';
		return $ids;
	}

	/**
	 * The saved schedule, each value checked against the choices it may take.
	 *
	 * @return array{enabled: bool, mode: string, shortcut: string, start_time: string, custom_schedule: array<int,array<int,bool>>}
	 */
	public static function get(): array {
		$p      = self::OPTION_PREFIX;
		$timing = self::stored_timing() ?? self::legacy_timing();
		$grid   = NetworkOptions::get( $p . 'custom_schedule', self::DEFAULTS['custom_schedule'] );

		return array(
			'enabled'         => (bool) NetworkOptions::get( $p . 'enabled', (int) self::DEFAULTS['enabled'] ),
			'mode'            => $timing['mode'],
			'shortcut'        => $timing['shortcut'],
			'start_time'      => $timing['start_time'],
			'custom_schedule' => self::normalize_custom_schedule( is_array( $grid ) ? $grid : array() ),
		);
	}

	/**
	 * Mode, frequency and start time as saved under the current modes, or null when nothing
	 * was saved under them yet.
	 *
	 * @return array{mode: string, shortcut: string, start_time: string}|null
	 */
	private static function stored_timing(): ?array {
		$p    = self::OPTION_PREFIX;
		$mode = NetworkOptions::get( $p . self::MODE_ID, null );
		if ( null === $mode || '' === $mode ) {
			return null;
		}

		$shortcut = (string) NetworkOptions::get( $p . 'shortcut', self::DEFAULTS['shortcut'] );
		$start    = (string) NetworkOptions::get( $p . 'start_time', self::DEFAULTS['start_time'] );

		return array(
			'mode'       => in_array( $mode, self::MODES, true ) ? $mode : self::DEFAULTS['mode'],
			'shortcut'   => in_array( $shortcut, self::SHORTCUTS, true ) ? $shortcut : self::DEFAULTS['shortcut'],
			'start_time' => in_array( $start, self::valid_start_times(), true ) ? $start : self::DEFAULTS['start_time'],
		);
	}

	/**
	 * What the values stored by earlier builds mean under the current modes — read, never
	 * rewritten, so it holds whatever path brought the build in. Then `auto` scanned once a
	 * day at the off-peak hour and ignored frequency and start time, and `manual` was the
	 * operator's own schedule. Both are Automatic now: the old `manual` with its frequency
	 * and start time (6:00 PM when none was stored), the old `auto` — and a fresh install —
	 * once a day at the off-peak hour, since a frequency left from an earlier `manual` was
	 * never in force. The switch is read as it is, so nothing that did not scan starts to.
	 *
	 * @return array{mode: string, shortcut: string, start_time: string}
	 */
	private static function legacy_timing(): array {
		$p = self::OPTION_PREFIX;
		if ( 'manual' !== NetworkOptions::get( $p . self::LEGACY_MODE_ID, null ) ) {
			return array(
				'mode'       => 'auto',
				'shortcut'   => self::DEFAULTS['shortcut'],
				'start_time' => self::START_AUTO,
			);
		}

		$shortcut = (string) NetworkOptions::get( $p . 'shortcut', self::DEFAULTS['shortcut'] );
		$start    = (string) NetworkOptions::get( $p . 'start_time', self::LEGACY_START_TIME );

		return array(
			'mode'       => 'auto',
			'shortcut'   => in_array( $shortcut, self::SHORTCUTS, true ) ? $shortcut : self::DEFAULTS['shortcut'],
			'start_time' => in_array( $start, self::start_times(), true ) ? $start : self::LEGACY_START_TIME,
		);
	}

	/**
	 * Persist schedule options. Missing keys are left untouched.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function update( array $data ): void {
		$p = self::OPTION_PREFIX;
		// The first save under the current modes writes out what the old values meant, so a
		// save naming only some fields cannot leave the rest to be read the new way.
		if ( null === self::stored_timing() ) {
			$data += self::legacy_timing();
		}
		if ( array_key_exists( 'enabled', $data ) ) {
			NetworkOptions::update( $p . 'enabled', (bool) $data['enabled'] ? 1 : 0, false );
		}
		if ( isset( $data['mode'] ) && in_array( $data['mode'], self::MODES, true ) ) {
			NetworkOptions::update( $p . self::MODE_ID, $data['mode'], false );
		}
		if ( isset( $data['shortcut'] ) && in_array( $data['shortcut'], self::SHORTCUTS, true ) ) {
			NetworkOptions::update( $p . 'shortcut', $data['shortcut'], false );
		}
		if ( isset( $data['start_time'] ) && in_array( $data['start_time'], self::valid_start_times(), true ) ) {
			NetworkOptions::update( $p . 'start_time', $data['start_time'], false );
		}
		if ( array_key_exists( 'custom_schedule', $data ) ) {
			NetworkOptions::update(
				$p . 'custom_schedule',
				self::normalize_custom_schedule( is_array( $data['custom_schedule'] ) ? $data['custom_schedule'] : array() ),
				false
			);
		}
	}

	/**
	 * Strip incoming data to only valid, typed schedule values.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $data ): array {
		$out = array();
		if ( array_key_exists( 'enabled', $data ) ) {
			$out['enabled'] = (bool) $data['enabled'];
		}
		if ( isset( $data['mode'] ) && is_string( $data['mode'] ) && in_array( $data['mode'], self::MODES, true ) ) {
			$out['mode'] = $data['mode'];
		}
		if ( isset( $data['shortcut'] ) && is_string( $data['shortcut'] ) && in_array( $data['shortcut'], self::SHORTCUTS, true ) ) {
			$out['shortcut'] = $data['shortcut'];
		}
		if ( isset( $data['start_time'] ) && is_string( $data['start_time'] ) && in_array( $data['start_time'], self::valid_start_times(), true ) ) {
			$out['start_time'] = $data['start_time'];
		}
		if ( array_key_exists( 'custom_schedule', $data ) ) {
			$out['custom_schedule'] = self::normalize_custom_schedule(
				is_array( $data['custom_schedule'] ) ? $data['custom_schedule'] : array()
			);
		}
		return $out;
	}

	public static function restore_defaults(): void {
		$p = self::OPTION_PREFIX;
		NetworkOptions::update( $p . 'enabled', (int) self::DEFAULTS['enabled'], false );
		NetworkOptions::update( $p . self::MODE_ID, self::DEFAULTS['mode'], false );
		NetworkOptions::update( $p . 'shortcut', self::DEFAULTS['shortcut'], false );
		NetworkOptions::update( $p . 'start_time', self::DEFAULTS['start_time'], false );
		NetworkOptions::update( $p . 'custom_schedule', self::DEFAULTS['custom_schedule'], false );
		// purge(), not delete(): restoring defaults is a user action nothing rewrites
		// afterwards, and the hour is in the copy-up inventory — so on a network converted
		// from a connected single site a plain delete holds only until the next update,
		// which copies the old hour back up and re-pins the automatic scan to it
		// ({@see NetworkOptions::purge()}).
		NetworkOptions::purge( $p . 'auto_hour' );
	}

	/**
	 * Stored hour (0-23) used for the automatic schedule. Picked once so a
	 * site keeps the same off-peak slot across reschedules. Returns null when
	 * no hour has been chosen yet.
	 */
	public static function get_auto_hour(): ?int {
		$stored = NetworkOptions::get( self::OPTION_PREFIX . 'auto_hour', null );
		if ( null === $stored || '' === $stored ) {
			return null;
		}
		$hour = (int) $stored;
		return ( $hour >= 0 && $hour <= 23 ) ? $hour : null;
	}

	public static function set_auto_hour( int $hour ): void {
		NetworkOptions::update( self::OPTION_PREFIX . 'auto_hour', max( 0, min( 23, $hour ) ), false );
	}

	/**
	 * Normalize a day-of-week × hour grid to the API contract:
	 * day 0–6 (0 = Sunday), hour 0–23, boolean values.
	 *
	 * @param array<mixed> $grid
	 * @return array<int,array<int,bool>>
	 */
	public static function normalize_custom_schedule( array $grid ): array {
		$normalized = array_fill( 0, 7, array_fill( 0, 24, false ) );

		foreach ( $grid as $day => $hours ) {
			$day_index = is_numeric( $day ) ? (int) $day : -1;
			if ( $day_index < 0 || $day_index > 6 || ! is_array( $hours ) ) {
				continue;
			}
			foreach ( $hours as $hour => $enabled ) {
				$hour_index = is_numeric( $hour ) ? (int) $hour : -1;
				if ( $hour_index < 0 || $hour_index > 23 ) {
					continue;
				}
				$normalized[ $day_index ][ $hour_index ] = (bool) $enabled;
			}
		}

		return $normalized;
	}

	/**
	 * Check whether a normalized custom schedule contains any enabled slot.
	 *
	 * @param array<int,array<int,bool>> $grid
	 */
	public static function custom_schedule_has_slots( array $grid ): bool {
		foreach ( $grid as $hours ) {
			foreach ( $hours as $enabled ) {
				if ( $enabled ) {
					return true;
				}
			}
		}
		return false;
	}
}
