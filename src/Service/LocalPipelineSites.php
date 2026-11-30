<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Lifecycle\NetworkSites;

defined( 'ABSPATH' ) || exit;

/**
 * Where protection runs for this network: how many of its blogs the edge serves,
 * out of how many — so how many the local WAF pipeline is still the enforcement
 * for (`0` when the whole network is served by the edge, `1` on a single site that
 * is not proxied), and the one `local`/`edge`/`mixed` verdict read from that.
 *
 * **The one read model of that question.** The WAF page names it
 * ({@see WafEnforcementService::state()}), the dashboard score and the scan's
 * posture finding gate on it ({@see FirewallStatusService::readiness()}), the
 * first-run checklist states it ({@see OnboardingService}) and the admin status
 * strip is bootstrapped from it ({@see self::known()}) — so no two of them can
 * answer "is the edge carrying this network's protection" differently. A surface
 * that needs the answer reads it here; asking the serving blog's own
 * {@see AccessGate::domain_proxied()} instead is how the checklist once described
 * a proxied main site as the whole network.
 *
 * Its own class because two services ask it and one of them depends on the other:
 * `WafEnforcementService` (which already depends on `FirewallStatusService`) needs
 * no cycle to share it.
 */
class LocalPipelineSites {

	/** Every blog is on the local pipeline — or the domain gate is closed, so none can be proxied. */
	public const PROTECTION_LOCAL = 'local';

	/** The edge serves every blog; the local layers are not registered anywhere. */
	public const PROTECTION_EDGE = 'edge';

	/** Some blogs are behind the edge and the rest are still filtered locally. */
	public const PROTECTION_MIXED = 'mixed';

	/**
	 * Cached walk behind {@see self::coverage()}, read only while the edge index
	 * cannot answer, stored as `{edge, total}` — the index's own shape, so
	 * {@see self::known()} can hand either to the status strip. A site transient: the
	 * answer describes the network, and every surface asking it is the network
	 * admin's. Only a walk that visited more than one blog is cached — on single-site
	 * the count *is* one option read, and caching it would put a five-minute lag
	 * between "the domain went assigned" and the screen admitting it, on the install
	 * where that transition is the whole flow.
	 */
	public const TRANSIENT = DURABL_PREFIX . 'waf_local_pipeline_sites';

	/**
	 * How long that count survives. Nothing invalidates it: the signal behind it is
	 * each blog's `domain_assignment_status`, recomputed on that blog's own hourly
	 * tick, so a window far shorter than the recompute already reports the change on
	 * the next page load.
	 */
	private const TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Blogs whose requests the local WAF pipeline is still filtering: every blog of
	 * {@see self::coverage()} the edge does not serve.
	 */
	public function count(): int {
		$coverage = $this->coverage();

		return $coverage['total'] - $coverage['edge'];
	}

	/**
	 * Whether the edge is **known** to serve none of this network's blogs — a zone
	 * bound and nothing behind the edge yet.
	 *
	 * Not `0 === coverage()['edge']`: past {@see NetworkSites::too_large()} with no
	 * index, {@see self::coverage()} answers its `edge: 0` fallback, which is the safe
	 * direction for where protection runs but the unsafe one for a caller that hides
	 * the edge's own figures on it (AI Bot Detection's analytics,
	 * {@see AiBotDetectionService::analytics()}) — on such a network that would hide
	 * them for good. An unwalked network is therefore answered `false` here.
	 */
	public function edge_serves_none(): bool {
		// {@see self::coverage_known()}, inlined so the answer is read once.
		$known = self::known();
		if ( null === $known && NetworkSites::too_large() ) {
			return false;
		}

		return 0 === ( $known ?? $this->coverage() )['edge'];
	}

	/**
	 * Whether {@see self::coverage()} answers the question rather than its fallback:
	 * true when the edge index or a cached walk holds the answer ({@see self::known()}),
	 * or when the network is small enough to walk; false only past
	 * {@see NetworkSites::too_large()} with neither, where the coverage is the
	 * `edge: 0, total: 1` stand-in that walked no blog.
	 *
	 * For a surface that would state something about the edge on that stand-in —
	 * the edge-settings notice on `GET /firewall/status`
	 * ({@see FirewallStatusService::status()}'s `coverage_known`) and
	 * {@see self::edge_serves_none()} — and must say nothing instead. Costs no walk.
	 */
	public function coverage_known(): bool {
		return null !== self::known() || ! NetworkSites::too_large();
	}

	/**
	 * How many of this network's blogs the edge serves, out of how many.
	 *
	 * The predicate is {@see \Durabl\Plugin\Waf\WafKernel::register()}'s own
	 * ({@see AccessGate::domain_proxied()}), asked once per blog through the single
	 * blog walk ({@see NetworkSites::each_blog()}, which runs the callback once against
	 * the only blog there is on single-site — so no caller branches on the
	 * installation type). Reach is the network: the rule set, the page and the panel
	 * binding are one network's, and another network's blogs answer for their own.
	 *
	 * A built edge index ({@see EdgeCoverage::summary()}) answers first: it holds the
	 * same predicate per blog, kept current at write, so it needs no walk and no cache.
	 * The walk answers where the index cannot — single-site, an index not filled yet.
	 * Both, and the cached walk, are re-gated on {@see AccessGate::domain_linked()}
	 * ({@see self::known()}), so an unlink or a lapse reads `edge: 0` at once on every
	 * surface instead of the edge the last walk saw.
	 *
	 * Past {@see NetworkSites::too_large()} the walk is refused and the answer is one
	 * blog left on the local pipeline (`edge: 0, total: 1`), whatever the serving
	 * blog's own status — the safe direction: a network nobody walked is never reported
	 * as edge-protected, so the score stays local, the scan's local finding stands and
	 * the WAF page reports `local`, rather than crediting the edge for 10 000 blogs on
	 * the strength of the one serving the page. That answer is deliberately **not**
	 * cached, since it is a fallback rather than the question's answer.
	 *
	 * @return array{edge:int,total:int}
	 */
	public function coverage(): array {
		$known = self::known();
		if ( null !== $known ) {
			return $known;
		}

		$edge = 0;

		$visited = NetworkSites::each_blog(
			static function () use ( &$edge ): void {
				if ( AccessGate::domain_proxied() ) {
					++$edge;
				}
			},
			'waf-enforcement'
		);

		if ( null === $visited ) {
			return array(
				'edge'  => 0,
				'total' => 1,
			);
		}

		$coverage = array(
			'edge'  => $edge,
			'total' => $visited,
		);

		if ( $visited > 1 ) {
			set_site_transient( self::TRANSIENT, $coverage, self::TTL );
		}

		return $coverage;
	}

	/**
	 * {@see self::coverage()} as far as it is answerable without a walk — the built
	 * edge index, or the last walk still cached — else null.
	 *
	 * For the admin status strip, bootstrapped on every screen of the plugin, which
	 * must never pay for a walk itself ({@see \Durabl\Plugin\Admin\Admin}); null
	 * there means the strip speaks for its own host. Reading the cached walk too
	 * means the strip agrees with the dashboard and the WAF page from the first walk
	 * either of them made, rather than only once the one-off index fill has run.
	 *
	 * **The cached walk is re-gated on {@see AccessGate::domain_linked()}**, the way
	 * {@see EdgeCoverage::summary()} gates the index: closed, no blog can be proxied
	 * (token, plan and zone are the network's), so a walk cached before an unlink or a
	 * lapse answers `edge: 0` with its blog count rather than the edge it saw. Without
	 * that the score, the scan finding and the WAF banner (all through
	 * {@see self::coverage()}) kept crediting the edge for the rest of the window while
	 * the checklist and the strip said local.
	 *
	 * @return array{edge:int,total:int}|null
	 */
	public static function known(): ?array {
		$summary = EdgeCoverage::summary();
		if ( null !== $summary ) {
			return $summary;
		}

		$cached = get_site_transient( self::TRANSIENT );
		if ( is_array( $cached ) && is_int( $cached['edge'] ?? null ) && is_int( $cached['total'] ?? null ) ) {
			return array(
				'edge'  => AccessGate::domain_linked() ? $cached['edge'] : 0,
				'total' => $cached['total'],
			);
		}

		return null;
	}

	/**
	 * The {@see self::PROTECTION_LOCAL}/{@see self::PROTECTION_EDGE}/{@see self::PROTECTION_MIXED}
	 * verdict of a {@see self::coverage()} answer. `edge` exactly when no blog is left
	 * on the local pipeline — the same `0` {@see FirewallStatusService::readiness()}
	 * reads as `edge_protected` — and `mixed` only with blogs on both sides, which a
	 * single site never has.
	 *
	 * @param array{edge:int,total:int} $coverage
	 */
	public static function protection( array $coverage ): string {
		if ( $coverage['total'] - $coverage['edge'] <= 0 ) {
			return self::PROTECTION_EDGE;
		}

		return $coverage['edge'] > 0 ? self::PROTECTION_MIXED : self::PROTECTION_LOCAL;
	}
}
