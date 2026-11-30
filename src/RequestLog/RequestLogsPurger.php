<?php
namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Repository\CspSourcesRepository;
use Durabl\Plugin\Repository\IgnoreRulesRepository;
use Durabl\Plugin\Repository\Query\TableMaintenance;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\Service\CspLearningService;
use Durabl\Plugin\Service\DbMaintenanceService;
use Durabl\Plugin\Service\IgnoreRulesService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\RequestLogsService;
use Durabl\Plugin\Service\SecurityHeadersService;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Cleanup cron(s) for the request_logs table.
 *
 *  - Nightly {@see CRON_HOOK}:       both retention rules plus the table's physical
 *                                    maintenance, in a local-time window just after
 *                                    02:00.
 *  - Hourly {@see CRON_HOURLY_TRIM_HOOK}: both retention rules, so neither waits a
 *                                    day — and the watchdog that re-arms the nightly
 *                                    chain.
 *  - Single {@see CRON_TRIM_HOOK}:   scheduled 5 min after a log insert to trim
 *                                    rows piling up during a traffic burst. The count
 *                                    rule alone: it answers the burst, and the insert
 *                                    path must carry nothing it does not need.
 *
 * **Both retention rules run hourly, not just nightly, and that is the age rule's
 * doing.** A run may delete at most what {@see RetentionBudget} allows — half a million
 * rows, and in practice what fits in its 20 s — so on a table far behind its cutoff one
 * hook a day drains the backlog over weeks, with the age limit quietly unmet meanwhile.
 * The count rule never had that problem, having three hooks. Sharing them costs nothing
 * once the table is inside its limits: the age pass then issues one short `DELETE` and
 * stops ({@see RequestLogsService::purge_older_than()}).
 *
 * The count-trim cuts the table back to the configured cap (oldest first) — and on a
 * network the cap is a budget divided between the blogs holding rows, so "oldest first"
 * applies inside each blog's share rather than across the table; see
 * {@see \Durabl\Plugin\Service\RequestLogsService::purge_excess()}. No COUNT/DELETE
 * runs on the insert path — inserts only ever schedule a deferred trim event.
 *
 * **On multisite every event here is booked per blog, and every body runs once per
 * network** ({@see NetworkJobGuard}): `request_logs` is one table for the whole
 * network, its cap and retention age are network-scoped options, and N blogs trimming
 * the same table is N times the work for one outcome. Booking stays per blog — see
 * {@see self::run()}.
 *
 * **Every entry point here also takes {@see self::RETENTION_LOCK} first**, which is the
 * reach that guard deliberately does not cover: one name for the whole network, and for a
 * single site the whole installation. Three hooks reach the same table under *two* guard
 * names, and core hands the cron lock to a second process once a run passes
 * `WP_CRON_LOCK_TIMEOUT` — so two of them deleting at once is reachable, and neither the
 * guard on a network nor anything at all on single-site was stopping it. See the constant.
 *
 * The nightly job is a **self-rescheduling one-shot**, not a `daily` recurring
 * event: `daily` means "every 86400 seconds from whenever it was first booked",
 * which is neither 02:00 nor even a stable local hour across a DST change. Each
 * run books the next one from the local calendar instead, and books it *first*,
 * so a slow or throwing run cannot break the chain.
 *
 * A one-shot chain can still be lost outright — concurrent WP-Cron spawns
 * overwriting the `cron` option, a DB imported from another environment, another
 * plugin clearing cron, a request that died between core unscheduling the event
 * and this callback re-booking it. Unlike the `daily` event it replaced, nothing
 * in core would ever bring it back, and the loss is silent: the hourly trim
 * keeps the row cap, so the only symptom is that the *age* limit quietly stops
 * being enforced. Hence {@see run_hourly_trim()} re-arms it — the same
 * chain-plus-watchdog shape `TrafficRollupCron` uses, on an event WP itself
 * re-books.
 */
class RequestLogsPurger {

	public const CRON_HOOK             = DURABL_PREFIX . 'purge_request_logs';
	public const CRON_TRIM_HOOK        = DURABL_PREFIX . 'trim_request_logs';
	public const CRON_HOURLY_TRIM_HOOK = DURABL_PREFIX . 'trim_request_logs_hourly';

	/**
	 * Delay between a log entry and the deferred one-shot trim event.
	 */
	private const TRIM_DELAY = 300; // 5 minutes.

	/** Local hour the nightly cleanup is anchored to. */
	private const NIGHTLY_HOUR = 2;

	/**
	 * How long one network-wide nightly run suppresses another blog's nightly event.
	 * Every blog anchors to the same local hour (plus a per-site offset inside it), so
	 * half a day covers the whole spread while leaving tomorrow's run free.
	 */
	private const NIGHTLY_WINDOW_SECONDS = 12 * HOUR_IN_SECONDS;

	/**
	 * Same, for the count trim. Short on purpose: it only has to collapse the N blogs
	 * whose hourly (or deferred) events fire in one WP-Cron sweep, not to become a
	 * second schedule — a real burst five minutes later must still be trimmed.
	 */
	private const TRIM_WINDOW_SECONDS = MINUTE_IN_SECONDS;

	/**
	 * Serialises retention over the shared table within one installation.
	 *
	 * {@see NetworkJobGuard} already does this *between blogs* — and on single-site it is a
	 * documented no-op, one blog needing no coordination with itself. That reasoning holds
	 * for a job that runs once, and retention does not: it has three hooks, and a run longer
	 * than `WP_CRON_LOCK_TIMEOUT` makes `wp-cron.php` hand the `doing_cron` transient to a
	 * second process, which then dispatches whichever of the other two is due. Both delete
	 * from the same table, and the pair of concurrent `DELETE`s this work started from is
	 * what that looks like on a server.
	 *
	 * Bounding the statements makes that far less likely and no less wrong, so this is the
	 * guard for the reach the other one does not cover. That reach is **the network, not the
	 * blog**, which is why {@see NamedLock::with_network()} and not {@see NamedLock::with()}:
	 * `with()` folds in `$wpdb->prefix`, the *current blog's* on multisite, so every blog
	 * would take a lock of its own and serialise with nobody. The guard would not make up for
	 * it either — it keys per job, and retention has two of them, so one blog's nightly age
	 * purge and another's hourly pass hold different names and run side by side. Single-site
	 * is unchanged by the choice: one network, one blog, one lock either way.
	 *
	 * An installation running several networks gets one lock per network rather than one
	 * overall. Accepted: they trim disjoint rows of the shared table
	 * ({@see \Durabl\Plugin\Repository\Query\BlogScope::maintenance_where()}), what
	 * is left is contention on the shared index trees, and every statement is bounded anyway.
	 *
	 * Taken fail-fast: a held lock means retention is running *now*, and queueing behind it
	 * would produce the second concurrent pass this exists to prevent. The next tick is an
	 * hour away at worst, five minutes in practice.
	 *
	 * `GET_LOCK()` is session-scoped, so a run killed mid-statement releases it when its
	 * MySQL connection closes — no TTL, no stale-lock recovery, and no option row. That is
	 * the property an option- or transient-based lock would not have, on precisely the
	 * failure this code had.
	 */
	private const RETENTION_LOCK = 'request_logs_retention';

	/**
	 * Wire cron callbacks. Call once from Plugin::init().
	 */
	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'on_nightly_cron' ) );
		add_action( self::CRON_TRIM_HOOK, array( __CLASS__, 'on_trim_cron' ) );
		add_action( self::CRON_HOURLY_TRIM_HOOK, array( __CLASS__, 'on_hourly_trim_cron' ) );
	}

	/*
	 * The action callbacks of the three cron hooks. They return nothing because
	 * WordPress discards an action callback's return value; the methods they run
	 * report their totals to direct callers (tests, manual invocation).
	 */

	/** {@see self::CRON_HOOK}: runs {@see self::run()}. */
	public static function on_nightly_cron(): void {
		self::run();
	}

	/** {@see self::CRON_TRIM_HOOK}: runs {@see self::run_trim()}. */
	public static function on_trim_cron(): void {
		self::run_trim();
	}

	/** {@see self::CRON_HOURLY_TRIM_HOOK}: runs {@see self::run_hourly_trim()}. */
	public static function on_hourly_trim_cron(): void {
		self::run_hourly_trim();
	}

	/**
	 * Activation/upgrade entry: start the nightly chain and book the hourly
	 * count-trim. The single-event trim is created on demand from
	 * {@see schedule_deferred_trim()}.
	 *
	 * Idempotent — a pending nightly event is left exactly where it is, with
	 * one exception: a *recurring* booking is a leftover from when this job was
	 * a plain `daily` event. Activation sweeps the plugin's hooks first, but an
	 * upgrade does not, so without converting it here the old event would keep
	 * firing at whatever time it was first booked and the local window would
	 * never take effect.
	 */
	public static function schedule(): void {
		$nightly = Cron::get_scheduled_event( self::CRON_HOOK );

		if ( false !== $nightly && ! empty( $nightly->schedule ) ) {
			Cron::unschedule_hook( self::CRON_HOOK );
			$nightly = false;
		}

		if ( false === $nightly ) {
			self::schedule_next_nightly();
		}

		if ( false === wp_next_scheduled( self::CRON_HOURLY_TRIM_HOOK ) ) {
			wp_schedule_event( time() + 900, 'hourly', self::CRON_HOURLY_TRIM_HOOK );
		}
	}

	/**
	 * Book the next nightly run, unless one is already pending.
	 */
	private static function schedule_next_nightly(): void {
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}

		wp_schedule_single_event( self::next_nightly_timestamp(), self::CRON_HOOK );
	}

	/**
	 * The next local {@see NIGHTLY_HOUR}:00, plus a per-site offset into that
	 * hour. Public so tests can pin "now" instead of the wall clock.
	 *
	 * Computed through `DateTimeImmutable` in the site's timezone rather than
	 * by adding 86400 to the last run: across a DST change consecutive local
	 * 02:00s are 23 or 25 hours apart, and a fixed-interval chain would drift
	 * an hour off the window every spring. In a zone that skips 02:00
	 * altogether that night, PHP normalizes to 03:00 — one run outside the
	 * window, which is preferable to skipping the night.
	 *
	 * @param int|null $now Unix timestamp; defaults to the current time.
	 */
	public static function next_nightly_timestamp( ?int $now = null ): int {
		$now    = null === $now ? time() : $now;
		$offset = self::window_offset();

		try {
			$today = ( new \DateTimeImmutable( '@' . $now ) )
				->setTimezone( Time::timezone() )
				->setTime( self::NIGHTLY_HOUR, 0, 0 );

			$timestamp = $today->getTimestamp() + $offset;
			if ( $timestamp > $now ) {
				return $timestamp;
			}

			return $today->modify( '+1 day' )
				->setTime( self::NIGHTLY_HOUR, 0, 0 )
				->getTimestamp() + $offset;
		} catch ( \Exception $e ) {
			// An unusable timezone must not cost us the chain.
			return $now + DAY_IN_SECONDS;
		}
	}

	/**
	 * Deterministic 0-3599s offset into the nightly hour, seeded by site URL +
	 * hook name. Stable, so recomputing it never moves an already-booked slot;
	 * per-site, so a host running many installs does not rebuild every one of
	 * their log tables at the same second.
	 */
	private static function window_offset(): int {
		// Mask to a non-negative int (crc32 can be negative on 32-bit PHP).
		return ( crc32( home_url() . '|' . self::CRON_HOOK ) & 0x7FFFFFFF ) % HOUR_IN_SECONDS;
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
		Cron::unschedule_hook( self::CRON_TRIM_HOOK );
		Cron::unschedule_hook( self::CRON_HOURLY_TRIM_HOOK );
	}

	/**
	 * Nightly cron entry point. Runs age-based purge first, then the count-trim
	 * to the cap as a fallback, and finally offers the table for physical
	 * maintenance. Returns the purge totals (handy for tests / manual
	 * invocation).
	 *
	 * The order is the point. Deleting rows is what leaves the clustered index
	 * full of holes, so the density {@see DbMaintenanceService} measures is only
	 * meaningful once tonight's retention has already run — and rebuilding
	 * before the delete would compact rows that are about to be dropped.
	 *
	 * Re-books the chain *before* doing any work: whatever happens to tonight's
	 * cleanup — an exception, a PHP timeout, a killed request — tomorrow's run
	 * is already queued. It also never asks what time it is: a WP-Cron that
	 * only fires at 09:00 because the site had no traffic overnight still has
	 * a night's worth of rows to purge.
	 *
	 * The re-booking is per blog and therefore *outside* the network guard: the event
	 * lives in each blog's own `cron` option, so a blog that skipped tonight's body must
	 * still arm tomorrow's — otherwise the first blog to win the guard would end up the
	 * only one scheduling. Everything after it runs once per network
	 * ({@see NetworkJobGuard}), because both deletes and the `OPTIMIZE` act on one
	 * shared table. A skipped run reports zeros; nothing was left undone, another blog
	 * did it minutes ago.
	 *
	 * @return array{by_age:int, by_count:int}
	 */
	public static function run(): array {
		self::schedule_next_nightly();

		$purged = self::locked(
			static function (): ?array {
				return NetworkJobGuard::run_once(
					NetworkJobGuard::JOB_REQUEST_LOGS_NIGHTLY,
					self::NIGHTLY_WINDOW_SECONDS,
					static function (): array {
						// One budget for both rules. They act on the same table in the same
						// request, so a budget each would let the nightly spend twice what any
						// other tick may — and the deadline exists precisely to keep a run
						// inside the cron lock.
						$run = new RetentionBudget();

						$purged = array(
							// Holds the retention lock and both guards' locks at once — three
							// differently-named locks on one connection, which is why MySQL 5.7+
							// is a plugin requirement ({@see NamedLock}).
							'by_age'   => self::purge_by_age( $run ),
							'by_count' => self::guarded_pass(
								static function ( RetentionBudget $budget ): int {
									return self::trim_by_count( $budget );
								},
								$run
							),
						);

						self::run_maintenance();
						self::purge_ignore_hits();
						self::purge_csp_learning();

						return $purged;
					}
				);
			}
		);

		return $purged ?? array(
			'by_age'   => 0,
			'by_count' => 0,
		);
	}

	/**
	 * Run `$body` while holding {@see self::RETENTION_LOCK}, or not at all.
	 *
	 * Null either way when it is skipped, which is the same answer the guard inside already
	 * gives for a run another blog just did — so every caller here already handles it.
	 *
	 * @template T
	 * @param  callable(): (T|null) $body
	 * @return T|null
	 */
	private static function locked( callable $body ) {
		return NamedLock::with_network( self::RETENTION_LOCK, 0, $body );
	}

	/**
	 * Offer the table for its nightly physical maintenance, and let nothing out.
	 *
	 * Deliberately after the return value is built and deliberately not part of
	 * it: retention is what this cron promises its callers, and a maintenance
	 * problem must neither undo the purge that already happened nor add a
	 * result key nothing reads.
	 *
	 * The service contains its own errors, but its containment ends at
	 * persisting the failure — an `update_option()` that throws would escape
	 * into whichever front-end request happened to trigger WP-Cron. This is
	 * that boundary.
	 *
	 * Only the nightly hook reaches this. The hourly and deferred trims share
	 * {@see run_trim()} instead, so no DDL, `information_schema` read or
	 * `COUNT(*)` can ever ride along with a burst-triggered trim.
	 *
	 * No wall-clock check before the DDL, deliberately. The 02:xx window is a
	 * *booking*: WP-Cron fires it at the first request past that time, which on
	 * a site with no overnight traffic is the next morning. Running late is
	 * accepted — the InnoDB rebuild is online, so log inserts keep working
	 * through it and only the final swap blocks, briefly — whereas a hard window
	 * would disable maintenance outright on exactly those sites.
	 *
	 * The service is constructed rather than resolved from the container: cron
	 * callbacks are static and have no handle on it — the same trade-off
	 * `TrafficRollupCron` makes, and the service takes no dependencies anyway.
	 */
	private static function run_maintenance(): void {
		try {
			( new DbMaintenanceService() )->maybe_optimize_request_logs();
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Request-log table maintenance could not run.',
				array( 'error' => TableMaintenance::redact( $e->getMessage() ) )
			);
		}
	}

	/** The ignore rules' hit counters past the hours the screen reads. */
	private static function purge_ignore_hits(): void {
		try {
			( new IgnoreRulesService( new IgnoreRulesRepository() ) )->purge_hits();
		} catch ( \Throwable $e ) {
			Logger::log_error( 'Ignore rule hit counters could not be purged.', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * CSP learning mode's retention: a finished session never closed, within 30 days of
	 * its end, and rows no session owns. Rides this nightly turn, once per network, rather
	 * than a hook of its own.
	 */
	private static function purge_csp_learning(): void {
		try {
			( new CspLearningService( new SecurityHeadersService(), new CspSourcesRepository() ) )->purge_expired();
		} catch ( \Throwable $e ) {
			Logger::log_error( 'CSP learning mode data could not be purged.', array( 'error' => TableMaintenance::redact( $e->getMessage() ) ) );
		}
	}

	/**
	 * The burst-triggered one-shot trim: the count rule alone, on a budget of its own.
	 *
	 * Deliberately the narrower of the two trim entry points. It is booked from the insert
	 * path ({@see self::schedule_deferred_trim()}) to answer a spike in rows, which is what
	 * the count rule is; the age rule has the hourly and nightly hooks and nothing to gain
	 * from a third.
	 */
	public static function run_trim(): int {
		return self::locked(
			static function (): int {
				return self::guarded_pass(
					static function ( RetentionBudget $run ): int {
						return self::trim_by_count( $run );
					}
				);
			}
		) ?? 0;
	}

	/**
	 * The hourly pass — both retention rules on one budget — plus the watchdog for the
	 * nightly chain; see the class docblock for why a self-rescheduling one-shot needs one,
	 * and why the age rule cannot live on that chain alone.
	 *
	 * A separate callback rather than a re-arm inside {@see run_trim()}: that one
	 * is also the burst-triggered deferred trim, and the insert path must stay
	 * free of anything it does not need. This one rides a recurring event WP
	 * re-books itself, so it is the one place here that cannot go missing
	 * silently.
	 *
	 * Costs nothing on the quiet path: {@see schedule_next_nightly()} guards with
	 * `wp_next_scheduled()`, which reads the already-loaded `cron` option, and
	 * writes only on the run that finds the chain broken.
	 */
	public static function run_hourly_trim(): int {
		self::schedule_next_nightly();

		return self::locked(
			static function (): int {
				return self::guarded_pass(
					static function ( RetentionBudget $run ): int {
						// Age first, as the nightly orders them: both rules take the oldest rows,
						// so whatever the age pass removes is also rows the count rule wanted, and
						// a backlogged table converges on the limit that is actually breached.
						self::purge_by_age( $run );

						return self::trim_by_count( $run );
					}
				);
			}
		) ?? 0;
	}

	/**
	 * Called from {@see RequestRecorder::commit()} right after a log row is
	 * inserted (any traffic type). Schedules a single one-shot trim 5 minutes
	 * from now — but only if no such event is already pending, so a burst of
	 * inserts collapses into one trim rather than one per request.
	 */
	public static function schedule_deferred_trim(): void {
		if ( false !== wp_next_scheduled( self::CRON_TRIM_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + self::TRIM_DELAY, self::CRON_TRIM_HOOK );
	}

	/** The age rule: drop everything behind the configured cutoff. */
	private static function purge_by_age( RetentionBudget $run ): int {
		try {
			return ( new RequestLogsService( new RequestLogsRepository() ) )
				->purge_older_than( LiveTrafficSettingsService::max_age_days(), $run );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: request logs age-purge failed: ' . Redactor::redact_text( $e->getMessage() ) );
			return 0;
		}
	}

	/**
	 * Run the retention rules `$pass` names, once per network per
	 * {@see self::TRIM_WINDOW_SECONDS}.
	 *
	 * Every event here is booked per blog, so on a network they fire N times over the one
	 * shared table. The window is deliberately short: it collapses the duplicates of one
	 * sweep without swallowing a genuine second burst five minutes later.
	 *
	 * Which rules run is the caller's business and the guard is not — one job name for
	 * every pass, because the subject they share is the table, not the rule. Two passes
	 * enforcing different rules on it concurrently is the duplicate this exists to drop.
	 *
	 * @param  callable(RetentionBudget): int $pass Rules to enforce, in order; returns the
	 *                                             rows the count rule removed.
	 * @param  RetentionBudget|null           $run  The nightly's budget when this is the
	 *                                             second of its two rules; null for an event
	 *                                             that is a whole run and opens its own.
	 * @return int Rows the count rule removed; `0` when another blog just ran this.
	 */
	private static function guarded_pass( callable $pass, ?RetentionBudget $run = null ): int {
		$trimmed = NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_REQUEST_LOGS_TRIM,
			self::TRIM_WINDOW_SECONDS,
			static function () use ( $pass, $run ): int {
				return $pass( $run ?? new RetentionBudget() );
			}
		);

		// null = another blog just trimmed the shared table; nothing for this tick to do.
		return null === $trimmed ? 0 : $trimmed;
	}

	/** The count rule: bring the table back inside its row budget. */
	private static function trim_by_count( RetentionBudget $run ): int {
		try {
			return ( new RequestLogsService( new RequestLogsRepository() ) )
				->purge_excess( LiveTrafficSettingsService::max_rows(), $run );
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'Durabl: request logs count-trim failed: ' . Redactor::redact_text( $e->getMessage() ) );
			return 0;
		}
	}
}
