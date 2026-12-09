<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Lifecycle\NetworkOptionsMigrator;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\OptionCache;

defined( 'ABSPATH' ) || exit;

/**
 * The one accessor for every option that describes the **installation** rather
 * than a blog: the panel identity (installation token, `plugin_instance_id`,
 * webhook secret), the entitlements the heartbeat writes back, and the server /
 * proxy topology every WAF layer resolves client IPs against.
 *
 * Why it exists: `get_option()` under multisite reads `wp_{blog_id}_options`, so
 * a three-blog network storing identity per blog is three independent
 * installations — three `plugin_instance_id`s, three OAuth flows, three
 * subscriptions for one site. Everything routed through here is stored once per
 * network instead.
 *
 * Two shape constraints, both load-bearing:
 *
 *  - **Static.** {@see InstallationTokenState}, {@see WebhookSecretState},
 *    {@see FeaturesState} and {@see DomainState} are `final class`es with static
 *    methods called from {@see \Durabl\Plugin\Waf\WafKernel} at
 *    `plugins_loaded` — before the container exists. An injectable service could
 *    not be reached from there.
 *  - **No `is_multisite()` in consumers.** `get_site_option()` /
 *    `update_site_option()` / `delete_site_option()` already fall through to their
 *    `wp_options` equivalents when `! is_multisite()`, so a consumer never has to
 *    know which installation it is running on. Keeping that knowledge out of the
 *    ~12 owner classes is the actual point of the layer.
 *
 * The one place that *does* have to know is autoload, because the fall-through is
 * not value-identical: `update_network_option()` / `add_network_option()` pass
 * `autoload = false` to their single-site counterparts (see
 * `wp-includes/option.php`), while `sitemeta` has no autoload column at all. Left
 * alone, moving a key here would silently drop it out of `alloptions` on every
 * single-site install — and `IpResolver` alone reads five of these on every
 * front-end request. So writers state their intent and single-site honours it;
 * see {@see self::update()}.
 *
 * On multisite without a persistent object cache, every key here that is not yet
 * in the `site-options` cache group costs its own uncached `wp_sitemeta` SELECT —
 * and the WAF resolves a dozen of these on every front-end request at
 * `plugins_loaded`. The first read of a request therefore bulk-primes the keys the
 * request path reads with one query ({@see self::maybe_prime()} over
 * {@see NetworkOptionsMigrator::prime_keys()}), the `sitemeta` analogue of core's
 * `wp_load_core_site_options()` — which likewise names a fixed list rather than
 * loading everything.
 *
 * Scope boundaries are documented per key on its owner class. Anything describing
 * what *a blog* does with its own pages (live traffic, log/analytics state) stays on
 * plain `get_option()` — do not route it through here.
 * The CDN's `cdn_enabled`/`cdn_replace_links`/`cdn_config` and `cache_enabled` used to
 * be that and are not any more: their screens are the network admin's alone, so the
 * toggles are the network's too — and the CDN's Settings blob with them, because it is
 * what the one scan of the whole install filters by. The schema version is **not** one
 * of those either:
 * `schema_version` is network-scoped and listed in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}, because there is
 * one table set per network; `db_version` is only the refused pre-network key
 * ({@see \Durabl\Plugin\Migration\Migrator::has_legacy_schema()}).
 */
final class NetworkOptions {

	/**
	 * Whether {@see self::maybe_prime()} already ran. A static's lifetime *is* the
	 * request in web SAPIs, so this is the "once per request" latch.
	 *
	 * @var bool
	 */
	private static $primed = false;

	/** Per-key lock name for {@see self::claim()}, so unrelated claims never block. */
	private const CLAIM_LOCK_PREFIX = 'network_option_claim.';

	/** The claim's critical section is three small queries. */
	private const CLAIM_LOCK_TIMEOUT_SECONDS = 5;

	/**
	 * Network-scoped read. Falls through to `get_option()` on single-site, so the
	 * value and the row are exactly the ones the pre-multisite code read. On
	 * multisite, the first read of the request primes every plugin network key
	 * with one bulk query first — see {@see self::maybe_prime()}.
	 *
	 * @param mixed $default_value Returned when the option is not set.
	 * @return mixed
	 */
	public static function get( string $key, $default_value = false ) {
		self::maybe_prime();

		return get_site_option( $key, $default_value );
	}

	/**
	 * Create the option, never overwriting an existing value — the "seed a default"
	 * and "claim a one-time marker" primitive, same contract as `add_option()`.
	 * Returns false when a value is already stored, which is what makes it usable
	 * as a guard (see {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator}).
	 *
	 * The bool cast here and below hedges the way WP's own wrappers do: each of these
	 * functions is filterable, so the return value is not guaranteed to be a bool.
	 *
	 * @param mixed     $value    Value to store.
	 * @param bool|null $autoload Single-site autoload flag; see {@see self::update()}.
	 */
	public static function add( string $key, $value, ?bool $autoload = null ): bool {
		if ( null !== $autoload && ! is_multisite() ) {
			return (bool) add_option( $key, $value, '', $autoload );
		}

		return (bool) add_site_option( $key, $value );
	}

	/**
	 * Network-scoped write.
	 *
	 * `$autoload` is the single-site autoload flag and nothing else: `sitemeta` has
	 * no such column, so on multisite it is ignored (network options live in the
	 * `site-options` cache group, which has no `alloptions`-style bundle to be in or
	 * out of). On single-site it is passed straight to `update_option()`, which is
	 * what keeps a key's read cost identical to what it was before it moved here —
	 * `update_site_option()` would force `autoload = false`.
	 *
	 * Pass it explicitly wherever the value was autoloaded (or deliberately not)
	 * before the move; omit it only when the key is genuinely cold and its previous
	 * flag does not matter.
	 *
	 * @param mixed     $value    Value to store.
	 * @param bool|null $autoload True to keep the key in `alloptions` on single-site,
	 *                            false to keep it out, null to leave WP's default
	 *                            handling in place.
	 */
	public static function update( string $key, $value, ?bool $autoload = null ): bool {
		if ( null !== $autoload && ! is_multisite() ) {
			return (bool) update_option( $key, $value, $autoload );
		}

		return (bool) update_site_option( $key, $value );
	}

	/**
	 * Write, treating a value already stored as a success.
	 *
	 * `update_option()` answers false for an unchanged value — it reports whether a row
	 * moved, not whether the option now holds what was asked for — so a caller that maps
	 * false to a failure turns "save the state you are already in" into an error. That is
	 * harmless for a toggle the UI only ever flips, and wrong for everything else: a form
	 * saving several keys, a settings blob rewritten in full, an idempotent seed.
	 *
	 * Use {@see self::update()} where the raw answer is wanted; use this where the
	 * question is "does the option hold this now".
	 *
	 * @param mixed     $value    Value to store.
	 * @param bool|null $autoload See {@see self::update()}.
	 */
	public static function put( string $key, $value, ?bool $autoload = null ): bool {
		// A sentinel no stored value can equal, so "absent" never reads as "already
		// correct" — `false`, `''` and `null` are all legitimate stored values.
		$current = self::get( $key, new \stdClass() );

		if ( ! $current instanceof \stdClass && self::already_stored( $current, $value ) ) {
			return true;
		}

		return self::update( $key, $value, $autoload );
	}

	/**
	 * Whether `$value` is what `$current` already holds — tolerant of the type a
	 * scalar comes back as once it has round-tripped through the options table
	 * without a persistent object cache. Every column there is text, so an `int`
	 * or `bool` written is read back as a string (`10` → `'10'`); a strict `===`
	 * sees that as a change that is not one, falls through to {@see self::update()}
	 * and — on WP 6.4+, whose own equality check correctly treats the two as equal
	 * — gets back `false` from `update_option()`/`update_site_option()` for a value
	 * that was, and remains, stored correctly. `set_grace_days()` saved against an
	 * unchanged grace period is exactly that: `GeneralPolicy::set_grace_days()`
	 * passes a bare `int`, and the spurious `false` is what made
	 * `LoginSecurityPolicyService::save_general()` answer a save failure after
	 * writing its other three keys fine.
	 *
	 * Arrays and objects are compared strictly instead: `maybe_unserialize()`
	 * preserves every element's original type across the round trip, so a stored
	 * array is never spuriously "different" the way a bare scalar is, and a loose
	 * comparison there would risk treating two genuinely different arrays as equal.
	 *
	 * @param mixed $current Value {@see self::get()} returned for this key.
	 * @param mixed $value   Value about to be written.
	 */
	private static function already_stored( $current, $value ): bool {
		if ( is_array( $current ) || is_array( $value ) || is_object( $current ) || is_object( $value ) ) {
			return $current === $value;
		}

		return (string) $current === (string) $value;
	}

	/**
	 * Create-if-absent **and report what is stored** — every network-scoped
	 * get-or-create goes through here rather than through {@see self::add()}, which
	 * cannot carry it on a network: `add_network_option()` is a read-then-insert
	 * against `wp_sitemeta`, which has no unique index on `site_id + meta_key`, and on
	 * success it caches the value *it* just wrote. So two first-touch requests can both
	 * insert and each read its own mint back — two `plugin_instance_id`s (a second
	 * installation on the panel) or two loopback secrets (two sides signing with
	 * different keys). Hence the network-wide lock: exactly one request inserts.
	 *
	 * The un-serialised fallback (no `GET_LOCK()`, or contention past the timeout)
	 * re-reads after its own insert instead, so racers still converge on whichever row
	 * the table answers with — weaker than the lock (the losing row survives), which is
	 * why it is the fallback. Refusing to mint is not an option: the caller would be
	 * left with no identity at all.
	 *
	 * Single-site takes no lock and is the old `add_option()` path unchanged —
	 * `option_name` is UNIQUE, so one row is all that can exist.
	 *
	 * @param  mixed     $value    Value to store when nothing is stored yet.
	 * @param  bool|null $autoload Single-site autoload flag; see {@see self::update()}.
	 * @return array{claimed: bool, value: mixed} `claimed` for one-time markers,
	 *         `value` (what is stored now) for mints.
	 */
	public static function claim( string $key, $value, ?bool $autoload = null ): array {
		if ( ! is_multisite() ) {
			return self::claim_once( $key, $value, $autoload, false );
		}

		return NamedLock::with_network(
			self::CLAIM_LOCK_PREFIX . $key,
			self::CLAIM_LOCK_TIMEOUT_SECONDS,
			static function () use ( $key, $value, $autoload ): array {
				return self::claim_once( $key, $value, $autoload, false );
			}
		) ?? self::claim_once( $key, $value, $autoload, true );
	}

	/**
	 * One claim attempt.
	 *
	 * @param mixed     $value
	 * @param bool|null $autoload
	 * @param bool      $verify Re-read after our own insert. Only the un-serialised
	 *                          path needs it — under the lock nothing can have raced.
	 * @return array{claimed: bool, value: mixed}
	 */
	private static function claim_once( string $key, $value, ?bool $autoload, bool $verify ): array {
		// Prime, then un-prime — never the other way round. The caller may have primed
		// at `plugins_loaded` and waited on the lock since, so its `notoptions` can list
		// a key another request has meanwhile stored, and `add_network_option()` trusts
		// that listing enough to skip its existence check. But a claim that is itself
		// the request's first network read would prime inside the `get()` below and
		// re-list the key, handing that skip straight back.
		self::maybe_prime();
		self::unprime( $key );

		// A sentinel rather than false/'': a claimed marker may legitimately hold a
		// falsy value, and "absent" is the only state that may be written.
		$missing = new \stdClass();
		$stored  = self::get( $key, $missing );

		if ( $missing !== $stored ) {
			return array(
				'claimed' => false,
				'value'   => $stored,
			);
		}

		$claimed = self::add( $key, $value, $autoload );

		// A refused add means someone stored it between the read and the write, so the
		// stored value is the answer either way — same re-read the $verify path needs.
		if ( $claimed && ! $verify ) {
			return array(
				'claimed' => true,
				'value'   => $value,
			);
		}

		self::unprime( $key );

		return array(
			'claimed' => $claimed,
			'value'   => self::get( $key, $value ),
		);
	}

	/** Network-scoped delete. Falls through to `delete_option()` on single-site. */
	public static function delete( string $key ): bool {
		$deleted = (bool) delete_site_option( $key );

		if ( ! is_multisite() ) {
			self::forget_autoloaded( $key );
		}

		return $deleted;
	}

	/**
	 * On single-site, a save through {@see self::update()} without `$autoload` (core's
	 * `update_site_option()`, i.e. `update_option( …, 'no' )`) or with `false` turns an
	 * autoloaded row's autoload off; before WordPress 6.4 core leaves its value in the
	 * cached `alloptions`. `delete_option()` then reads the row as not autoloaded and
	 * clears only the option's own cache entry, so the deleted value is still served
	 * from `alloptions` — for the rest of the request, and for good under a persistent
	 * object cache, where a later {@see self::claim()} finds it and seeds nothing.
	 *
	 * The bundle is dropped rather than written back without the key: this request's
	 * copy may predate other requests' writes, and writing it back would undo them.
	 */
	private static function forget_autoloaded( string $key ): void {
		$alloptions = wp_cache_get( 'alloptions', 'options', true );

		if ( is_array( $alloptions ) && array_key_exists( $key, $alloptions ) ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Delete the network value **and** the pre-conversion per-blog row the copy-up
	 * read it from.
	 *
	 * **Which clears belong here:** the ones a user action performs while the plugin
	 * stays installed and nothing rewrites afterwards — the zone binding on unlink
	 * ({@see DomainState::clear_zone_id()}) and everything the disconnect drops
	 * ({@see \Durabl\Plugin\Service\TrafficmindService::forget_credentials()}: the
	 * installation token, the webhook secret, the entitlement/plan/subscription
	 * snapshots, the advisory flags). A clear that is one step of an ongoing sync —
	 * a flag the heartbeat turns off, a consumed nonce, a rotated key — stays on
	 * {@see self::delete()}: the writer that turned it off runs again, so a resurrected
	 * row corrects itself within the hour.
	 *
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator} copies up and never
	 * moves, so on a network converted from a connected single site the main site's
	 * own row outlives the copy — and `migrate()` re-runs on every version bump,
	 * filling whatever the network lacks. A plain {@see self::delete()} therefore only
	 * holds until the next plugin update, which copies the cleared value straight back
	 * up: an unlinked zone re-binds itself, `AccessGate::domain_linked()` reads true
	 * again, and every panel call addresses an id the panel no longer links. Dropping
	 * the source row with it is what makes the clear permanent.
	 *
	 * Only the main site's row can resurrect (it is the copy-up's only source); the
	 * other blogs' dead rows are swept by the uninstall's per-blog pass, as before.
	 * Single-site has no second row — the network option *is* the per-blog option —
	 * so it is byte-for-byte {@see self::delete()} there.
	 */
	public static function purge( string $key ): bool {
		$deleted = self::delete( $key );

		if ( is_multisite() ) {
			$main_site = Network::main_site_id();
			if ( 0 !== $main_site ) {
				delete_blog_option( $main_site, $key );
			}
		}

		return $deleted;
	}

	/**
	 * Make a cold set of network keys cheap to read for the rest of the request, with the
	 * scope decision here rather than at the call site: the `sitemeta` prime on multisite
	 * ({@see self::maybe_prime()}), {@see OptionCache} on single-site.
	 *
	 * Same prohibition as `OptionCache`: never prime a key whose freshness comes from
	 * busting the cache, or whose absence is a mutex ({@see self::claim()} is for those).
	 *
	 * @param string[] $names Full option names, prefix included.
	 */
	public static function prime_names( array $names ): void {
		if ( ! is_multisite() ) {
			OptionCache::prime( $names );

			return;
		}

		// Both halves, and the second is not redundant. The request-path prime names a
		// fixed hot list ({@see NetworkOptionsMigrator::prime_keys()}), so a caller's own
		// names are no longer covered by it the way they were while it selected by prefix
		// — the scanner's four settings sections are precisely the keys that list leaves
		// out, and priming them is why these call sites exist.
		self::maybe_prime();
		self::prime_batch( $names );
	}

	/**
	 * Put a key that is read on every request back into the single-site `alloptions`
	 * bundle, repairing a row an earlier build stored with `autoload = no`.
	 *
	 * `update_option()` cannot do it: it returns early on an unchanged value, before it
	 * looks at the flag — so a site whose value is already the one it wants keeps the
	 * cold row forever, and every request pays a dedicated `SELECT` for it.
	 *
	 * **No-op on multisite**, which is why this lives here rather than on the owner
	 * class: `sitemeta` has no autoload column, so a network's copy of the key is
	 * neither in nor out of a bundle — there is nothing to repair, and the `$wpdb`
	 * fallback below would rewrite the *current blog's* leftover `wp_options` row
	 * instead of anything the plugin still reads. Autoload is the one thing the two
	 * scopes do not share (see {@see self::update()}), so it is also the one thing this
	 * layer has to branch on.
	 */
	public static function ensure_autoloaded( string $key ): void {
		if ( is_multisite() ) {
			return;
		}

		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( $key, true );

			return;
		}

		self::force_autoload( $key );
	}

	/**
	 * WordPress 6.3 fallback for {@see self::ensure_autoloaded()} (core has
	 * `wp_set_option_autoload()` from 6.4). The `autoload` condition keeps the write
	 * idempotent, so an already-repaired site changes no row — and only a row that
	 * really changed is worth throwing the bundle away for.
	 */
	private static function force_autoload( string $key ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no core API flips autoload before WP 6.4; the alloptions bundle is invalidated right below.
		$updated = $wpdb->update(
			$wpdb->options,
			array( 'autoload' => 'yes' ),
			array(
				'option_name' => $key,
				'autoload'    => 'no',
			)
		);

		if ( false !== $updated && 0 !== $updated ) {
			wp_cache_delete( 'alloptions', 'options' );
		}
	}

	/**
	 * Once per request, on multisite only, load every plugin network key with one
	 * bulk `sitemeta` query and seed the caches `get_network_option()` consults, so
	 * the per-key reads that follow are cache hits instead of one uncached SELECT
	 * each. Single-site needs nothing: there the keys live in `wp_options` and ride
	 * along in `alloptions`. A persistent object cache needs nothing either — it
	 * keeps the `site-options` group warm across requests (a miss lands in
	 * `notoptions` once, ever), so there the bulk query would be a per-request
	 * regression, not a saving, and is skipped.
	 *
	 * Two cache shapes, both matching core exactly (`wp-includes/option.php`):
	 *
	 *  - Values are cached **unserialized** under `"<network id>:<key>"` —
	 *    `get_network_option()` runs `maybe_unserialize()` *before* its
	 *    `wp_cache_set()` and returns the cached value as-is, so priming the raw
	 *    `meta_value` would hand serialized strings to every consumer.
	 *  - Known keys the query did not return are merged into the
	 *    `"<network id>:notoptions"` entry, the way a per-key miss would be —
	 *    without this, every key that is merely *absent* (nothing stored yet) would
	 *    still fall through to its own SELECT and the prime would only help
	 *    connected installs.
	 *
	 * Writes need no coherence work here: core's `update_network_option()` /
	 * `add_network_option()` refresh the per-key entry and drop the key from
	 * `notoptions`, and `delete_network_option()` evicts the per-key entry — a primed
	 * cache is indistinguishable from one warmed by individual reads. What core
	 * cannot repair is a *decision taken against the primed snapshot after another
	 * request committed*: every cross-request create-if-absent therefore goes through
	 * {@see self::claim()}, which un-primes before it decides. A read-then-write that
	 * is not a claim has to do it itself — the copy-up loop in
	 * {@see NetworkOptionsMigrator::migrate()} un-primes every key it is about to
	 * compare — and {@see self::flush_cache()} un-primes for the same reason.
	 *
	 * The key list is {@see NetworkOptionsMigrator::prime_keys()} — what the *request path*
	 * reads, not the whole network-scoped inventory ({@see NetworkOptionsMigrator::keys()},
	 * which the copy-up and the uninstall sweep still walk). A key missing from it resolves
	 * correctly either way; it just pays the per-key SELECT this prime exists to avoid, on
	 * an admin or cron path where that is nothing. Naming the keys is also what keeps the
	 * deliberately-unlisted run state out: a checkpoint primed at the top of a request
	 * would be served to a driver that claimed the step after another one advanced it.
	 */
	private static function maybe_prime(): void {
		if ( self::$primed || ! is_multisite() ) {
			return;
		}

		self::$primed = true;

		self::prime_batch( NetworkOptionsMigrator::prime_keys() );
	}

	/**
	 * One bulk `sitemeta` read for a named set of keys, cached the way core would have
	 * cached them per key. Shared by {@see self::maybe_prime()} (the request-path set,
	 * once) and {@see self::prime_names()} (whatever a caller asks for).
	 *
	 * Skipped under a persistent object cache for the same reason the request-path prime
	 * is: the `site-options` group survives between requests there, so a bulk query would
	 * be a per-request regression rather than a saving.
	 *
	 * @param string[] $keys Full option names, prefix included.
	 */
	private static function prime_batch( array $keys ): void {
		$keys = array_values( array_unique( $keys ) );

		if ( array() === $keys ) {
			return;
		}

		/** @var \wpdb $wpdb */
		global $wpdb;

		// isset()-style access never warns, so a boot order where $wpdb is not a
		// fully-initialised multisite instance yet degrades to per-key reads.
		if ( empty( $wpdb->sitemeta ) ) {
			return;
		}

		if ( wp_using_ext_object_cache() ) {
			return;
		}

		$network_id = get_current_network_id();

		// The query **names its keys**. A prefix scan was the earlier shape and it read
		// the whole plugin keyspace to cache a third of it: every value came back over the
		// wire — the scanner's settings and reputation snapshots, the CDN's scan and push
		// state, the run state keyed by run id that must never be cached at all — and each
		// row that survived the filter was then `maybe_unserialize()`d. One of those rows
		// is `scan_wp_signatures_cache`, the whole malware catalogue with a pattern and a
		// description per signature, unpacked into a PHP array on every front-end hit of
		// every blog. The IN list is longer to look at and is the cheap half of that
		// trade: an exact match on `(site_id, meta_key)` for the keys actually wanted.
		$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );

		// `$placeholders` is `%s` repeated count($keys) times and nothing else; every key
		// goes in through `prepare()`.
		$sql = Sql::prepare(
			'SELECT `meta_key`, `meta_value` FROM %i WHERE `site_id` = %d AND `meta_key` IN (' . $placeholders . ')',
			$wpdb->sitemeta,
			$network_id,
			...$keys
		);
		if ( null === $sql ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- the point of this method is to replace N cached reads with one; $sql is the prepared statement built directly above.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		// No inventory filter any more: `IN` already returns nothing else, which is also
		// what keeps the deliberately-unlisted run state out of the cache.
		$found = array();

		foreach ( (array) $rows as $row ) {
			$found[ $row['meta_key'] ] = true;
			wp_cache_set( $network_id . ':' . $row['meta_key'], maybe_unserialize( $row['meta_value'] ), 'site-options' );
		}

		$notoptions_key = $network_id . ':notoptions';
		$notoptions     = wp_cache_get( $notoptions_key, 'site-options' );
		$notoptions     = is_array( $notoptions ) ? $notoptions : array();

		foreach ( $keys as $key ) {
			if ( ! isset( $found[ $key ] ) ) {
				$notoptions[ $key ] = true;
			}
		}

		wp_cache_set( $notoptions_key, $notoptions, 'site-options' );
	}

	/**
	 * Forget that this request primed, so the next read primes again. Production
	 * never calls it — the latch's lifetime is the request — but the PHPUnit
	 * process spans many simulated requests, and each priming test needs a fresh one.
	 */
	public static function reset_prime(): void {
		self::$primed = false;
	}

	/**
	 * Drop this request's cached view of one network key — the value entry *and*
	 * any `notoptions` listing — so the next read or claim consults the DB.
	 * **No-op on single-site**, where nothing primes and `wp_options.option_name`
	 * is UNIQUE, so a stale claim cannot insert anything twice.
	 *
	 * Rarely called directly: {@see self::claim()} wraps it for every create-if-absent,
	 * and {@see NetworkOptionsMigrator::migrate()} calls it per key before its copy-up
	 * comparison. Both primed at `plugins_loaded`, so a request that waited on a lock
	 * holds a snapshot older than the other side's commit — and deciding from it is not
	 * merely a wrong read: `add_network_option()` trusts a `notoptions` hit enough to
	 * skip its existence check, so the stale claim inserts a real duplicate row and
	 * reports success.
	 */
	public static function unprime( string $key ): void {
		if ( ! is_multisite() ) {
			return;
		}

		$network_id = get_current_network_id();

		wp_cache_delete( $network_id . ':' . $key, 'site-options' );

		$notoptions_key = $network_id . ':notoptions';
		$notoptions     = wp_cache_get( $notoptions_key, 'site-options' );

		if ( is_array( $notoptions ) && isset( $notoptions[ $key ] ) ) {
			unset( $notoptions[ $key ] );
			wp_cache_set( $notoptions_key, $notoptions, 'site-options' );
		}
	}

	/**
	 * Drop this request's cached view of one site transient — its value row and its
	 * timeout row, cache entry *and* `notoptions` listing — so the next
	 * `get_site_transient()` reads the DB. For a read-modify-write serialised on a
	 * lock whose request already read the transient before taking it: without this
	 * the read under the lock answers from that pre-lock snapshot, and concurrent
	 * writers all store the same successor ({@see \Durabl\Plugin\Waf\LoginLimit\LoginLimiter::record_failure()}).
	 *
	 * **Under a persistent object cache it refreshes instead of deleting**: the
	 * transient then lives *in* the cache (`site-transient` group), so
	 * `wp_cache_delete()` would delete the value itself — yet drop-ins still keep a
	 * request-local copy of what they fetched, which is exactly the stale snapshot.
	 * A forced `wp_cache_get()` re-reads the shared store and overwrites that copy.
	 * Single-site stores a site transient as a plain option with autoload off, so it
	 * is cached under its own name in `options`, never in `alloptions`.
	 */
	public static function forget_site_transient( string $transient ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_get( $transient, 'site-transient', true );

			return;
		}

		foreach ( array( '_site_transient_' . $transient, '_site_transient_timeout_' . $transient ) as $name ) {
			if ( is_multisite() ) {
				self::unprime( $name );
				continue;
			}

			wp_cache_delete( $name, 'options' );

			$notoptions = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
				unset( $notoptions[ $name ] );
				wp_cache_set( 'notoptions', $notoptions, 'options' );
			}
		}
	}

	/**
	 * Drop the cached read of one network option, for the narrow case where a value
	 * another request wrote has to be observed inside this one (the proxy-detection
	 * callback lands in a separate request from the scan step that triggered it —
	 * {@see \Durabl\Plugin\Service\DetectProxyService::get_recommendation()}).
	 *
	 * Which cache depends on the installation type, and the two paths deliberately
	 * do not overlap. Single-site keeps an autoloaded value in the `alloptions` bundle
	 * of the `options` group, which can only be evicted wholesale, and one stored with
	 * autoload off under its own name (plus a possible `notoptions` listing). Multisite
	 * keeps it under `"<network id>:<key>"` in `site-options` (plus a possible primed `notoptions`
	 * listing — {@see self::unprime()}) and must **not** touch `alloptions`: the key
	 * never lives there, and under a persistent object cache evicting the blog's
	 * whole autoloaded bundle on every poll would force a full reload each time and
	 * widen exposure to the concurrent `alloptions`-repopulation race, for nothing.
	 */
	public static function flush_cache( string $key ): void {
		if ( ! is_multisite() ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( $key, 'options' );

			$notoptions = wp_cache_get( 'notoptions', 'options' );
			if ( is_array( $notoptions ) && isset( $notoptions[ $key ] ) ) {
				unset( $notoptions[ $key ] );
				wp_cache_set( 'notoptions', $notoptions, 'options' );
			}

			return;
		}

		self::unprime( $key );
	}
}
