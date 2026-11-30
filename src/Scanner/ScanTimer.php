<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Runtime timer for a single scan step.
 *
 * Tracks two independent deadlines:
 *
 *   Stage deadline — fires when the current HTTP request has consumed its
 *   per-request budget (stage_seconds measured from REQUEST_TIME_FLOAT).
 *   A stage timeout causes the active check to pause and serialize its cursor
 *   so the next loopback request can resume from the same file.
 *
 *   Total deadline — fires when the overall scan has consumed its global
 *   budget (total_seconds measured from $scan_started_at).  After each
 *   run_chunk() call ScanRunService checks total_exceeded(); if true it marks
 *   the run as timed-out instead of scheduling another loopback.
 *
 * Both deadlines are checked per-file inside scan_known_files() via
 * exceeded(), which returns true when either limit fires.  ScanRunService
 * then uses total_exceeded() to decide whether to continue or abort.
 *
 * Time limits are read from wp_options so they can be tuned per-install:
 *   durabl_scan_stage_timeout  (default: 5 s)
 *   durabl_scan_total_timeout  (default: 10800 s / 3 h)
 *
 * The public Performance settings may override these values at construction
 * time. A value of 0 means "use the option/default fallback", not "disable
 * the limit".
 *
 * Use ScanTimer::from_options() in production.  The constructor is public
 * for unit tests that need deterministic deadlines.
 */
class ScanTimer {

	const DEFAULT_STAGE_SECONDS = 5;
	const DEFAULT_TOTAL_SECONDS = 10800;

	/**
	 * Cap applied to PHP's max_execution_time before halving it.
	 * Prevents excessively long stages on hosts with generous or unlimited limits.
	 */
	const MAX_INI_STAGE_SECONDS = 90;

	const OPTION_STAGE = DURABL_PREFIX . 'scan_stage_timeout';
	const OPTION_TOTAL = DURABL_PREFIX . 'scan_total_timeout';

	/**
	 * Unix timestamp (with microseconds) at which the stage budget expires.
	 *
	 * @var float
	 */
	private $stage_deadline;

	/**
	 * Effective per-request budget in seconds.
	 *
	 * @var int
	 */
	private $stage_seconds;

	/**
	 * Unix timestamp (with microseconds) at which the total budget expires.
	 *
	 * @var float
	 */
	private $total_deadline;

	/**
	 * Reads both limits from wp_options and constructs the timer.
	 * Use this in production code; pass $scan_started_at from the checkpoint.
	 *
	 * @param float $scan_started_at Unix timestamp (microtime precision) when the scan began.
	 * @param int   $stage_override  Explicit stage timeout from Performance settings. 0 keeps the option/default fallback.
	 * @param int   $total_override  Explicit total timeout from Performance settings. 0 keeps the option/default fallback.
	 */
	public static function from_options( float $scan_started_at, int $stage_override = 0, int $total_override = 0 ): self {
		$requested = $stage_override > 0
			? $stage_override
			: (int) NetworkOptions::get( self::OPTION_STAGE, self::DEFAULT_STAGE_SECONDS );

		$stage = max( 1, self::cap_stage_seconds( $requested ) );

		return new self( $stage, self::total_seconds( $total_override ), $scan_started_at );
	}

	/**
	 * The total-scan budget in seconds: the Performance setting when set, else the
	 * option/default. One resolution shared by the timer and the watchdog, so the
	 * two never disagree about how long a scan may take.
	 *
	 * @param int $override Explicit total timeout from Performance settings. 0 keeps the option/default fallback.
	 */
	public static function total_seconds( int $override = 0 ): int {
		$total = $override > 0
			? $override
			: (int) NetworkOptions::get( self::OPTION_TOTAL, self::DEFAULT_TOTAL_SECONDS );

		return max( 1, $total );
	}

	/**
	 * Caps the requested stage timeout so it never exceeds half of PHP's hard
	 * execution limit, ensuring the cooperative ScanTimer pause always fires
	 * before PHP can hard-kill the process. Uses floor(ini/2), bounded by
	 * DEFAULT_STAGE_SECONDS..MAX_INI_STAGE_SECONDS. When PHP runs in unlimited
	 * mode (max_execution_time = 0) the requested value is returned unchanged.
	 *
	 * @param int      $requested  Desired stage timeout in seconds (>= 1).
	 * @param int|null $ini_limit  PHP max_execution_time override; null reads ini_get (tests pass explicit value).
	 */
	public static function cap_stage_seconds( int $requested, ?int $ini_limit = null ): int {
		$ini = $ini_limit ?? (int) @ini_get( 'max_execution_time' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( $ini <= 0 ) {
			// PHP unlimited mode — no cap needed.
			return max( self::DEFAULT_STAGE_SECONDS, $requested );
		}

		$safe_ini = min( $ini, self::MAX_INI_STAGE_SECONDS );
		$max_safe = max( self::DEFAULT_STAGE_SECONDS, (int) floor( $safe_ini / 2 ) );

		return min( $requested > 0 ? $requested : self::DEFAULT_STAGE_SECONDS, $max_safe );
	}

	/**
	 * Initialises both deadlines from explicit values.
	 *
	 * @param int   $stage_seconds   Per-request budget in seconds.
	 * @param int   $total_seconds   Total-scan budget in seconds.
	 * @param float $scan_started_at Unix timestamp (microtime precision) when the scan began.
	 */
	public function __construct( int $stage_seconds, int $total_seconds, float $scan_started_at ) {
		$request_start        = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$this->stage_seconds  = $stage_seconds;
		$this->stage_deadline = $request_start + $stage_seconds;
		$this->total_deadline = $scan_started_at + $total_seconds;
	}

	/**
	 * Returns the resolved per-request stage budget used by this timer.
	 */
	public function stage_seconds(): int {
		return $this->stage_seconds;
	}

	/**
	 * Returns true when the per-request stage budget is exhausted.
	 * Signal: pause current check and resume on the next loopback.
	 */
	public function stage_exceeded(): bool {
		return microtime( true ) >= $this->stage_deadline;
	}

	/**
	 * Returns true when the total scan budget is exhausted.
	 * Signal: ScanRunService should abort the scan rather than scheduling
	 * another loopback.
	 */
	public function total_exceeded(): bool {
		return microtime( true ) >= $this->total_deadline;
	}

	/**
	 * Returns true when either the stage or total budget is exhausted.
	 * Use this inside per-file loops to decide when to stop and return state.
	 */
	public function exceeded(): bool {
		return $this->stage_exceeded() || $this->total_exceeded();
	}
}
