<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\DomainConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Cron\Heartbeat;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Source-of-truth for the site's `{ domain, dns_method }` pair is the
 * platform zone resource (`GET /plugin/v1/zone/{zone_id}` via
 * {@see DomainConnection::get_zone()}). Locally we persist `OPTION_DOMAIN_ID` —
 * the upstream zone id used to address the zone on subsequent calls — plus
 * `OPTION_DOMAIN`, a display-only cache of the domain name (see that constant),
 * and project the panel response into the wire shape the React `DomainSettings`
 * page expects.
 *
 * Saving forwards `{ domain, dns_method }` to the platform; on upstream
 * rejection the local `OPTION_DOMAIN_ID` is not touched, keeping the two
 * sides in sync.
 */
class DomainSettingsService {

	/**
	 * Upstream zone id, persisted locally. This service owns its lifecycle
	 * (create persists it, delete clears it); the canonical key lives on
	 * {@see DomainState::OPTION_DOMAIN_ID}, the shared gate that reads it —
	 * **network-scoped**, so every read and write here goes through that class
	 * rather than through `get_option()`.
	 */
	public const OPTION_DOMAIN_ID = DomainState::OPTION_DOMAIN_ID;

	/**
	 * Local display cache of the connected domain name. Source of truth is still
	 * the upstream zone (`get_zone()['name']`); this is refreshed on every
	 * successful fetch and only used as a fallback when the upstream fetch fails
	 * (e.g. a lapsed subscription), so the Domain settings input keeps showing the
	 * linked domain instead of falling back to the site host.
	 */
	public const OPTION_DOMAIN = DURABL_PREFIX . 'domain';

	/**
	 * The host that was actually connected, as the panel resolved it (`site_host`
	 * on the connect response). **Nothing upstream can answer this later:** a zone
	 * is only delegable at the registrable domain, so the panel binds
	 * `example.com` for a `blog.example.com` connect and `get_zone()['name']` —
	 * the zone's name — is all it will ever report back. Without this the third
	 * level the operator typed was gone the moment the page reloaded, and the
	 * Domain card showed them a domain they had not entered. Network-scoped like
	 * the binding it names; empty on an installation connected by an older build,
	 * where the zone name stays the only thing to show.
	 */
	public const OPTION_SITE_HOST = DURABL_PREFIX . 'site_host';

	public const OPTION_CACHE_DOMAIN = DURABL_PREFIX . 'cache_domain';

	public const OPTION_CACHE_ENABLED = DURABL_PREFIX . 'cache_enabled';

	/**
	 * Fired after a domain connects and persists locally.
	 * {@see \Durabl\Plugin\Plugin::handle_domain_connected()} uses it to
	 * recompute the domain-assignment status immediately
	 * ({@see self::refresh_assignment_status()}), without waiting for the hourly
	 * heartbeat. A hook rather than an inline call so the connect path shares the
	 * one recompute entry point with the heartbeat/DNS/license triggers.
	 *
	 * Fired with one argument, `bool $zone_created`: true when this connect created
	 * the zone, false when it linked a zone that already existed — whose WAF settings
	 * are the operator's and must not be overwritten by the local ones
	 * ({@see WafHandoverService::request()}).
	 */
	public const DOMAIN_CONNECTED_HOOK = DURABL_PREFIX . 'domain_connected';

	/**
	 * Per-blog window suppressing the next unattended assignment recompute
	 * ({@see self::refresh_assignment_status_if_due()}). A plain transient, so it is
	 * this blog's — which is the point: the recompute it paces is per blog, unlike the
	 * heartbeat's own network-wide send lease. Public so
	 * {@see \Durabl\Plugin\Lifecycle\Uninstaller::purge_transients()} can drop it
	 * by key under a persistent object cache, where no DB sweep reaches it.
	 */
	public const ASSIGNMENT_REFRESH_TRANSIENT = DURABL_PREFIX . 'assignment_refresh';

	/**
	 * Per-blog window throttling {@see self::schedule_assignment_catch_up()}'s *booking*,
	 * which {@see self::ASSIGNMENT_REFRESH_TRANSIENT} cannot: that one is stamped by the
	 * recompute, and the outcomes where the catch-up loops are exactly the ones where the
	 * recompute never runs (a heartbeat tick that cannot reach the panel returns
	 * `failed`/`error`, so `Plugin::handle_heartbeat()` skips it). Without a marker of its
	 * own the blog stays on `STATUS_CHECKING` and every admin request books another tick.
	 * Public so {@see \Durabl\Plugin\Lifecycle\Uninstaller::purge_transients()}
	 * can drop it by key.
	 */
	public const ASSIGNMENT_CATCH_UP_TRANSIENT = DURABL_PREFIX . 'assignment_catch_up';

	/** Cron hook {@see self::schedule_refused_recheck()} books: it only refreshes the assignment status. */
	public const ASSIGNMENT_RECHECK_HOOK = DURABL_PREFIX . 'assignment_recheck_tick';

	/** Per-blog window throttling {@see self::schedule_refused_recheck()}. */
	public const ASSIGNMENT_RECHECK_TRANSIENT = DURABL_PREFIX . 'assignment_recheck';

	/**
	 * Network-wide window throttling how often {@see self::schedule_refused_recheck()}
	 * drops the shared zone snapshot ({@see self::ZONE_SNAPSHOT_TRANSIENT}).
	 */
	public const ZONE_RECHECK_TRANSIENT = DURABL_PREFIX . 'zone_recheck';

	/**
	 * Network-wide cache of the **zone-level** half of the assignment signals — the
	 * bound domain and `sync_ns`, as {@see self::get()} returned them. A *site*
	 * transient, unlike {@see self::ASSIGNMENT_REFRESH_TRANSIENT}: the recompute is per
	 * blog but its zone half is one shared answer, so without this every blog's hourly
	 * tick spends its own zone fetch to re-read the same value — N (subdomain) or 2N
	 * (subfolder, with {@see self::PROXY_SIGNAL_TRANSIENT}) upstream calls an hour on
	 * an N-blog network. Only the unattended path reads it
	 * ({@see self::refresh_assignment_status_if_due()}); every on-demand trigger still
	 * fetches fresh and rewrites what is cached here, and the transitions that make it
	 * unanswerable rather than stale drop it outright
	 * ({@see self::forget_shared_zone_snapshot()}, {@see self::forget_shared_zone_signals()}).
	 * Public so
	 * {@see \Durabl\Plugin\Lifecycle\Uninstaller::purge_transients()} can drop it
	 * by key.
	 */
	public const ZONE_SNAPSHOT_TRANSIENT = DURABL_PREFIX . 'zone_signals';

	/**
	 * Network-wide cache of the zone's **address records with their proxy flag**, out
	 * of which every blog answers the one question that is its own: does the edge serve
	 * *my* host ({@see self::host_proxied()}). Kept apart from
	 * {@see self::ZONE_SNAPSHOT_TRANSIENT} because the two are written by different
	 * calls and one of them can be missing.
	 *
	 * Shape:
	 *
	 * ```
	 * array(
	 *     'zone'  => 'example.com',                                    // whose records these are
	 *     'names' => array( 'example.com' => true, '*.example.com' => false ), // complete set …
	 *     'hosts' => array( 'blog.example.com' => true ),              // … or per-host answers
	 * )
	 * ```
	 *
	 * `names` present means the set is complete, so a host missing from it genuinely has
	 * no record. **The flag is stored per name, not filtered on**: an unproxied record is
	 * the evidence that decides a host whose wildcard is proxied ({@see self::proxied_for()}),
	 * so a cache holding only the proxied half cannot answer at all. Only a zone with more
	 * records than {@see self::PROXY_PAGE_SIZE} stores `hosts` instead, where absence means
	 * "not asked yet". A value from an older build — the zone-wide `'1'`/`'0'` verdict, or
	 * the proxied-only `records` list — is read as a miss.
	 */
	public const PROXY_SIGNAL_TRANSIENT = DURABL_PREFIX . 'zone_proxy_signal';

	/**
	 * How long one recompute suppresses the next on the same blog. Under the hourly
	 * heartbeat tick that drives it — the same reasoning as the heartbeat's own
	 * network send window — so a tick that fires a few minutes early still refreshes
	 * instead of skipping to the hour after.
	 */
	private const ASSIGNMENT_REFRESH_WINDOW = 50 * MINUTE_IN_SECONDS;

	private const ASSIGNMENT_RECHECK_WINDOW = 10 * MINUTE_IN_SECONDS;

	/**
	 * How many records one page of {@see self::probe_zone()} asks for. Generous next to
	 * any real zone, because the whole point is to get *all* of them in one call and
	 * answer every blog locally; a zone that overflows it falls back to a per-host probe
	 * ({@see self::probe_host()}) rather than to a wrong answer.
	 *
	 * Twice what the proxied-only page needed: the request no longer filters by proxy
	 * status (it cannot — an unproxied record is the evidence a shadowed host turns on),
	 * so one page now has to hold the zone's MX, TXT and NS rows as well. The panel puts
	 * no ceiling of its own on the range, so the only cost of asking for more is the
	 * response, once per window per network.
	 */
	private const PROXY_PAGE_SIZE = 200;

	/**
	 * The record types that decide where a host resolves. A TXT or MX row at the name
	 * says nothing about that, so counting it would make a host with an SPF record look
	 * as if it had an address record of its own — which under a proxied wildcard flips
	 * the verdict ({@see self::proxied_for()}). Mirrors the panel's own address-type
	 * list, which classifies the same hosts for the subdomain table.
	 *
	 * @var string[]
	 */
	private const ADDRESS_TYPES = array( 'A', 'AAAA', 'CNAME' );

	public const DNS_METHOD_AUTO   = 'auto';
	public const DNS_METHOD_MANUAL = 'manual';

	/**
	 * Allowed values for `dns_method`. Kept here (rather than in the
	 * controller) so the validator and the enum live next to each other.
	 *
	 * @var string[]
	 */
	public const DNS_METHODS = array(
		self::DNS_METHOD_AUTO,
		self::DNS_METHOD_MANUAL,
	);

	private const MAX_LENGTH = 253;

	/**
	 * Network hosts sent along with a connect, mirroring the panel's
	 * `WPPluginNetworkScanHostLimit`: it resolves that many against public DNS and
	 * leaves the rest to be bound one by one, so sending more would only produce
	 * names dropped upstream with nothing here to show for it.
	 */
	private const CONNECT_SCAN_HOSTS = 25;

	/** @var DomainConnection */
	private $platform;
	/** @var DomainVerificationService */
	private $verification;
	/** @var DnsService */
	private $dns;
	/** @var NetworkSitesInventory */
	private $inventory;

	public function __construct(
		DomainConnection $platform,
		DomainVerificationService $verification,
		DnsService $dns,
		NetworkSitesInventory $inventory
	) {
		$this->platform     = $platform;
		$this->verification = $verification;
		$this->dns          = $dns;
		$this->inventory    = $inventory;
	}

	/**
	 * Returns the current `{ domain, dns_method, registered, error }`
	 * snapshot. Fetches the live values from the platform zone resource;
	 * when the domain gate is closed (not connected/subscribed, or no
	 * `OPTION_DOMAIN_ID` stored) returns blanks with `registered: false`.
	 *
	 * When the site is registered but the upstream fetch fails, `error` is
	 * set to `true` (with blank `domain`/`dns_method`) so the UI can render
	 * an error state rather than mistaking "panel unreachable" for "no
	 * domain configured" and letting the user overwrite live values.
	 *
	 * Every snapshot also carries {@see DomainState::assignment_check_fields()}: when this
	 * blog's assignment verdict was last computed, `null` while unbound.
	 *
	 * @return array{domain: string, site_host: string, dns_method: string, registered: bool, zone_bound: bool, error: bool, sync_ns?: mixed, nameservers?: mixed, assignment_checked_at: ?string, assignment_check_age: ?int}
	 */
	public function get(): array {
		return array_merge( $this->snapshot(), DomainState::assignment_check_fields() );
	}

	/**
	 * {@see self::get()} without the check fields.
	 *
	 * A failed zone read keeps the binding — except when the panel itself says the
	 * zone is no longer this installation's ({@see self::recover_zone_read()}).
	 *
	 * @return array{domain: string, site_host: string, dns_method: string, registered: bool, zone_bound: bool, error: bool, sync_ns?: mixed, nameservers?: mixed}
	 */
	private function snapshot(): array {
		$domain_id = DomainState::zone_id();
		// The domain gate (token + subscription + stored domain). A lapsed
		// subscription reads false here, so the snapshot collapses to
		// "not registered" until it is renewed — the stored id is kept for a
		// clean renewal, and the panel is not asked about the zone meanwhile.
		//
		// `zone_bound` is what keeps a lapsed installation from reading as a fresh
		// one: the zone still exists (and still answers for the domain), so the
		// names it was bound under are reported from the local display caches —
		// no upstream call — for the screen that says so and offers the unlink.
		if ( ! AccessGate::domain_linked() ) {
			return self::unbound_snapshot();
		}

		try {
			$zone = $this->platform->get_zone( $domain_id );
		} catch ( ApiException $e ) {
			$recovered = $this->recover_zone_read( $domain_id, $e );
			if ( true === $recovered ) {
				// The binding is gone: answer as the gate-closed branch above does.
				return self::unbound_snapshot();
			}
			if ( ! is_array( $recovered ) ) {
				Logger::log_error(
					'DomainSettings: zone fetch rejected.',
					array(
						'domain_id' => $domain_id,
						'http'      => $e->status,
						'message'   => $e->getMessage(),
					)
				);
				return self::error_snapshot();
			}
			$zone = $recovered;
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'DomainSettings: zone fetch failed.',
				array(
					'domain_id' => $domain_id,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return self::error_snapshot();
		}

		$name = (string) ( $zone['name'] ?? '' );

		// Refresh the local display cache so it survives a later upstream
		// failure (e.g. a lapsed subscription); see self::error_snapshot().
		if ( '' !== $name ) {
			self::persist_network_option( self::OPTION_DOMAIN, $name );
		}

		return array(
			'domain'      => $name,
			// Read locally and never from the zone: the zone knows its own name,
			// not which of its hosts this installation connected under.
			'site_host'   => (string) NetworkOptions::get( self::OPTION_SITE_HOST, '' ),
			'dns_method'  => self::normalize_dns_method(
				(string) ( $zone['dns_method'] ?? self::DNS_METHOD_AUTO )
			),
			'registered'  => true,
			'zone_bound'  => true,
			'error'       => false,
			'sync_ns'     => $zone['sync_ns'] ?? false,
			'nameservers' => $zone['nameservers'] ?? array(),
		);
	}

	/**
	 * The snapshot of a closed domain gate — nothing bound, an unlinked zone, or a
	 * lapsed subscription. Built from local state only, never an upstream call.
	 *
	 * @return array{domain: string, site_host: string, dns_method: string, registered: bool, zone_bound: bool, error: bool}
	 */
	private static function unbound_snapshot(): array {
		$bound = DomainState::zone_bound();

		return array(
			'domain'     => $bound ? (string) NetworkOptions::get( self::OPTION_DOMAIN, '' ) : '',
			'site_host'  => $bound ? (string) NetworkOptions::get( self::OPTION_SITE_HOST, '' ) : '',
			'dns_method' => self::DNS_METHOD_AUTO,
			'registered' => false,
			'zone_bound' => $bound,
			'error'      => false,
		);
	}

	/**
	 * Decide what a rejected zone read means. `true` when the binding was dropped, the
	 * zone's resource when a re-check found it after all, `false` to keep everything as
	 * it is and report the read as failed.
	 *
	 * **Only the panel's own refusal unlinks** ({@see self::is_panel_answer()}): the
	 * panel answers a deleted, foreign or no-longer-accessible zone with 403
	 * (`ConnectedZoneAndGet`). A 404 is not that answer — it is a deletion racing the
	 * read, or the panel's routing being broken for every installation at once — so it
	 * buys **one** repeat of the read, and only a refusal on the repeat unlinks. Anything
	 * else (5xx, a transport failure, an intermediary's page without the panel's error
	 * type) keeps the binding: a fault must never read as an unlink.
	 *
	 * @return array<string, mixed>|bool
	 */
	private function recover_zone_read( string $domain_id, ApiException $first ) {
		if ( self::is_panel_answer( $first, 403, 'forbidden' ) ) {
			return $this->forget_panel_binding( $domain_id, 'zone_read' );
		}
		if ( ! self::is_panel_answer( $first, 404, 'not_found' ) ) {
			return false;
		}

		try {
			$zone = $this->platform->get_zone( $domain_id );
		} catch ( \Throwable $e ) {
			$unlinked = $e instanceof ApiException
				&& self::is_panel_answer( $e, 403, 'forbidden' )
				&& $this->forget_panel_binding( $domain_id, 'zone_read_recheck' );

			Logger::log_warning(
				'DomainSettings: zone read answered 404; re-checked.',
				array(
					'state' => $unlinked ? 'unlinked' : 'kept',
					'http'  => $e instanceof ApiException ? $e->status : 0,
				)
			);

			return $unlinked;
		}

		Logger::log_warning( 'DomainSettings: zone read answered 404; re-checked.', array( 'state' => 'recovered' ) );

		return $zone;
	}

	/**
	 * Whether `$e` is the panel answering `$status` with its own error envelope
	 * (`error.type` is set only when the body is that envelope — an HTML page from a
	 * proxy in front of the panel has none) on a call that was not one blog's: a
	 * `site`-labelled zone read can be refused by the panel's caller-scope check, which
	 * says nothing about the zone ({@see PanelScope::acts_for_site()}).
	 */
	private static function is_panel_answer( ApiException $e, int $status, string $type ): bool {
		return $status === $e->status && $type === $e->type && ! PanelScope::acts_for_site();
	}

	/**
	 * Drop the binding because **the panel** no longer links this installation to its
	 * zone — deleted there, unlinked there, or no longer accessible to the account.
	 * Two callers: the heartbeat's explicit `domain_linked: false`
	 * ({@see \Durabl\Plugin\Plugin::handle_heartbeat()}) and a refused zone read
	 * ({@see self::recover_zone_read()}).
	 *
	 * **Compare-and-clear**: nothing happens unless the stored zone id is still
	 * `$expected_zone_id`, read past this request's prime — a heartbeat answered about the
	 * state it was sent in must not wipe a zone connected while it was in flight.
	 *
	 * The teardown is {@see self::clear_options()} — the local WAF, the recorder and the
	 * RUM beacon run again from the next request, the cache rewriting stops, the origin
	 * lock goes off with its keys. The CDN is not touched: its storage belongs to the
	 * installation, not to the zone. No `disconnect-domain` call: the panel already
	 * holds no binding, or refuses this zone to the installation.
	 */
	public function forget_panel_binding( string $expected_zone_id, string $trigger ): bool {
		if ( '' === $expected_zone_id ) {
			return false;
		}

		NetworkOptions::unprime( DomainState::OPTION_DOMAIN_ID );
		if ( DomainState::zone_id() !== $expected_zone_id ) {
			return false;
		}

		$host = (string) NetworkOptions::get( self::OPTION_SITE_HOST, '' );
		if ( '' === $host ) {
			$host = (string) NetworkOptions::get( self::OPTION_DOMAIN, '' );
		}

		self::clear_options();

		// The deletes are best-effort: on a network a failed DELETE leaves the row, and
		// the next read finds the zone still bound. Report that as no unlink — the
		// binding is kept and the next trigger tries again — rather than as a cleared
		// one nothing local reflects.
		NetworkOptions::unprime( DomainState::OPTION_DOMAIN_ID );
		if ( '' !== DomainState::zone_id() ) {
			Logger::log_error(
				'Durabl: the panel no longer links this installation to its zone, but the local binding could not be cleared.',
				array( 'reason' => $trigger )
			);
			return false;
		}

		DomainState::record_unlinked( $host, DomainState::UNLINK_SOURCE_PANEL );

		Logger::log_warning(
			'Durabl: the panel no longer links this installation to its zone; the local binding was cleared.',
			array( 'reason' => $trigger )
		);

		return true;
	}

	/**
	 * Snapshot returned when the site is registered but the upstream zone
	 * fetch failed: `registered` stays true (the binding is intact) while
	 * `error` flags that the live values could not be loaded. Falls back to the
	 * cached domain name (`OPTION_DOMAIN`) so the input keeps showing the linked
	 * domain instead of the site host.
	 *
	 * @return array{domain: string, site_host: string, dns_method: string, registered: bool, zone_bound: bool, error: bool}
	 */
	private static function error_snapshot(): array {
		return array(
			'domain'     => (string) NetworkOptions::get( self::OPTION_DOMAIN, '' ),
			'site_host'  => (string) NetworkOptions::get( self::OPTION_SITE_HOST, '' ),
			'dns_method' => self::DNS_METHOD_AUTO,
			'registered' => true,
			'zone_bound' => true,
			'error'      => true,
		);
	}

	/**
	 * Recompute the domain-assignment status from two upstream signals —
	 * nameservers synced (`sync_ns` on the zone, panel-owned, flipped
	 * asynchronously by the panel's ns-checker daemon with no local event) and a
	 * DNS proxy record present — and rewrite the cache, returning the fresh
	 * status. The status vocabulary, cached read ({@see DomainState::status()})
	 * and storage ({@see DomainState::record()}) all live in {@see DomainState};
	 * this is only the remote half that produces the signals.
	 *
	 * Best-effort: on any upstream failure the cache is left untouched and the
	 * last-known status returned, so a transient failure never regresses a working
	 * site to "not set up". While unbound the cache is cleared (not written
	 * `STATUS_NOT_REGISTERED` — {@see DomainState::status()} already special-cases
	 * "currently unregistered"), so a stale value can't leak through after a later
	 * rebind.
	 *
	 * The proxy records are looked up for every host of {@see self::status_hosts()}: on the
	 * main site the connected host and the host of the saved `home` option, on a subsite
	 * the saved `home` host alone, never a host the request names. The blog has a proxy
	 * only when the edge serves all of them ({@see self::hosts_proxied()}).
	 *
	 * Triggers: the hourly heartbeat tick — **per blog**, through
	 * {@see self::refresh_assignment_status_if_due()}, not only on the blog that won
	 * the network send window — the refused-request recheck through the same method
	 * ({@see self::ASSIGNMENT_RECHECK_HOOK}), a local DNS-records mutation, domain connect
	 * ({@see self::DOMAIN_CONNECTED_HOOK}), license activation with a domain still
	 * bound, and the operator's on-demand "Check connection status"
	 * ({@see \Durabl\Plugin\Api\DomainSettingsController::refresh_assignment()},
	 * `POST /domain-settings/assignment`). Every trigger calls this same method — a
	 * valid status always needs both signals, so there is no cheaper partial refresh.
	 *
	 * On a network an on-demand trigger also hands its verdict to every other blog
	 * ({@see self::propagate_to_network()}): the operator acts from Network Admin, and
	 * subsites would otherwise stay a window — or, with no traffic of their own, an
	 * unbounded time — behind. That fan-out is what makes `$shared_zone_read = false` a
	 * **network-scoped operation** rather than a recompute of one blog's status: it
	 * writes every blog's `domain_assignment_status`, the value each of them arms or
	 * stands down its own local pipeline by. Its reach is enforced at the route and
	 * again in {@see self::may_propagate()}.
	 *
	 * @param bool $shared_zone_read Allow the zone-level signals to come from the
	 *                               network-wide caches ({@see self::ZONE_SNAPSHOT_TRANSIENT},
	 *                               {@see self::PROXY_SIGNAL_TRANSIENT}) instead of a
	 *                               fetch of this blog's own. True only on the
	 *                               unattended per-blog path; every on-demand trigger
	 *                               leaves it false, so "Check connection status", a DNS
	 *                               mutation and connect always ask upstream — and
	 *                               refresh those caches for the ticks that follow.
	 */
	public function refresh_assignment_status( bool $shared_zone_read = false ): string {
		// Open a fresh window first, whatever this attempt concludes: the window is a
		// rate limit on the two upstream calls below, so a zone that keeps failing must
		// not turn every later tick into another two requests. Stamping here also means
		// an on-demand refresh (the operator's button, a DNS mutation) resets the
		// unattended cadence instead of racing it.
		set_transient( self::ASSIGNMENT_REFRESH_TRANSIENT, time(), self::ASSIGNMENT_REFRESH_WINDOW );

		if ( ! AccessGate::domain_linked() ) {
			// A rejected token hides the entitlements rather than dropping them, so the
			// binding only reads as gone. Clearing here would wipe every blog's verdict
			// and leave it on `checking` after the first accepted response; keep it.
			if ( InstallationTokenState::reconnect_required() ) {
				return DomainState::status();
			}
			DomainState::clear();
			return DomainState::STATUS_NOT_REGISTERED;
		}

		$settings = $this->zone_signals( $shared_zone_read );
		if ( ! empty( $settings['error'] ) || empty( $settings['registered'] ) ) {
			return DomainState::status();
		}

		// The proxied-records question is asked **about this blog's hosts**, so every blog
		// gets its own honest answer — no inheriting a zone-wide verdict, and no guessing
		// from the zone's name (the panel binds the registrable domain, which says nothing
		// about which host under it the edge serves).
		$has_proxy = $this->hosts_proxied(
			self::status_hosts(),
			(string) ( $settings['domain'] ?? '' ),
			$shared_zone_read
		);
		if ( null === $has_proxy ) {
			return DomainState::status();
		}

		$ns_synced = (bool) ( $settings['sync_ns'] ?? false );
		$status    = DomainState::record( $ns_synced, $has_proxy );

		if ( ! $shared_zone_read && self::may_propagate() ) {
			$this->propagate_to_network( (string) ( $settings['domain'] ?? '' ), $ns_synced );
		}

		return $status;
	}

	/**
	 * Whether this call may write the *other* blogs' status.
	 *
	 * The route is the access control ({@see \Durabl\Plugin\Api\DomainSettingsController}
	 * demands network reach for `POST /domain-settings/assignment`); this is the backstop
	 * for the next caller, because the fan-out below is a network-wide write reachable from
	 * a plain service method — and the value it writes gates each blog's own local pipeline.
	 *
	 * **A caller with no user behind it passes.** The unattended triggers — a heartbeat
	 * tick, an applied webhook, the licence refresh after a checkout
	 * ({@see \Durabl\Plugin\Service\LicenseService::LICENSE_ACTIVATED_HOOK}, fired from
	 * a pull as well as from a REST activation) — act for the whole installation by
	 * construction, which is the same reading {@see \Durabl\Plugin\Client\PanelScope}
	 * gives them. Asking `current_user_can()` there answers false and would silently switch
	 * the fan-out off in exactly the cases it exists for.
	 */
	private static function may_propagate(): bool {
		return ! is_user_logged_in() || Scope::permitted( Scope::NETWORK );
	}

	/**
	 * Hand the freshly-fetched verdict to **every other blog of the network**, from the
	 * same record set, so an operator action does not leave them a window behind.
	 *
	 * Why this exists: a blog only recomputes on its own hourly tick, and WP-Cron fires
	 * only on requests that blog receives — so "Check connection status" or a DNS
	 * mutation, both of which run in Network Admin (the main site's context), used to fix
	 * the main site's status and leave every subsite on the old one for up to a window,
	 * or indefinitely for a blog with no traffic of its own. Nothing about the answer is
	 * per blog except the host it is matched against, so there is nothing to wait for.
	 *
	 * Free in upstream terms: the zone snapshot and the record page were just fetched by
	 * the caller, and each blog's verdict is {@see self::proxied_for()} over that set for
	 * every host of that blog's own {@see self::status_hosts()}. Only the on-demand path
	 * does this — the unattended tick is already per blog, and fanning out from it would
	 * turn every blog's tick into a walk of the whole network.
	 *
	 * Two cases skip a blog rather than guess: a blog with no host that parses, and a zone
	 * too large for one page (no complete set to match against, so those blogs keep asking
	 * for themselves). Past `wp_is_large_network()` the walk itself is refused and logged
	 * by {@see NetworkSites::each_blog()}, which leaves the pre-existing per-tick
	 * behaviour in place. On single-site the walk visits the one blog this method already
	 * computed, so it is a no-op there.
	 *
	 * `switch_to_blog()` swaps the options, so {@see self::status_hosts()} answers for the
	 * switched blog: the connected host and the saved `home` host on the main site, the
	 * blog's own saved `home` host otherwise. The blog has a proxy only when every one of
	 * them is proxied. **It writes the status and nothing else** — not the visited
	 * blog's {@see self::ASSIGNMENT_REFRESH_TRANSIENT}, so that blog's next tick still
	 * recomputes its status itself.
	 *
	 * Writes go through {@see DomainState::record_without_lock()}: taking the per-blog
	 * `domain_state` lock once per blog would put a sum of lock waits, and three DB round
	 * trips per blog, inside one operator request — see that method for why this caller may
	 * skip it. The same reason sends the verdicts to {@see EdgeCoverage} in one write
	 * after the walk rather than one per blog.
	 */
	private function propagate_to_network( string $zone, bool $ns_synced ): void {
		$cached = self::cached_records( $zone );
		$names  = $cached['names'] ?? null;

		if ( ! is_array( $names ) ) {
			return;
		}

		$source   = get_current_blog_id();
		$verdicts = array();

		NetworkSites::each_blog(
			static function ( int $blog_id ) use ( $names, $ns_synced, $source, &$verdicts ): void {
				if ( $blog_id === $source ) {
					return;
				}

				$hosts = self::status_hosts();
				if ( array() === $hosts ) {
					return;
				}

				$has_proxy = true;
				foreach ( $hosts as $host ) {
					if ( ! self::proxied_for( $names, $host ) ) {
						$has_proxy = false;
						break;
					}
				}

				$status               = DomainState::record_without_lock( $ns_synced, $has_proxy );
				$verdicts[ $blog_id ] = DomainState::STATUS_ASSIGNED === $status;
			},
			'domain-assignment'
		);

		EdgeCoverage::apply( $verdicts );
	}

	/**
	 * The unattended entry point: recompute this blog's status unless it already did
	 * so inside {@see self::ASSIGNMENT_REFRESH_WINDOW}. Returns what
	 * {@see self::refresh_assignment_status()} answers, or null when the window
	 * suppressed the attempt.
	 *
	 * Why it exists: the hourly tick is booked on every blog, but the heartbeat *send*
	 * is claimed network-wide ({@see \Durabl\Plugin\Cron\Heartbeat::LEASE_TRANSIENT}),
	 * so hanging the recompute off a successful send gave the whole network one
	 * refresh an hour — on whichever blog happened to win. Everything else the send
	 * writes back is the network's (entitlements, the license snapshot), so one winner
	 * is correct there; the assignment status is not
	 * ({@see DomainState::OPTION_STATUS}), and a blog left on the default keeps its
	 * local WAF running for good. Pacing therefore moves out of the lease and into
	 * this per-blog window.
	 *
	 * The *pacing* is per blog; the two upstream signals it needs are not, so this is
	 * also the one path allowed to read them from the network-wide caches — see
	 * {@see self::ZONE_SNAPSHOT_TRANSIENT}. Otherwise moving off the lease would have
	 * traded one refresh an hour for one zone fetch per blog per hour.
	 */
	public function refresh_assignment_status_if_due(): ?string {
		if ( false !== get_transient( self::ASSIGNMENT_REFRESH_TRANSIENT ) ) {
			return null;
		}

		return $this->refresh_assignment_status( true );
	}

	/**
	 * Drop the shared zone snapshot so the next unattended recompute asks upstream
	 * again. For the real-time `domain.ns_synced` push, which
	 * {@see WebhookService::apply()} applies straight to
	 * {@see DomainState::apply_ns_synced()}: that writes the *status* but not the
	 * snapshot the per-blog ticks derive from, so a snapshot another blog fetched
	 * before the push would make the next tick re-derive from the pre-push `sync_ns`
	 * and undo it for the rest of the window — on the very blog the webhook was
	 * delivered to.
	 *
	 * {@see self::PROXY_SIGNAL_TRANSIENT} is deliberately left alone: an `ns_synced`
	 * event says nothing about the zone's DNS records. The transitions that invalidate
	 * *both* go through {@see self::forget_shared_zone_signals()}.
	 *
	 * Also called by {@see self::schedule_refused_recheck()}, so its recompute reads
	 * `sync_ns` from the panel again.
	 */
	public static function forget_shared_zone_snapshot(): void {
		delete_site_transient( self::ZONE_SNAPSHOT_TRANSIENT );
	}

	/**
	 * Drop **both** shared zone caches — for the transitions where the binding itself
	 * changes ({@see self::clear_options()}: unlink, reset, disconnect). Neither answer
	 * survives a rebind: the snapshot names the old zone's domain and `sync_ns`, and the
	 * proxy verdict was probed against it, so a tick landing inside the window would
	 * derive a status for the new binding out of the old one's evidence.
	 */
	private static function forget_shared_zone_signals(): void {
		self::forget_shared_zone_snapshot();
		delete_site_transient( self::PROXY_SIGNAL_TRANSIENT );
	}

	/**
	 * Bring a blog that has never computed its own status forward off the hourly
	 * cadence, without doing upstream work inside the request: a blog created (or
	 * first visited in the admin) mid-window would otherwise sit on
	 * {@see DomainState::STATUS_CHECKING} until its next tick.
	 *
	 * `STATUS_CHECKING` is exactly the "bound here, never computed here" state —
	 * {@see DomainState::status()} answers `STATUS_NOT_REGISTERED` while unbound and
	 * the stored value otherwise — so the guard is one autoloaded read on top of the
	 * gate the admin has already resolved.
	 *
	 * Two windows hold it back, and the second is not redundant: a recompute that ran
	 * stamps {@see self::ASSIGNMENT_REFRESH_TRANSIENT}, but a tick that never got that
	 * far — the panel unreachable, so `Plugin::handle_heartbeat()` returns before the
	 * recompute — stamps nothing, and this blog would book again on every admin request
	 * for as long as the transport stays down. {@see self::ASSIGNMENT_CATCH_UP_TRANSIENT}
	 * is therefore stamped *here*, before booking, so an out-of-band catch-up costs at
	 * most one extra tick per window per blog whatever the tick concludes.
	 *
	 * Static and container-less: it books an event rather than building the service
	 * graph, and it reuses the heartbeat hook instead of adding one, so nothing has to
	 * be taught to unschedule it ({@see \Durabl\Plugin\Cron\CronRegistry}).
	 */
	public static function schedule_assignment_catch_up(): void {
		if ( DomainState::STATUS_CHECKING !== DomainState::status() ) {
			return;
		}

		if ( false !== get_transient( self::ASSIGNMENT_REFRESH_TRANSIENT ) ) {
			return;
		}

		if ( false !== get_transient( self::ASSIGNMENT_CATCH_UP_TRANSIENT ) ) {
			return;
		}

		// Stamped before the booking, not after it: what has to be throttled is the
		// attempt, and the tick it books may well conclude nothing.
		set_transient( self::ASSIGNMENT_CATCH_UP_TRANSIENT, time(), self::ASSIGNMENT_REFRESH_WINDOW );

		wp_schedule_single_event( time(), Heartbeat::HEARTBEAT_HOOK );
	}

	/**
	 * Book an early recompute for an `assigned` blog whose origin lock refuses requests,
	 * so a `sync_ns` the panel has cleared reaches it within minutes instead of an hour.
	 * It books {@see self::ASSIGNMENT_RECHECK_HOOK}, which refreshes the assignment status
	 * and sends no heartbeat. At most once per window per network it also drops the shared
	 * zone snapshot, so the recompute reads `sync_ns` from the panel again; the cached
	 * records ({@see self::PROXY_SIGNAL_TRANSIENT}) stay. The status still comes from the
	 * panel; nothing here opens the lock.
	 */
	public static function schedule_refused_recheck(): void {
		if ( DomainState::STATUS_ASSIGNED !== DomainState::status() ) {
			return;
		}

		if ( false !== get_transient( self::ASSIGNMENT_RECHECK_TRANSIENT ) ) {
			return;
		}

		set_transient( self::ASSIGNMENT_RECHECK_TRANSIENT, time(), self::ASSIGNMENT_RECHECK_WINDOW );
		delete_transient( self::ASSIGNMENT_REFRESH_TRANSIENT );

		if ( false === get_site_transient( self::ZONE_RECHECK_TRANSIENT ) ) {
			set_site_transient( self::ZONE_RECHECK_TRANSIENT, time(), self::ASSIGNMENT_RECHECK_WINDOW );
			self::forget_shared_zone_snapshot();
		}

		wp_schedule_single_event( time(), self::ASSIGNMENT_RECHECK_HOOK );
	}

	/**
	 * Forget what this blog concluded about its own host, so the next tick derives it
	 * again from scratch.
	 *
	 * **Invalidation, never a recompute — and that is not a shortcut.** The one caller
	 * is the host lifecycle on `wp_update_site`
	 * ({@see \Durabl\Plugin\Plugin::handle_site_updated()}), and inside that hook the
	 * saved `home` option still holds the **old** host: core rewrites the blog's `home`
	 * and `siteurl` options *after* `update_blog_details()` returns, i.e. after this
	 * runs. {@see self::refresh_assignment_status()} derives the status from that saved
	 * host on every blog, together with the connected host on the main site
	 * ({@see self::status_hosts()}), so calling it here would confidently store the verdict
	 * for the hostname the blog just stopped using.
	 *
	 * Clearing instead leaves the blog on {@see DomainState::STATUS_CHECKING}, which
	 * reads as "not proxied" — so {@see AccessGate::domain_proxied()} answers false and
	 * the blog's **local** contour comes back on: WAF pipeline, RUM beacon, Live Traffic
	 * recorder, static proxy. That is the safe direction, and the reason this exists at
	 * all: a blog renamed from a proxied host onto one the edge has never seen would
	 * otherwise keep reading `assigned` for up to {@see self::ASSIGNMENT_REFRESH_WINDOW}
	 * and hold its whole local protection down while its traffic went straight past the
	 * edge.
	 *
	 * The three windows go with the status. Dropping only the option would leave the blog
	 * in `STATUS_CHECKING` with a live window in front of it — neither the unattended tick
	 * ({@see self::refresh_assignment_status_if_due()}) nor the `admin_init` catch-up
	 * ({@see self::schedule_assignment_catch_up()}) would act, and the recompute the
	 * clearing exists to trigger would be exactly what it prevented. The recheck window
	 * ({@see self::ASSIGNMENT_RECHECK_TRANSIENT}) was opened for the old host, so a refusal
	 * on the new one does not wait it out.
	 *
	 * Static and container-less, like {@see self::schedule_assignment_catch_up()} and
	 * {@see NetworkSitesInventory::forget_digest()}: `wp_update_site` fires on every post
	 * publication of every blog, and building a service graph there is what the whole
	 * handler is shaped to avoid. The caller runs it switched into the blog the event is
	 * about — the option and the three transients are per blog, and the hook may arrive from
	 * another blog's context.
	 */
	public static function forget_assignment(): void {
		DomainState::clear();
		delete_transient( self::ASSIGNMENT_REFRESH_TRANSIENT );
		delete_transient( self::ASSIGNMENT_CATCH_UP_TRANSIENT );
		delete_transient( self::ASSIGNMENT_RECHECK_TRANSIENT );
	}

	/**
	 * The zone-level signals the derivation needs (`domain`, `sync_ns`), from the
	 * network-wide cache when `$allow_shared` and something is cached, otherwise from
	 * this blog's own {@see self::get()} — which then fills the cache for the ticks
	 * that follow. See {@see self::ZONE_SNAPSHOT_TRANSIENT} for why the cache is
	 * network-scoped while the status it feeds is not.
	 *
	 * Only a usable snapshot is cached: an error / unregistered answer is left out, so
	 * one blog's failed fetch never freezes the whole network on it for a window, and
	 * the caller still gets that answer verbatim and keeps the last-known status.
	 *
	 * @return array<string, mixed>
	 */
	private function zone_signals( bool $allow_shared ): array {
		if ( $allow_shared ) {
			$cached = get_site_transient( self::ZONE_SNAPSHOT_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$settings = $this->get();
		if ( empty( $settings['error'] ) && ! empty( $settings['registered'] ) ) {
			set_site_transient(
				self::ZONE_SNAPSHOT_TRANSIENT,
				array(
					'registered' => true,
					'error'      => false,
					'domain'     => (string) ( $settings['domain'] ?? '' ),
					'sync_ns'    => ! empty( $settings['sync_ns'] ),
				),
				self::ASSIGNMENT_REFRESH_WINDOW
			);
		}

		return $settings;
	}

	/**
	 * Whether the edge serves **every one of this blog's hosts** — the second assignment
	 * signal.
	 *
	 * The hosts are asked in order, each through {@see self::host_proxied()} with the
	 * caller's `$allow_shared` unchanged: on demand every host is asked upstream, and the
	 * unattended path may answer from the shared cache. The first answer that is not `true`
	 * ends the walk, and no later host is asked: `false` when that host is not served,
	 * `null` when it has no answer (the records call failed), which keeps the last-known
	 * status. `true` only when every host is served; `null` for an empty list.
	 *
	 * @param string[] $hosts
	 */
	private function hosts_proxied( array $hosts, string $zone, bool $allow_shared ): ?bool {
		if ( array() === $hosts ) {
			return null;
		}

		foreach ( $hosts as $host ) {
			$proxied = $this->host_proxied( $host, $zone, $allow_shared );
			if ( false === $proxied ) {
				return false;
			}

			if ( null === $proxied ) {
				return null;
			}
		}

		return true;
	}

	/**
	 * Whether the edge serves **one host of this blog**.
	 * `null` when the question could not be asked (no host to ask about, or the records
	 * call failed).
	 *
	 * The panel binds the registrable domain, so the zone's *name* is no evidence about
	 * any particular host under it: `blog.example.com` and `shop.example.com` live in one
	 * zone and only one of them may be proxied. The question is therefore asked per host
	 * and answered from the zone's address records, matched locally
	 * ({@see self::proxied_for()}). `$zone` only labels the cache — a rebind inside the
	 * window must not be answered from the previous zone's records.
	 *
	 * One page of records serves every blog of a network, which is why the cache is
	 * network-wide even though the verdict is per host: an N-blog network spends one
	 * upstream call per window, not N.
	 */
	private function host_proxied( string $host, string $zone, bool $allow_shared ): ?bool {
		if ( '' === $host ) {
			return null;
		}

		$cached = self::cached_records( $zone );

		if ( $allow_shared && null !== $cached ) {
			$answer = self::answer_from( $cached, $host );
			if ( null !== $answer ) {
				return $answer;
			}
		}

		// A zone whose records did not fit one page is remembered as such, so the
		// unattended path goes straight to its own host instead of re-downloading a page
		// that cannot answer for it. Only that path: on-demand must re-try the page, both
		// because the zone may have shrunk back under one page and because a complete set
		// is what {@see self::propagate_to_network()} needs — taking the hint there would
		// save one request and cost the whole network its fan-out.
		if ( $allow_shared && null !== $cached && ! isset( $cached['names'] ) ) {
			return $this->probe_host( $host, $zone, self::known_hosts( $cached ) );
		}

		return $this->probe_zone( $host, $zone );
	}

	/**
	 * Fetch one page of the zone's records and answer from it. A page shorter than the
	 * window proves it holds *every* record, so a host missing from it genuinely has
	 * none and the set can answer for every other blog too; a full page proves nothing
	 * about the rest, so the zone is marked large and this host is asked about directly
	 * ({@see self::probe_host()}).
	 *
	 * **Asked without the `proxy_status` filter**, unlike the build this replaces. The
	 * proxied half of a zone cannot answer the question on its own: a host whose own
	 * record is unproxied is simply absent from it, and absence under a proxied wildcard
	 * used to read as "the edge serves this host" — see {@see self::proxied_for()} for
	 * what that cost.
	 *
	 * Deliberately independent of `totalCount`: a short page is the pagination fact this
	 * needs, whatever the panel counts.
	 */
	private function probe_zone( string $host, string $zone ): ?bool {
		$known = self::cached_records( $zone );
		$page  = $this->dns->list_records( 0, self::PROXY_PAGE_SIZE, null, null, null );
		if ( ! is_array( $page ) ) {
			return null;
		}

		$rows  = self::rows_of( $page );
		$names = self::record_map( $rows );

		// The rows the panel returned, not the names that survived normalisation: a full
		// page of nameless, repeated or non-address rows would otherwise look like a
		// complete set, and absence in it would be read as an authoritative "no record".
		if ( count( $rows ) >= self::PROXY_PAGE_SIZE ) {
			// `log_warning`, not `log_info`: info is a no-op outside verbose logging
			// ({@see Logger::log_info()}), and this branch bounds what the mechanism
			// guarantees — no complete set means no network fan-out and a probe per blog per
			// window — so it must leave a trace in production, the same way
			// {@see NetworkSites::each_blog()} announces a refused walk. No `$data`: the only
			// fact worth carrying is in the message, and a fresh context key is a payload
			// decision (these logs ship to the panel under consent).
			Logger::log_warning(
				'DomainSettings: the zone holds more records than one page; falling back to a per-host probe.'
			);

			// The marker is written now, so a probe that fails below still leaves the zone
			// known-large — but with the per-host answers other blogs already collected, not
			// over them: wiping the map would make every blog re-probe after each operator
			// action, which is what the map exists to avoid.
			$hosts = self::known_hosts( $known );
			self::store_records( $zone, null, $hosts );

			return $this->probe_host( $host, $zone, $hosts );
		}

		self::store_records( $zone, $names, array() );

		return self::proxied_for( $names, $host );
	}

	/**
	 * The large-zone fallback: ask the panel for the records matching this host.
	 *
	 * The filter narrows the request server-side, but the verdict is still decided by
	 * {@see self::proxied_for()} over the names that came back — the panel's `search` is
	 * a convenience, not a contract this class relies on, and a substring match could
	 * legitimately return a deeper host. Unfiltered by proxy status for the same reason
	 * as {@see self::probe_zone()}, and here it is what makes the search worth trusting
	 * at all: the host's own record comes back whichever way its flag points, so this
	 * path resolves a shadowed host correctly too.
	 *
	 * Its one known blind spot is a wildcard record, which no host-shaped search returns;
	 * a large zone whose coverage is only a wildcard therefore answers `false` — the
	 * fail-safe direction (redundant local work, never lost protection).
	 *
	 * @param array<string, bool> $hosts Per-host answers already collected for this zone,
	 *                                   which this one is merged into rather than over.
	 */
	private function probe_host( string $host, string $zone, array $hosts ): ?bool {
		$page = $this->dns->list_records( 0, self::PROXY_PAGE_SIZE, $host, null, null );
		if ( ! is_array( $page ) ) {
			return null;
		}

		$answer         = self::proxied_for( self::record_map( self::rows_of( $page ) ), $host );
		$hosts[ $host ] = $answer;

		self::store_records( $zone, null, $hosts );

		return $answer;
	}

	/**
	 * The cached record set for `$zone`, or null when there is nothing usable: no entry,
	 * one belonging to a different zone (a rebind inside the window), or one written by
	 * an older build.
	 *
	 * Two older shapes read as a miss, and the second is the point of this change: the
	 * zone-wide `'1'`/`'0'` verdict, and the `records` list of *proxied* names only —
	 * which cannot say whether a host has an unproxied record of its own shadowing the
	 * wildcard above it. Both are simply re-fetched, and both expire within the window
	 * anyway.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function cached_records( string $zone ): ?array {
		$cached = get_site_transient( self::PROXY_SIGNAL_TRANSIENT );

		if ( ! is_array( $cached ) || ( $cached['zone'] ?? null ) !== $zone ) {
			return null;
		}

		if ( ! is_array( $cached['names'] ?? null ) && ! is_array( $cached['hosts'] ?? null ) ) {
			return null;
		}

		return $cached;
	}

	/**
	 * The per-host answers a cache entry carries, or an empty map — for a large zone,
	 * where they are the only thing that can answer and are accumulated across blogs.
	 *
	 * @param array<string, mixed>|null $cached
	 * @return array<array-key, mixed> Host => proxied, as stored; each value is read through a cast.
	 */
	private static function known_hosts( ?array $cached ): array {
		return is_array( $cached['hosts'] ?? null ) ? $cached['hosts'] : array();
	}

	/**
	 * Answer `$host` out of a cache entry: from the complete record set when there is
	 * one, otherwise from the per-host answers a large zone accumulated. Null means the
	 * entry cannot answer for this host — ask upstream.
	 *
	 * @param array<string, mixed> $cached
	 */
	private static function answer_from( array $cached, string $host ): ?bool {
		if ( isset( $cached['names'] ) && is_array( $cached['names'] ) ) {
			return self::proxied_for( $cached['names'], $host );
		}

		$hosts = self::known_hosts( $cached );

		return array_key_exists( $host, $hosts ) ? (bool) $hosts[ $host ] : null;
	}

	/**
	 * Write the shared entry. `$names` null marks the zone as larger than one page, so
	 * later reads know absence proves nothing and only `$hosts` can answer.
	 *
	 * A read-modify-write on `$hosts` without a lock: two blogs of a large network can
	 * drop each other's entry, which costs one extra probe next window and never a wrong
	 * answer, so the lock a large zone would need on every tick is not worth it.
	 *
	 * @param array<string,bool>|null $names
	 * @param array<string,bool>      $hosts
	 */
	private static function store_records( string $zone, ?array $names, array $hosts ): void {
		$value = array( 'zone' => $zone );

		if ( null !== $names ) {
			$value['names'] = $names;
		} else {
			$value['hosts'] = $hosts;
		}

		set_site_transient( self::PROXY_SIGNAL_TRANSIENT, $value, self::ASSIGNMENT_REFRESH_WINDOW );
	}

	/**
	 * The rows of a records-list response, or an empty list when the shape is unusable.
	 *
	 * @param array<string, mixed> $page
	 * @return array<int, mixed>
	 */
	private static function rows_of( array $page ): array {
		return is_array( $page['data'] ?? null ) ? $page['data'] : array();
	}

	/**
	 * The zone's address records as `name => proxied`, out of one page of rows.
	 *
	 * Only {@see self::ADDRESS_TYPES} count — a TXT or MX row says nothing about where a
	 * host resolves, and treating it as "this host has its own record" would shadow the
	 * wildcard above it. Names are normalised ({@see self::record_host()}); rows without
	 * a usable one are dropped, which is why the page-full check counts rows instead of
	 * this ({@see self::probe_zone()}).
	 *
	 * A name carrying several address records is proxied when **any** of them is: traffic
	 * following that answer reaches the edge whatever a sibling row says. The panel's own
	 * classifier resolves the same tie the same way.
	 *
	 * @param array<int, mixed> $rows
	 * @return array<string, bool>
	 */
	private static function record_map( array $rows ): array {
		$names = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$type = strtoupper( trim( (string) ( $row['type'] ?? '' ) ) );
			if ( ! in_array( $type, self::ADDRESS_TYPES, true ) ) {
				continue;
			}

			$name = self::record_host( (string) ( $row['name'] ?? '' ) );
			if ( '' === $name ) {
				continue;
			}

			$names[ $name ] = ! empty( $names[ $name ] ) || ! empty( $row['proxy_status'] );
		}

		return $names;
	}

	/**
	 * A record name as a comparable host. The panel reports full hostnames — the apex
	 * included, as `example.com` rather than `@` — so this only has to fold case and drop
	 * the trailing dot an absolute name may carry.
	 */
	private static function record_host( string $name ): string {
		return strtolower( rtrim( trim( $name ), '.' ) );
	}

	/**
	 * Whether the edge serves `$host`, decided the way a resolver decides it: **the most
	 * specific name in the zone wins.**
	 *
	 * An exact record answers alone. A resolver stops at it and never falls through to
	 * the wildcard above — so `blog.example.com` pointing straight at the origin is *not*
	 * served by the edge, however proxied `*.example.com` may be. The build this replaces
	 * asked for the zone's proxied records only, could therefore not see that record at
	 * all, and answered "proxied": the blog then switched its whole local request path
	 * off ({@see AccessGate::domain_proxied()}) while its traffic went straight past the
	 * edge — unprotected on both sides, and reachable by nothing more exotic than an
	 * operator unbinding one host of a wildcard zone.
	 *
	 * With no exact record the ancestors are walked closest-first, and the **first name
	 * the zone holds decides** — which is RFC 4592's closest encloser:
	 *
	 * - a wildcard at that level answers, so `*.blog.example.com` outranks
	 *   `*.example.com` for `x.blog.example.com`, and `*.example.com` does serve
	 *   `a.b.example.com` when nothing sits between them;
	 * - a **bare** name at that level is an intervening node, and no wildcard higher up
	 *   is ever synthesised from: with `sub.example.com` in the zone,
	 *   `deep.sub.example.com` is not served by `*.example.com` — a resolver answers
	 *   NXDOMAIN there. Answering `false` is also the safe direction: the blog keeps its
	 *   own pipeline armed for a host the edge does not serve.
	 *
	 * A wildcard never covers the apex, which falls out of the walk rather than being
	 * special-cased: `example.com`'s only ancestor is `com`, and nothing the zone holds
	 * lives there.
	 *
	 * **The panel decides the same way** for the other blogs of the network
	 * (`dns.CoveringChain` + `classifyNetworkSiteHosts`), so the subdomain table and a
	 * blog's own verdict cannot contradict each other on the question that matters:
	 * where a host resolves. One deliberate asymmetry is left, in the direction that
	 * costs nothing here — the walk above treats only address records as a node
	 * ({@see self::ADDRESS_TYPES}), while the panel treats any record type as one, as a
	 * resolver does. A TXT-only name between a host and a proxied wildcard therefore
	 * reads as covering here and as `no_record` there, and the panel is right: nothing
	 * serves such a host. Matching it locally would need the whole zone, which a large
	 * one never gives us ({@see self::probe_host()} asks about a single host), and the
	 * error runs the safe way — the blog reads itself as proxied and stands its pipeline
	 * down for a hostname no resolver answers, so no request reaches it either way.
	 * Being precise is the *table's* job: it is what the operator acts on, and it has
	 * the zone in a database.
	 *
	 * @param array<array-key, mixed> $names Name => proxied; read from a stored option, so each value is cast.
	 */
	private static function proxied_for( array $names, string $host ): bool {
		if ( array_key_exists( $host, $names ) ) {
			return (bool) $names[ $host ];
		}

		$suffix = $host;

		while ( Str::contains( $suffix, '.' ) ) {
			$suffix = (string) substr( $suffix, (int) strpos( $suffix, '.' ) + 1 );
			if ( '' === $suffix ) {
				break;
			}

			if ( array_key_exists( '*.' . $suffix, $names ) ) {
				return (bool) $names[ '*.' . $suffix ];
			}

			// The closest encloser exists but carries no wildcard: synthesis stops here
			// and nothing above it answers for this host.
			if ( array_key_exists( $suffix, $names ) ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * The hosts the current blog's assignment status is computed for, in the shape
	 * {@see self::host_of()} gives, unique and without empty values.
	 *
	 * On the main site (a single site, or the main site of the network in the current
	 * switched blog context) they are the connected host ({@see self::OPTION_SITE_HOST})
	 * when one is stored and the host of the blog's saved `home` option. On a subsite it is
	 * the saved `home` host alone. The saved `home` is read as stored
	 * (`wp_load_alloptions()`). Neither is read through `home_url()`, whose `WP_HOME` may
	 * be built from the request's `Host` header.
	 *
	 * @return string[]
	 */
	public static function status_hosts(): array {
		$hosts = array();

		if ( ! is_multisite() || is_main_site() ) {
			$hosts[] = self::connected_host();
		}

		$saved   = wp_load_alloptions();
		$hosts[] = self::host_of( isset( $saved['home'] ) && is_string( $saved['home'] ) ? $saved['home'] : '' );

		return array_values( array_unique( array_diff( $hosts, array( '' ) ) ) );
	}

	/**
	 * The connected host ({@see self::OPTION_SITE_HOST}) in the shape
	 * {@see self::host_of()} gives, or `''` when none is stored. An IPv6 literal is
	 * returned in brackets.
	 */
	private static function connected_host(): string {
		$host = NetworkOptions::get( self::OPTION_SITE_HOST, '' );
		$host = is_string( $host ) ? trim( $host ) : '';
		if ( '' === $host ) {
			return '';
		}

		if ( false !== strpos( $host, '://' ) ) {
			return self::host_of( $host );
		}

		if ( substr_count( $host, ':' ) > 1 && '[' !== $host[0] ) {
			$host = '[' . $host . ']';
		}

		return self::host_of( 'http://' . $host );
	}

	/**
	 * A URL's host in the **one comparable shape** this repository uses — lowercase
	 * and without the root dot — or `''` when the URL has none.
	 *
	 * The dot matters because this value is matched against DNS record names, and
	 * everything else on both sides of that comparison already drops it:
	 * {@see self::record_host()} for the zone's names, `dns.CanonicalName()` for the
	 * panel's, and {@see NetworkSitesInventory::reported_host()} for the host the
	 * network reports upstream. Left on, a blog whose saved `home` is
	 * `https://blog.example.com./` matched no record at all and read as not proxied,
	 * while the panel's table said `proxied` for the same host — the two verdicts a
	 * blog gates its local pipeline on, disagreeing about one name.
	 */
	private static function host_of( string $url ): string {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		return is_string( $host ) ? rtrim( strtolower( $host ), '.' ) : '';
	}

	/**
	 * Validates `$domain`, verifies it routes here (unless `$force`), forwards it
	 * to the platform, and persists on success. Returns the registered domain
	 * or a WP_Error; an unverified domain yields a `domain_unverified` 422 with a
	 * `reason` so the UI can offer "add anyway" (re-call with `$force = true`).
	 *
	 * Answers with the zone-review data too ({@see self::zone_review()}) — what a
	 * freshly created zone needs shown before its nameservers are delegated.
	 *
	 * @return array{domain: string, zone_created: bool, network_hosts: array<int, array{host: string, status: string}>}|\WP_Error
	 */
	public function create( string $domain, bool $force = false ) {
		$domain = self::normalize( $domain );
		if ( '' === $domain ) {
			return ApiError::validation(
				'invalid_domain',
				__( 'Enter a domain before continuing with registration', 'durabl' )
			);
		}
		if ( ! self::is_valid_domain( $domain ) ) {
			return ApiError::validation(
				'invalid_domain',
				__( 'Enter a valid hostname for this domain', 'durabl' )
			);
		}

		if ( ! $force ) {
			$verification = $this->verification->verify( $domain );
			if ( empty( $verification['verified'] ) ) {
				return ApiError::unprocessable(
					'domain_unverified',
					__( 'Could not verify that this domain points to this site', 'durabl' ),
					array(
						'reason' => $verification['reason'],
					)
				);
			}
		}

		try {
			$resource = $this->platform->connect_domain( $domain, $this->scan_hosts( $domain ) );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'DomainSettings: connect domain rejected.',
				array(
					'domain'  => $domain,
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
			return ApiError::from_upstream(
				$e,
				'platform_rejected',
				__( 'Trafficmind rejected the requested domain registration', 'durabl' )
			);
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'DomainSettings: connect domain failed.',
				array(
					'domain'    => $domain,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return ApiError::upstream( 'platform_unreachable' );
		}

		$domain_id = isset( $resource['id'] ) ? (string) $resource['id'] : '';
		if ( '' === $domain_id ) {
			Logger::log_error(
				'DomainSettings: returned an invalid domain id.',
				array(
					'domain'    => $domain,
					'resource'  => $resource,
					'domain_id' => $domain_id,
				)
			);
			return ApiError::upstream(
				'platform_invalid_response',
				__( 'Trafficmind returned an unexpected response', 'durabl' )
			);
		}

		$system_domain = isset( $resource['system_domain'] ) ? (string) $resource['system_domain'] : '';
		if ( '' === $system_domain ) {
			Logger::log_error(
				'DomainSettings: returned an invalid system domain.',
				array(
					'domain'   => $domain,
					'resource' => $resource,
				)
			);
			return ApiError::upstream(
				'platform_invalid_response',
				__( 'Trafficmind returned an unexpected response', 'durabl' )
			);
		}

		// OPTION_DOMAIN_ID is the only locally-persisted bit — it identifies
		// the zone to address on subsequent panel calls and gates the
		// controller's "already registered" check. `domain` / `dns_method`
		// live exclusively upstream from now on. Written through DomainState
		// because the binding is the network's, not this blog's.
		if ( ! DomainState::store_zone_id( $domain_id ) ) {
			Logger::log_error(
				'DomainSettings: failed to persist OPTION_DOMAIN_ID after upstream success.',
				array(
					'domain'    => $domain,
					'domain_id' => $domain_id,
				)
			);
			return ApiError::internal(
				'local_persist_failed',
				__( 'Domain was registered upstream but could not be saved locally', 'durabl' )
			);
		}

		if ( ! self::persist_network_option( self::OPTION_CACHE_DOMAIN, $system_domain ) ) {
			Logger::log_error(
				'DomainSettings: failed to persist OPTION_CACHE_DOMAIN after upstream success.',
				array(
					'domain'    => $domain,
					'domain_id' => $domain_id,
				)
			);
			return ApiError::internal(
				'local_persist_failed',
				__( 'Domain was registered upstream but could not be saved locally', 'durabl' )
			);
		}

		// What the panel bound, in its two parts: the zone (the registrable domain,
		// which is the only level a zone is delegable at) and the host inside it
		// that was actually connected. An older panel answers neither, so both fall
		// back to the entered name — on a second-level connect they are the same
		// string anyway, which is the case that was invisible until now.
		$zone_root = self::normalize( (string) ( $resource['zone_root'] ?? '' ) );
		$site_host = self::normalize( (string) ( $resource['site_host'] ?? '' ) );
		if ( '' === $zone_root ) {
			$zone_root = $domain;
		}
		if ( '' === $site_host ) {
			$site_host = $domain;
		}

		// Best-effort display cache of the domain name (a failed write only
		// costs the localhost fallback on a later upstream failure, never the
		// connect itself), refreshed on every successful get().
		self::persist_network_option( self::OPTION_DOMAIN, $zone_root );
		// The host, on the other hand, is not a cache of anything: no later call
		// can re-derive it ({@see self::OPTION_SITE_HOST}).
		self::persist_network_option( self::OPTION_SITE_HOST, $site_host );

		$review = self::zone_review( $resource );

		// Compute the domain-assignment status now (via the hook handler) so the
		// Domain settings tab flips off "checking" immediately rather than
		// waiting up to an hour for the next heartbeat refresh. Whether the zone
		// was created by this connect decides what the WAF move may push into it.
		do_action( self::DOMAIN_CONNECTED_HOOK, $review['zone_created'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return array(
			'domain'      => $zone_root,
			'site_host'   => $site_host,
			// How the host came to be proxied — `created`/`updated`/`existing`, or
			// `missing` for a host the panel would not put behind the edge (no
			// address to forward to, or an alias to a name inside the same zone,
			// which is already served through that name). Passed straight to the
			// screen and deliberately **not** stored: it describes this one connect,
			// while what the zone holds keeps changing from the DNS page afterwards —
			// a kept copy would be a claim with no writer to correct it. The standing
			// answer is `domain_assignment_status`, which is recomputed from the
			// records themselves.
			'host_record' => (string) ( $resource['host_record'] ?? '' ),
		) + $review;
	}

	/**
	 * The network's other hosts, for the connect's scan to cover.
	 *
	 * The host being connected is dropped: the panel guarantees its record on
	 * every connect, so spending one of the scan's slots on it would cost a real
	 * subdomain its place.
	 *
	 * @return string[]
	 */
	private function scan_hosts( string $domain ): array {
		$hosts = $this->inventory->distinct_hosts( self::CONNECT_SCAN_HOSTS + 1 );

		return array_slice(
			array_values( array_diff( $hosts, array( strtolower( $domain ) ) ) ),
			0,
			self::CONNECT_SCAN_HOSTS
		);
	}

	/**
	 * What the connect response says about the zone it just bound, for the review
	 * dialog to render.
	 *
	 * `zone_created` is the connect's own answer ({@see DomainConnection::connect_domain()}:
	 * the panel's `201 Created`, against `200` for a zone that already existed) — on a
	 * rebind the records are the operator's own and reviewing them would be a proposal
	 * to delete work nobody proposed, and the WAF move must leave such a zone's settings
	 * alone. It is never read off `records`: the panel sends those only when a created
	 * zone also has network hosts to report and omits them when empty, so a created
	 * zone with nothing imported would read as one that already existed. The records
	 * themselves are not passed on: the dialog reads the zone through
	 * `GET /dns/records`, which is the same set for a zone created a second ago and
	 * carries the ids a removal needs.
	 *
	 * @param array<string, mixed> $connected The connect response's zone resource.
	 * @return array{zone_created: bool, network_hosts: array<int, array{host: string, status: string}>}
	 */
	private static function zone_review( array $connected ): array {
		$hosts = array();

		foreach ( (array) ( $connected['network_hosts'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['host'] ) ) {
				continue;
			}

			$hosts[] = array(
				'host'   => (string) $entry['host'],
				'status' => (string) ( $entry['status'] ?? '' ),
			);
		}

		return array(
			'zone_created'  => true === ( $connected['zone_created'] ?? false ),
			'network_hosts' => $hosts,
		);
	}

	/**
	 * Caching dashboard state — `{ enabled, cache_domain }`. `cache_domain`
	 * is the CDN host stored in `OPTION_CACHE_DOMAIN`; it's seeded when the
	 * domain is registered upstream. The UI uses it to disambiguate
	 * "toggle is off" from "toggle can't be turned on" (missing CDN host).
	 *
	 * @return array{enabled: bool, cache_domain: string}
	 */
	public function get_cache_state(): array {
		return array(
			'enabled'      => (bool) NetworkOptions::get( self::OPTION_CACHE_ENABLED, false ),
			'cache_domain' => (string) NetworkOptions::get( self::OPTION_CACHE_DOMAIN, '' ),
		);
	}

	/**
	 * Toggle the static-asset rewrite. Turning it on requires two things: the
	 * account still carries the Caching entitlement, and `OPTION_CACHE_DOMAIN` is
	 * set — otherwise we'd rewrite asset URLs to an empty host and break the
	 * public site. Turning it off is always allowed; the rewriter no-ops when the
	 * flag is false so static URLs fall back to their origin host immediately.
	 *
	 * **The asymmetry is the point.** The route itself is role-only, so an
	 * administrator whose subscription lapsed can always switch rewriting off —
	 * otherwise the only control over a CDN host they no longer pay for would sit
	 * behind the gate that just closed. The entitlement is enforced here, on the
	 * enable direction only, which is also what stops a downgraded site from
	 * turning it back on after {@see \Durabl\Plugin\Service\FeatureTransitionService}
	 * switched it off.
	 *
	 * @return array{enabled: bool, cache_domain: string}|\WP_Error
	 */
	public function set_cache_enabled( bool $enabled ) {
		if ( $enabled ) {
			$gate = FeaturesState::require_feature_current( FeaturesState::CACHING );
			if ( null !== $gate ) {
				return $gate;
			}

			$cache_domain = (string) NetworkOptions::get( self::OPTION_CACHE_DOMAIN, '' );
			if ( '' === $cache_domain ) {
				return ApiError::precondition(
					'cache_domain_missing',
					__( 'Cache domain is not configured. Register the domain to enable caching.', 'durabl' )
				);
			}
		}

		if ( ! self::persist_network_option( self::OPTION_CACHE_ENABLED, $enabled ) ) {
			Logger::log_error(
				'DomainSettings: failed to persist OPTION_CACHE_ENABLED.',
				array( 'enabled' => $enabled )
			);
			return ApiError::internal(
				'local_persist_failed',
				__( 'Cache setting could not be saved', 'durabl' )
			);
		}

		return $this->get_cache_state();
	}

	/**
	 * Best-effort upstream disconnect: asks the platform to clear this
	 * installation's connected-domain link ({@see DomainConnection::disconnect_domain()}).
	 * Guarded on a locally-known link (OPTION_DOMAIN_ID) so it only fires when a
	 * domain was connected. The domain itself is never deleted upstream — only
	 * the association drops, so it can be re-linked by saving again.
	 *
	 * Failures are logged but never thrown, so unlink (user action) and uninstall
	 * can always complete locally regardless of network state.
	 */
	public function disconnect_upstream(): void {
		$domain_id = DomainState::zone_id();
		if ( '' === $domain_id ) {
			return;
		}

		try {
			$this->platform->disconnect_domain();
		} catch ( ApiException $e ) {
			Logger::log_error(
				'DomainSettings: unlink domain rejected.',
				array(
					'domain_id' => $domain_id,
					'http'      => $e->status,
					'message'   => $e->getMessage(),
				)
			);
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'DomainSettings: unlink domain failed.',
				array(
					'domain_id' => $domain_id,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * The upstream disconnect of an unlink, where — unlike
	 * {@see self::disconnect_upstream()} — the answer can decide whether the unlink
	 * may proceed. Null when the unlink may go on; otherwise the refusal:
	 *
	 *   - 402/403: the panel refusing this installation the zone. Returned through
	 *     {@see ApiError::from_upstream()} (its own status and sentence) whatever
	 *     `$strict` says — the panel still holds the binding, and clearing it locally
	 *     would record a clean "unlinked" over it. It is not a subscription refusal:
	 *     the panel serves `disconnect-domain` to a lapsed installation, so it is
	 *     never presented as an upsell;
	 *   - 429: {@see ApiError::rate_limited()}, asking to wait, whatever `$strict`
	 *     says — the disconnect never reached the panel, which still holds the binding;
	 *   - with `$strict` (the installation is lapsed, so this call is the whole
	 *     unlink): any other panel answer through {@see ApiError::from_upstream()} (its
	 *     own 4xx sentence, or the fixed 502 for an outage), anything else
	 *     {@see ApiError::upstream()};
	 *   - without it (subscribed): any other failure stays best-effort — logged, null.
	 *
	 * Each is logged here, the only place that knows which call it was.
	 */
	private function disconnect_for_unlink( bool $strict ): ?\WP_Error {
		$domain_id = DomainState::zone_id();

		try {
			$this->platform->disconnect_domain();
			return null;
		} catch ( ApiException $e ) {
			$refused = in_array( $e->status, array( 402, 403, 429 ), true );
			Logger::log_error(
				$refused || $strict
					? 'DomainSettings: unlink domain rejected; binding kept.'
					: 'DomainSettings: unlink domain rejected.',
				array(
					'domain_id' => $domain_id,
					'http'      => $e->status,
					'message'   => $e->getMessage(),
				)
			);
			if ( 429 === $e->status ) {
				return ApiError::rate_limited(
					'domain_unlink_rejected',
					__( 'Too many attempts. Please wait a few minutes and try again.', 'durabl' ),
					array( 'retry_after' => $e->retry_after )
				);
			}
			return $refused || $strict ? ApiError::from_upstream( $e, 'domain_unlink_rejected' ) : null;
		} catch ( \Throwable $e ) {
			Logger::log_error(
				$strict
					? 'DomainSettings: unlink domain failed; binding kept.'
					: 'DomainSettings: unlink domain failed.',
				array(
					'domain_id' => $domain_id,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return $strict ? ApiError::upstream( 'domain_unlink_failed' ) : null;
		}
	}

	/**
	 * Unlink the site from its platform domain: disconnects the link upstream and
	 * clears the local binding. The domain stays registered upstream and can be
	 * re-linked by saving again. Clearing the cache options also turns caching off
	 * (the cache host goes with the link). The route carries reach only, so a
	 * **lapsed** installation (zone bound, no active subscription) unlinks too.
	 *
	 * The CDN is not touched: its storage belongs to the installation and is served
	 * from its own host, whether or not a domain is connected.
	 *
	 * On a subscribed installation the disconnect is best-effort — except for a
	 * 402/403 refusal, below. On a lapsed installation it is not: it runs first and any
	 * failure is returned as-is with nothing torn down locally.
	 *
	 * A 402/403 on the disconnect is not a subscription answer — the panel serves
	 * `disconnect-domain` to a lapsed installation — so it is returned through
	 * {@see ApiError::from_upstream()} (`domain_unlink_rejected`, the panel's status
	 * and sentence) with the binding kept. Clearing locally over it would record
	 * "unlinked" while the panel still holds the domain.
	 *
	 * What a successful unlink leaves behind is {@see DomainState::OPTION_UNLINKED},
	 * so the screen can tell "unlinked" from "never bound".
	 *
	 * @return array{domain: string, dns_method: string, registered: bool, zone_bound: bool, error: bool}|\WP_Error
	 */
	public function unlink() {
		// Read before the clear below drops them: whether there was a zone to unlink
		// at all (a DELETE on an unbound install is a no-op, not an "unlinked" state),
		// and the name the operator knew it by, for the "unlinked" notice.
		$was_bound = DomainState::zone_bound();
		$lapsed    = DomainState::BINDING_LAPSED === DomainState::binding();
		$host      = (string) NetworkOptions::get( self::OPTION_SITE_HOST, '' );
		if ( '' === $host ) {
			$host = (string) NetworkOptions::get( self::OPTION_DOMAIN, '' );
		}

		if ( $was_bound ) {
			$refusal = $this->disconnect_for_unlink( $lapsed );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		self::clear_options();

		if ( $was_bound ) {
			DomainState::record_unlinked( $host );
		}

		return $this->get();
	}

	/**
	 * Removes the locally-persisted zone id. Safe to call independently of
	 * upstream state (e.g. when resetting local config).
	 *
	 * Also clears the cache options seeded alongside the domain
	 * (`OPTION_CACHE_DOMAIN` on registration, `OPTION_CACHE_ENABLED` via the
	 * toggle) — otherwise a reset leaves the rewriter "enabled" against a
	 * de-registered CDN host — the `OPTION_DOMAIN` display cache and the legacy
	 * `durabl_dns_method` row (no longer written — DNS method lives upstream
	 * now — but sites upgraded from an older version still carry it in
	 * `wp_options`, so delete it so it doesn't orphan on uninstall), and the
	 * cached {@see DomainState} assignment status (stale once the binding is
	 * gone — reads already re-gate on it, this is hygiene).
	 *
	 * All three network options go through `purge()`, not `delete()`: unlink is a
	 * user action that clears them while the plugin stays installed, and a plain
	 * `delete()` would leave the main site's copy-up source row behind for the next
	 * `NetworkOptionsMigrator::migrate()` pass to silently restore.
	 *
	 * The CDN state is not part of it: the storage belongs to the installation, not
	 * to the zone, so it outlives an unlink. A disconnect drops it separately
	 * ({@see CdnSettingsService::forget_storage()}).
	 */
	public static function clear_options(): void {
		DomainState::clear_zone_id();
		NetworkOptions::purge( self::OPTION_DOMAIN );
		NetworkOptions::purge( self::OPTION_SITE_HOST );
		NetworkOptions::purge( self::OPTION_CACHE_DOMAIN );
		NetworkOptions::purge( self::OPTION_CACHE_ENABLED );
		delete_option( DURABL_PREFIX . 'dns_method' );
		DomainState::clear();
		// The two network-wide zone signals go with the binding they describe — see
		// {@see self::forget_shared_zone_signals()}.
		self::forget_shared_zone_signals();
		// The WAF move and the local copy describe this binding too: the next link
		// moves the local set again, and the copy it keeps stays in force meanwhile.
		WafHandoverService::forget();
		WafLocalMirror::forget();
	}

	/**
	 * Writes a **network-scoped** option and verifies the stored value matches what
	 * was requested. The write returns false both for failures and for "value
	 * unchanged" — the read-back disambiguates.
	 *
	 * The zone binding, the cache domain it seeds, and the toggle that switches the
	 * rewriter on are all one per installation: there is a single zone, so a single
	 * cache domain, and every blog's rewriter emits it and reads the same enabled flag
	 * ({@see \Durabl\Plugin\Tools\UrlRewriting\CacheUrlRewriter}).
	 * Kept per blog they would be set on the site that registered and empty (or off)
	 * everywhere else, so every other blog would silently stop rewriting — and with
	 * the Caching screen in the network admin alone, no subsite has a control left
	 * that could reach its own copy anyway.
	 *
	 * `autoload = true` preserves the read cost these keys had before the move: on
	 * single-site they stay in `alloptions` (the rewriters read them on every
	 * front-end request); on multisite the flag is ignored and the key rides the
	 * bulk `sitemeta` prime instead — which is why each one must be listed in
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}.
	 *
	 * @param mixed $value
	 */
	private static function persist_network_option( string $key, $value ): bool {
		NetworkOptions::update( $key, $value, true );

		$stored = NetworkOptions::get( $key, null );

		return $stored === $value || (string) $stored === (string) $value;
	}

	private static function normalize_dns_method( string $value ): string {
		return in_array( $value, self::DNS_METHODS, true ) ? $value : self::DNS_METHOD_AUTO;
	}

	/**
	 * Trim, lowercase, strip a scheme/path if the user pasted a URL.
	 */
	private static function normalize( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		// Accept "https://example.com/path" by extracting the host.
		if ( false !== strpos( $value, '://' ) ) {
			$host = wp_parse_url( $value, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host ) {
				$value = $host;
			}
		}
		return strtolower( $value );
	}

	/**
	 * Hostname check: alphanumeric + hyphen labels, dot-separated, no leading
	 * or trailing hyphen per RFC 1035 §2.3.1, total ≤ 253 chars, ≥ 2 labels
	 * (we don't accept bare hostnames like "localhost").
	 */
	private static function is_valid_domain( string $domain ): bool {
		if ( strlen( $domain ) > self::MAX_LENGTH ) {
			return false;
		}
		return (bool) preg_match(
			'/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',
			$domain
		);
	}
}
