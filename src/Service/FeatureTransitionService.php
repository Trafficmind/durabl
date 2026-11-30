<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Reconciles the local state an entitlement leaves behind when the resolved
 * feature set changes — in both directions.
 *
 * Closing a gate is enough for a feature that only reads: the screens lock, the
 * routes answer 402, nothing else happens. It is *not* enough for one that persisted an
 * "on" flag the public request path acts on. CDN and cache URL rewriting are
 * exactly that — with `durabl_cdn_enabled` / `durabl_cdn_replace_links`
 * (the {@see FeaturesState::CDN} capability) / `durabl_cache_enabled` (the
 * {@see FeaturesState::CACHING} capability) still set, every front-end page kept pointing at
 * an edge the account no longer pays for, and the operator could not undo it
 * because the endpoints that own those flags were themselves behind the gate that
 * had just closed. This handler is the half of the fix that changes state; the
 * rewriters also read the entitlement directly, so they fail closed on the next
 * request whether or not this ran ({@see \Durabl\Plugin\Tools\UrlRewriting\CacheUrlRewriter},
 * {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter}).
 *
 * **Both directions switch the same flags off, and that is not a typo.**
 * {@see self::handle_revoked()} is the obvious one. {@see self::handle_granted()}
 * exists because a key can only be *gained* on a site whose local set had lost it,
 * which is precisely where a stale "on" flag may still be sitting: either the
 * revoke handler never ran (the site was already downgraded when it shipped, so its
 * feature set has not changed since and the revoke hook can never fire for it) or
 * its write failed. Letting rewriting resume against that flag is worse than
 * leaving it off — the CDN storage may have been reaped or gone unsynced through
 * the lapse, so every asset URL would point at a host that no longer carries the
 * file. Whenever the revoke side did its job the granted side finds both flags
 * already off and does nothing, which is the normal case.
 *
 * Runs off {@see FeaturesState::FEATURES_REVOKED_HOOK} /
 * {@see FeaturesState::FEATURES_GRANTED_HOOK} (wired in `Plugin::init()`), so it
 * covers every path that can change the set — the hourly heartbeat, the
 * post-activation live pull, a `switch-subscription` in either direction, seat
 * release, and disconnect — without any of them knowing about it.
 *
 * **Only local writes.** A revoked feature means the panel routes for it are
 * closed too, so this never calls upstream: no storage teardown, no purge. It
 * turns local flags off and leaves the remote resources to the panel, which owns
 * their lifecycle on the account side.
 *
 * **The state is persisted, not just suppressed** — re-subscribing brings the gate
 * back open with delivery and rewriting *off*, and the operator turns them back on
 * deliberately, which is also what re-runs the sync that makes rewriting safe.
 */
class FeatureTransitionService {

	/** @var CdnSettingsService */
	private $cdn;
	/** @var DomainSettingsService */
	private $domain;

	public function __construct(
		CdnSettingsService $cdn,
		DomainSettingsService $domain
	) {
		$this->cdn    = $cdn;
		$this->domain = $domain;
	}

	/**
	 * Handle one revocation announcement. Unknown / unhandled keys are ignored,
	 * so adding a feature that needs no teardown costs nothing here.
	 *
	 * @param string[] $lost Keys that were in the resolved set and no longer are.
	 */
	public function handle_revoked( array $lost ): void {
		$this->disable_state(
			'entitlement lost',
			in_array( FeaturesState::CDN, $lost, true ),
			in_array( FeaturesState::CACHING, $lost, true ),
			true
		);
	}

	/**
	 * Handle one grant announcement — the safety net described in the class
	 * docblock. Silent unless a flag really did survive the lapse.
	 *
	 * @param string[] $gained Keys that were not in the resolved set and now are.
	 */
	public function handle_granted( array $gained ): void {
		$this->disable_state(
			'entitlement restored with stale flags',
			in_array( FeaturesState::CDN, $gained, true ),
			in_array( FeaturesState::CACHING, $gained, true )
		);
	}

	/**
	 * Fan the teardown out to every blog it applies to.
	 *
	 * The feature set is network-scoped, so {@see FeaturesState} fires each
	 * transition hook exactly **once per network**, in whichever blog's context
	 * first observes the diff — while the CDN flags being reset
	 * (`durabl_cdn_enabled`, `durabl_cdn_replace_links`) are per-blog.
	 * Resetting only the observing blog would leave every other subsite holding a
	 * stale "on", and re-subscribing would resume URL rewriting there against
	 * storage that may have been reaped during the lapse. So this iterates the
	 * network's blogs with `switch_to_blog()`; `CdnSettingsService`
	 * writes through plain `get_option()`/`update_option()` with no per-blog
	 * memoisation (verified), so each pass reads and writes the switched blog, and
	 * the `CONFIG_CHANGED_HOOK` auto-sync rescheduling books against the switched
	 * blog's cron, which is the correct per-blog behaviour.
	 *
	 * `durabl_cache_enabled` is **not** one of those any more: it is a network
	 * option, so the fan-out writes it once whatever blog it is standing in — the
	 * guard below reads the same value on every pass, and after the first one it is
	 * already off. The loop stays for the CDN half.
	 *
	 * **{@see NetworkSites::each_blog()} is the walk**, at {@see NetworkSites::NETWORK}
	 * reach, rather than a `get_sites()` loop of its own — which is the convention
	 * (that method is the only blog walk in the plugin), and here it is also the fix
	 * for the bound this used to lack. The feature set is one network's
	 * entitlement, but `get_sites()` reads an unstated `network_id` as *every*
	 * network, so on an installation running several the teardown reached across
	 * the boundary: one tenant's lapsed subscription switched off the CDN delivery
	 * and cache toggle of a neighbour's blogs — a write on the front-end request
	 * path of an account that is paid up, undone only by an administrator noticing
	 * their own toggles had moved. The walk also brings paging and per-blog error
	 * isolation, and it removes the last `is_multisite()` from this class: on
	 * single-site the callback runs once for the only blog there is.
	 *
	 * **Large networks bail to the current blog, deliberately.** Past
	 * `wp_is_large_network()` (10k+ blogs by default) `each_blog()` answers `null`
	 * and visits nobody, because an unbounded `switch_to_blog()` loop on the
	 * heartbeat request is worse than the stale flags: the rewriters on every blog
	 * gate on the entitlement itself and fail closed on the next request regardless
	 * (see the class docblock), so the flags are UI truth, not enforcement. The
	 * current blog is still reset, and the bail is logged here as well as inside the
	 * walk — the actionable part is that the other blogs' toggles still read "on".
	 *
	 * The two capabilities are separate because they are sold separately — the
	 * CDN alone is Trafficmind CDN, edge caching comes with Edge Protection — so a
	 * downgrade from one to the other drops exactly one of them, and only that
	 * one's flags go off.
	 *
	 * @param string $reason Logged so the two directions can be told apart.
	 * @param bool   $cdn    Whether the CDN capability changed.
	 * @param bool   $cache  Whether the caching capability changed.
	 * @param bool   $remember Whether to keep a restore point for the CDN ({@see CdnLapseService::remember_for_restore()}):
	 *                       only for a lost capability, never for the safety switch-off on a grant.
	 */
	private function disable_state( string $reason, bool $cdn, bool $cache, bool $remember = false ): void {
		if ( ! $cdn && ! $cache ) {
			return;
		}

		$visited = NetworkSites::each_blog(
			function () use ( $reason, $cdn, $cache, $remember ): void {
				$this->disable_state_for_current_blog( $reason, $cdn, $cache, $remember );
			},
			'feature transition',
			NetworkSites::NETWORK
		);

		if ( null !== $visited ) {
			return;
		}

		Logger::log_warning(
			'FeatureTransition: large network — resetting rewriting flags on the current blog only.',
			array( 'reason' => $reason )
		);

		$this->disable_state_for_current_blog( $reason, $cdn, $cache, $remember );
	}

	/**
	 * Turn off what the changed capabilities left switched on — for the blog the
	 * request is currently switched to: CDN delivery for {@see FeaturesState::CDN}
	 * (which forces link replacement off with it and stops the auto-sync tick —
	 * see {@see CdnSettingsService::set_enabled()}) and, for
	 * {@see FeaturesState::CACHING}, the cache toggle that drives
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\CacheUrlRewriter} — the latter
	 * network-scoped, so the first pass is the one that writes it.
	 *
	 * The CDN half is network-scoped now, so the fan-out writes it once whatever blog
	 * it is standing in: the guard below reads the same pair of network options on every
	 * pass, and after the first one they are already off.
	 *
	 * Each flag is checked before it is written, so a transition on a site that
	 * never enabled either one is silent — no options touched, no log line, and no
	 * `CONFIG_CHANGED_HOOK` rescheduling work. That check is what makes the granted
	 * direction free in the normal case — and what keeps the multisite fan-out
	 * above cheap on blogs that never enabled anything.
	 *
	 * @param string $reason Logged so the two directions can be told apart.
	 * @param bool   $cdn    Whether to switch CDN delivery off.
	 * @param bool   $cache  Whether to switch the cache toggle off.
	 * @param bool   $remember Whether to save the CDN restore point first. The flags are network-scoped,
	 *                       so the restore point is too; later passes find delivery already off and save nothing.
	 */
	private function disable_state_for_current_blog( string $reason, bool $cdn, bool $cache, bool $remember = false ): void {
		$disabled = array();

		if ( $cdn && ( $this->cdn->is_enabled() || $this->cdn->is_link_replacement_enabled() ) ) {
			if ( $remember && $this->cdn->is_enabled() ) {
				CdnLapseService::remember_for_restore( $this->cdn->is_link_replacement_enabled() );
			}
			$this->cdn->set_enabled( false );
			$disabled[] = 'cdn';
		}

		if ( $cache && true === ( $this->domain->get_cache_state()['enabled'] ?? false ) ) {
			$result = $this->domain->set_cache_enabled( false );
			if ( is_wp_error( $result ) ) {
				// set_cache_enabled() already logged the failed write. Report it
				// here too: the rewriter's entitlement check still fails closed,
				// but the stored flag now disagrees with the UI.
				Logger::log_error(
					'FeatureTransition: could not persist the cache toggle off.',
					array(
						'reason' => $reason,
						'code'   => $result->get_error_code(),
					)
				);
			} else {
				$disabled[] = 'cache';
			}
		}

		if ( array() === $disabled ) {
			return;
		}

		Logger::log_warning(
			'FeatureTransition: URL rewriting switched off.',
			array(
				'reason'   => $reason,
				'disabled' => $disabled,
			)
		);
	}
}
