<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\MetricLogRepository;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\RequestLog\LogBudget;

defined( 'ABSPATH' ) || exit;

/** Retention and shared row-budget policy for raw RUM metrics. */
class MetricLogsRetentionService {

	/** Oldest complete window required by the public 30-day RUM reports. */
	public const MAX_AGE_DAYS = 31;

	/**
	 * Rows one network's blogs may hold in the shared metric log.
	 *
	 * A plugin constant rather than a setting, so unlike the request log's budget there is no
	 * screen behind it — but the reach is the same: it bounds the blogs of the network whose
	 * cron is running, not the table. On an installation running several networks the table's
	 * ceiling is therefore this number times the number of networks, which is the trade the
	 * alternative makes worse: dividing one cap across every tenant lets a neighbour's traffic
	 * spike delete this network's performance history, with nobody on either side holding a
	 * control that could see it, let alone raise it.
	 */
	public const MAX_ROWS = 100000;

	/** Rows any one DELETE statement may remove. */
	public const DELETE_BATCH_SIZE = 10000;

	/** Owners one cap pass may trim, with the largest surplus first. */
	public const MAX_BLOGS_PER_TRIM = 10;

	/** @var MetricLogRepository */
	private $repository;

	public function __construct( MetricLogRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Delete one bounded batch older than the supported RUM window.
	 *
	 * The calculation is explicitly UTC. Thirty-one days is the minimum whole-day age
	 * that preserves the existing `30d` report, whose SQL window begins at UTC midnight
	 * thirty calendar days ago and can therefore reach almost thirty-one days behind now.
	 *
	 * @param \DateTimeImmutable|null $now Clock seam for deterministic tests.
	 * @return int|null Rows deleted, or null when the repository write failed.
	 */
	public function purge_older_than( ?\DateTimeImmutable $now = null ): ?int {
		$utc = new \DateTimeZone( 'UTC' );
		$now = ( $now ?? new \DateTimeImmutable( 'now', $utc ) )->setTimezone( $utc );

		return $this->repository->delete_older_than(
			$now->modify( '-' . self::MAX_AGE_DAYS . ' days' ),
			self::DELETE_BATCH_SIZE
		);
	}

	/**
	 * Trim one bounded pass toward the network-wide row cap.
	 *
	 * Quiet owners keep their complete demand and release unused budget to busy owners.
	 * Owners that no longer exist receive no share. Inside every overflowing owner the
	 * repository removes oldest rows first, so globally older timestamps in one blog do
	 * not let another blog erase that history disproportionately.
	 *
	 * **Another network's blogs leave the snapshot before anything is measured**, the same
	 * split {@see \Durabl\Plugin\Service\RequestLogsService::purge_excess()} makes and for
	 * the reason {@see LogBudget::shares()} states: a foreign owner must not arrive merely
	 * missing from `$existing`, because that is how residue is marked for reclaiming. They then
	 * neither raise the total that decides whether a pass runs at all, nor claim a share, nor
	 * give one up — see {@see self::MAX_ROWS} for what that costs. Residue stays in and is still
	 * trimmed first.
	 *
	 * @return int|null Rows deleted; null when the count snapshot or global delete failed.
	 */
	public function purge_excess(): ?int {
		$counts = $this->repository->counts_by_blog();

		if ( null === $counts ) {
			return null;
		}

		$existing = null;
		$foreign  = false;

		if ( BlogScope::multi_network() ) {
			$owners   = BlogScope::owners( array_keys( $counts ) );
			$existing = $owners['mine'];
			$foreign  = array() !== $owners['foreign'];
			$counts   = array_diff_key( $counts, array_flip( $owners['foreign'] ) );
		}

		$total = array_sum( $counts );
		if ( $total <= self::MAX_ROWS ) {
			return 0;
		}

		$batch = min( $total - self::MAX_ROWS, self::DELETE_BATCH_SIZE );

		if ( ! BlogScope::shared_schema() ) {
			return $this->repository->delete_oldest( $batch );
		}

		$existing = $existing ?? BlogScope::existing_blogs( array_keys( $counts ) );
		reset( $counts );

		// The whole-table statement needs one more thing than a single existing owner: that the
		// table *is* this network's. Carrying no owner predicate, beside a neighbour writing to
		// the same table it would take their oldest rows to meet this network's cap.
		if ( ! $foreign && 1 === count( $counts ) && in_array( (int) key( $counts ), $existing, true ) ) {
			return $this->repository->delete_oldest( $batch );
		}

		$shares   = LogBudget::shares( self::MAX_ROWS, $counts, $existing );
		$overflow = LogBudget::overflow( $counts, $shares );
		$deleted  = 0;
		$trimmed  = 0;

		foreach ( $overflow as $blog_id => $excess ) {
			if ( $trimmed >= self::MAX_BLOGS_PER_TRIM ) {
				Logger::log_info(
					'[metric_logs] Balanced trim deferred overflow owners to the next run.',
					array( 'count' => count( $overflow ) - $trimmed )
				);
				break;
			}

			$requested = min( (int) $excess, self::DELETE_BATCH_SIZE );
			$removed   = $this->repository->delete_oldest_for_blog( (int) $blog_id, $requested );
			++$trimmed;

			if ( null === $removed ) {
				Logger::log_error(
					'[metric_logs] Failed to trim an owner\'s overflow rows.',
					array(
						'blog_id' => (int) $blog_id,
						'rows'    => $requested,
					)
				);
				continue;
			}

			$deleted += $removed;
		}

		return $deleted;
	}
}
