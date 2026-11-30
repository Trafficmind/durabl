<?php

namespace Durabl\Plugin\Tools\Analytics\Rollup;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * Each blog's fold horizon, published where the shared log's trim can read it.
 *
 * The rollup's own progress lives in `rollup_state`, which is per blog and therefore
 * invisible to a trim running on another blog — and the trim deletes *other blogs'* rows
 * ({@see \Durabl\Plugin\Service\RequestLogsService::purge_excess()}). So each pass
 * republishes one value here: the slowest raw watermark, i.e. the point from which its raw
 * rows have **not** been folded into the aggregates yet.
 *
 * **What the trim does with it.** It deletes only rows older than that point, so a burst
 * that grows the log faster than the rollup folds it costs history at the tail rather than
 * a permanently missing window in every report. This is a deliberate reversal of the older
 * "the purger consults no watermark" rule, and only in that one direction: the rollup still
 * never widens the cap, never forces a trim and never delays one it does not have to.
 *
 * Fair sharing is what made it worth doing. While a blog had the whole cap it could hold
 * minutes of raw log; with the budget divided N ways its own window is N times narrower, so
 * the race between its writes and its own fold got that much tighter — the same reason its
 * reports, not the neighbour's, are what a missing window costs.
 *
 * **A stale mark protects nothing.** Past {@see TrafficRollupCron::STALE_AFTER_SECONDS} — the
 * bound the watchdog already calls stalled — the value is ignored and the trim enforces the
 * budget in full. Otherwise a blog whose chain died would hold the shared table over its
 * limit indefinitely, which is a storage promise broken to protect reports that are not
 * being written anyway. A blog that has never folded anything publishes nothing and is
 * likewise unprotected: this guards a rollup that is demonstrably running.
 *
 * The table can therefore exceed its budget, but only by what a healthy chain has yet to
 * fold — minutes of traffic — and it converges back on the next trim.
 *
 * **Network-scoped, no lock.** One map for the whole network, written by every blog's tick.
 * Each writer only ever touches its own key, so a lost update costs one tick of freshness
 * for one blog and degrades in both safe directions: an older mark protects more rows, and
 * an old enough one stops protecting any. Out of `NetworkOptionsMigrator::keys()` for the
 * reason the trim's usage snapshot is — written and read by cron, so priming it on every
 * front-end request would serve nobody.
 */
final class RollupWatermarks {

	public const OPTION = DURABL_PREFIX . 'rollup_watermarks';

	/**
	 * Record where this blog's fold has got to, or drop its entry when there is no mark.
	 *
	 * @param int         $blog_id Blog the mark belongs to.
	 * @param string|null $mark    UTC `Y-m-d H:i:s`, or null when nothing has been folded.
	 */
	public static function publish( int $blog_id, ?string $mark ): void {
		$stored = self::stored();

		if ( null === $mark ) {
			if ( ! array_key_exists( $blog_id, $stored ) ) {
				return;
			}

			unset( $stored[ $blog_id ] );
		} else {
			// An unchanged mark writes nothing: an idle blog's tick still runs every
			// minute, and its watermark only moves when a window is folded.
			if ( ( $stored[ $blog_id ] ?? null ) === $mark ) {
				return;
			}

			$stored[ $blog_id ] = $mark;
		}

		NetworkOptions::update( self::OPTION, $stored, false );
	}

	/**
	 * The point before which this blog's rows may be trimmed, or null for no protection.
	 *
	 * @param int $blog_id Blog whose rows are about to be trimmed.
	 */
	public static function floor_for( int $blog_id ): ?string {
		$mark = self::stored()[ $blog_id ] ?? null;

		if ( ! is_string( $mark ) || '' === $mark ) {
			return null;
		}

		$at = strtotime( $mark . ' UTC' );

		if ( false === $at || time() - $at > TrafficRollupCron::STALE_AFTER_SECONDS ) {
			return null;
		}

		return $mark;
	}

	/**
	 * Drop one blog's mark — its rows are gone, so it is not an owner any more.
	 *
	 * Called by {@see \Durabl\Plugin\Lifecycle\SiteProvisioner::deprovision_site()} once
	 * the last of them is deleted, never before: while any remain, the trim still has to know
	 * how far that blog folded before it may delete them.
	 */
	public static function forget( int $blog_id ): void {
		self::publish( $blog_id, null );
	}

	/**
	 * Every published mark, stale ones included.
	 *
	 * {@see self::floor_for()} hides a stale mark because a stale mark must not hold the trim
	 * back; {@see RollupSweeper} needs to *see* it, because a stale mark is how a blog whose
	 * cron never fires announces itself.
	 *
	 * @return array<int,string>
	 */
	public static function all(): array {
		return self::stored();
	}

	/**
	 * The published map, `blog_id => mark`.
	 *
	 * @return array<int,string>
	 */
	private static function stored(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );
		$marks  = array();

		foreach ( is_array( $stored ) ? $stored : array() as $blog_id => $mark ) {
			if ( is_string( $mark ) ) {
				$marks[ (int) $blog_id ] = $mark;
			}
		}

		return $marks;
	}
}
