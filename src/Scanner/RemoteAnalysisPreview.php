<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The free remote analysis preview (TM-2962): what an installation without a
 * subscription gets from the remote malware analysis — one pass in a full scan
 * at most once in WINDOW_SECONDS, reported as one summary finding. The panel
 * enforces the same window per installation and answers a preview with totals
 * only, never a verdict per file; this record is what keeps the plugin from
 * asking before the window ends, and what the scan page reads for the summary.
 *
 * One network-scoped option, born there and read only by the scanner, so it is
 * in neither `NetworkOptionsMigrator::keys()` nor the prime.
 */
class RemoteAnalysisPreview {

	/** Network option holding the record. */
	const OPTION = DURABL_PREFIX . 'scan_remote_preview';

	/** How often a preview may run: the panel's window. */
	const WINDOW_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * Most files a record names. The panel analyses a few hundred files a window
	 * for a preview, so this bounds the option, not the analysis.
	 */
	const MAX_FILES = 500;

	/**
	 * How long before the window ends the totals of an awaiting summary stop
	 * being read: after the window the panel answers zero totals, as for an
	 * empty window, so a read must land well inside it.
	 */
	const SETTLE_MARGIN_SECONDS = HOUR_IN_SECONDS;

	/**
	 * Whether a preview may run now: the window since the last one has passed
	 * and the panel has not asked to wait longer.
	 */
	public static function due( ?int $now = null ): bool {
		$now = null === $now ? time() : $now;
		return $now >= self::next_at();
	}

	/** When the next preview may run; 0 when one may run now. */
	public static function next_at(): int {
		$state = self::state();
		$after = $state['analyzed_at'] > 0 ? $state['analyzed_at'] + self::WINDOW_SECONDS : 0;
		return max( $after, $state['retry_at'] );
	}

	/**
	 * The stored record. `files` are the absolute paths a preview sent — the
	 * panel never says which of them it flagged — or, after a collapse, the
	 * files the full analysis flagged: what a subscription later asks the panel
	 * about. `awaiting` marks counts the panel has not answered yet: set when a
	 * window starts, cleared by the totals or by a write that replaces the
	 * summary; `settle_attempts` counts the later reads of them and `settle_at`
	 * is when the next one is due
	 * ({@see \Durabl\Plugin\Service\RemoteAnalysisTierService::settle()}).
	 *
	 * @return array{analyzed_at:int,retry_at:int,run_id:int,total:int,checked:int,flagged:int,settle_attempts:int,settle_at:int,awaiting:bool,files:string[]}
	 */
	public static function state(): array {
		$raw = NetworkOptions::get( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();

		$state = array();
		foreach ( array( 'analyzed_at', 'retry_at', 'run_id', 'total', 'checked', 'flagged', 'settle_attempts', 'settle_at' ) as $key ) {
			$state[ $key ] = max( 0, (int) ( $raw[ $key ] ?? 0 ) );
		}
		$state['awaiting'] = true === ( $raw['awaiting'] ?? false );
		$state['files']    = self::paths( $raw['files'] ?? array() );
		return $state;
	}

	/**
	 * Starts a window for $run_id: a pass the panel answered has spent its
	 * quota, so the next preview waits for the window whether or not this run
	 * finishes. The record describes this window alone from now on — no counts
	 * and no files yet, its totals awaited — so a run stopped after its first
	 * upload never reports the last window's counts under this window's time.
	 * Only the panel's own deferral (`retry_at`) is kept.
	 */
	public static function start_window( int $run_id, ?int $now = null ): void {
		$state = self::state();

		NetworkOptions::update(
			self::OPTION,
			array(
				'analyzed_at'     => null === $now ? time() : $now,
				'retry_at'        => $state['retry_at'],
				'run_id'          => max( 0, $run_id ),
				'total'           => 0,
				'checked'         => 0,
				'flagged'         => 0,
				'settle_attempts' => 0,
				'settle_at'       => 0,
				'awaiting'        => true,
				'files'           => array(),
			),
			false
		);
	}

	/**
	 * Marks the counts as awaiting the panel's totals, or no longer awaiting
	 * them; either way the reads start again, with none booked.
	 */
	public static function await_summary( bool $awaiting ): void {
		$state                    = self::state();
		$state['awaiting']        = $awaiting;
		$state['settle_attempts'] = 0;
		$state['settle_at']       = 0;

		NetworkOptions::update( self::OPTION, $state, false );
	}

	/**
	 * Counts one more read of the awaited totals that brought none.
	 *
	 * @return int The reads counted so far.
	 */
	public static function count_settle_attempt(): int {
		$state = self::state();
		++$state['settle_attempts'];

		NetworkOptions::update( self::OPTION, $state, false );
		return $state['settle_attempts'];
	}

	/**
	 * Records when the next read of the awaited totals is due, for every blog
	 * whose cron holds a settle event. Nothing is recorded once the wait ended.
	 */
	public static function settle_at( int $at ): void {
		$state = self::state();
		if ( ! $state['awaiting'] ) {
			return;
		}
		$state['settle_at'] = max( 0, $at );

		NetworkOptions::update( self::OPTION, $state, false );
	}

	/**
	 * Until when the awaited totals may still be read: the window's end less
	 * SETTLE_MARGIN_SECONDS; 0 for a record with no window.
	 *
	 * @param array{analyzed_at:int} $state
	 */
	public static function settle_until( array $state ): int {
		$analyzed_at = (int) $state['analyzed_at'];
		return $analyzed_at > 0 ? $analyzed_at + self::WINDOW_SECONDS - self::SETTLE_MARGIN_SECONDS : 0;
	}

	/**
	 * Records the run, counts and files a summary stands for, without touching
	 * the window: a preview's (whose window started with its first answer), a
	 * summary carried into a later run, one built from earlier findings, or the
	 * counts of a pass that was not a preview.
	 *
	 * @param array{total:int,checked:int,flagged:int} $counts
	 * @param string[]                                  $files
	 */
	public static function remember( int $run_id, array $counts, array $files = array() ): void {
		NetworkOptions::update( self::OPTION, self::with_counts( self::state(), $run_id, $counts, $files ), false );
	}

	/**
	 * Records counts that answer the window, like remember(), and ends the wait
	 * for its totals: the panel's own totals, or a write that replaces the
	 * summary they would have replaced (a full analysis, a collapse, an upgrade).
	 *
	 * @param array{total:int,checked:int,flagged:int} $counts
	 * @param string[]                                  $files
	 */
	public static function remember_settled( int $run_id, array $counts, array $files = array() ): void {
		$state                    = self::with_counts( self::state(), $run_id, $counts, $files );
		$state['awaiting']        = false;
		$state['settle_attempts'] = 0;
		$state['settle_at']       = 0;

		NetworkOptions::update( self::OPTION, $state, false );
	}

	/**
	 * Records that the panel refused a preview until $retry_at (its quota
	 * window is spent), so no scan asks again before then.
	 */
	public static function defer_until( int $retry_at ): void {
		$state             = self::state();
		$state['retry_at'] = max( $state['retry_at'], $retry_at );

		NetworkOptions::update( self::OPTION, $state, false );
	}

	/**
	 * The record with a pass's run, counts and files.
	 *
	 * @param array<string,mixed>                                   $state
	 * @param array{total:int,checked:int,flagged:int} $counts
	 * @param string[]                                  $files
	 * @return array<string,mixed>
	 */
	private static function with_counts( array $state, int $run_id, array $counts, array $files ): array {
		$state['run_id'] = max( 0, $run_id );
		foreach ( array( 'total', 'checked', 'flagged' ) as $key ) {
			$state[ $key ] = max( 0, (int) ( $counts[ $key ] ?? 0 ) );
		}
		$state['files'] = self::paths( $files );
		return $state;
	}

	/**
	 * Normalises a stored list of paths: strings only, unique, at most MAX_FILES.
	 *
	 * @param mixed $raw
	 * @return string[]
	 */
	private static function paths( $raw ): array {
		$non_empty = static function ( string $path ): bool {
			return '' !== $path;
		};
		$paths     = array_values( array_unique( array_filter( array_map( 'strval', (array) $raw ), $non_empty ) ) );
		return array_slice( $paths, 0, self::MAX_FILES );
	}
}
