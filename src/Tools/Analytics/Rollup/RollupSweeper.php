<?php

namespace Durabl\Plugin\Tools\Analytics\Rollup;

use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\TrafficAggregatesRepository;
use Durabl\Plugin\Repository\CrawlEventsRepository;
use Durabl\Plugin\Repository\RobotsEventsRepository;
use Durabl\Plugin\Service\RobotsReportsService;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * Folds for the blogs that cannot fold for themselves.
 *
 * The rollup chain is per blog and WP-Cron only fires on a request that blog receives, so a
 * blog can write traffic and never aggregate it. It is not a hypothetical: a subsite under a
 * bot sweep logs thousands of rows while every one of those requests is **blocked before
 * `init`**, which is where WP spawns cron — so the busier that blog gets, the further behind
 * its own reports fall. Traffic through the page cache does the same for the same reason.
 *
 * Its rows are not safe meanwhile. The trim divides one budget between owners
 * ({@see \Durabl\Plugin\RequestLog\LogBudget}), so a blog past its share is trimmed, and
 * {@see RollupWatermarks} only protects a fold that is running — a blog whose chain never
 * runs publishes a stale mark and gets no protection. Without this sweep, that blog's window
 * is deleted having never been read: its Live Traffic looks busy and every report of the same
 * period is empty.
 *
 * **What it does.** Any blog whose tick runs asks the log, once per network per
 * {@see self::WINDOW_SECONDS}, which blogs hold rows nobody folded, then folds for the worst
 * of them under `switch_to_blog()`. Everything the pass touches follows the switch: the
 * blog's `rollup_state`, its rollup lock, the owner stamped on the rows it writes. "Which
 * blogs" stops at this network — see {@see self::foldable_spans()}.
 *
 * **What it deliberately does not do.** It never runs before the current blog's own fold
 * (a neighbour's backlog must not spend the budget this blog's reports need), it never
 * exceeds what is left of that tick's budget, and it takes each target's own rollup lock —
 * fail-fast, so a blog that is folding for itself right now is simply skipped. Single-site
 * has nobody to sweep for and does none of this.
 *
 * The cadence is the promise: three sweeps fit inside
 * {@see TrafficRollupCron::STALE_AFTER_SECONDS}, so a swept blog's published mark stays fresh
 * between sweeps and the trim keeps protecting its unfolded rows in the meantime. Widening
 * the window past that bound would leave gaps where the protection lapses.
 */
final class RollupSweeper {

	/**
	 * How long one sweep suppresses the next, network-wide.
	 *
	 * Not a free choice: it has to stay well inside
	 * {@see TrafficRollupCron::STALE_AFTER_SECONDS}, so a blog swept once still has a fresh
	 * mark — and therefore the trim's protection — when the next sweep is due. Three sweeps
	 * per staleness bound leaves room for a sweep that runs late. `RollupSweeperTest` pins
	 * the relation, since the two constants are only meaningful together.
	 */
	public const WINDOW_SECONDS = 5 * MINUTE_IN_SECONDS;

	/**
	 * Least budget worth switching a blog for. Below this a pass cannot read a window and
	 * write it, so the switch, the lock and the state read would be paid for nothing.
	 */
	private const MIN_BUDGET_SECONDS = 2;

	/** Passes one foreign blog may take in a single sweep — its own chain owns the rest. */
	private const MAX_PASSES_PER_BLOG = 10;

	/**
	 * Fold for lagging blogs until `$budget_seconds` is spent.
	 *
	 * @param  int $budget_seconds What is left of the calling tick's budget.
	 * @return array<int,int> Rows written per blog; empty when the sweep was skipped.
	 */
	public static function run( int $budget_seconds ): array {
		if ( ! BlogScope::shared_schema() || $budget_seconds < self::MIN_BUDGET_SECONDS ) {
			return array();
		}

		$written = NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_ROLLUP_SWEEP,
			self::WINDOW_SECONDS,
			static function () use ( $budget_seconds ): array {
				return self::sweep( $budget_seconds );
			}
		);

		return null === $written ? array() : $written;
	}

	/**
	 * One sweep: ask the log who is behind, then fold for them worst-first.
	 *
	 * @param  int $budget_seconds Seconds this sweep may spend folding.
	 * @return array<int,int> Rows written per blog.
	 */
	private static function sweep( int $budget_seconds ): array {
		$deadline = time() + $budget_seconds;
		$lagging  = self::lagging_blogs(
			self::foldable_spans( ( new TrafficAggregatesRepository() )->raw_span_by_blog() ),
			RollupWatermarks::all(),
			BlogScope::current()
		);

		// Robots-only observations may have no crawler/referral rollup input at all.
		$robot_spans = ( new RobotsEventsRepository() )->maintenance_spans();
		$mine        = BlogScope::owners( array_keys( $robot_spans ) )['mine'];
		foreach ( $robot_spans as $owner => $oldest ) {
			if ( BlogScope::current() !== $owner && in_array( $owner, $mine, true ) && TrafficRollupCron::STALE_AFTER_SECONDS < self::age( $oldest, time() ) ) {
				$lagging[ $owner ] = min( $lagging[ $owner ] ?? $oldest, $oldest );
			}
		}
		StableSort::asort( $lagging );

		if ( array() === $lagging ) {
			return array();
		}

		$written = array();

		foreach ( $lagging as $blog_id => $unfolded_from ) {
			$left = $deadline - time();

			if ( $left < self::MIN_BUDGET_SECONDS ) {
				Logger::log_info(
					'[traffic_rollup] Sweep out of budget; the rest wait for the next one.',
					array( 'remaining_blogs' => count( $lagging ) - count( $written ) )
				);
				break;
			}

			$written[ $blog_id ] = self::fold_for_blog( (int) $blog_id, (string) $unfolded_from, $left );
		}

		return $written;
	}

	/**
	 * Drop the owners this sweep has no business folding for.
	 *
	 * Two kinds, and one query answers both ({@see BlogScope::owners()}). **Owners that are not
	 * blogs any more:** the span query spans the installation, and rows can outlive their blog —
	 * a sweep that failed on a table, or a deletion this plugin never saw at all, since
	 * `wp_delete_site()` runs in the main site's context and a plugin activated on the deleted
	 * subsite alone is never on the hook
	 * ({@see \Durabl\Plugin\Lifecycle\SiteProvisioner::deprovision_site()}). Folding for one
	 * of those would switch into a blog whose options are gone and write aggregates nothing can
	 * read. **Blogs of another network:** they are alive and foldable, and still not this
	 * sweep's work. The tick's budget is finite and spent worst-first over everything this
	 * returns, so a neighbour tenant's backlog would starve this network's own lagging blogs
	 * indefinitely — and the mark the pass publishes lands in *this* network's
	 * `rollup_watermarks`, where their own trim will never read it. Their sweep runs on their
	 * own tick, under their own guard.
	 *
	 * One `get_sites()` where the installation has one network, which is the cost
	 * {@see BlogScope::existing_blogs()} had here before.
	 *
	 * @param  array<int,array{oldest:string,newest:string}> $spans
	 * @return array<int,array{oldest:string,newest:string}>
	 */
	private static function foldable_spans( array $spans ): array {
		if ( array() === $spans ) {
			return array();
		}

		$mine = BlogScope::owners( array_keys( $spans ) )['mine'];

		return array_intersect_key( $spans, array_flip( $mine ) );
	}

	/**
	 * Which blogs hold raw rows nobody folded, worst first.
	 *
	 * Pure: everything it needs is passed in, so the rule is testable as a rule. Two
	 * conditions, and both are needed. **Rows past the mark** — otherwise the sweep would
	 * switch to idle blogs to fold nothing. **A mark past the staleness bound** — otherwise
	 * every healthy blog qualifies, since a fold horizon always trails the open bucket, and
	 * the sweep would spend its budget duplicating work those blogs are doing themselves.
	 * A blog with no mark at all is judged by its oldest row, so a new blog gets the same
	 * grace before a neighbour folds on its behalf.
	 *
	 * Ordered by the oldest unfolded row: that is the row closest to being trimmed, so the
	 * blog with the most to lose is served first.
	 *
	 * @param  array<int,array{oldest:string,newest:string}> $spans   Raw span per blog.
	 * @param  array<int,string>                             $marks   Published fold horizons.
	 * @param  int                                           $current Blog whose tick is running.
	 * @param  int|null                                      $now     Override for tests.
	 * @return array<int,string> `blog_id => oldest unfolded datetime`.
	 */
	public static function lagging_blogs( array $spans, array $marks, int $current, ?int $now = null ): array {
		$now     = null === $now ? time() : $now;
		$lagging = array();

		foreach ( $spans as $blog_id => $span ) {
			$blog_id = (int) $blog_id;

			// The current blog just folded for itself, under its own lock and its own
			// budget. Sweeping it here would be the same work twice.
			if ( $blog_id === $current ) {
				continue;
			}

			$mark = $marks[ $blog_id ] ?? null;

			// A value that is not a datetime is not a fold horizon: read as one it would
			// *string*-compare above every real timestamp and quietly excuse the blog from
			// ever being swept. Treated as no mark at all instead.
			if ( null !== $mark && PHP_INT_MAX === self::age( $mark, $now ) ) {
				$mark = null;
			}

			if ( null === $mark ) {
				if ( self::age( $span['oldest'], $now ) <= TrafficRollupCron::STALE_AFTER_SECONDS ) {
					continue;
				}

				$lagging[ $blog_id ] = $span['oldest'];

				continue;
			}

			// A row at the mark is unfolded: the mark is where the next window starts.
			if ( $span['newest'] < $mark || self::age( $mark, $now ) <= TrafficRollupCron::STALE_AFTER_SECONDS ) {
				continue;
			}

			$lagging[ $blog_id ] = max( $mark, $span['oldest'] );
		}

		// Oldest unfolded row first, blog id breaking ties so two sweeps agree.
		ksort( $lagging );
		StableSort::asort( $lagging );

		return $lagging;
	}

	/**
	 * Fold for one foreign blog, inside its own context and under its own lock.
	 *
	 * `switch_to_blog()` is what makes the pass belong to that blog: `BlogScope::current()`
	 * then answers with it, so the rollup lock, the `rollup_state` read and the `blog_id`
	 * written to every aggregate row are all its own. Restored in a `finally` — leaving a
	 * switched blog behind would hand the rest of the request another blog's options.
	 *
	 * @param  int    $blog_id       Blog to fold for.
	 * @param  string $unfolded_from Oldest unfolded row, for the log line only.
	 * @param  int    $budget        Seconds this blog's pass may spend.
	 * @return int Rows written.
	 */
	private static function fold_for_blog( int $blog_id, string $unfolded_from, int $budget ): int {
		switch_to_blog( $blog_id );

		try {
			if ( ! TrafficAggregatesRepository::acquire_rollup_lock() ) {
				// It is folding for itself after all — which is the outcome this sweep
				// wants, so there is nothing to report.
				return 0;
			}

			try {
				$robots_started = microtime( true );
				RobotsReportsService::process( min( 2.0, max( 0.0, $budget - 1.0 ) ) );
				$budget  = max( 1, $budget - (int) ceil( microtime( true ) - $robots_started ) );
				$service = new TrafficRollupService( new TrafficAggregatesRepository() );
				$result  = $service->catch_up( self::MAX_PASSES_PER_BLOG, null, $budget );
				$written = array_sum( is_array( $result['written'] ?? null ) ? $result['written'] : array() );

				RollupWatermarks::publish( $blog_id, $service->slowest_raw_watermark() );
				( new CrawlEventsRepository() )->purge_current_blog();

				Logger::log_info(
					'[traffic_rollup] Swept a blog whose own chain is not running.',
					array(
						'blog_id'       => $blog_id,
						'unfolded_from' => $unfolded_from,
						'rows'          => $written,
						'pending'       => ! empty( $result['pending'] ),
					)
				);

				return $written;
			} catch ( \Throwable $e ) {
				// One blog's failure must not end the sweep, let alone the tick that called
				// it: the next blog may be perfectly foldable.
				Logger::log_error(
					'[traffic_rollup] Sweep failed for a blog.',
					array(
						'blog_id' => $blog_id,
						'error'   => $e->getMessage(),
					)
				);

				return 0;
			} finally {
				TrafficAggregatesRepository::release_rollup_lock();
			}
		} finally {
			restore_current_blog();
		}
	}

	/** Seconds a UTC `Y-m-d H:i:s` value is behind $now; unparsable reads as ancient. */
	private static function age( string $datetime, int $now ): int {
		$at = strtotime( $datetime . ' UTC' );

		return false === $at ? PHP_INT_MAX : $now - $at;
	}
}
