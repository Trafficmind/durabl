<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Model\Tables;

defined( 'ABSPATH' ) || exit;

/**
 * The single point that knows which blog a row belongs to.
 *
 * The plugin keeps one schema per network ({@see Tables}), so a row in
 * `request_logs` or `metric_logs` is only meaningful together with its `blog_id`.
 * Every writer takes the value from here and — from the read side onwards — every
 * predicate is built here too, because a scope applied at the call sites is a scope
 * that is one new method away from being forgotten. `BlogScopeCoverageTest` fails a
 * read path that resolves a blog-scoped table without going through this class.
 *
 * `get_current_blog_id()` is deliberately **not** called anywhere else for query
 * purposes: on single-site it is a constant `1`, so a stray call looks correct in
 * every test and every dev install, and only diverges on a network.
 *
 * **Two predicates come out of here, because a read has two legitimate reaches.**
 * {@see self::where()} is the boundary — one blog's rows, and what every write, fold and
 * trim takes — while {@see self::report_where()} is what a *report* takes, widening to every
 * blog only when a Network Admin screen is the one asking. Nothing else widens, and the two
 * are not interchangeable in either direction: a report stuck on `where()` shows a network
 * administrator the main site's figures as the network's, and a fold or a beacon write on
 * `report_where()` would attribute the whole network's traffic to one blog.
 * {@see self::maintenance_where()} is the third and the narrowest in purpose — what a
 * retention sweep issued for the *network* may delete — and it is not a reach at all on the
 * installations that run one network, where it renders nothing.
 *
 * **"Every blog" stops at the network, and only a multi-network installation can tell.**
 * The tables resolve through `$wpdb->base_prefix` ({@see Tables::name()}), so one set of them
 * serves the whole *installation*, while the options that govern them — the row budget, the
 * retention window, the panel identity — live in `sitemeta` and are one per *network*. On the
 * installations that run a single network (all but a handful) the two are the same thing and
 * nothing here applies. Where they are not, each network is a separate tenant: its own token,
 * its own zone, its own super administrators — so a widened read stops at
 * {@see self::multi_network()}'s bound, and a budget must not be divided with, or reclaimed
 * from, a neighbour's blogs. {@see self::owners()} is that second half, and it answers with
 * three classes rather than two, because "not a blog of mine" and "not a blog at all" have
 * opposite consequences: the first must be left alone, the second is residue to reclaim.
 * {@see self::existing_blogs()} stays the existence question alone and therefore stays
 * installation-wide — narrowing *it* to the network is precisely how the leak would become
 * data loss, since every consumer of it treats a missing owner as reclaimable.
 */
final class BlogScope {

	/** Physical column name on every blog-scoped table. */
	public const COLUMN = 'blog_id';

	/** `wpdb` format for the column, for callers assembling `$formats` arrays. */
	public const FORMAT = '%d';

	/**
	 * Owner id of a row that belongs to the network rather than to a blog — a finding
	 * on the shared filesystem, a core/plugin/theme asset. Only tables declared
	 * {@see Tables::SCOPE_BLOG_AND_NETWORK} may store it; `0` is never a real blog id
	 * (`get_current_blog_id()` returns `1` on single-site).
	 */
	public const NETWORK = 0;

	/** Request-scoped memo for {@see self::multi_network()}.
	 *
	 * @var bool|null */
	private static $multi_network;

	/**
	 * The blog owning the rows this request writes and reads.
	 *
	 * Returns `1` on single-site, where it is also what `get_current_blog_id()` has
	 * always returned — which is why every blog-scoped predicate is a no-op there and
	 * a single-site install behaves exactly as it did before the tables were shared.
	 */
	public static function current(): int {
		return (int) get_current_blog_id();
	}

	/**
	 * Whether the current blog is a real blog at all.
	 *
	 * `get_current_blog_id()` answers `0` when WordPress never resolved a site for this
	 * execution — an unresolvable host, a bootstrap that stopped short of `ms-settings.php`,
	 * a CLI context pointed at a site that no longer exists. Every read then filters on an
	 * owner nothing matches, which is merely empty; a **write** stores rows no blog can read,
	 * no report counts and no purge removes, because `0` in a blog-scoped table is not the
	 * network's row (only `scan_issues` and `cdn_files` give it that meaning) but nobody's.
	 * A network that hit such a window once is left carrying rows nothing will ever address,
	 * which is what this exists to prevent.
	 *
	 * Writers ask before they write, and answer to it differently on purpose: a fold raises
	 * ({@see self::assert_owner()}) so the window is retried once the blog resolves, while
	 * the request log drops the row and logs — losing one log line beats a fatal in a
	 * shutdown handler, and beats an unaddressable row.
	 */
	public static function resolved(): bool {
		return self::current() > 0;
	}

	/**
	 * Refuse to write rows nobody will own.
	 *
	 * @param  string $suffix Table the write is headed for, for the message only.
	 * @throws \RuntimeException When the current blog is not a real blog.
	 */
	public static function assert_owner( string $suffix ): void {
		if ( self::resolved() ) {
			return;
		}

		throw new \RuntimeException(
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- internal guard; logged, never rendered.
			"Durabl: refusing to write '{$suffix}' rows with no owning blog (get_current_blog_id() answered 0)."
		);
	}

	/**
	 * Whether the tables are shared with other blogs at all.
	 *
	 * Asked by the one caller that has to *divide* something between owners rather than
	 * filter to one: the shared log's row budget ({@see \Durabl\Plugin\RequestLog\LogBudget}).
	 * Every other consumer wants a predicate, and a predicate needs no such question —
	 * on single-site it matches every row.
	 *
	 * `is_multisite()` lives here for the same reason `get_current_blog_id()` does: the
	 * "which blogs own rows" axis is this class's, and a bare call at a call site reads
	 * correct on every single-site install and only diverges on a network.
	 */
	public static function shared_schema(): bool {
		return is_multisite();
	}

	/**
	 * Whether this WordPress installation runs more than one network.
	 *
	 * The one question that decides whether the tables are shared past the network
	 * boundary. `wp_site` is an auto-increment table and `wp_blogs.site_id` names the
	 * owning network, so the model has always allowed several; what core does not ship is
	 * a way to *create* the second one (`WP_Multi_Network` and hand-written rows are how
	 * they exist in the wild). Nor does it ship a predicate — there is no
	 * `is_multi_network()` — hence this one.
	 *
	 * **False is the answer that keeps everything unchanged.** Past this, `report_where()`
	 * renders the fragment it always did and `owners()` classifies nobody as foreign, so a
	 * single-network install issues byte-for-byte the SQL and the deletes it issued before
	 * the bound existed. That is deliberate: the bound is a fix for a configuration almost
	 * nobody runs, and it must not cost the ones who do not.
	 *
	 * Memoised because {@see self::report_where()} is on the report path and asks per
	 * statement — some sixty of them in the analytics reads. `WP_Network_Query` caches too,
	 * but in a group an external object cache may serve, and the answer cannot change inside
	 * a request. {@see self::reset_cache()} is the test seam.
	 *
	 * `get_networks()` lives in `ms-network.php` and does not exist on single-site, which
	 * the `shared_schema()` guard is what keeps this callable there.
	 */
	public static function multi_network(): bool {
		if ( null !== self::$multi_network ) {
			return self::$multi_network;
		}

		if ( ! self::shared_schema() ) {
			self::$multi_network = false;

			return false;
		}

		// Two is all the question needs; `fields` keeps it off the network objects.
		$networks = (array) get_networks(
			array(
				'fields' => 'ids',
				'number' => 2,
			)
		);

		self::$multi_network = count( $networks ) > 1;

		return self::$multi_network;
	}

	/** Drop the {@see self::multi_network()} memo. Tests only. */
	public static function reset_cache(): void {
		self::$multi_network = null;
	}

	/**
	 * Of the given owner ids, the ones that are still a blog at all.
	 *
	 * WordPress never reuses a `blog_id`, so rows of a deleted blog are unreachable
	 * rather than misattributed — but they still occupy the shared tables, and a budget
	 * divided between owners must not hand a share to an owner that is gone.
	 *
	 * **Installation-wide, and stated rather than defaulted** (`network_id => 0`, which
	 * `WP_Site_Query` reads as every network — the convention
	 * {@see \Durabl\Plugin\Lifecycle\NetworkSites::each_blog()} spells out). That is the
	 * question this answers: *does this owner still exist*. It is deliberately **not** "is it
	 * a blog of my network" — a neighbour's blog is not gone, and a caller that folds the two
	 * together turns a cross-tenant leak into data loss, because an owner counted as gone gets
	 * a share of zero and is therefore the *first* thing a trim deletes. Callers that have to
	 * tell the two apart ask {@see self::owners()}.
	 *
	 * Bounded by the ids asked about, not by the size of the network: the caller passes
	 * the blogs that actually hold rows, so a 10 000-site network costs no more here
	 * than a three-site one. `number` is set explicitly because `get_sites()` otherwise
	 * caps at 100 and would silently report the 101st owner as deleted.
	 *
	 * Archived, spam and deleted flags are deliberately **not** filtered: all three are
	 * reversible states of a blog that still exists, and its log is evidence. A blog
	 * that is really gone has no row in `wp_blogs` and drops out here.
	 *
	 * @param  int[] $ids Owner ids to check.
	 * @return int[] Those that exist, in the order the query returns them.
	 */
	public static function existing_blogs( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		if ( ! self::shared_schema() ) {
			// No `wp_blogs` to query: the one blog is the only owner there can be.
			return in_array( self::current(), $ids, true ) ? array( self::current() ) : array();
		}

		return self::blogs_of( $ids, 0 );
	}

	/**
	 * The given owners, split by whose blogs they are.
	 *
	 * Three classes, and the third is the one with no key of its own: `mine` are blogs of this
	 * network, `foreign` are blogs of another network on this installation, and whatever is in
	 * neither list is **residue** — an id that is no blog anywhere, left by a deleted site
	 * whose sweep did not run (or ran before this plugin existed). A caller that divides
	 * something between owners needs all three separately: residue is its to reclaim, a
	 * neighbour's rows are not its to touch, and its own blogs are what the budget is for.
	 *
	 * **One query where there is one network**, which is every installation but a handful:
	 * `foreign` is then empty by construction and `mine` is what
	 * {@see self::existing_blogs()} already answered. The second query is bounded by the
	 * owners that turned out to exist, not by the ids asked about.
	 *
	 * @param  int[] $ids Owner ids to classify.
	 * @return array{mine: int[], foreign: int[]}
	 */
	public static function owners( array $ids ): array {
		$existing = self::existing_blogs( $ids );

		if ( array() === $existing || ! self::multi_network() ) {
			return array(
				'mine'    => $existing,
				'foreign' => array(),
			);
		}

		$mine = self::blogs_of( $existing, get_current_network_id() );

		return array(
			'mine'    => $mine,
			'foreign' => array_values( array_diff( $existing, $mine ) ),
		);
	}

	/**
	 * Which of `$ids` exist as blogs, within one network or across the installation.
	 *
	 * @param  int[] $ids        Owner ids to look up.
	 * @param  int   $network_id Network to bound the answer to; `0` is every network.
	 * @return int[]
	 */
	private static function blogs_of( array $ids, int $network_id ): array {
		return array_map(
			'intval',
			(array) get_sites(
				array(
					'network_id' => $network_id,
					'fields'     => 'ids',
					'site__in'   => $ids,
					'number'     => count( $ids ),
				)
			)
		);
	}

	/**
	 * Backticked column name for a column list or a `GROUP BY`.
	 *
	 * @param string $alias Table alias to qualify with, when a statement joins.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function column( string $alias = '' ): string {
		$column = '`' . self::COLUMN . '`';

		return '' === $alias ? $column : '`' . $alias . '`.' . $column;
	}

	/**
	 * The predicate restricting a read to what the current blog may see.
	 *
	 * Returns a bound-free fragment — the value is an int by construction, so there is
	 * nothing to bind and callers keep their existing placeholder counts. Meant to be
	 * concatenated into a `WHERE`:
	 *
	 *     'SELECT … FROM %i WHERE ' . BlogScope::where() . ' AND `created_at` >= %s'
	 *
	 * On single-site it renders `` `blog_id` = 1 `` — true for every row, which is what
	 * makes the shared-schema reads byte-for-byte equivalent to the per-blog ones they
	 * replaced.
	 *
	 * @param bool   $with_network Also match rows owned by the network (`blog_id = 0`).
	 *                             Only for {@see Tables::SCOPE_BLOG_AND_NETWORK} tables —
	 *                             `scan_issues` findings on the shared filesystem, CDN
	 *                             rows for core/plugin/theme assets — where a blog must
	 *                             see the network's rows alongside its own.
	 * @param string $alias        Table alias to qualify the column with, when a
	 *                             statement joins.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function where( bool $with_network = false, string $alias = '' ): string {
		$column = self::column( $alias );

		if ( ! $with_network ) {
			// @phpstan-ignore return.type (the only part not written here is the blog id, an int.)
			return $column . ' = ' . self::current();
		}

		// An IN list rather than `= 0 OR = N`: with `blog_id` leading the key, one
		// equality list is two range scans, while the OR form invites a full scan.
		// @phpstan-ignore return.type (the only part not written here is the blog id, an int.)
		return $column . ' IN (' . self::NETWORK . ', ' . self::current() . ')';
	}

	/**
	 * The predicate a **report** reads under: this blog's rows, or every blog's when a
	 * Network Admin screen is the one asking ({@see PanelScope::reads_network()}).
	 *
	 * A subsite screen and a blog's own report keep {@see self::where()} — the boundary this
	 * class exists for. The network admin's screens are the other half of it: the WAF, the
	 * scanner and the whole Live Traffic policy are configured once for the network, and a
	 * page that governs every blog cannot report on one of them. Before this, every network
	 * report answered for the main site alone, silently — the main site is a blog like any
	 * other, so nothing looked wrong, it was just the wrong site's traffic.
	 *
	 * **The reach is resolved here rather than passed in**, for the reason the rest of this
	 * class exists: a scope threaded through some sixty repository methods is a scope one new
	 * report forgets, and the failure mode is silent on the only install that can see it. It
	 * is a property of the request either way — {@see PanelScope::reads_network()} reads the
	 * label the admin screen sent and re-checks the capability behind it, so nothing here can
	 * be widened by a caller.
	 *
	 * **`blog_id > 0`, not the absence of a predicate.** Owner `0` is nobody's row — a fold
	 * that ran before its blog resolved, or what an earlier build left behind
	 * ({@see BlogDataPurger::purge_unowned()}) — and a report that counts it counts traffic
	 * no blog would ever show. Naming the column also keeps the reach visible in the
	 * statement, which is what `TrafficReportScopeTest` reads it back from.
	 *
	 * Rows can still outlive their blog: the deletion sweep is best-effort and never runs at
	 * all for a blog the plugin was not loaded for, so a network total may include a deleted
	 * subsite's history until that residue is swept. That is the same caveat
	 * {@see \Durabl\Plugin\Repository\Query\TrafficAggregateQueries::totals_by_blog()}
	 * carries, and the reason it must not be read as a site list; here there is no blog id in
	 * the answer to intersect, and an `IN` list of every blog is not an option on a network of
	 * any size.
	 *
	 * **"Every blog" means every blog of *this* network** ({@see self::network_where()}), which
	 * only costs a predicate where the installation runs more than one; everywhere else the
	 * fragment is the `blog_id > 0` it always was. The bound *replaces* the `> 0` test rather
	 * than adding to it: owner `0` is no blog, so no row of `wp_blogs` carries it. Without it a
	 * super administrator of one network is served its neighbour's traffic, request logs and RUM
	 * on every Network Admin screen — the capability they hold is over their own network, and
	 * the shared table is not a permission.
	 *
	 * @param string $alias Table alias to qualify the column with, when a statement joins.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function report_where( string $alias = '' ): string {
		if ( ! PanelScope::reads_network() ) {
			return self::where( false, $alias );
		}

		$bound = self::network_where( $alias );

		return '' === $bound ? self::column( $alias ) . ' > ' . self::NETWORK : $bound;
	}

	/**
	 * The predicate an **installation report** reads under: every blog of this network,
	 * whoever is asking.
	 *
	 * An installation report (the email reports) describes the whole network and is sent to
	 * its administrators, never served to a browser. It is built by a cron tick, where there
	 * is no admin screen to label the request, so {@see self::report_where()} would narrow it
	 * to the blog the tick runs in. A method takes this predicate only when its caller asks
	 * for the installation reach explicitly; a screen never does.
	 *
	 * On single-site it is {@see self::where()}, so the statement is the one a blog's own
	 * report issues. On a network it is the widened {@see self::report_where()} form: the
	 * {@see self::network_where()} bound where the installation runs more than one network,
	 * `blog_id > 0` otherwise.
	 *
	 * @param string $alias Table alias to qualify the column with, when a statement joins.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function installation_where( string $alias = '' ): string {
		if ( ! self::shared_schema() ) {
			return self::where( false, $alias );
		}

		$bound = self::network_where( $alias );

		return '' === $bound ? self::column( $alias ) . ' > ' . self::NETWORK : $bound;
	}

	/**
	 * The predicate bounding a read to the blogs of **this** network — `''` where the
	 * installation runs only one, and there is nothing to bound.
	 *
	 * The inclusive half of the pair; {@see self::maintenance_where()} is the exclusive one, and
	 * **residue is the whole difference**. A read wants my blogs and nothing else: an orphaned
	 * owner's traffic is not a site anyone can be shown. A delete wants everything that is not
	 * a neighbour's, so that same orphan is reclaimed rather than preserved for good. Picking
	 * the wrong one of the two is silent both ways round.
	 *
	 * A semi-join over `wp_blogs` rather than an id list — a list of every blog is not an option
	 * at network scale — and `wp_blogs` is small enough to be materialised once per statement.
	 * Bound-free like the rest of this class: the network id is an int by construction and the
	 * table name comes from `wpdb`, so callers keep their placeholder counts.
	 *
	 * @param  string $alias Table alias to qualify the column with, when a statement joins.
	 * @return string Predicate, or `''` when there is nothing to bound.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function network_where( string $alias = '' ): string {
		if ( ! self::multi_network() ) {
			return '';
		}

		global $wpdb;

		// @phpstan-ignore return.type (not written here: `$wpdb->blogs`, core's table name, and the network id, an int.)
		return self::column( $alias ) . ' IN ( SELECT `blog_id` FROM `' . $wpdb->blogs
			. '` WHERE `site_id` = ' . get_current_network_id() . ' )';
	}

	/**
	 * The predicate a network's **maintenance** statement runs under: everything the
	 * installation holds except another network's rows.
	 *
	 * Retention and the row budget are settings of one network — `sitemeta`, and a screen
	 * only its own administrator reaches — while the table they govern belongs to the
	 * installation. So a sweep issued here may take its own blogs' rows, and it may reclaim
	 * **residue** (an owner that is no blog anywhere, left by a site deletion whose sweep
	 * never ran), but never a neighbour's, whose retention is a number this network's admin
	 * cannot see, let alone set. Stated as the complement rather than as "my blogs plus the
	 * ones that are gone": that is one subquery instead of two, and residue needs no
	 * enumeration. That inclusion of residue is the only thing separating it from
	 * {@see self::network_where()} — see there for why the two are not interchangeable.
	 *
	 * **Empty where the installation runs one network**, which is the point rather than a
	 * shortcut: the callers append nothing and their statements stay byte-for-byte what they
	 * were, down to the plan the server picks for them.
	 *
	 * @param  string $alias Table alias to qualify the column with, when a statement joins.
	 * @return string Predicate, or `''` when there is nothing to bound.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function maintenance_where( string $alias = '' ): string {
		if ( ! self::multi_network() ) {
			return '';
		}

		global $wpdb;

		// @phpstan-ignore return.type (not written here: `$wpdb->blogs`, core's table name, and the network id, an int.)
		return self::column( $alias ) . ' NOT IN ( SELECT `blog_id` FROM `' . $wpdb->blogs
			. '` WHERE `site_id` <> ' . get_current_network_id() . ' )';
	}

	/**
	 * Owner column for a `$wpdb->insert()` data array, ready to merge:
	 * `array_merge( BlogScope::row(), $row )`.
	 *
	 * @param  bool $network_owned Store the row against the network instead of the
	 *                             current blog. Only for
	 *                             {@see Tables::SCOPE_BLOG_AND_NETWORK} tables.
	 * @return array<string, int>
	 */
	public static function row( bool $network_owned = false ): array {
		return array( self::COLUMN => $network_owned ? self::NETWORK : self::current() );
	}

	/**
	 * Owner id to store, checked against the table's declared scope.
	 *
	 * Raises when a caller asks to store a network-owned row in a table that has no
	 * network rows: silently writing `0` there would produce a row no blog can read
	 * and no blog's deletion sweeps.
	 */
	public static function value_for( string $suffix, bool $network_owned = false ): int {
		if ( ! $network_owned ) {
			return self::current();
		}

		if ( ! Tables::holds_network_rows( $suffix ) ) {
			throw new \InvalidArgumentException(
				esc_html( "Durabl: table '{$suffix}' does not hold network-owned rows." )
			);
		}

		return self::NETWORK;
	}
}
