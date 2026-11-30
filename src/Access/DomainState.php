<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Local, container-less state of the site's domain: the raw zone-id binding and
 * the cached domain-assignment status. It lives in Access/ so {@see AccessGate}
 * composes tiers 3–4 from same-layer state instead of reaching down into a
 * service, the same shape as {@see FeaturesState}.
 *
 * **The two keys have different scopes, and that split is the class's point on a
 * network:** the binding ({@see self::OPTION_DOMAIN_ID}) is the installation's —
 * one network, one zone — while the assignment status ({@see self::OPTION_STATUS})
 * is the blog's, because "the edge serves this host" is answered per host. Each
 * constant documents its own side.
 *
 * Static so it works from bootstrap contexts (WafKernel, Admin localization,
 * firewalls). It owns the option keys and every pure read/write of them; the
 * remote lifecycle that feeds the status — the upstream zone + DNS probes — stays
 * in {@see \Durabl\Plugin\Service\DomainSettingsService::refresh_assignment_status()},
 * which hands the resolved signals back here via {@see self::record()}.
 *
 * {@see self::record()} has more than one caller that can race in wall-clock
 * time — the hourly heartbeat, DNS-record mutations, connect/license-activation,
 * and the real-time webhook's {@see self::apply_ns_synced()} — and the last one
 * is a genuine read-modify-write (it reads the last-persisted `has_proxy` signal
 * out of {@see self::OPTION_STATUS} before combining it with the pushed
 * `ns_synced` signal). Two of those racing would be a lost-update bug worse than
 * either writer's own value: a hybrid neither ever intended. {@see self::record()}
 * and {@see self::apply_ns_synced()} therefore take {@see self::LOCK_NAME}, a per-blog
 * {@see NamedLock} independent of the webhook's per-event_type ordering lock.
 *
 * The two network fan-outs write the other blogs without that lock:
 * {@see \Durabl\Plugin\Service\DomainSettingsService::propagate_to_network()} through
 * {@see self::record_without_lock()}, and {@see self::apply_ns_synced_to_other_blogs()}.
 * On those blogs a fan-out, the other fan-out and the blog's own tick are
 * last-writer-wins; the blog's next tick corrects the result.
 */
final class DomainState {

	/** Serializes every {@see self::record()}/{@see self::apply_ns_synced()} writer against every other. */
	private const LOCK_NAME = 'domain_state';

	/**
	 * Max wait for {@see self::LOCK_NAME}. Contention here is rare (the
	 * heartbeat, a DNS mutation, and a webhook push landing in the same
	 * instant), so a writer that times out proceeds unlocked rather than
	 * silently dropping a legitimate recompute — losing this race is a brief,
	 * self-correcting flicker, whereas silently not writing at all would look
	 * like the plugin ignored the caller's action (e.g. the admin's "Check
	 * connection status" button).
	 */
	private const LOCK_TIMEOUT_SECONDS = 2;

	/**
	 * Locally-persisted upstream zone id. Written / cleared by
	 * {@see \Durabl\Plugin\Service\DomainSettingsService} (the lifecycle
	 * owner) through {@see self::store_zone_id()} / {@see self::clear_zone_id()};
	 * read here as the domain gate's final condition. Single source of truth for
	 * the option key.
	 *
	 * **Network-scoped** ({@see NetworkOptions}), like the installation token it is
	 * paired with: one network binds one zone — the panel says the same thing from
	 * its side, where the binding hangs off the installation (`connected_domain_id`),
	 * not off a site. Stored per blog it was the *main site's* row, so every subsite
	 * read `''` and fell out of the ladder at tier 3: no zone id →
	 * {@see AccessGate::domain_linked()} false → every remote read empty →
	 * {@see self::status()} collapsed to `STATUS_NOT_REGISTERED` →
	 * {@see AccessGate::domain_proxied()} false. Listed in
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}, so a
	 * network converted from a connected single site copies the binding up instead
	 * of losing it.
	 */
	public const OPTION_DOMAIN_ID = DURABL_PREFIX . 'domain_id';

	/**
	 * Cached domain-assignment status. A `durabl_*` option (no dedicated
	 * table). The sole persisted signal: {@see self::derive_status()} is a
	 * bijection over the two upstream booleans (`ns_synced`, `has_proxy`), so
	 * {@see self::apply_ns_synced()} recovers the last-known `has_proxy` via
	 * {@see self::has_proxy_from_status()} instead of this class needing a
	 * second option to persist it separately.
	 *
	 * **Per blog, deliberately — the one half of this class that is not the
	 * network's.** The zone is shared, but being *served by the edge* is a property
	 * of a host, and on a subdomain network each blog has its own: a proxied record
	 * for `example.com` says nothing about `site2.example.com`. The status is what
	 * {@see AccessGate::domain_proxied()} reads to switch off the local request-path
	 * work (the WAF pipeline, the RUM beacon, the static proxy), so one shared
	 * answer would disarm a blog the edge never sees. Each blog therefore computes
	 * and stores its own — see
	 * {@see \Durabl\Plugin\Service\DomainSettingsService::refresh_assignment_status()}
	 * for how a blog gets its own recompute without owning the heartbeat window.
	 */
	public const OPTION_STATUS = DURABL_PREFIX . 'domain_assignment_status';

	/**
	 * When this blog's {@see self::OPTION_STATUS} was last derived from **two freshly
	 * computed signals** (unix seconds) — what "Checked N minutes ago" on the Domain
	 * tab reports. Per blog like the status it dates. Written by {@see self::record()}
	 * and {@see self::record_without_lock()} only: {@see self::apply_ns_synced()}
	 * recombines one pushed signal with a stored one, which is not a check, and a
	 * recompute that could not reach the panel writes nothing. Dropped with the status
	 * by {@see self::clear()}. Autoload off — only the two domain-settings routes read
	 * it; the uninstall's per-blog prefix sweep removes it.
	 */
	public const OPTION_CHECKED_AT = DURABL_PREFIX . 'domain_assignment_checked_at';

	/**
	 * When and under which host the operator last unlinked the zone — the one fact
	 * that tells "unlinked" apart from "never bound" once the zone id is gone
	 * ({@see self::binding()}). Written by
	 * {@see \Durabl\Plugin\Service\DomainSettingsService::unlink()} through
	 * {@see self::record_unlinked()}, dropped by the next {@see self::store_zone_id()}.
	 *
	 * **Network-scoped** like the binding it describes, and born there: nothing to copy
	 * up, so it is absent from {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}
	 * (the uninstall's `sitemeta` sweep goes by prefix and still reaches it). Display
	 * only — no gate reads it.
	 */
	public const OPTION_UNLINKED = DURABL_PREFIX . 'domain_unlinked';

	/**
	 * When the current zone was linked — the panel keeps no such date. Set by
	 * {@see self::store_zone_id()} when the zone changes, dropped by
	 * {@see self::clear_zone_id()}. Network-scoped and copied up with the zone id,
	 * display only.
	 */
	public const OPTION_LINKED_AT = DURABL_PREFIX . 'domain_linked_at';

	/*
	 * {@see self::binding()} values — the zone's lifecycle as the admin UI shows it,
	 * mirrored by `frontend/src/lib/domainBinding.js`. Orthogonal to the assignment
	 * status below, which answers "does the edge serve this host" and collapses to
	 * `not_registered` in all three unbound-looking cases.
	 */

	/** No zone was ever bound (or the unlink marker is gone with an uninstall). */
	public const BINDING_NONE = 'none';

	/** The operator unlinked the zone; {@see self::unlinked()} says when and which host. */
	public const BINDING_UNLINKED = 'unlinked';

	/** A zone is bound and the subscription is live — {@see AccessGate::domain_linked()}. */
	public const BINDING_ACTIVE = 'active';

	/**
	 * A zone id is still stored but the domain gate reads false — there is no active
	 * subscription. That is an expiry *or* a seat the operator released on purpose
	 * ({@see \Durabl\Plugin\Service\LicenseService::deactivate_license()} drops
	 * the features and keeps the zone), and nothing local tells the two apart, so no
	 * copy built on this state may claim the subscription "ended" or ask for a renewal.
	 * The zone and, unless the operator moved them, the nameservers delegated to it
	 * still answer for the domain; the plugin can read (not write) its records.
	 */
	public const BINDING_LAPSED = 'lapsed';

	/** {@see self::unlinked()}'s `source`: the operator pressed Unlink domain. */
	public const UNLINK_SOURCE_OPERATOR = 'operator';

	/**
	 * {@see self::unlinked()}'s `source`: the panel said the zone was deleted, unlinked
	 * or no longer this installation's, and the binding was dropped for it
	 * ({@see \Durabl\Plugin\Service\DomainSettingsService::forget_panel_binding()}).
	 * The screen must then not claim the zone is still registered.
	 */
	public const UNLINK_SOURCE_PANEL = 'panel';

	/** No domain bound — missing zone id, installation token, or `edge` capability. */
	public const STATUS_NOT_REGISTERED = 'not_registered';

	/** Bound, but never successfully computed yet. */
	public const STATUS_CHECKING = 'checking';

	/** Neither signal is done. */
	public const STATUS_UNASSIGNED = 'unassigned';

	/** A DNS proxy record exists; nameservers are not yet synced. */
	public const STATUS_NAMESERVERS_PENDING = 'nameservers_pending';

	/** Nameservers are synced; no DNS proxy record exists yet. */
	public const STATUS_PROXY_RECORD_PENDING = 'proxy_record_pending';

	/** Both signals are done — the domain is correctly assigned. */
	public const STATUS_ASSIGNED = 'assigned';

	/**
	 * The raw stored zone id, ungated — no subscription/token check. The single
	 * owner of the {@see self::OPTION_DOMAIN_ID} read; {@see AccessGate::domain_linked()}
	 * and {@see \Durabl\Plugin\Service\RemoteZoneService::zone_id()} both go
	 * through it instead of reading the option directly. It survives a lapsed
	 * subscription (the id is kept for a clean renewal); the gate is what reads
	 * false then.
	 */
	public static function zone_id(): string {
		return (string) NetworkOptions::get( self::OPTION_DOMAIN_ID, '' );
	}

	/**
	 * Whether a zone id is stored — a pure read, **no subscription or token check**.
	 *
	 * Deliberately not a rung of {@see AccessGate}'s ladder: it stays true through a
	 * lapsed subscription, because the zone does too — its nameservers keep answering
	 * for the domain whatever the plan. It is what admits the zone's records read
	 * after an expiry ({@see AccessGate::require_feature_or_bound_zone()}) and what
	 * tells a lapsed installation apart from a fresh one ({@see self::binding()}). Never gate an edge
	 * feature or the local request path on it — that is {@see AccessGate::domain_linked()}.
	 */
	public static function zone_bound(): bool {
		return '' !== self::zone_id();
	}

	/**
	 * The zone's lifecycle — one of the `BINDING_*` constants. Local reads only.
	 */
	public static function binding(): string {
		if ( self::zone_bound() ) {
			return AccessGate::domain_linked() ? self::BINDING_ACTIVE : self::BINDING_LAPSED;
		}

		return null !== self::unlinked() ? self::BINDING_UNLINKED : self::BINDING_NONE;
	}

	/** Unix time the current zone was linked, or null when not known. */
	public static function linked_at(): ?int {
		$at = (int) NetworkOptions::get( self::OPTION_LINKED_AT, 0 );

		return $at > 0 ? $at : null;
	}

	/**
	 * The last unlink — `{host, at, source}` (`at` in unix seconds, `source` one of the
	 * `UNLINK_SOURCE_*` constants) — or null when there is none or the stored value is
	 * not that shape. A row written before `source` existed reads as the operator's.
	 *
	 * @return array{host: string, at: int, source: string}|null
	 */
	public static function unlinked(): ?array {
		$stored = NetworkOptions::get( self::OPTION_UNLINKED, null );
		if ( ! is_array( $stored ) || empty( $stored['at'] ) ) {
			return null;
		}

		return array(
			'host'   => (string) ( $stored['host'] ?? '' ),
			'at'     => (int) $stored['at'],
			'source' => self::UNLINK_SOURCE_PANEL === ( $stored['source'] ?? null ) ? self::UNLINK_SOURCE_PANEL : self::UNLINK_SOURCE_OPERATOR,
		);
	}

	/**
	 * Remember an unlink of `$host`: the operator's
	 * ({@see \Durabl\Plugin\Service\DomainSettingsService::unlink()}) or the
	 * panel's ({@see self::UNLINK_SOURCE_PANEL}). A disconnect of the whole account is
	 * not an unlink of the domain and does not call it.
	 */
	public static function record_unlinked( string $host, string $source = self::UNLINK_SOURCE_OPERATOR ): void {
		NetworkOptions::update(
			self::OPTION_UNLINKED,
			array(
				'host'   => $host,
				'at'     => time(),
				'source' => self::UNLINK_SOURCE_PANEL === $source ? self::UNLINK_SOURCE_PANEL : self::UNLINK_SOURCE_OPERATOR,
			),
			false
		);
	}

	/**
	 * Whether a heartbeat response says the panel no longer links this installation to
	 * its zone: `domain_linked` present and **strictly** `false`. Absent (a panel that
	 * predates the field, or one that could not tell), `null`, or any non-boolean value
	 * says nothing, so a fault never reads as an unlink — `contract/plugin-heartbeat/`.
	 *
	 * @param array<string, mixed> $response The decoded heartbeat response.
	 */
	public static function panel_reports_unlinked( array $response ): bool {
		return array_key_exists( 'domain_linked', $response ) && false === $response['domain_linked'];
	}

	/**
	 * The domain fields of the installation status — the one composition behind both
	 * `GET /installation/status` and the admin bootstrap's `installationStatus`, so the
	 * first paint and the poll cannot disagree.
	 *
	 * `domain_assignment_status` keeps its meaning (it is what the local pipeline gates
	 * on, and reads `not_registered` whenever the domain gate is closed); the three
	 * beside it are what separate a fresh, an unlinked and a lapsed installation.
	 *
	 * @return array{domain_assignment_status: string, zone_bound: bool, domain_binding: string, domain_unlinked: array{host: string, at: int, source: string}|null, domain_linked_at: int|null}
	 */
	public static function installation_fields(): array {
		$binding    = self::binding();
		$zone_bound = self::BINDING_ACTIVE === $binding || self::BINDING_LAPSED === $binding;

		return array(
			'domain_assignment_status' => self::status(),
			'zone_bound'               => $zone_bound,
			'domain_binding'           => $binding,
			'domain_unlinked'          => self::BINDING_UNLINKED === $binding ? self::unlinked() : null,
			'domain_linked_at'         => $zone_bound ? self::linked_at() : null,
		);
	}

	/**
	 * Persist the zone id returned by the panel on connect. The only writer of
	 * {@see self::OPTION_DOMAIN_ID}; the connect lifecycle itself stays in
	 * {@see \Durabl\Plugin\Service\DomainSettingsService::create()}.
	 *
	 * Reports whether the value is actually stored rather than what
	 * `update_site_option()` returned — that answers false both for a failed write
	 * and for a value that did not change, and the caller has to tell a genuine
	 * persist failure (which it surfaces as a 500) from a re-save of the same id.
	 */
	public static function store_zone_id( string $zone_id ): bool {
		// Keys belong to the zone; another zone's kids start at 1 too.
		$changed = self::zone_id() !== $zone_id;
		if ( $changed ) {
			OriginAuthKeys::clear();
		}

		// Autoloaded on single-site: `AccessGate::domain_linked()` reads it on every
		// request, so it must not cost a query. Ignored on multisite, where the value
		// lives in `sitemeta` and rides the bulk prime instead ({@see NetworkOptions}).
		NetworkOptions::update( self::OPTION_DOMAIN_ID, $zone_id, true );

		$stored = self::zone_id() === $zone_id;
		if ( $stored && '' !== $zone_id ) {
			// A new binding supersedes the last unlink — the zone is no longer "unlinked".
			NetworkOptions::delete( self::OPTION_UNLINKED );
			// A re-save of the same zone keeps its date.
			if ( $changed ) {
				NetworkOptions::update( self::OPTION_LINKED_AT, time(), false );
			}
		}

		return $stored;
	}

	/**
	 * Drop the zone binding on unlink/reset. Counterpart of {@see self::store_zone_id()}.
	 *
	 * {@see NetworkOptions::purge()} rather than `delete()`: on a network converted
	 * from a connected single site the main site still carries the per-blog row the
	 * copy-up read, and `NetworkOptionsMigrator::migrate()` re-runs on every version
	 * bump — so a plain network delete would be undone by the next plugin update,
	 * silently re-binding the network to the zone the operator just unlinked.
	 */
	public static function clear_zone_id(): void {
		NetworkOptions::purge( self::OPTION_DOMAIN_ID );
		NetworkOptions::purge( self::OPTION_LINKED_AT );
		OriginAuthKeys::clear();
	}

	/**
	 * Cached assignment status — a pure local read, never an upstream call.
	 * Re-gated on {@see AccessGate::domain_linked()} (`edge` capability +
	 * installation token + zone id): when the site is no longer bound — unlinked,
	 * disconnected, subscription lapsed — the status collapses to
	 * `STATUS_NOT_REGISTERED` regardless of any stale cache, so no explicit
	 * invalidation on those transitions is required. Those three cases are told apart
	 * by {@see self::binding()}, never by this value.
	 */
	public static function status(): string {
		if ( ! AccessGate::domain_linked() ) {
			return self::STATUS_NOT_REGISTERED;
		}

		$stored = (string) get_option( self::OPTION_STATUS, '' );
		return '' !== $stored ? $stored : self::STATUS_CHECKING;
	}

	/**
	 * True only when traffic is actually flowing through the edge — the terminal
	 * {@see self::STATUS_ASSIGNED} state (nameservers synced AND a DNS proxy
	 * record present). The single predicate for "protection runs at the edge, so
	 * the local request-path work is redundant" — e.g. the local WAF pipeline and
	 * the RUM beacon short-circuit on it via {@see AccessGate::domain_proxied()}.
	 * Because {@see self::status()} re-gates on {@see AccessGate::domain_linked()},
	 * a true result here proves every tier below it as well.
	 */
	public static function is_proxied(): bool {
		return self::STATUS_ASSIGNED === self::status();
	}

	/**
	 * The other half of {@see self::is_proxied()}: a proxied DNS record covers this
	 * blog's host, whether or not the zone's nameservers are delegated yet.
	 *
	 * Deliberately **not** a protection predicate — before delegation the record is
	 * configuration and traffic still follows the old DNS, which is why
	 * {@see AccessGate::domain_proxied()} keeps reading `is_proxied()`. It answers the
	 * DNS question alone, for a screen reporting how a host is configured: the
	 * subdomain table's own row for the zone's name, when the panel could not be
	 * reached ({@see \Durabl\Plugin\Service\NetworkSitesService::list()}).
	 */
	public static function has_proxy_record(): bool {
		return self::has_proxy_from_status( self::status() );
	}

	/**
	 * When this blog's status was last computed from both signals
	 * ({@see self::OPTION_CHECKED_AT}), in unix seconds — null while the domain gate
	 * is closed (the status then reads `not_registered` whatever is stored) or before
	 * the first computation.
	 */
	public static function checked_at(): ?int {
		if ( ! AccessGate::domain_linked() ) {
			return null;
		}

		$stored = (int) get_option( self::OPTION_CHECKED_AT, 0 );

		return $stored > 0 ? $stored : null;
	}

	/**
	 * {@see self::checked_at()} as the two response fields both domain-settings routes
	 * carry: the moment in ISO 8601 UTC and its age measured by the server, so a client
	 * with a skewed clock reads the same age — the `last_sync`/`sync_age` convention of
	 * {@see InstallationState}.
	 *
	 * @return array{assignment_checked_at: ?string, assignment_check_age: ?int}
	 */
	public static function assignment_check_fields(): array {
		$at = self::checked_at();

		return array(
			'assignment_checked_at' => null !== $at ? gmdate( 'c', $at ) : null,
			'assignment_check_age'  => null !== $at ? max( 0, time() - $at ) : null,
		);
	}

	/**
	 * Persist the status derived from the two upstream signals and return it.
	 * The locked writer of {@see self::OPTION_STATUS}; the IO that produces the
	 * signals stays in {@see \Durabl\Plugin\Service\DomainSettingsService::refresh_assignment_status()}.
	 * Serialized against every other {@see self::LOCK_NAME} writer — see the
	 * class docblock for why a plain write here isn't safe on its own.
	 */
	public static function record( bool $ns_synced, bool $has_proxy ): string {
		$status = self::with_lock_or_fallback(
			function () use ( $ns_synced, $has_proxy ) {
				return self::record_unlocked( $ns_synced, $has_proxy );
			}
		);
		self::stamp_checked();

		return $status;
	}

	/**
	 * Persist a status **without** {@see self::LOCK_NAME} — for a writer that already holds
	 * both signals and is not doing a read-modify-write.
	 *
	 * The one caller is
	 * {@see \Durabl\Plugin\Service\DomainSettingsService::propagate_to_network()},
	 * which writes a fresh verdict for every blog of the network inside one operator
	 * request: taking the lock there would put three DB round trips *and* a sum of lock
	 * waits (2s each, {@see self::LOCK_TIMEOUT_SECONDS}) into that request, on the very
	 * installs where the fan-out matters most.
	 *
	 * On the blogs it writes, this fan-out, {@see self::apply_ns_synced_to_other_blogs()}
	 * and the blog's own tick are last-writer-wins; the blog's next tick corrects the
	 * result. See the class docblock.
	 *
	 * It also leaves {@see EdgeCoverage} alone: the fan-out collects every blog's verdict
	 * and hands them over in one write, rather than one locked write per blog.
	 */
	public static function record_without_lock( bool $ns_synced, bool $has_proxy ): string {
		$status = self::store_status( self::derive_status( $ns_synced, $has_proxy ) );
		self::stamp_checked();

		return $status;
	}

	/**
	 * Apply a real-time `ns_synced` signal — e.g. from the panel→plugin webhook's
	 * `domain.ns_synced` event ({@see \Durabl\Plugin\Service\WebhookService}) —
	 * purely locally: combines it with the last-known `has_proxy` signal (recovered
	 * from {@see self::OPTION_STATUS}, kept current by
	 * {@see \Durabl\Plugin\Service\DomainSettingsService::refresh_assignment_status()})
	 * and recomputes the cached status. No upstream call — the webhook receiver
	 * must never call back to the panel from inside the handler; the hourly
	 * heartbeat (which does call out) remains the authoritative reconciler.
	 *
	 * The read-then-write here is why {@see self::LOCK_NAME} exists at all: read
	 * the last-known `has_proxy` and combine-and-write the status back atomically
	 * relative to {@see self::record()}'s own writers (the heartbeat can be
	 * recomputing both signals fresh from the panel at the same moment a webhook
	 * delivery lands), so this never combines the pushed `ns_synced` with a value
	 * a {@see self::record()} writer is concurrently replacing. The network fan-outs
	 * do not take the lock; see the class docblock.
	 */
	public static function apply_ns_synced( bool $ns_synced ): string {
		if ( ! AccessGate::domain_linked() ) {
			// Same result self::status() would give for this case, without
			// re-checking domain_linked() a second time.
			return self::STATUS_NOT_REGISTERED;
		}

		return self::with_lock_or_fallback(
			function () use ( $ns_synced ) {
				return self::record_unlocked( $ns_synced, self::has_proxy_from_status( (string) get_option( self::OPTION_STATUS, '' ) ) );
			}
		);
	}

	/**
	 * {@see self::apply_ns_synced()}'s webhook-facing counterpart: owns the
	 * `domain.ns_synced` event's wire shape (`{ns_synced: bool}`) the way
	 * {@see LicenseSnapshot::ingest()} and {@see InstallationState::ingest_flags()}
	 * own theirs, so {@see \Durabl\Plugin\Service\WebhookService::apply()}
	 * can hand every event's `$data` straight to its sink uniformly instead of
	 * picking fields out of it itself.
	 *
	 * Returns the status of the blog the event was delivered to. A delivery to the
	 * main site then applies the same value to the other blogs of the network for up
	 * to `$fan_out_seconds` ({@see self::apply_ns_synced_to_other_blogs()}).
	 *
	 * @param array<string, mixed> $data
	 */
	public static function ingest_ns_synced( array $data, float $fan_out_seconds ): string {
		$ns_synced = ! empty( $data['ns_synced'] );
		$status    = self::apply_ns_synced( $ns_synced );
		self::apply_ns_synced_to_other_blogs( $ns_synced, $fan_out_seconds );

		return $status;
	}

	/**
	 * Apply a pushed `ns_synced` signal to the other blogs of the network when the
	 * delivery is handled on the main site. A network binds one zone
	 * ({@see self::OPTION_DOMAIN_ID}) and `sync_ns` belongs to that zone, so the push
	 * is true for every blog, while the panel delivers the webhook to the main site
	 * alone. A delivery handled on a subsite applies to that subsite only: its replay
	 * guard and ordering mark are its own.
	 *
	 * The walk stops `$seconds` after it starts, so the delivery still finishes within
	 * the sender's timeout. A blog it does not reach keeps its status until its own
	 * refresh.
	 *
	 * Each blog combines the pushed value with its own last-known `has_proxy`, the same
	 * recovery {@see self::apply_ns_synced()} uses. A blog with no stored status is
	 * skipped: it has no known `has_proxy` and computes its own status. The check date
	 * ({@see self::OPTION_CHECKED_AT}) is not written, because a push is not a check.
	 *
	 * The writes take no {@see self::LOCK_NAME}, for the reasons
	 * {@see self::record_without_lock()} gives: one lock per blog would put a sum of lock
	 * waits into one request. A blog's own tick that lands between the read and the
	 * write here can lose its verdict to this one; its next tick restores it. The
	 * verdicts reach {@see EdgeCoverage} in one write after the walk.
	 */
	private static function apply_ns_synced_to_other_blogs( bool $ns_synced, float $seconds ): void {
		if ( ! is_multisite() || ! is_main_site() || ! AccessGate::domain_linked() ) {
			return;
		}

		$source   = get_current_blog_id();
		$verdicts = array();

		NetworkSites::each_blog_after(
			0,
			microtime( true ) + $seconds,
			static function ( int $blog_id ) use ( $ns_synced, $source, &$verdicts ): void {
				if ( $blog_id === $source ) {
					return;
				}

				$stored = (string) get_option( self::OPTION_STATUS, '' );
				if ( '' === $stored ) {
					return;
				}

				$status               = self::store_status( self::derive_status( $ns_synced, self::has_proxy_from_status( $stored ) ) );
				$verdicts[ $blog_id ] = self::STATUS_ASSIGNED === $status;
			},
			'domain-ns-synced'
		);

		EdgeCoverage::apply( $verdicts );
	}

	/**
	 * Drop the cached status. Two callers, two different reasons:
	 *   - {@see \Durabl\Plugin\Service\DomainSettingsService::clear_options()}
	 *     (unlink) — hygiene; reads already re-gate on binding, so this isn't
	 *     load-bearing there.
	 *   - {@see \Durabl\Plugin\Service\DomainSettingsService::refresh_assignment_status()}
	 *     (site found unbound) — a correctness requirement: leaves nothing behind
	 *     that could surface as a stale answer if the site becomes registered
	 *     again before the next refresh.
	 */
	public static function clear(): void {
		delete_option( self::OPTION_STATUS );
		delete_option( self::OPTION_CHECKED_AT );
		EdgeCoverage::mark_current( false );
	}

	/**
	 * The one place the two signals combine into a status — every one of the
	 * four possible combinations gets its own named value, so no information is
	 * lost by exposing a single field. {@see self::has_proxy_from_status()} is
	 * its inverse.
	 */
	private static function derive_status( bool $ns_synced, bool $has_proxy ): string {
		if ( $ns_synced && $has_proxy ) {
			return self::STATUS_ASSIGNED;
		}
		if ( $ns_synced ) {
			return self::STATUS_PROXY_RECORD_PENDING;
		}
		if ( $has_proxy ) {
			return self::STATUS_NAMESERVERS_PENDING;
		}
		return self::STATUS_UNASSIGNED;
	}

	/**
	 * Inverse of {@see self::derive_status()}: recovers the `has_proxy` half of
	 * an already-persisted status string, so {@see self::apply_ns_synced()}
	 * doesn't need a second option just to remember it. A status that isn't one
	 * of {@see self::derive_status()}'s four outputs — empty (never computed) or
	 * `checking` — has no known signals yet, so it defaults to false, same as
	 * the option this replaces defaulted to when absent.
	 */
	private static function has_proxy_from_status( string $status ): bool {
		return self::STATUS_ASSIGNED === $status || self::STATUS_NAMESERVERS_PENDING === $status;
	}

	/**
	 * Runs `$write` under {@see self::LOCK_NAME}, falling back to running it
	 * unlocked (best-effort — see {@see self::LOCK_TIMEOUT_SECONDS}) if the lock
	 * couldn't be acquired in time. Shared by {@see self::record()} and
	 * {@see self::apply_ns_synced()} so the "serialize, but never drop the
	 * write" policy is defined once.
	 *
	 * @param callable(): string $write
	 */
	private static function with_lock_or_fallback( callable $write ): string {
		return NamedLock::with( self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS, $write ) ?? $write();
	}

	/**
	 * The raw, non-locking write {@see self::record()} and {@see self::apply_ns_synced()}
	 * both run under {@see self::with_lock_or_fallback()} — kept separate so
	 * neither caller ever has to acquire the lock twice (MySQL's `GET_LOCK()`
	 * re-entrancy isn't relied on anywhere in this codebase).
	 */
	private static function record_unlocked( bool $ns_synced, bool $has_proxy ): string {
		return self::store( self::derive_status( $ns_synced, $has_proxy ) );
	}

	private static function store( string $status ): string {
		self::store_status( $status );
		EdgeCoverage::mark_current( self::STATUS_ASSIGNED === $status );

		return $status;
	}

	/**
	 * Date the verdict just written. Only the two full-verdict writers call it — see
	 * {@see self::OPTION_CHECKED_AT} for why {@see self::apply_ns_synced()} does not.
	 */
	private static function stamp_checked(): void {
		update_option( self::OPTION_CHECKED_AT, time(), false );
	}

	private static function store_status( string $status ): string {
		update_option( self::OPTION_STATUS, $status );

		return $status;
	}
}
