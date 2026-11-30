<?php

namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * How the shared request log's row budget is divided between the blogs that write to it.
 *
 * The network admin sets one number — how many rows the whole `request_logs` table may
 * hold ({@see \Durabl\Plugin\Service\LiveTrafficSettingsService::max_rows()}) — and
 * this class answers how many of them each blog may keep. Nothing here touches the
 * database or WordPress: it is arithmetic over a `blog_id => rows` map, which is what
 * makes the policy testable against a table of cases rather than against a fixture.
 *
 * **Why not simply take the oldest rows.** That is what the trim did while every blog had
 * its own table, where it could not mean anything else. On a shared table it means the
 * busiest blog decides how much history everyone else keeps: an attacked subsite writing
 * thousands of blocked requests would push its quiet neighbours' rows out of the table
 * entirely, and a neighbour's Live Traffic screen would be empty for traffic it did
 * receive. The cap is a storage limit, not an eviction policy.
 *
 * **Why not a cap per blog.** Then the table's size is the admin's number times the number
 * of blogs — a figure nobody typed, growing every time a subsite is created.
 *
 * So: one budget, divided *fairly*. Fairly means max-min fair (water-filling), not equal
 * shares — a blog that uses less than its equal share releases the remainder to the
 * blogs that want more, in the same way a shared uplink is divided. That matters because
 * the equal share is nearly always the wrong number: on a real network a handful of blogs
 * produce almost all traffic, and dividing 2 000 rows by fifty blogs would leave the
 * active ones with forty rows each while the table sat far below the limit the admin
 * allowed.
 *
 * Consequences worth knowing:
 *
 *  - a blog can never be trimmed below what it actually wrote while another blog is over
 *    its own share, which is the property the old trim lacked;
 *  - a single active blog gets the whole budget, so a network behaves exactly like a
 *    single site until a second blog starts logging;
 *  - the shares always sum to at most the budget, so the table stays inside the number the
 *    admin set — there is no per-blog minimum that could quietly overshoot it.
 */
final class LogBudget {

	/**
	 * Rows each owner may keep, given the budget and what each currently holds.
	 *
	 * Owners absent from `$existing` — the rows of a deleted blog — get a share of zero,
	 * so the trim reclaims them first. That also means the trim cleans up after a blog
	 * whose deletion hook never ran, without knowing anything about blog deletion.
	 *
	 * Which is why a blog of *another* network must never reach here at all rather than arrive
	 * missing from `$existing`: it is the caller's job to drop it from `$counts`
	 * ({@see \Durabl\Plugin\Repository\Query\BlogScope::owners()}), because the two ways of
	 * not being this budget's business have opposite outcomes — one is reclaimed first, the
	 * other must not be touched.
	 *
	 * @param  int            $budget   Rows the whole table may hold.
	 * @param  array<int,int> $counts   `blog_id => rows currently held`.
	 * @param  int[]          $existing Owner ids that are still blogs, of the ones this budget
	 *                                  governs.
	 * @return array<int,int> `blog_id => rows it may keep`, one entry per owner in
	 *                        `$counts`.
	 */
	public static function shares( int $budget, array $counts, array $existing ): array {
		$budget    = max( 0, $budget );
		$shares    = array();
		$claimants = array();

		foreach ( $counts as $blog_id => $rows ) {
			$blog_id            = (int) $blog_id;
			$shares[ $blog_id ] = 0;

			if ( in_array( $blog_id, $existing, true ) ) {
				$claimants[ $blog_id ] = max( 0, (int) $rows );
			}
		}

		// Smallest demand first — that is what makes it water-filling: each blog in turn
		// takes at most an equal share of what is *still* unclaimed, so everything the
		// modest ones leave behind is redistributed to those that follow. `ksort()` first
		// (the value sort keeps ties in that order, {@see StableSort}) so equal demands
		// are settled by blog id and the division is reproducible.
		ksort( $claimants );
		StableSort::asort( $claimants );

		$remaining = $budget;
		$left      = count( $claimants );

		foreach ( $claimants as $blog_id => $rows ) {
			// Integer division on the *remaining* budget, recomputed per blog: the
			// leftover of an uneven split lands with the blogs that want it, and the
			// shares still sum to exactly the budget when demand exceeds it.
			$grant              = min( $rows, intdiv( $remaining, $left ) );
			$shares[ $blog_id ] = $grant;
			// The grant is at most the remaining budget, so the difference is a non-negative int.
			$remaining = (int) ( $remaining - $grant );
			--$left;
		}

		return $shares;
	}

	/**
	 * How many rows each owner is over its share, largest excess first.
	 *
	 * Ordered because a trim run deletes for a bounded number of blogs
	 * ({@see \Durabl\Plugin\Service\RequestLogsService::MAX_BLOGS_PER_TRIM}) and the
	 * blogs holding the most surplus are the ones keeping the table over the limit.
	 *
	 * @param  array<int,int> $counts `blog_id => rows currently held`.
	 * @param  array<int,int> $shares `blog_id => rows it may keep`.
	 * @return array<int,int> `blog_id => rows to delete`, only for owners over their share.
	 */
	public static function overflow( array $counts, array $shares ): array {
		$overflow = array();

		foreach ( $counts as $blog_id => $rows ) {
			$blog_id = (int) $blog_id;
			$excess  = (int) $rows - (int) ( $shares[ $blog_id ] ?? 0 );

			if ( $excess > 0 ) {
				$overflow[ $blog_id ] = $excess;
			}
		}

		StableSort::arsort( $overflow );

		return $overflow;
	}
}
