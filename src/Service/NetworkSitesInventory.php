<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Network;

defined( 'ABSPATH' ) || exit;

/**
 * The network's blogs, as the sync reports them upstream: `blog_id`, host and
 * path, read straight from `wp_blogs`.
 *
 * **The plugin keeps no registry of its own.** `wp_blogs` already answers which
 * blogs exist and where they live, and a copy would be a second truth to keep in
 * step with every subsite rename, creation and deletion. What the panel adds on
 * top — the per-host DNS/proxy status — is the panel's, not a cached mirror.
 *
 * Paging is by **`blog_id` cursor**, not by offset, because a sync run may span
 * several cron ticks: an offset shifts when a blog is deleted mid-run, and the
 * blog that slides past the seam would keep the previous generation and be swept
 * by the run's own final chunk. That costs one extra id query per page (see
 * {@see self::page()}) and is worth it.
 *
 * Every method is inert on single-site: `get_sites()` lives in `ms-blogs.php`,
 * which `wp-settings.php` only loads on a network, so calling one there is a
 * fatal rather than a wrong answer.
 */
class NetworkSitesInventory {

	/**
	 * Blogs per page, matching the sync endpoint's own chunk cap so a page maps
	 * onto exactly one request.
	 */
	public const PAGE_SIZE = 200;

	/**
	 * Cached {@see self::digest()}. A site transient: the answer describes the
	 * network, and every blog's heartbeat asks the same question.
	 */
	public const DIGEST_TRANSIENT = DURABL_PREFIX . 'network_sites_digest';

	/**
	 * How long the digest survives without an invalidating event. The three site
	 * hooks ({@see \Durabl\Plugin\Plugin::init()}) cover every change made
	 * through WordPress; the TTL is what bounds a change made around it — a blog
	 * row edited by hand, a migration script — to one day of a stale answer.
	 */
	private const DIGEST_TTL = DAY_IN_SECONDS;

	/**
	 * One page of blogs after `$after_blog_id`, lowest id first.
	 *
	 * Two queries: the network's ids (one cached `WP_Site_Query`, sliced here) and
	 * the page's own rows. The slice is what makes the cursor a `blog_id` rather
	 * than an offset — `WP_Site_Query` has no id-range argument, and the obvious
	 * workaround of appending one through `sites_clauses` is unsafe: the query
	 * cache key is built from the *known* query vars only, so two cursors would
	 * collide on one cached result.
	 *
	 * Archived, spam and deleted-flagged blogs are included deliberately. They are
	 * still rows of this network — `network_sites_count` counts them — and whether
	 * a host deserves a proxied record is the operator's call on the subdomain
	 * table, not a flag's.
	 *
	 * @return array<int, array{blog_id:int, host:string, path:string, is_main:bool}>
	 */
	public function page( int $after_blog_id = 0, int $limit = self::PAGE_SIZE ): array {
		if ( ! is_multisite() || $limit < 1 ) {
			return array();
		}

		$ids = $this->blog_ids();
		if ( empty( $ids ) ) {
			return array();
		}

		$wanted = array();
		foreach ( $ids as $id ) {
			if ( $id > $after_blog_id ) {
				$wanted[] = $id;
			}
			if ( count( $wanted ) === $limit ) {
				break;
			}
		}

		return $this->rows_for_ids( $wanted );
	}

	/**
	 * The reported rows for a set of blog ids, ascending.
	 *
	 * `network_id` is stated here for the same reason as in {@see self::blog_ids()} —
	 * `WP_Site_Query` reads a missing one as *every* network — and it matters more
	 * here, because this is the one path whose ids can come from a **request**
	 * ({@see self::hosts_for()}): without it, a bind could name a blog of a
	 * neighbouring network and have its host resolved as this one's.
	 *
	 * @param int[] $ids
	 * @return array<int, array{blog_id:int, host:string, path:string, is_main:bool}>
	 */
	private function rows_for_ids( array $ids ): array {
		if ( empty( $ids ) ) {
			return array();
		}

		return self::reported(
			(array) get_sites(
				array(
					'network_id' => get_current_network_id(),
					'site__in'   => $ids,
					'number'     => count( $ids ),
					'orderby'    => 'id',
					'order'      => 'ASC',
				)
			)
		);
	}

	/**
	 * Project `WP_Site` rows onto what the sync and the table read — the one place
	 * a blog's reported host and path are shaped.
	 *
	 * @param array<int, mixed> $sites
	 * @return array<int, array{blog_id:int, host:string, path:string, is_main:bool}>
	 */
	private static function reported( array $sites ): array {
		$main_id  = (int) Network::main_site_id();
		$reported = array();

		foreach ( $sites as $site ) {
			$blog_id = (int) ( $site->blog_id ?? 0 );
			if ( 0 === $blog_id ) {
				continue;
			}

			$reported[] = array(
				'blog_id' => $blog_id,
				'host'    => self::reported_host( (string) ( $site->domain ?? '' ) ),
				'path'    => self::normalize_path( (string) ( $site->path ?? '/' ) ),
				'is_main' => $blog_id === $main_id,
			);
		}

		return $reported;
	}

	/**
	 * A reported hostname, in the shape the panel stores it — lowercase, no port,
	 * no brackets around an IPv6 literal, no trailing root dot.
	 *
	 * **Half of the digest's wire contract** ({@see self::digest()}): the panel
	 * normalises what it receives (`normalizeNetworkSiteHost`) and fingerprints its
	 * *stored* rows, so a value that survives the wire unchanged is the only kind
	 * whose two fingerprints can agree. A port is the case that actually occurs —
	 * a stand installed on `localhost:8080` carries one in `wp_blogs.domain`, and
	 * reporting it made every heartbeat ask for a sync that changed nothing.
	 *
	 * It is also the right shape for everything else the host is used for: a DNS
	 * record name has no port either, so a bind, a wildcard match and the table's
	 * own display all want this value rather than the raw column.
	 *
	 * **Public because the host lifecycle compares in this shape or not at all.**
	 * `Plugin::handle_site_updated()` decides whether a `wp_update_site` changed the
	 * blog's *hostname* by folding both `WP_Site::$domain` values through here, and
	 * {@see NetworkSitesService::release_host()} folds the old one again before it
	 * reaches a DNS name. A second normaliser beside this one would be a second wire
	 * contract: a port left on would send `localhost:8080` to `/hosts/unbind`, and a
	 * port stripped differently would read a rename where there is none — the hook
	 * also fires on every post publication ({@see \Durabl\Plugin\Plugin::handle_site_updated()}).
	 */
	public static function reported_host( string $raw ): string {
		$host = strtolower( trim( $raw ) );

		if ( 1 === preg_match( '/^\[(.+)\](?::\d+)?$/', $host, $matches ) ) {
			$host = $matches[1];
		} elseif ( 1 === preg_match( '/^([^:]+):\d+$/', $host, $matches ) ) {
			$host = $matches[1];
		}

		return rtrim( $host, '.' );
	}

	/**
	 * A reported path, bracketed with slashes — the form `wp_blogs.path` itself
	 * carries (`/` in subdomain mode, `/shop/` in subfolder mode) and the other
	 * half of the digest contract ({@see self::reported_host()}).
	 */
	private static function normalize_path( string $raw ): string {
		$path = trim( $raw );
		if ( '' === $path ) {
			return '/';
		}

		if ( '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		return '/' === substr( $path, -1 ) ? $path : $path . '/';
	}

	/**
	 * One page by **offset**, for the admin table — where a reader pages back and
	 * forth and the panel's own registry is paged the same way, so page N on both
	 * sides describes the same blogs while the two are in step.
	 *
	 * The sync keeps its `blog_id` cursor ({@see self::page()}) for the opposite
	 * reason: it walks once, across ticks, and must not let a deletion mid-run
	 * slide a blog past the seam. That cursor is also why *it* has to slice an id
	 * list — `WP_Site_Query` has no id-range argument — while an offset is one the
	 * query itself takes, so this path asks for its ten rows and nothing else.
	 *
	 * @return array<int, array{blog_id:int, host:string, path:string, is_main:bool}>
	 */
	public function page_at( int $offset, int $limit ): array {
		if ( ! is_multisite() || $limit < 1 || $offset < 0 ) {
			return array();
		}

		return self::reported(
			(array) get_sites(
				array(
					'network_id' => get_current_network_id(),
					'number'     => $limit,
					'offset'     => $offset,
					'orderby'    => 'id',
					'order'      => 'ASC',
				)
			)
		);
	}

	/**
	 * How many blogs this network has — what the table's pager divides.
	 *
	 * `count => true` rather than counting an id list: this runs on every load of a
	 * table that shows ten rows, and a network near `wp_is_large_network()` would
	 * otherwise hand back ten thousand ids to be counted in PHP.
	 */
	public function count(): int {
		if ( ! is_multisite() ) {
			return 0;
		}

		return (int) get_sites(
			array(
				'network_id' => get_current_network_id(),
				'count'      => true,
			)
		);
	}

	/**
	 * The hosts of the named blogs, deduplicated, ids this network does not have
	 * silently absent.
	 *
	 * This is what makes a bind request addressable by `blog_id`: the host is
	 * never taken from the caller, so a network administrator cannot name a host
	 * outside their own network however the request is shaped — and the lookup
	 * behind it is network-scoped ({@see self::rows_for_ids()}), which is what makes
	 * that true on an install running more than one network.
	 *
	 * @param int[] $blog_ids
	 * @return string[]
	 */
	public function hosts_for( array $blog_ids ): array {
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
		if ( ! is_multisite() || empty( $ids ) ) {
			return array();
		}

		$hosts = array();
		foreach ( $this->rows_for_ids( $ids ) as $site ) {
			if ( '' !== $site['host'] ) {
				$hosts[ $site['host'] ] = true;
			}
		}

		return array_keys( $hosts );
	}

	/**
	 * Pages walked at most while collecting distinct hosts. The bound matters
	 * only for a network whose blogs mostly share one host: there the answer is
	 * settled long before the walk ends, and the hosts left unseen are bound from
	 * the subdomain table instead of holding up a connect.
	 */
	private const HOST_WALK_PAGES = 5;

	/**
	 * Up to `$limit` distinct hosts of the network — what a fresh zone's scan is
	 * asked to cover, since its wordlist cannot contain a network's own names.
	 *
	 * The single-host network is answered by one query and never walked: there is
	 * nothing to collect there but the main site's host, which the connect creates
	 * a record for by itself.
	 *
	 * @return string[]
	 */
	public function distinct_hosts( int $limit ): array {
		if ( $limit < 1 || ! $this->has_multiple_hosts() ) {
			return array();
		}

		$hosts  = array();
		$offset = 0;

		for ( $walked = 0; $walked < self::HOST_WALK_PAGES; $walked++ ) {
			$page = $this->page_at( $offset, self::PAGE_SIZE );
			if ( empty( $page ) ) {
				break;
			}

			foreach ( $page as $site ) {
				if ( '' !== $site['host'] ) {
					$hosts[ $site['host'] ] = true;
				}
			}

			if ( count( $hosts ) >= $limit ) {
				break;
			}

			$offset += self::PAGE_SIZE;
		}

		return array_slice( array_keys( $hosts ), 0, $limit );
	}

	/**
	 * The main site's host — the one host whose record the connect creates and
	 * guarantees, and therefore the one nothing here needs to bind.
	 *
	 * Normalised like every reported host ({@see self::reported_host()}), because
	 * that is what it is compared against.
	 */
	public function main_host(): string {
		if ( ! is_multisite() ) {
			return '';
		}

		return self::reported_host( $this->main_domain() );
	}

	/**
	 * The main site's `wp_blogs.domain` **as stored** — for the one caller that
	 * compares it in SQL rather than against a reported host.
	 */
	private function main_domain(): string {
		$main = get_site( Network::main_site_id() );

		return (string) ( $main->domain ?? '' );
	}

	/**
	 * Whether this network runs on more than one distinct host — the one question
	 * that decides whether there is anything to bind at all.
	 *
	 * Asked of `wp_blogs`, never of `SUBDOMAIN_INSTALL`: the constant describes how
	 * new blogs are created, not where the existing ones live. A path network can
	 * hold a domain-mapped blog, and a subdomain network can hold one under someone
	 * else's apex — which is `out_of_zone` and cannot be bound at all.
	 *
	 * One query rather than a walk: every blog either carries the main site's host
	 * or is the proof we are looking for, so a single "is there a row with another
	 * domain" read answers it whatever the network's size.
	 *
	 * The **stored** domain is what goes into the query — `domain__not_in` compares
	 * against the column, so a normalised value (port stripped) would exclude no
	 * row at all on a stand that runs on one.
	 */
	public function has_multiple_hosts(): bool {
		if ( ! is_multisite() ) {
			return false;
		}

		$host = $this->main_domain();
		if ( '' === $host ) {
			return false;
		}

		$others = (array) get_sites(
			array(
				'network_id'     => get_current_network_id(),
				'domain__not_in' => array( $host ),
				'fields'         => 'ids',
				'number'         => 1,
			)
		);

		return ! empty( $others );
	}

	/**
	 * Whether any blog **other than** `$except_blog_id` still runs on this stored
	 * domain — the one question that decides whether the host lifecycle may take a
	 * name off the edge.
	 *
	 * A host is not a blog's property but a name several blogs can share (two
	 * subsites of one hostname on different paths, a domain-mapped pair). Unbinding
	 * on the strength of one blog's rename or deletion would switch the edge off for
	 * every neighbour still served by that name, and the panel cannot see the
	 * difference: it is handed a hostname, and one hostname is what it acts on.
	 *
	 * The **stored** `wp_blogs.domain` goes into the query, not a reported host —
	 * the same reason {@see self::has_multiple_hosts()} carries: `domain__in`
	 * compares against the column, so a normalised value with its port stripped
	 * matches no row at all on a stand that runs on one. Callers therefore pass
	 * `WP_Site::$domain` through untouched and normalise only what they send
	 * upstream.
	 *
	 * `site__not_in` is what makes the answer about the *others*. On a rename the
	 * blog's row already carries the new domain, so the old one would not be found
	 * anyway; on a deletion the row is still there (core deletes it after
	 * `wp_uninitialize_site`) and without the exclusion the query would always find
	 * the blog being deleted and refuse every unbind. One code path, one query,
	 * correct for both. The exclusion is stated unconditionally — core skips an
	 * empty `site__not_in` — so the arguments stay one literal at the call site,
	 * which is what {@see \Tests\Unit\SiteQueryNetworkBoundTest} reads the reach
	 * from: a query assembled in a variable states its network nowhere the guard
	 * can see it.
	 *
	 * `network_id` is mandatory here as everywhere: `WP_Site_Query` reads a missing
	 * one as *every* network, and a neighbouring network's blog on the same host
	 * would veto an unbind this network is entitled to make.
	 */
	public function host_in_use( string $stored_domain, int $except_blog_id = 0 ): bool {
		if ( ! is_multisite() || '' === trim( $stored_domain ) ) {
			return false;
		}

		return ! empty(
			(array) get_sites(
				array(
					'network_id'   => get_current_network_id(),
					'domain__in'   => array( $stored_domain ),
					'site__not_in' => $except_blog_id > 0 ? array( $except_blog_id ) : array(),
					'fields'       => 'ids',
					'number'       => 1,
				)
			)
		);
	}

	/**
	 * Fingerprint of the whole network's composition — what the heartbeat carries
	 * so the panel can tell whether a full sync is worth asking for.
	 *
	 * **Wire contract, mirrored panel-side:** sha256 over `blog_id:host:path\n`
	 * per blog, in ascending `blog_id` order, over the **normalised** host and path
	 * ({@see self::reported_host()}) — the panel fingerprints its stored rows, and
	 * stored means normalised. Changing the shape here means changing it there in
	 * the same change set, or every heartbeat reports a difference that is not one
	 * and asks for a sync that changes nothing.
	 */
	public function digest(): string {
		if ( ! is_multisite() ) {
			return '';
		}

		$cached = get_site_transient( self::DIGEST_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$hash  = hash_init( 'sha256' );
		$after = 0;

		do {
			$page = $this->page( $after, self::PAGE_SIZE );
			$size = count( $page );

			foreach ( $page as $site ) {
				hash_update( $hash, $site['blog_id'] . ':' . $site['host'] . ':' . $site['path'] . "\n" );
				$after = $site['blog_id'];
			}
		} while ( self::PAGE_SIZE === $size );

		$digest = hash_final( $hash );
		set_site_transient( self::DIGEST_TRANSIENT, $digest, self::DIGEST_TTL );

		return $digest;
	}

	/**
	 * Drop the cached digest. Called from the site lifecycle hooks — a blog
	 * created, deleted or moved to another host changes the network's composition,
	 * and the next heartbeat must say so instead of repeating yesterday's answer.
	 *
	 * Static and container-less: it runs on hooks that must not build a service
	 * graph, and on single-site it is never reached (the hooks are multisite-only).
	 */
	public static function forget_digest(): void {
		delete_site_transient( self::DIGEST_TRANSIENT );
	}

	/**
	 * Every blog id of the network the request runs on, ascending.
	 *
	 * `network_id` is always stated: `WP_Site_Query` reads a missing one as *every*
	 * network, and the sync reports one network's blogs under one installation
	 * token — another network's blogs would arrive as this installation's.
	 *
	 * @return int[]
	 */
	private function blog_ids(): array {
		$ids = (array) get_sites(
			array(
				'network_id' => get_current_network_id(),
				'fields'     => 'ids',
				'number'     => 0,
				'orderby'    => 'id',
				'order'      => 'ASC',
			)
		);

		return array_map( 'intval', $ids );
	}
}
