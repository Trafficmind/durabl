<?php

namespace Durabl\Plugin\Cron;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the body of a cron job **once per network per window**, for the jobs whose
 * subject the whole network shares.
 *
 * WP-Cron has no network scope: the `cron` option lives in each blog's `wp_options`,
 * so a recurring event booked by {@see CronRegistry} exists once *per blog* and fires
 * once per blog. That is right for anything a blog owns, and wrong for the jobs whose
 * subject is shared — the `request_logs` retention trim (one table, one row cap), the
 * `metric_logs` retention pass (one table, one age and row cap), the
 * file-log prune and the log shipping (one `wp-content/durabl` tree, one outbox),
 * the aggregate tiers' retention (one cutoff per table, walked on a purge index that
 * carries no `blog_id`).
 * On a ten-blog network those bodies ran ten times: ten `COUNT(*)`s and ten `DELETE`s
 * over the same table, ten walks of the same directory, ten concurrent drains of the
 * same outbox racing each other's prefix rewrites.
 *
 * Two mechanisms, and both are needed:
 *
 *  - **A network-wide {@see NamedLock}, acquired fail-fast.** WP-Cron fires every
 *    blog's due event in the same sweep, so the duplicates are genuinely concurrent.
 *    A refused lock means another blog is running this job *right now*, and the answer
 *    is to skip, not to queue behind it.
 *  - **A network-scoped `last_run` marker.** The lock alone only serialises the
 *    duplicates, it does not remove them: blog 2's tick would simply wait its turn and
 *    then redo the work. `$window_seconds` is how long a completed run suppresses the
 *    next one; pass `0` for a job that is a resumable queue, where a second pass in the
 *    same window is useful work rather than a duplicate ({@see \Durabl\Plugin\Logging\LogShipper}).
 *
 * **Single-site takes neither** — no lock, no marker, no option row: there is one blog,
 * so the body runs exactly as it did before this class existed.
 *
 * **The marker is stamped before the body runs, not after.** A body that throws would
 * otherwise be retried by every other blog's event in the same window — N crashes, and
 * for the nightly job N attempts at an `OPTIMIZE TABLE`. Every consumer here is a
 * periodic, idempotent retention pass, so work lost to a failed run is simply done by
 * the next tick.
 *
 * Booking stays per blog and outside the guard: each blog must keep its own chain
 * armed ({@see \Durabl\Plugin\RequestLog\RequestLogsPurger::schedule_next_nightly()}),
 * or the one blog that happened to win the guard would be the only one still scheduling.
 */
final class NetworkJobGuard {

	/**
	 * The daily certificate check behind `site.ssl_expiring`
	 * ({@see \Durabl\Plugin\Notifications\Events\Site\SslExpiryWatch}): one address per network, so one
	 * question to the platform a day, not one per blog.
	 */
	public const JOB_SSL_CHECK = 'ssl_check';

	/**
	 * The hourly tick of the scheduled reports ({@see \Durabl\Plugin\Notifications\Events\Reports\ReportSender}):
	 * one set of reports per installation, so one turn per network.
	 */
	public const JOB_REPORTS = 'reports';

	/** Retention trim of `request_logs` — one shared table, one row cap. */
	public const JOB_REQUEST_LOGS_TRIM = 'request_logs_trim';

	/** The nightly request-log pass: age purge, count trim, table maintenance. */
	public const JOB_REQUEST_LOGS_NIGHTLY = 'request_logs_nightly';

	/** Hourly age and balanced-cap retention over the shared `metric_logs` table. */
	public const JOB_METRIC_LOGS_RETENTION = 'metric_logs_retention';

	/** Hourly age purge of the shared `login_attempts` table. */
	public const JOB_LOGIN_ATTEMPTS_PURGE = 'login_attempts_purge';

	/** Hourly sweep of the session activity entries in the shared user meta. */
	public const JOB_SESSION_ACTIVITY_SWEEP = 'session_activity_sweep';

	/** Hourly age and row-cap purge of the shared `custom_rules_logs` table. */
	public const JOB_CUSTOM_RULES_LOGS_PURGE = 'custom_rules_logs_purge';

	/** Hourly retention purge of this network's audit log records. */
	public const JOB_ACTION_LOGS_PURGE = 'action_logs_purge';

	/** Hourly expiry purge of the restorable copies of files the scanner deleted. */
	public const JOB_SCAN_FILE_BACKUPS_PURGE = 'scan_file_backups_purge';

	/** Minute-level report of failed sign-ins to the panel. */
	public const JOB_LOGIN_FAILURES_REPORT = 'login_failures_report';

	/** Sending this network's audit log to the platform. */
	public const JOB_ACTION_LOGS_SHIP = 'action_logs_ship';

	/** Hourly age purge of the shared `recaptcha_scores` table. */
	public const JOB_RECAPTCHA_SCORES_PURGE = 'recaptcha_scores_purge';

	/** File-log retention over the shared `wp-content/durabl` tree. */
	public const JOB_LOGS_PRUNE = 'logs_prune';

	/** Draining the shared shipping outbox. */
	public const JOB_LOG_SHIPPING = 'log_shipping';

	/** Daily retention sweep of the four aggregate tiers — one retention per table. */
	public const JOB_AGGREGATE_PURGE = 'aggregate_purge';

	/**
	 * The daily static-file prefix recalibration
	 * ({@see \Durabl\Plugin\RequestLog\StaticProxyCalibration}). Its subject is the
	 * server in front of the install and its answer is one network option, so N blogs would
	 * each spend two loopback requests a day to write the same value.
	 */
	public const JOB_STATIC_PROXY_CALIBRATION = 'static_proxy_calibration';

	/**
	 * Folding for the blogs whose own WP-Cron never fires
	 * ({@see \Durabl\Plugin\Tools\Analytics\Rollup\RollupSweeper}). Network-wide
	 * because the subject is other blogs' backlogs: N ticks asking the same question would
	 * fold the same rows N times.
	 */
	public const JOB_ROLLUP_SWEEP = 'rollup_sweep';

	/**
	 * Daily refresh of the panel-delivered trusted-proxy presets and platform user
	 * agents. One webserver per network, so one set of presets — and the cron handler
	 * forces the refresh past the service's own cooldown
	 * ({@see \Durabl\Plugin\Service\DetectProxyService::OPTION_PRESET_RANGES_CHECK}),
	 * which is exactly what would let N blogs each issue the same upstream fetch.
	 */
	public const JOB_PRESETS_REFRESH = 'presets_refresh';

	/**
	 * Reporting the network's blogs upstream
	 * ({@see \Durabl\Plugin\Service\NetworkSitesSyncService}). The subject is
	 * the whole network under one installation token, so N blogs would each send
	 * the same walk — and each under its own generation, so the last one to finish
	 * would sweep the rows the others had just written.
	 */
	public const JOB_NETWORK_SITES_SYNC = 'network_sites_sync';

	/**
	 * A scheduled scan — one filesystem, so one scan. Every blog books the slot and all
	 * derive the same second for it ({@see \Durabl\Plugin\Scanner\ScanScheduler}),
	 * so the lock collapses the common case; the window covers a lagging cron sweep.
	 */
	public const JOB_SCAN_RUN = 'scan_run';

	/**
	 * The one-off fill of the network's edge index
	 * ({@see \Durabl\Plugin\Cron\EdgeCoverageBackfill}). Every blog that served a
	 * network admin screen may have booked it; one walk is enough.
	 */
	public const JOB_EDGE_INDEX_BACKFILL = 'edge_index_backfill';

	/**
	 * The hourly refresh of the local copy of the zone's WAF configuration
	 * ({@see \Durabl\Plugin\Service\WafLocalMirror::sync()}): one copy in the
	 * network's tables, so one pull per network per hour, whichever blog's heartbeat
	 * gets there first.
	 */
	public const JOB_WAF_MIRROR = 'waf_mirror';

	/**
	 * The hourly check behind the daily refresh of Tools → Database's storage figures
	 * ({@see \Durabl\Plugin\Service\DiskUsageService::refresh_if_stale()}): one
	 * filesystem per installation, so one check per network, whichever blog ticks first.
	 */
	public const JOB_STORAGE_REFRESH = 'storage_refresh';

	/**
	 * The same check for Database storage
	 * ({@see \Durabl\Plugin\Service\DatabaseStorageService::refresh_if_stale()}), run
	 * from the same hourly tick: one database per installation, so one check per network.
	 */
	public const JOB_DB_STORAGE_REFRESH = 'db_storage_refresh';

	/**
	 * The hourly database backup check
	 * ({@see \Durabl\Plugin\Service\DatabaseBackupService::tick()}): the scheduled
	 * backup and the retention sweep. One database per installation, so one check per
	 * network, whichever blog ticks first.
	 */
	public const JOB_DB_BACKUP = 'db_backup';

	/**
	 * How long a completed scheduled scan suppresses the next tick. Must stay under the
	 * shortest gap the scheduler can produce, or it would swallow a slot the user
	 * configured — a coverage loss, and a silent one.
	 *
	 * That gap is one hour, from adjacent custom-grid slots, and it holds only because
	 * every slot of an installation carries the *same* within-hour offset
	 * ({@see \Durabl\Plugin\Scanner\ScanScheduler::slot_offset()}): a per-slot draw
	 * would put two adjacent hours as little as a second apart and this window would eat
	 * the second one. Re-deriving the offset per slot means revisiting this constant.
	 */
	public const SCAN_RUN_WINDOW_SECONDS = 30 * MINUTE_IN_SECONDS;

	/** Marker option prefix; the suffix is the job name. */
	private const MARKER_PREFIX = DURABL_PREFIX . 'network_job_';

	/** Lock name prefix, so unrelated jobs never block each other. */
	private const LOCK_PREFIX = 'network_job.';

	/**
	 * Fail-fast: a held lock means the job is running elsewhere this very moment, and
	 * waiting would only produce the duplicate run the marker then has to suppress.
	 */
	private const LOCK_TIMEOUT_SECONDS = 0;

	/**
	 * Run `$body` unless this network already ran `$job` within `$window_seconds`.
	 *
	 * @template T
	 * @param  string        $job            One of the `JOB_*` constants.
	 * @param  int           $window_seconds How long a completed run suppresses the next
	 *                                       one; `0` to serialise only.
	 * @param  callable(): T $body
	 * @return T|null `null` when the run was skipped — either another blog holds the
	 *         lock, or the window has not elapsed.
	 */
	public static function run_once( string $job, int $window_seconds, callable $body ) {
		if ( ! is_multisite() ) {
			return $body();
		}

		return NamedLock::with_network(
			self::LOCK_PREFIX . $job,
			self::LOCK_TIMEOUT_SECONDS,
			static function () use ( $job, $window_seconds, $body ) {
				$marker = self::marker( $job );

				// This request may have primed the network keyspace at `plugins_loaded`
				// and waited on the lock since, so its cached view of the marker can be
				// older than the run that just finished — the same staleness
				// {@see NetworkOptions::claim()} un-primes for.
				NetworkOptions::unprime( $marker );

				$last = (int) NetworkOptions::get( $marker, 0 );
				$now  = time();

				// A marker from the future (clock moved back, DB imported from another
				// environment) must not suppress the job forever.
				if ( $window_seconds > 0 && $last <= $now && $now - $last < $window_seconds ) {
					return null;
				}

				NetworkOptions::update( $marker, $now );

				return $body();
			}
		);
	}

	/**
	 * Withdraw the `last_run` stamp of `$job`, for a body that reports a failed run
	 * without throwing: the stamp goes on before the body runs, so without this a
	 * failure would suppress every other blog's attempt for the whole window. Call it
	 * only from inside the body passed to {@see self::run_once()}, which holds the lock.
	 * A body that throws keeps its stamp, as documented on the class.
	 *
	 * Single-site keeps no marker, so there is nothing to withdraw.
	 */
	public static function release( string $job ): void {
		if ( ! is_multisite() ) {
			return;
		}

		NetworkOptions::delete( self::marker( $job ) );
	}

	/** Marker option name for one job. */
	public static function marker( string $job ): string {
		return self::MARKER_PREFIX . $job;
	}

	/**
	 * Every marker option this class can create.
	 *
	 * Deliberately **not** part of {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}:
	 * that list is the inventory of options that *moved* from per-blog to network scope,
	 * and these never existed per blog — there is nothing to copy up, and the guard
	 * un-primes the one key it reads anyway. The list exists so teardown can evict them
	 * from the `site-options` cache ({@see \Durabl\Plugin\Lifecycle\Uninstaller}),
	 * where a survivor would tell a reinstall the job had just run.
	 *
	 * @return string[]
	 */
	public static function marker_keys(): array {
		return array_map(
			array( self::class, 'marker' ),
			array(
				self::JOB_REQUEST_LOGS_TRIM,
				self::JOB_REQUEST_LOGS_NIGHTLY,
				self::JOB_METRIC_LOGS_RETENTION,
				self::JOB_LOGS_PRUNE,
				self::JOB_LOGIN_ATTEMPTS_PURGE,
				self::JOB_SESSION_ACTIVITY_SWEEP,
				self::JOB_CUSTOM_RULES_LOGS_PURGE,
				self::JOB_ACTION_LOGS_PURGE,
				self::JOB_SCAN_FILE_BACKUPS_PURGE,
				self::JOB_LOGIN_FAILURES_REPORT,
				self::JOB_ACTION_LOGS_SHIP,
				self::JOB_RECAPTCHA_SCORES_PURGE,
				self::JOB_LOG_SHIPPING,
				self::JOB_AGGREGATE_PURGE,
				self::JOB_ROLLUP_SWEEP,
				self::JOB_STATIC_PROXY_CALIBRATION,
				self::JOB_PRESETS_REFRESH,
				self::JOB_SCAN_RUN,
				self::JOB_NETWORK_SITES_SYNC,
				self::JOB_EDGE_INDEX_BACKFILL,
				self::JOB_WAF_MIRROR,
				self::JOB_STORAGE_REFRESH,
				self::JOB_DB_STORAGE_REFRESH,
				self::JOB_DB_BACKUP,
				self::JOB_SSL_CHECK,
				self::JOB_REPORTS,
			)
		);
	}
}
