<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Notifications\Events\Firewall\BlockWatcher;
use Durabl\Plugin\RequestLog\RequestRecorder;
use Durabl\Plugin\RequestLog\StaticAssetProxy;
use Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall;
use Durabl\Plugin\Waf\AiCrawler\AiCrawlerFirewall;
use Durabl\Plugin\Waf\Challenge\ChallengeFirewall;
use Durabl\Plugin\Waf\CustomRules\CustomRulesFirewall;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;
use Durabl\Plugin\Waf\MissingHeaders\MissingHeadersFirewall;
use Durabl\Plugin\Waf\OWASP\OWASPFirewall;
use Durabl\Plugin\Waf\RateLimits\RateLimitFirewall;

defined( 'ABSPATH' ) || exit;

/**
 * Single declarative registration point for the WAF request pipeline.
 *
 * {@see self::FIREWALLS} is the source of truth for layer precedence: layers
 * share `plugins_loaded` priority 1, so WordPress runs them in registration
 * (array) order — reordering the array reorders the chain. Keep the documented
 * invariants below intact.
 *
 * Registration is invoked from the plugin bootstrap (`durabl.php`) at file
 * load, NOT from the `Plugin` composition root: `Plugin` is itself hooked on
 * `plugins_loaded` (priority 10), so registering these `plugins_loaded`
 * callbacks from there would be too late — they would never fire for the
 * current request.
 */
final class WafKernel {

	/**
	 * Every acting firewall, in execution order, with its `plugins_loaded`
	 * priority. Each exposes a static `inspect(): void`. This is the single
	 * source of truth for layer precedence — WordPress runs callbacks by
	 * priority, then by registration (array) order within a priority, so the
	 * array encodes both. All layers run before the main plugin (priority 10).
	 *
	 * Invariants:
	 *  - ChallengeFirewall (priority 0, global Under Attack Mode) runs before
	 *    the priority-1 rule layers.
	 *  - MissingHeadersFirewall heads the priority-1 layers: its test is free,
	 *    so a flood of headerless POSTs is refused before OWASP scores the body
	 *    or the IP blacklist looks the address up.
	 *  - IpBlacklistFirewall MUST precede AccessRulesFirewall: it inserts the
	 *    cache row (source='ip_blacklist') that AccessRulesFirewall reads and
	 *    enforces in the same hook invocation.
	 *
	 * @var array<int, array{0: class-string, 1: int}>
	 */
	private const FIREWALLS = array(
		array( ChallengeFirewall::class, 0 ),
		array( MissingHeadersFirewall::class, 1 ),
		array( OWASPFirewall::class, 1 ),
		array( IpBlacklistFirewall::class, 1 ),
		array( AccessRulesFirewall::class, 1 ),
		array( RateLimitFirewall::class, 1 ),
		array( CustomRulesFirewall::class, 1 ),
		array( AiCrawlerFirewall::class, 1 ),
	);

	/**
	 * Wire the WAF pipeline onto `plugins_loaded`. Call once, before the action
	 * fires (i.e. from the bootstrap entrypoint, not under WP-CLI).
	 *
	 * When the site is served through the Trafficmind edge
	 * ({@see AccessGate::domain_proxied()}, the terminal STATUS_ASSIGNED tier),
	 * protection AND request logging run there, so the local pipeline is
	 * redundant and is not registered: neither the RequestRecorder observer nor
	 * any firewall but one. MissingHeadersFirewall stays, because the edge has
	 * no counterpart to its rule and forwards both headers untouched, so the
	 * origin still sees what it tests. A lapsed subscription or a
	 * not-yet-assigned domain reads false and the local WAF takes over again.
	 * This is a pure local-options read, safe at bootstrap.
	 *
	 * The emergency switch ({@see FirewallOverride}) registers no firewall layer,
	 * MissingHeadersFirewall included; the origin lock, the RequestRecorder
	 * observer and the static proxy stay.
	 */
	public static function register(): void {
		// Before the edge short-circuit below: the lock only ever acts while the
		// domain is proxied, which is exactly when nothing else is registered.
		add_action( 'plugins_loaded', array( OriginLock::class, 'inspect' ), -10 );

		// The emergency switch takes every firewall layer and nothing else: the origin
		// lock has its own, and requests are still logged.
		$firewall_off = FirewallOverride::disabled();

		if ( AccessGate::domain_proxied() ) {
			if ( ! $firewall_off ) {
				add_action( 'plugins_loaded', array( MissingHeadersFirewall::class, 'inspect' ), 1 );
			}
			return;
		}

		// Behind the proxied-domain check like the rest of the pipeline: this layer exists
		// only to get a `request_logs` row for a static file, and a proxied domain
		// writes no local rows. StaticProxyUrlRewriter switches off on the same
		// condition, so no prefixed URLs are emitted there either (HTML cached from
		// before the switch 404s until the cache is purged).
		//
		// Priority 2 is load-order-critical in both directions: after every firewall
		// (so asset requests are filtered like any other) and after RequestRecorder's
		// -1, so the shutdown commit handler exists before this layer `exit`s.
		if ( StaticAssetProxy::is_enabled_anywhere() ) {
			add_action( 'plugins_loaded', array( StaticAssetProxy::class, 'inspect' ), 2 );
		}

		// RequestRecorder is not a firewall, so it is not in FIREWALLS. It runs
		// at priority -1 — before any layer that can `exit` — so its shutdown
		// commit handler is registered before a blocking layer can terminate the
		// request; otherwise blocked/challenged requests would never be logged
		// (shutdown handlers still run after exit). The request data itself is
		// captured by the Http\Request singleton on first access. Layers report
		// their verdict via Http\Request::set_verdict(); the recorder reads it at commit.
		add_action( 'plugins_loaded', array( RequestRecorder::class, 'inspect' ), -1 );

		if ( $firewall_off ) {
			return;
		}

		foreach ( self::FIREWALLS as [ $firewall, $priority ] ) {
			add_action( 'plugins_loaded', array( $firewall, 'inspect' ), $priority );
		}

		// Counts the requests that end blocked, for the `firewall.attack_threshold` and
		// `firewall.ip_blocked` notification events. Only here: a proxied domain returned above, and
		// there the panel originates them. A request that is not blocked costs it one `in_array()`.
		BlockWatcher::register();
	}
}
