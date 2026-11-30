<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Which blogs of this network the edge serves: the network-wide index behind the
 * status strip's "edge / local / mixed" answer in the network admin.
 *
 * **Invariant: the index is the set of blogs whose stored
 * {@see DomainState::OPTION_STATUS} is `assigned`.** It mirrors that per-blog option
 * rather than the gated {@see DomainState::status()}, so {@see self::summary()}
 * re-gates on {@see AccessGate::domain_linked()} the same way the per-blog read does.
 * {@see DomainState} is the only writer of that option and keeps the index in step
 * on every write; the network fan-outs, which write many blogs in one request, hand
 * their verdicts over in one {@see self::apply()} instead.
 *
 * The status lives in each blog's own options table, so answering the question on
 * read would take a `switch_to_blog()` per blog on every network admin screen. The
 * verdict changes rarely and is read often, which is why it is stored at write.
 *
 * Only the edge set is kept: a blog that is absent is served locally, the same safe
 * direction {@see DomainState} takes for a status it has not computed yet.
 *
 * **Network-scoped and born there**, so it is outside
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}, and outside
 * `prime_keys()` because the request path never reads it. Uninstall reaches it
 * through the `sitemeta` prefix sweep. Single-site keeps nothing: there is one blog,
 * and its own status is the whole answer.
 *
 * Lock order: {@see DomainState} writers hold `domain_state` and take
 * {@see self::LOCK_NAME} inside it; {@see self::apply()} takes only the latter. No path
 * takes them the other way round. That nesting — and the two a webhook delivery
 * produces, `webhook_seq_<event>` → `domain_state` → this for the blog it is delivered
 * to and `webhook_seq_<event>` → this for the other blogs of the network — is what
 * {@see \Durabl\Plugin\Tools\NamedLock}'s MySQL 5.7+ / MariaDB 10.3+ floor
 * exists for: an older server releases the outer lock when this one is acquired,
 * silently. A new caller that takes this lock inside another belongs in that list.
 */
final class EdgeCoverage {

	/** Sorted ids of the blogs whose stored assignment status is `assigned`. */
	public const OPTION = DURABL_PREFIX . 'edge_blogs';

	/**
	 * Set once the index has been filled from every blog's stored status
	 * ({@see \Durabl\Plugin\Cron\EdgeCoverageBackfill}). Until then the index
	 * holds only the blogs recomputed since this build, so {@see self::summary()}
	 * refuses to answer rather than understate the edge.
	 */
	public const OPTION_BUILT = DURABL_PREFIX . 'edge_blogs_built';

	/** Serialises the read-modify-write of {@see self::OPTION} across blogs. */
	private const LOCK_NAME = 'edge_coverage';

	/**
	 * Contention is two blogs recomputing in the same instant, so a writer that times
	 * out writes unlocked instead of dropping its change. A lost update heals on that
	 * blog's next recompute, because {@see self::mark()} compares against the index
	 * rather than against the previous status.
	 */
	private const LOCK_TIMEOUT_SECONDS = 2;

	/**
	 * Record whether the edge serves `$blog_id`. Costs one cached read when the index
	 * already agrees, which is the ordinary case: a blog's verdict is recomputed far
	 * more often than it changes.
	 */
	public static function mark( int $blog_id, bool $edge ): void {
		if ( ! is_multisite() || $blog_id < 1 ) {
			return;
		}

		if ( in_array( $blog_id, self::ids(), true ) === $edge ) {
			return;
		}

		self::apply( array( $blog_id => $edge ) );
	}

	/** {@see self::mark()} for the blog the request is switched to. */
	public static function mark_current( bool $edge ): void {
		if ( is_multisite() ) {
			self::mark( get_current_blog_id(), $edge );
		}
	}

	/**
	 * Record the verdicts of several blogs in one locked write.
	 *
	 * @param array<int, bool> $verdicts Blog id => whether the edge serves it.
	 */
	public static function apply( array $verdicts ): void {
		if ( ! is_multisite() || empty( $verdicts ) ) {
			return;
		}

		$write = static function () use ( $verdicts ): bool {
			// The lock may have been waited on, so this request's cached copy can be
			// older than the writer that just released it.
			NetworkOptions::unprime( self::OPTION );

			$current = self::ids();
			$next    = array_fill_keys( $current, true );

			foreach ( $verdicts as $blog_id => $edge ) {
				$blog_id = (int) $blog_id;
				if ( $blog_id < 1 ) {
					continue;
				}

				if ( $edge ) {
					$next[ $blog_id ] = true;
				} else {
					unset( $next[ $blog_id ] );
				}
			}

			$next = array_keys( $next );
			sort( $next );

			if ( $next === $current ) {
				return true;
			}

			if ( empty( $next ) ) {
				NetworkOptions::delete( self::OPTION );
			} else {
				NetworkOptions::update( self::OPTION, $next );
			}

			return true;
		};

		if ( null === NamedLock::with_network( self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS, $write ) ) {
			$write();
		}
	}

	/** Drop `$blog_id` from the index — its status was cleared or the blog is going away. */
	public static function forget( int $blog_id ): void {
		self::mark( $blog_id, false );
	}

	/** Whether the index has been filled from every blog at least once. */
	public static function built(): bool {
		return is_multisite() && '' !== (string) NetworkOptions::get( self::OPTION_BUILT, '' );
	}

	/** Stamp the index as complete. Only the backfill, after its write, may call it. */
	public static function mark_built(): void {
		NetworkOptions::update( self::OPTION_BUILT, '1' );
	}

	/**
	 * How many of this network's blogs the edge serves, out of how many.
	 *
	 * Null where the answer is not one this index can give: single-site, a network
	 * too large to walk (the backfill never runs there), or an index not built yet.
	 * `total` is every blog of the network, the same set the Settings → Domain table
	 * lists, so the two never disagree about the denominator. `edge` is intersected
	 * with the blogs that still exist, because the index can outlive a blog deleted
	 * while the plugin was not loaded.
	 *
	 * @return array{edge:int,total:int}|null
	 */
	public static function summary(): ?array {
		if ( ! self::built() || NetworkSites::too_large() ) {
			return null;
		}

		$total = (int) get_sites(
			array(
				'network_id' => get_current_network_id(),
				'count'      => true,
			)
		);

		$ids = self::ids();
		if ( empty( $ids ) || ! AccessGate::domain_linked() ) {
			return array(
				'edge'  => 0,
				'total' => $total,
			);
		}

		$edge = (int) get_sites(
			array(
				'network_id' => get_current_network_id(),
				'site__in'   => $ids,
				'count'      => true,
			)
		);

		return array(
			'edge'  => min( $edge, $total ),
			'total' => $total,
		);
	}

	/**
	 * The stored index, reduced to positive ints.
	 *
	 * @return int[]
	 */
	private static function ids(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $stored ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		sort( $ids );

		return $ids;
	}
}
