<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\RequestLog\LogBudget;
use Durabl\Plugin\RequestLog\RetentionBudget;
use Durabl\Plugin\Tools\Analytics\Rollup\RollupWatermarks;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

class RequestLogsService {

	/** The row's fields that carry text from the request itself. */
	private const REQUEST_TEXT = array( 'host', 'method', 'path', 'uri', 'query_string', 'user_agent', 'referer', 'http_version', 'mime_type', 'x_forwarded_for', 'x_requested_with' );

	/**
	 * Blogs one trim run deletes for, most surplus first.
	 *
	 * A bound, not a policy: with fifty blogs over their share, fifty `DELETE`s would all
	 * land on the request that happened to trigger the cron. The tail is not dropped — the
	 * log is trimmed three ways (nightly, hourly, and five minutes after a burst of
	 * inserts), so whatever is left is taken by the next run minutes later, and the run
	 * that defers says so in the log.
	 */
	public const MAX_BLOGS_PER_TRIM = 10;

	/**
	 * Rows one retention `DELETE` may remove.
	 *
	 * The bound this class exists to impose. Retention used to hand the whole overflow to
	 * one statement, so a table 6.47 M rows over its budget produced one `DELETE … LIMIT
	 * 6472333`: a single InnoDB transaction rewriting five index trees, holding its locks
	 * and undo history for minutes, rolled back in full if anything killed it — which left
	 * the backlog untouched for the next run to attempt identically. Every log insert on the
	 * site queues behind that.
	 *
	 * The figure is the one this plugin already uses for the sibling shared log
	 * ({@see MetricLogsRetentionService::DELETE_BATCH_SIZE}), not a new number: `request_logs`
	 * was the retention path that never got it. It is a *safe* bound rather than a measured
	 * optimum — the run bounds below are what actually cap the work.
	 *
	 * What a batch actually asks for is this **or** the repository's own hard clamp,
	 * whichever is lower ({@see RequestLogsRepository::MAX_DELETE_ROWS}, taken in
	 * {@see self::delete_in_batches()}). The two carry the same figure today, and a batch
	 * that asked past the clamp would come back short of what it requested — which this
	 * class reads as "nothing older is left" and would answer by ending the pass after one
	 * statement.
	 */
	public const DELETE_BATCH_SIZE = 10000;

	/** @var RequestLogsRepository */
	private $repository;

	public function __construct( RequestLogsRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * One page of request log rows, listed or grouped.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<string, mixed>
	 */
	public function list( array $filters, int $page, int $per_page, string $group_by = '' ): array {
		if ( '' !== $group_by && in_array( $group_by, RequestLogsRepository::GROUPS, true ) ) {
			$result = $this->repository->find_grouped( $filters, $group_by, $page, $per_page );
			$mode   = 'grouped';
		} else {
			$result   = $this->repository->find_all( $filters, $page, $per_page );
			$mode     = 'list';
			$group_by = '';
		}

		return array(
			'data'     => $result['data'],
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
			'mode'     => $mode,
			'group_by' => $group_by,
		);
	}

	/**
	 * Persist one row. Used by the request logger. Returns the inserted row's
	 * `id` or null on failure — logging must never abort the request, so errors
	 * are swallowed by the repository.
	 *
	 * The id is a per-install AUTO_INCREMENT counter, not a stable handle: the
	 * value is reusable after a tail delete and the log is trimmed continuously.
	 * Callers use it as a success flag, nothing more.
	 *
	 * Every URL the row stores — `path`, `uri`, `query_string` and the same-origin
	 * `referer`, which carries the previous page's query — is redacted here, before
	 * the repository sees it ({@see Redactor}), and so before its column
	 * truncation, so a cut can never land inside an unredacted pair. The text the
	 * request supplied is then cleaned ({@see Utf8::clean()}).
	 *
	 * @param array<string, mixed> $data
	 */
	public function record( array $data ): ?int {
		foreach ( array( 'uri', 'referer' ) as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$data[ $field ] = Redactor::redact_uri( (string) $data[ $field ], Redactor::CREDENTIALS );
			}
		}
		if ( isset( $data['path'] ) ) {
			$data['path'] = Redactor::redact_path( (string) $data['path'] );
		}
		if ( isset( $data['query_string'] ) ) {
			$data['query_string'] = Redactor::redact_query( (string) $data['query_string'], Redactor::CREDENTIALS );
		}
		foreach ( self::REQUEST_TEXT as $field ) {
			if ( isset( $data[ $field ] ) && is_scalar( $data[ $field ] ) ) {
				$data[ $field ] = Utf8::clean( (string) $data[ $field ] );
			}
		}

		return $this->repository->insert( $data );
	}

	/**
	 * Drop rows older than $days, in bounded batches. Intended for a daily cron.
	 *
	 * The window is a network option, so the delete stops at this network's rows plus whatever
	 * residue it finds — see {@see BlogScope::maintenance_where()}, which is where that bound
	 * costs nothing on the installations that run one network.
	 *
	 * There is no count to compute a target from and none is wanted: the rule is "everything
	 * behind the cutoff", so the loop asks for a batch until one comes back short. That is
	 * also why this rule was the more dangerous of the two unbounded ones — the count trim at
	 * least measured first, while this statement's size was whatever the cutoff happened to
	 * cover, and on a first run or after the age setting was lowered that is the table.
	 *
	 * @param int                  $days Age limit in days; at least one.
	 * @param RetentionBudget|null $run  The work this cron invocation may still do. Passed in
	 *                                   by a caller that runs both retention rules, so they
	 *                                   share one budget instead of taking one each.
	 */
	public function purge_older_than( int $days, ?RetentionBudget $run = null ): int {
		$days   = max( 1, $days );
		$cutoff = ( new \DateTimeImmutable( 'now' ) )
			->modify( "-{$days} days" );
		// A whole number of days is always a valid modifier; false is never returned.
		if ( false === $cutoff ) {
			return 0;
		}

		$pass = $this->delete_in_batches(
			function ( int $rows ) use ( $cutoff ): ?int {
				return $this->repository->delete_older_than( $cutoff, $rows );
			},
			PHP_INT_MAX,
			$run ?? new RetentionBudget()
		);

		return $pass['deleted'];
	}

	/**
	 * Trim the request log back inside its row budget. Called by all three retention events
	 * — the nightly one, the hourly one and the deferred one-shot trim — while the age rule
	 * beside it ({@see self::purge_older_than()}) has the first two.
	 *
	 * The budget is one number for the whole shared table, set by the network admin. Who
	 * gives up rows is decided here: each blog keeps at least what a fair division of the
	 * budget grants it ({@see LogBudget}), and only blogs above their share are trimmed —
	 * so a subsite under attack cannot evict a quiet neighbour's history, which taking the
	 * table's globally oldest rows would do.
	 *
	 * Every delete also stays below the owning blog's fold horizon while its rollup is
	 * running ({@see RollupWatermarks}): rows the aggregates have not read yet are the only
	 * copy of that window, and the trim is a storage limit, not a reason to lose a report.
	 * A stalled — or never started — chain publishes no usable horizon and the budget is
	 * enforced in full.
	 *
	 * Single-site never divides anything: {@see BlogScope::shared_schema()} is false, so the
	 * pass is one `COUNT(*)` plus the batched delete of {@see self::trim_whole_table()}, with
	 * no per-blog measurement and no new option. A network where one blog is the only owner
	 * takes the same path, for the same reason it is correct there.
	 *
	 * **How much of that the run actually does is bounded** — {@see self::delete_in_batches()}.
	 * The budget is what the table may hold, not a promise that one invocation reaches it: a
	 * large backlog is drained over several runs, each committing what it removed, rather
	 * than by one statement whose size is the size of the backlog. A run that has nothing
	 * left to spend does not even measure.
	 *
	 * **The budget is one network's, and so is what it may take.** The number is a network
	 * option while the table is the installation's, so on an installation running several
	 * networks the measurement arrives with owners this budget does not govern: a neighbour's
	 * blogs answer to their own admin's figure, set on a screen this one cannot reach. They are
	 * dropped before the division — neither claiming a share nor giving up a row — which leaves
	 * the honest consequence standing: the *table* may hold the sum of the networks' budgets,
	 * because that is what a per-network setting over a shared table means. Residue stays in and
	 * is still reclaimed first: an owner that is no blog anywhere is nobody's history, and
	 * whichever network's trim reaches it may have it. The whole split costs one
	 * `get_networks()` ({@see BlogScope::multi_network()}) and, only where it answers true, one
	 * further `get_sites()`.
	 *
	 * @param int                  $budget Rows the whole table may hold.
	 * @param RetentionBudget|null $run    The work this cron invocation may still do; see
	 *                                     {@see self::purge_older_than()}. A method parameter
	 *                                     rather than a constructor one, so the container's
	 *                                     autowiring of this service stays untouched.
	 */
	public function purge_excess( int $budget, ?RetentionBudget $run = null ): int {
		$budget = max( 0, $budget );
		$run    = $run ?? new RetentionBudget();

		if ( $run->spent() ) {
			// Measuring is the expensive half of a trim — one `COUNT(*)`, or one
			// `GROUP BY blog_id` — and it is expensive precisely while the table is far over
			// its budget, which is the state this runs in. The nightly spends one budget on
			// both rules, so the trim can arrive after the age purge has used it up: asking
			// the table how far over it is, for a pass that may not delete a row, buys
			// nothing and spends wall clock past the deadline that keeps a run inside the
			// cron lock. Whichever bound ran out was logged where it ran out.
			return 0;
		}

		if ( ! BlogScope::shared_schema() ) {
			return $this->trim_whole_table(
				$budget,
				RollupWatermarks::floor_for( BlogScope::current() ),
				$run
			);
		}

		$counts   = $this->repository->counts_by_blog();
		$existing = null;
		$foreign  = array();

		if ( BlogScope::multi_network() ) {
			$owners   = BlogScope::owners( array_keys( $counts ) );
			$existing = $owners['mine'];

			foreach ( $owners['foreign'] as $blog_id ) {
				$foreign[ $blog_id ] = $counts[ $blog_id ] ?? 0;
				unset( $counts[ $blog_id ] );
			}

			if ( array() !== $foreign ) {
				// The one thing about this configuration that is otherwise invisible: the table
				// sits far over the number on this network's screen, and the trim is right to
				// leave it there. Said once per run, on an installation almost nobody runs.
				Logger::log_info(
					'[request_logs] Rows of another network are outside this budget.',
					array(
						'count' => count( $foreign ),
						'rows'  => array_sum( $foreign ),
					)
				);
			}
		}

		// The cheap whole-table statement stays available only while the whole table is this
		// network's: it carries no owner predicate, so beside a neighbour writing to the same
		// table it would meet this budget out of *their* oldest rows.
		if ( array() === $foreign && count( $counts ) <= 1 ) {
			reset( $counts );
			$owner = (int) ( key( $counts ) ?? BlogScope::current() );

			return $this->trim_whole_table( $budget, RollupWatermarks::floor_for( $owner ), $run );
		}

		if ( array() === $counts ) {
			// Every row in the table is another network's: their budget, their trim.
			return 0;
		}

		$shares   = LogBudget::shares(
			$budget,
			$counts,
			$existing ?? BlogScope::existing_blogs( array_keys( $counts ) )
		);
		$overflow = LogBudget::overflow( $counts, $shares );
		$deleted  = 0;
		$trimmed  = 0;

		foreach ( $overflow as $blog_id => $excess ) {
			if ( $trimmed >= self::MAX_BLOGS_PER_TRIM ) {
				Logger::log_info(
					'[request_logs] Fair-share trim deferred the remaining blogs to the next run.',
					array(
						'trimmed'   => $trimmed,
						'remaining' => count( $overflow ) - $trimmed,
					)
				);
				break;
			}

			$blog_id = (int) $blog_id;
			$excess  = (int) $excess;
			$floor   = RollupWatermarks::floor_for( $blog_id );

			$pass = $this->delete_in_batches(
				function ( int $rows ) use ( $blog_id, $floor ): ?int {
					return $this->repository->delete_oldest_for_blog( $blog_id, $rows, $floor );
				},
				$excess,
				$run
			);

			$deleted += $pass['deleted'];
			++$trimmed;

			if ( 'exhausted' === $pass['stopped'] ) {
				// Expected, not an error: the surplus is newer than what that blog has
				// folded. Logged because it is otherwise indistinguishable from a trim that
				// silently stopped working — the table sits over its budget either way.
				Logger::log_info(
					'[request_logs] Trim held back by the blog\'s fold horizon.',
					array(
						'blog_id' => $blog_id,
						'over'    => $excess,
						'deleted' => $pass['deleted'],
					)
				);
			}

			if ( 'run_budget' === $pass['stopped'] || 'db_error' === $pass['stopped'] ) {
				// Nothing blog-specific ended that pass, so every owner after it would end
				// the same way — and each would log the same line. The next tick starts from
				// the surplus this run left behind.
				break;
			}
		}

		return $deleted;
	}

	/**
	 * Bring the whole table back inside $budget, in bounded batches.
	 *
	 * The statement carries no owner predicate, so the caller has already established that
	 * there is nothing to divide — a single site, or one blog owning a table no other
	 * network writes to. See {@see self::purge_excess()} for the second condition.
	 *
	 * A budget below 1 is a no-op rather than "empty the table". That is the guard the
	 * repository used to carry, kept here because the measurement moved: the configured cap
	 * is clamped to at least 1 ({@see LiveTrafficSettingsService::max_rows()}), so a zero
	 * can only arrive from a caller that has not decided anything, and emptying the log is
	 * not what it meant.
	 *
	 * The `COUNT(*)` runs once per invocation and never per batch: the batches subtract from
	 * a target computed here, and a re-measurement between them would cost an index scan to
	 * learn what the loop already knows.
	 *
	 * @param RetentionBudget $run What this cron invocation may still do.
	 */
	private function trim_whole_table( int $budget, ?string $floor, RetentionBudget $run ): int {
		if ( $budget < 1 ) {
			return 0;
		}

		$count = $this->repository->count_rows();

		if ( null === $count ) {
			// Already logged with the driver's message by the repository; this run has
			// nothing to act on, and the next tick re-measures.
			return 0;
		}

		if ( $count <= $budget ) {
			return 0;
		}

		$pass = $this->delete_in_batches(
			function ( int $rows ) use ( $floor ): ?int {
				return $this->repository->delete_oldest( $rows, $floor );
			},
			$count - $budget,
			$run
		);

		return $pass['deleted'];
	}

	/**
	 * Rows this network holds in the shared log, or null when the count failed.
	 */
	public function count_network_rows(): ?int {
		if ( ! BlogScope::multi_network() ) {
			return $this->repository->count_rows();
		}

		$counts = $this->repository->counts_by_blog();
		$mine   = BlogScope::owners( array_keys( $counts ) )['mine'];

		return (int) array_sum( array_intersect_key( $counts, array_flip( $mine ) ) );
	}

	/**
	 * Delete every row this network holds. One `TRUNCATE` where the table is this
	 * network's alone, batches otherwise — bounded like a retention run, so a large
	 * table may need a second call (`complete: false`). Null when nothing could be deleted.
	 *
	 * @return array{deleted:int, complete:bool}|null
	 */
	public function delete_all(): ?array {
		$before = $this->count_network_rows();
		if ( null === $before ) {
			return null;
		}
		if ( 0 === $before ) {
			return array(
				'deleted'  => 0,
				'complete' => true,
			);
		}

		if ( ! BlogScope::multi_network() && $this->repository->truncate() ) {
			return array(
				'deleted'  => $before,
				'complete' => true,
			);
		}

		$deletes = array(
			function ( int $rows ): ?int {
				return $this->repository->delete_oldest( $rows );
			},
		);
		if ( BlogScope::multi_network() ) {
			$deletes = array();
			foreach ( BlogScope::owners( array_keys( $this->repository->counts_by_blog() ) )['mine'] as $blog_id ) {
				$deletes[] = function ( int $rows ) use ( $blog_id ): ?int {
					return $this->repository->delete_oldest_for_blog( $blog_id, $rows );
				};
			}
		}

		$run     = new RetentionBudget();
		$deleted = 0;
		$stopped = 'exhausted';
		foreach ( $deletes as $delete ) {
			$pass     = $this->delete_in_batches( $delete, PHP_INT_MAX, $run );
			$deleted += $pass['deleted'];
			$stopped  = $pass['stopped'];
			if ( 'exhausted' !== $stopped ) {
				break;
			}
		}

		if ( 'db_error' === $stopped && 0 === $deleted ) {
			return null;
		}

		return array(
			'deleted'  => $deleted,
			'complete' => 'exhausted' === $stopped,
		);
	}

	/**
	 * Issue bounded `DELETE`s until the target is met or a bound is reached.
	 *
	 * Every exit is explicit, because the one thing worse than a single huge statement is a
	 * loop that can neither finish nor stop:
	 *
	 *  - the target is met — the rule is satisfied;
	 *  - a batch removed fewer rows than it asked for — nothing older is left, or the blog's
	 *    fold horizon holds the rest back ({@see RollupWatermarks}); either way another
	 *    statement would delete nothing;
	 *  - the run is out of budget, by statements or by wall clock ({@see RetentionBudget});
	 *  - the delete failed, which ends the run rather than retrying inside it.
	 *
	 * Nothing is lost by stopping early. Each batch is its own autocommitted statement, so
	 * the rows it removed stay removed, and the log is trimmed three ways — nightly, hourly,
	 * and five minutes after a burst of inserts — so the remainder is taken minutes later
	 * from the table's new state. There is no cursor and no checkpoint: the table is the
	 * state.
	 *
	 * Which of them ended the pass is the return value's second half, because the caller has
	 * to tell them apart: a pass that stopped short because the blog's fold horizon held it
	 * back is worth a log line, and one that stopped because the *run* is out of budget is
	 * already logged here and means every remaining blog would stop the same way.
	 *
	 * @param callable(int): ?int $delete Removes at most N rows; null when the statement failed.
	 * @param int                 $target Rows this rule wants removed; `PHP_INT_MAX` for a rule
	 *                                    that has no count, only a predicate.
	 * @param RetentionBudget     $run    What this cron invocation may still do.
	 * @return array{deleted:int, stopped:string} `stopped` is one of `target_met`,
	 *         `exhausted`, `run_budget`, `db_error`.
	 */
	private function delete_in_batches( callable $delete, int $target, RetentionBudget $run ): array {
		$deleted = 0;
		$stopped = 'target_met';

		while ( $deleted < $target ) {
			if ( $run->spent() ) {
				Logger::log_info(
					'[request_logs] Retention reached its budget for this run; the rest is the next run\'s.',
					array(
						'reason'  => $run->reason(),
						'deleted' => $deleted,
					)
				);
				$stopped = 'run_budget';
				break;
			}

			// The repository's clamp is part of the minimum, not an assumption: a batch
			// asking past it would be answered short and read as exhaustion below.
			$requested = min(
				self::DELETE_BATCH_SIZE,
				RequestLogsRepository::MAX_DELETE_ROWS,
				$target - $deleted
			);
			$run->consume();

			$removed = $delete( $requested );

			if ( null === $removed ) {
				// The repository logged the driver's message. Stopping is the whole response:
				// a retry inside this invocation would meet the same failure with the same
				// statement, and the next tick is minutes away.
				$stopped = 'db_error';
				break;
			}

			$deleted += $removed;

			if ( $removed < $requested ) {
				$stopped = 'exhausted';
				break;
			}
		}

		return array(
			'deleted' => $deleted,
			'stopped' => $stopped,
		);
	}
}
