<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The subdomain screen's whole backend: which hosts this network has, what the
 * bound zone says about each, and binding them to the edge.
 *
 * **Two sources, one row.** Hosts come from `wp_blogs` ({@see NetworkSitesInventory})
 * because that is the only truth about which blogs exist and where they live;
 * statuses come from the panel, which is the only side that knows the zone's
 * records — including the two answers a blog cannot reach on its own
 * (`out_of_zone` versus "no record", and completeness on a zone larger than one
 * page of records).
 *
 * **The hosts are sent with the question, not just the blog ids.** The panel then
 * classifies the names this network runs on *now*, during the read, instead of
 * answering from the registry its sync fills — which is booked daily and otherwise
 * asked for only when a heartbeat digest disagrees. Reading the registry left three
 * wrong answers on the screen, none of them visible in the response: a freshly
 * connected network showed "Not checked yet" for every row, including the main site
 * whose proxied record the connect had just guaranteed; a blog created since the
 * last sync had no row to be answered from; and a subsite moved to another hostname
 * was answered for the host it used to have. The row is still joined by `blog_id`,
 * and now also checked against the host it describes ({@see self::reported_for()}).
 *
 * Nothing the panel answers is stored locally. A blog's own verdict is computed
 * for its hosts by {@see DomainSettingsService::hosts_proxied()} and lives in its
 * `domain_assignment_status`; a second writer into that key — a status handed
 * down from this screen — would race the blog's own recompute for no gain.
 */
class NetworkSitesService {

	/**
	 * Whether a blog created from now on is bound to the edge automatically
	 * ({@see \Durabl\Plugin\Lifecycle\SiteProvisioner}'s new-site path).
	 *
	 * Network-scoped: it is a policy for the network's blogs, decided once in
	 * Network Admin. Deliberately outside {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()},
	 * like {@see NetworkSitesSyncService::OPTION_STATE} — that list inventories the
	 * options that *moved* from per-blog scope and there is nothing to copy up
	 * here, while the read happens on site creation and admin screens, never on
	 * the request path. Teardown still reaches it: the uninstall sweeps `sitemeta`
	 * by the plugin's key prefix.
	 */
	public const OPTION_AUTO_BIND = DURABL_PREFIX . 'network_auto_bind';

	/**
	 * The one status value this class names. Every other verdict is the panel's
	 * vocabulary passed through untouched (`unproxied`, `no_record`, `out_of_zone`);
	 * this one is also what a blog can conclude locally, and
	 * {@see self::local_verdict()} is the one place that does.
	 */
	private const STATUS_PROXIED = 'proxied';

	/**
	 * Hosts per bind/unbind request. Matches the panel's own batch cap, which
	 * refuses anything larger — a "bind all" is a progress bar over several
	 * requests, not one request that holds a connection open while every host is
	 * resolved against public DNS.
	 */
	public const BIND_BATCH_LIMIT = 10;

	/**
	 * Which site event asked for a bind — carried into the failure line under the
	 * `action` key {@see \Durabl\Plugin\Logging\LogSanitizer} allows, and the
	 * only thing that distinguishes the two paths through
	 * {@see self::auto_bind_site()} once one of them has failed.
	 *
	 * Constants rather than literals at the two call sites, because the value is read
	 * by whoever is holding a log line and a broken network, and "renmaed" would read
	 * as a state rather than as a typo.
	 */
	public const EVENT_SITE_CREATED = 'site_created';
	public const EVENT_SITE_RENAMED = 'site_renamed';

	/**
	 * The unbind outcomes that mean the record is off the edge — the panel's own
	 * per-host vocabulary (`WPPluginHostResult.State`), and the whitelist rather
	 * than a blacklist so a state added upstream reads as "not released" instead of
	 * passing silently.
	 *
	 * The three it leaves out all keep the host proxied and are worth a line:
	 * `wildcard` (a proxied wildcard above the host still serves it, and switching
	 * that off would unbind every sibling — so the panel deliberately does nothing),
	 * `out_of_zone` (the name is not in the bound zone) and `failed`.
	 */
	private const RELEASED_STATES = array( 'unproxied', 'already_unproxied', 'no_record' );

	/** @var NetworkSitesInventory */
	private $inventory;
	/** @var PlatformConnection */
	private $platform;

	public function __construct(
		NetworkSitesInventory $inventory,
		PlatformConnection $platform
	) {
		$this->inventory = $inventory;
		$this->platform  = $platform;
	}

	/**
	 * One page of the network's sites, hosts first and statuses where the panel
	 * has them.
	 *
	 * The page is cut locally, so the list is complete and correctly ordered even
	 * while the panel is unreachable — then every row simply carries no status.
	 * That is the difference between a table that says "we cannot reach the panel"
	 * and one that says "this network has no sites".
	 *
	 * @return array{sites: array<int, array<string, mixed>>, page: int, per_page: int,
	 *               total: int, counts: array<string, int>|null, zone: array<string, mixed>|null,
	 *               panel_available: bool}
	 */
	public function list( int $page = 1, int $per_page = 25 ): array {
		$page     = max( 1, $page );
		$per_page = max( 1, min( NetworkSitesInventory::PAGE_SIZE, $per_page ) );

		$blogs = $this->inventory->page_at( ( $page - 1 ) * $per_page, $per_page );
		// The panel is asked about **these** blogs on **these** hosts, not about its own
		// page N: it pages its registry by offset too, and the two drift apart as soon as
		// a blog is created or deleted, which left every row past the seam reading a
		// neighbour's status — a proxied host showing "Not checked yet" with a Connect
		// button. The hosts travel because the answer is about a hostname, and the one
		// the panel stored is only as fresh as the last sync.
		$remote = $this->remote_page( $page, $per_page, $blogs );

		$statuses = array();
		foreach ( (array) ( $remote['sites'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['blog_id'] ) ) {
				continue;
			}
			$statuses[ (int) $entry['blog_id'] ] = $entry;
		}

		$zone_name = $this->zone_name( $remote );

		$sites = array();
		foreach ( $blogs as $blog ) {
			$reported = $this->reported_for( $blog, $statuses );
			// The row that *is* the binding, when the network's host is the zone itself.
			// A host under the zone (`blog.example.com` in `example.com`) is an ordinary
			// row: the connect gave it a record, but the table still manages it.
			$apex   = '' !== $zone_name && $blog['host'] === $zone_name;
			$status = '' !== (string) ( $reported['dns_status'] ?? '' ) ? (string) $reported['dns_status'] : null;

			$sites[] = array(
				'blog_id'          => $blog['blog_id'],
				'host'             => $blog['host'],
				'path'             => $blog['path'],
				'is_main'          => $blog['is_main'],
				// Whether this row is the zone's own name. The screen offers it neither
				// action: connecting it is what the connect above the table already did, and
				// disconnecting it would take the whole installation off the edge — the same
				// record the zone-review dialog refuses to let anyone prune.
				'is_zone_apex'     => $apex,
				// Absent, not "unknown": the panel may have had nothing to say about this
				// host at all — no zone bound, or a record lookup that failed with no stored
				// verdict behind it — and the screen shows that as a state of its own. An
				// empty string is that same absence on the wire, so it folds into null here
				// rather than reaching the table as a status nobody maps.
				'dns_status'       => $status ?? $this->local_verdict( $blog, $apex ),
				'dns_checked_at'   => $reported['dns_checked_at'] ?? null,
				// What the last active probe found for the host, beside what the zone's
				// records say ({@see NetworkSiteProbeService}). Same absent-versus-value
				// rule, and the same source: the panel's registry row, written by the
				// row's own "Check" button
				// ({@see \Durabl\Plugin\Api\NetworkSitesController::check()}) and
				// read by the table's `probe` column — never recomputed here.
				'probe_state'      => isset( $reported['probe_state'] ) ? (string) $reported['probe_state'] : null,
				'probe_checked_at' => $reported['probe_checked_at'] ?? null,
			);
		}

		return array(
			'sites'           => $sites,
			'page'            => $page,
			'per_page'        => $per_page,
			'total'           => $this->inventory->count(),
			'counts'          => isset( $remote['counts'] ) && is_array( $remote['counts'] ) ? $remote['counts'] : null,
			'zone'            => isset( $remote['zone'] ) && is_array( $remote['zone'] ) ? $remote['zone'] : null,
			'panel_available' => null !== $remote,
		);
	}

	/**
	 * Put the named blogs' hosts behind the edge.
	 *
	 * Addressed by `blog_id` and not by host: the ids come from this network's own
	 * `wp_blogs`, so a request can only ever name a host this network actually
	 * runs. The panel enforces zone membership on top of that — the two checks
	 * answer different questions, and neither replaces the other.
	 *
	 * @param int[] $blog_ids
	 * @return array<string, mixed>|\WP_Error
	 */
	public function bind( array $blog_ids ) {
		return $this->apply_to_hosts(
			$blog_ids,
			function ( array $hosts ): array {
				return $this->platform->bind_hosts( $hosts );
			},
			'bind'
		);
	}

	/**
	 * Take the named blogs' hosts back off the edge. The zone keeps the records
	 * (they are what makes the host resolve at all); only the proxy is switched
	 * off.
	 *
	 * @param int[] $blog_ids
	 * @return array<string, mixed>|\WP_Error
	 */
	public function unbind( array $blog_ids ) {
		return $this->apply_to_hosts(
			$blog_ids,
			function ( array $hosts ): array {
				return $this->platform->unbind_hosts( $hosts );
			},
			'unbind'
		);
	}

	/**
	 * Put a blog's **current** host behind the edge, if the network says sites are
	 * bound automatically.
	 *
	 * **Two events reach this, and `$event` is what tells them apart in the log.**
	 * A blog joined the network (`wp_initialize_site`), or a blog arrived on a
	 * hostname it did not have before (`wp_update_site`, where the old name has just
	 * been released — {@see self::release_host()}). The work is identical; what is
	 * not is what the operator has to do about a failure, and a line reading "a new
	 * blog" for a rename sends them looking for a site that was not created. Named
	 * rather than described, because the failure line is the only place either event
	 * is visible at all.
	 *
	 * **Best-effort, and deliberately so.** A site created without its record is a
	 * site the operator binds from the table a minute later; a site creation that
	 * failed because the panel was slow is a site that does not exist at all. So
	 * every refusal here is a log line and a return, never an exception thrown back
	 * into `wp_initialize_site` or into the post publication `wp_update_site` also
	 * fires on.
	 *
	 * The failure line names the host it tried and the event, and deliberately **not**
	 * the name a rename left: that one is gone from the table, so it is not what the
	 * operator acts on — the row now showing unproxied is — and its own release either
	 * succeeded or logged itself.
	 *
	 * Nothing is stored locally, and **nothing is recomputed**: a network-wide
	 * assignment refresh here would put two upstream calls and a `switch_to_blog()`
	 * walk of every existing blog inside the request that creates a site — a request
	 * that on an open network is a user signup. The blog derives its own verdict on
	 * its next heartbeat tick, or on the `admin_init` catch-up that books one for a
	 * blog which has never computed a status; until then it reads "not proxied",
	 * which arms its local pipeline. That is the safe direction, and there is nothing
	 * to hurry for — a site created a second ago has no visitors yet, and a renamed
	 * one just had its verdict dropped for the same reason
	 * ({@see DomainSettingsService::forget_assignment()}).
	 *
	 * @param string $event {@see self::EVENT_SITE_CREATED} / {@see self::EVENT_SITE_RENAMED}.
	 */
	public function auto_bind_site( int $blog_id, string $event ): void {
		if ( ! is_multisite() || 0 === $blog_id || ! self::auto_bind_enabled() ) {
			return;
		}

		// No zone bound — or no subscription left to bind with: there is nothing
		// upstream to add a record to, and the panel would only answer 409.
		if ( ! AccessGate::domain_linked() ) {
			return;
		}

		$hosts = $this->inventory->hosts_for( array( $blog_id ) );
		if ( empty( $hosts ) ) {
			Logger::log_warning(
				'NetworkSites: a blog to bind resolved to no host.',
				array(
					'blog_id' => $blog_id,
					'action'  => $event,
				)
			);
			return;
		}

		// A blog on the main site's host — every blog of a path network — needs
		// nothing: that record came with the domain. Answered locally, so creating or
		// renaming a site on such a network costs no upstream request at all.
		if ( $hosts[0] === $this->inventory->main_host() ) {
			return;
		}

		$result = $this->bind( array( $blog_id ) );

		if ( is_wp_error( $result ) ) {
			Logger::log_warning(
				'NetworkSites: could not bind a blog automatically.',
				array(
					'blog_id'    => $blog_id,
					'domain'     => $hosts[0],
					'action'     => $event,
					'error_code' => $result->get_error_code(),
				)
			);
		}
	}

	/**
	 * Take a **named host** off the edge — the one path in this class addressed by
	 * hostname instead of by `blog_id`, because at the moment it runs there is no
	 * blog left to resolve the name from.
	 *
	 * **The only legitimate sources of `$host` are the payloads of two core hooks:**
	 * `wp_update_site`'s `$old_site->domain` (the blog's row already carries the new
	 * domain, so the old name is unresolvable) and `wp_uninitialize_site`'s
	 * `$old_site->domain` (the blog is about to stop existing). Both are values
	 * WordPress has just read out of *this network's* `wp_blogs`. **It must not be
	 * called from a REST controller, an ajax handler, cron, or any other path where a
	 * host could arrive from user input** — that is what the `blog_id` addressing of
	 * {@see self::bind()}/{@see self::unbind()} exists for, and the REST surface keeps
	 * it. `SiteHostLifecycleTest` scans the sources to keep that true.
	 *
	 * Two guards stand between one blog's rename or deletion and its neighbours'
	 * traffic, and neither is optional:
	 *
	 *  - the **main site's host** is never released: that record came with the domain
	 *    and taking it off the edge is a network-wide availability regression;
	 *  - a host **another blog still runs on** is never released
	 *    ({@see NetworkSitesInventory::host_in_use()}): the panel acts on a hostname,
	 *    so an unbind for the blog that left would switch the edge off for the ones
	 *    that stayed.
	 *
	 * `$host` is passed in **as stored** and used in both shapes deliberately: the
	 * shared-host query compares against the `wp_blogs.domain` column, while the panel
	 * is sent the reported form ({@see NetworkSitesInventory::reported_host()}), which
	 * is what a DNS name looks like. A host that normalises to nothing is a diagnosed
	 * skip, never a fallback to some wider name.
	 *
	 * Best-effort throughout, like {@see self::auto_bind_site()}: it runs inside
	 * `wp_update_site` — which core also fires on every post publication — and inside
	 * a site deletion, so every refusal is a log line and a return. Nothing is written
	 * locally and no assignment status is recomputed; the zone keeps the records and
	 * only the proxy flag is switched off, which is what makes a mistaken release
	 * reversible by one flag.
	 *
	 * Best-effort is why **the answer is read and not just its status code**: a batch
	 * never fails as a whole, so a host that stayed proxied comes back as a per-host
	 * state inside a 200 ({@see self::RELEASED_STATES}). Nothing retries it — the blog
	 * is renamed or gone — so the line is the only trace there is.
	 *
	 * @param string $host    `WP_Site::$domain`, as stored.
	 * @param int    $blog_id The blog the event is about, excluded from the
	 *                        shared-host question — on a deletion its row is still
	 *                        there, and without the exclusion nothing would ever be
	 *                        released.
	 */
	public function release_host( string $host, int $blog_id = 0 ): void {
		if ( ! is_multisite() ) {
			return;
		}

		$name = NetworkSitesInventory::reported_host( $host );
		if ( '' === $name ) {
			Logger::log_warning(
				'NetworkSites: a site lifecycle event carried no usable host.',
				array( 'blog_id' => $blog_id )
			);
			return;
		}

		// No zone bound — or no subscription left to manage it with: there is nothing
		// upstream holding a record, and the panel would only answer 409.
		if ( ! AccessGate::domain_linked() ) {
			return;
		}

		if ( $name === $this->inventory->main_host() ) {
			return;
		}

		if ( $this->inventory->host_in_use( $host, $blog_id ) ) {
			Logger::log_info(
				'NetworkSites: a host left behind by one blog is still served to others.',
				array(
					'blog_id' => $blog_id,
					'domain'  => $name,
				)
			);
			return;
		}

		$result = $this->call_hosts(
			array( $name ),
			function ( array $hosts ): array {
				return $this->platform->unbind_hosts( $hosts );
			},
			'unbind'
		);

		if ( is_wp_error( $result ) ) {
			// The host stays proxied upstream while nothing answers on it. That is a
			// stale record for the operator to drop from the Subdomains table, not a
			// reason to fail the rename or the deletion this runs inside — so it is
			// named in the log, under the one key `LogSanitizer` allows for a hostname.
			Logger::log_warning(
				'NetworkSites: could not take a host off the edge.',
				array(
					'blog_id'    => $blog_id,
					'domain'     => $name,
					// `error_code`, not `code`: the sanitiser's whitelist carries the former
					// and silently drops the latter, which would leave the line with no way
					// to tell a 502 from a refused batch.
					'error_code' => $result->get_error_code(),
				)
			);

			return;
		}

		// **A 200 is not the answer.** The batch never fails as a whole — the panel
		// reports per host — and two of its outcomes leave the record proxied while
		// answering success: `wildcard`, which is not even a failure upstream but a
		// deliberate refusal, and `failed`. On a deletion there is no blog left to
		// retry and no screen the operator would look at, so unlogged that is exactly
		// the stale record this whole path exists to retire, invisible.
		$state = self::released_state( $result, $name );
		if ( '' !== $state && ! in_array( $state, self::RELEASED_STATES, true ) ) {
			Logger::log_warning(
				'NetworkSites: a host was left on the edge by its own release.',
				array(
					'blog_id' => $blog_id,
					'domain'  => $name,
					'state'   => $state,
				)
			);
		}
	}

	/**
	 * The one host's outcome out of a per-host answer, or `''` when there is none to
	 * read.
	 *
	 * Matched **by host**, folded through the one normaliser
	 * ({@see NetworkSitesInventory::reported_host()}) rather than a second one: the
	 * panel canonicalises each name it acted on the same way, so the comparison
	 * holds. A single-entry answer is then read positionally, because exactly one
	 * host went out and the echo is a convenience rather than a contract.
	 *
	 * **An unreadable answer is deliberately not a warning.** No results, or a shape
	 * this cannot parse, is a wire-contract question — one that would fire on every
	 * release the moment the envelope changed, which is how a line that matters gets
	 * turned off. What the caller acts on is a state the panel actually reported.
	 *
	 * @param array<string, mixed> $result
	 */
	private static function released_state( array $result, string $host ): string {
		$results = isset( $result['results'] ) && is_array( $result['results'] )
			? array_values( $result['results'] )
			: array();

		foreach ( $results as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			if ( NetworkSitesInventory::reported_host( (string) ( $entry['host'] ?? '' ) ) === $host ) {
				return (string) ( $entry['state'] ?? '' );
			}
		}

		if ( 1 === count( $results ) && is_array( $results[0] ) ) {
			return (string) ( $results[0]['state'] ?? '' );
		}

		return '';
	}

	/**
	 * The network-wide settings this screen owns, plus the one fact that decides
	 * whether the screen exists: a network on a single host has nothing to bind —
	 * the record for that host was created with the domain itself.
	 *
	 * It travels with the settings rather than the list so a single-host network
	 * costs one local read and never asks the panel for a table it will not render.
	 *
	 * @return array<string, bool>
	 */
	public function settings(): array {
		return array(
			'auto_bind'      => self::auto_bind_enabled(),
			'multiple_hosts' => $this->inventory->has_multiple_hosts(),
		);
	}

	/**
	 * Store this screen's settings and answer with what stuck.
	 *
	 * @return array<string, bool>
	 */
	public function update_settings( bool $auto_bind ): array {
		NetworkOptions::update( self::OPTION_AUTO_BIND, $auto_bind ? '1' : '0' );

		return $this->settings();
	}

	/**
	 * Whether a newly created blog binds itself. Static and container-less: the
	 * site-creation path reads it while provisioning, where building a service
	 * graph would be the expensive part of a cheap decision.
	 */
	public static function auto_bind_enabled(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_AUTO_BIND, '1' );
	}

	/**
	 * Resolve blog ids to hosts and hand them to the panel. **Writes DNS and nothing
	 * else.**
	 *
	 * The zone's records do move here, which makes every blog's cached
	 * `domain_assignment_status` stale — a wildcard covers hosts this request never
	 * named — but the recompute belongs to the **run**, not to the request:
	 * {@see DomainSettingsService::refresh_assignment_status()} costs two upstream
	 * calls plus a `switch_to_blog()` walk of the whole network, and "Connect all"
	 * sends one request per ten hosts. Doing it here made a 200-host network pay
	 * twenty walks (~4 000 blog switches) and forty extra round-trips for one
	 * operator action, and put the same walk inside `wp_initialize_site` on every
	 * auto-bound site creation. The caller triggers it once instead — the table's
	 * business hook owns the batch loop and `POST /domain-settings/assignment` is the
	 * same endpoint the "Check connection status" button uses.
	 *
	 * A caller that skips it (wp-cli, curl) leaves each blog on its stored verdict
	 * until that blog's own window expires — `ASSIGNMENT_REFRESH_WINDOW`, 50 minutes.
	 *
	 * @param int[]                                   $blog_ids
	 * @param callable(string[]): array<string, mixed> $call
	 * @return array<string, mixed>|\WP_Error
	 */
	private function apply_to_hosts( array $blog_ids, callable $call, string $action ) {
		if ( ! is_multisite() ) {
			return ApiError::precondition(
				'not_a_network',
				__( 'This site is not part of a WordPress network.', 'durabl' )
			);
		}

		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $blog_ids ),
					static function ( int $id ): bool {
						return 0 !== $id;
					}
				)
			)
		);
		if ( empty( $ids ) ) {
			return ApiError::validation(
				'no_sites',
				__( 'No sites were selected.', 'durabl' )
			);
		}
		if ( count( $ids ) > self::BIND_BATCH_LIMIT ) {
			return ApiError::validation(
				'too_many_sites',
				__( 'Too many sites in one request.', 'durabl' )
			);
		}

		$hosts = $this->inventory->hosts_for( $ids );
		if ( empty( $hosts ) ) {
			return ApiError::not_found(
				'unknown_sites',
				__( 'None of the selected sites belong to this network.', 'durabl' )
			);
		}

		return $this->call_hosts( array_values( array_unique( $hosts ) ), $call, $action );
	}

	/**
	 * Hand a resolved host list to the panel and turn every way that can fail into
	 * one `WP_Error` — the transport half of a bind or an unbind, with no idea where
	 * the hosts came from.
	 *
	 * Split out of {@see self::apply_to_hosts()} because there is now a second caller
	 * whose hosts are **not** resolved from blog ids ({@see self::release_host()}, the
	 * host lifecycle's own path), and the alternative was a third copy of the same
	 * `ApiException`/`\Throwable` interception. Only the resolution differs between
	 * the two; how a failure is logged and answered must not.
	 *
	 * **What reaches the log is a count, a status and the panel's message** — never
	 * the hosts, and never anything from the request's credentials. A caller that
	 * wants the host named in its own line logs it itself, under the `domain` key
	 * {@see \Durabl\Plugin\Logging\LogSanitizer} allows.
	 *
	 * @param string[]                                $hosts
	 * @param callable(string[]): array<string, mixed> $call
	 * @return array<string, mixed>|\WP_Error
	 */
	private function call_hosts( array $hosts, callable $call, string $action ) {
		try {
			return $call( $hosts );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'NetworkSites: host ' . $action . ' rejected.',
				array(
					'count'   => count( $hosts ),
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);

			// A permission the panel holds this account to is the operator's to read as
			// such, not a failed connection; any other refusal keeps the one sentence.
			if ( $e->is_permission_denied() ) {
				return ApiError::from_upstream( $e, 'network_sites_' . $action . '_failed' );
			}

			return ApiError::upstream(
				'network_sites_' . $action . '_failed',
				__( 'Trafficmind rejected the request.', 'durabl' )
			);
		} catch ( \Throwable $e ) {
			Logger::log_error( 'NetworkSites: host ' . $action . ' failed.', array( 'message' => $e->getMessage() ) );

			return ApiError::upstream(
				'network_sites_' . $action . '_failed',
				__( 'Trafficmind could not be reached', 'durabl' )
			);
		}
	}

	/**
	 * The bound zone's name, folded for comparison against a reported host.
	 *
	 * The panel's answer is the authority — it comes from the zone row the
	 * installation is bound to — and the local display cache is the fallback for the
	 * read that could not reach it, which is exactly when the apex row would otherwise
	 * lose its status too. That cache is refreshed from the zone on every successful
	 * fetch, and the Domain page performs one on load, so the only window where it can
	 * still hold the host the operator typed rather than the zone it reduced to is the
	 * moment right after a connect on a third-level install.
	 *
	 * @param array<string, mixed>|null $remote
	 */
	private function zone_name( ?array $remote ): string {
		$name = (string) ( $remote['zone']['name'] ?? '' );

		if ( '' === $name ) {
			$name = (string) NetworkOptions::get( DomainSettingsService::OPTION_DOMAIN, '' );
		}

		return rtrim( strtolower( trim( $name ) ), '.' );
	}

	/**
	 * What this installation knows about the apex on its own, for the read the panel
	 * did not answer.
	 *
	 * Only the positive half is answered, and only for the blog whose option this is:
	 * `domain_assignment_status` says whether a proxied record covers *this* blog's
	 * host ({@see DomainSettingsService::refresh_assignment_status()}), which for the
	 * blog serving the zone's own name is the apex's answer. Its negative half cannot
	 * be reported — "no proxied record" is `unproxied` or `no_record` depending on what
	 * the zone holds, and only the panel can tell those apart, so the row stays "not
	 * checked" rather than claiming either.
	 *
	 * Why it exists at all: with the panel unreachable, every row loses its status —
	 * and the one row the page has already answered two cards above ("Connected", "DNS
	 * proxy record") must not be the one reading "Not checked yet".
	 *
	 * @param array{blog_id:int, host:string, path:string, is_main:bool} $blog
	 */
	private function local_verdict( array $blog, bool $apex ): ?string {
		// get_current_blog_id() rather than `is_main`: this screen is served from Network
		// Admin, so the two agree — but what makes the option readable is that the row is
		// the blog being served, not that it is the network's first one. Not a
		// `Repository\Query\BlogScope` question either (that rule is about which blog owns
		// the rows a query reads); this asks whose options the request is already holding.
		if ( ! $apex || get_current_blog_id() !== $blog['blog_id'] ) {
			return null;
		}

		return DomainState::has_proxy_record() ? self::STATUS_PROXIED : null;
	}

	/**
	 * The panel's row for a blog — or nothing, when the answer describes another
	 * hostname than the one this blog runs on today.
	 *
	 * The panel is asked about the host it is handed and echoes it back, so a
	 * disagreement means the two sides are not talking about the same name: a build
	 * that ignores the hosts and answers from its registry, or a row moved between
	 * the two reads. Either way the verdict belongs to a different host, and showing
	 * it beside this one is the failure this parameter exists to remove — dropping it
	 * costs a grey "Not checked yet" that the next load corrects.
	 *
	 * @param array{blog_id:int, host:string, path:string, is_main:bool} $blog
	 * @param array<int, array<string, mixed>>                          $statuses
	 * @return array<string, mixed>
	 */
	private function reported_for( array $blog, array $statuses ): array {
		$reported = $statuses[ $blog['blog_id'] ] ?? array();
		if ( empty( $reported ) ) {
			return array();
		}

		$answered = strtolower( trim( (string) ( $reported['host'] ?? '' ) ) );

		return '' === $answered || $answered === $blog['host'] ? $reported : array();
	}

	/**
	 * The panel's answer for the named blogs, or null when it could not be read.
	 * Null is a state the screen renders — it is not an error worth failing the
	 * whole list over, since the hosts are local and complete without it.
	 *
	 * `$page`/`$per_page` still travel so the request is readable in a log; with the
	 * blogs present the panel answers those rows and ignores the window.
	 *
	 * @param array<int, array{blog_id:int, host:string, path:string, is_main:bool}> $blogs
	 * @return array<string, mixed>|null
	 */
	private function remote_page( int $page, int $per_page, array $blogs ): ?array {
		if ( ! $this->platform->has_credentials() ) {
			return null;
		}

		try {
			return $this->platform->list_network_sites( $page, $per_page, '', $blogs );
		} catch ( ApiException $e ) {
			Logger::log_error(
				'NetworkSites: registry read rejected.',
				array(
					'status'  => $e->status,
					'message' => $e->getMessage(),
				)
			);
		} catch ( \Throwable $e ) {
			Logger::log_error( 'NetworkSites: registry read failed.', array( 'message' => $e->getMessage() ) );
		}

		return null;
	}
}
