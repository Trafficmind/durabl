<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Generic named advisory lock via MySQL's `GET_LOCK()`/`RELEASE_LOCK()`, for
 * serializing a critical section across concurrent PHP requests/processes —
 * used where {@see FixedWindowCounter}'s `wp_cache_incr()`-or-transient
 * approach isn't enough because the section needs real correctness (not an
 * approximate count) and a persistent object cache isn't guaranteed to be
 * configured: most WP installs have none, so `wp_cache_add()`'s atomicity
 * only holds within one PHP-FPM/Apache worker, not across the concurrent
 * ones a public endpoint can land on.
 *
 * `GET_LOCK()` names are visible **server-wide**, not scoped to the current
 * database — two unrelated WP installs sharing one MySQL server would
 * collide on an identical `$name`. Every entry point therefore folds in the
 * database name (`DB_NAME`) and the table prefix before hashing — the prefix
 * alone left two installs on the default `wp_` sharing every lock — so callers
 * only need a name that's unique *within* their own install. Pick between the entry points by what the
 * guarded state is scoped to: {@see self::with()} for per-blog state,
 * {@see self::with_network()} for anything a whole network shares, and
 * {@see self::attempt_network()} for the same network lock where the caller has
 * to tell a busy lock from a database that cannot take one.
 *
 * **Requires MySQL 5.7+ / MariaDB 10.3+.** Several call paths hold two or more
 * *different*-named locks on the same connection simultaneously —
 * `WebhookService::process_locked()`'s `webhook_seq_<event_type>` lock wraps
 * a call into `DomainState::apply_ns_synced()`, which takes its own
 * `domain_state` lock and, through `DomainState::store()`, the network-wide
 * `edge_coverage` lock of `Access\EdgeCoverage::apply()` inside that — three
 * deep, and the deepest path there is — and, after it, the same delivery takes
 * `edge_coverage` again, directly, for the other blogs of the network; `EdgeCoverageBackfill` reaches the same
 * innermost lock from `NetworkJobGuard::run_once()`'s
 * `network_job.edge_index_backfill`; `Upgrader`'s network-upgrade lock wraps the
 * `NetworkOptions::claim()` locks of the markers it stamps; and
 * `WafLocalMirror::sync()`'s `waf_mirror` lock is taken inside
 * `WafHandoverService`'s `waf_handover` lock (a move that completes, a finish, a
 * settings choice) and inside `NetworkJobGuard::run_once()`'s `network_job.waf_mirror`; and
 * `MessageSender::run()`'s `message_sender` lock wraps `PasswordResetGate::email_link()`'s
 * per-account `password_reset_mail_<id>` lock; and `SettingsTransfer::import()`'s
 * `settings_import` lock wraps every lock the settings and WAF routes it calls take; and
 * `SecurityHeadersService::restore_defaults()`'s `security_headers` lock wraps the
 * `NetworkOptions::claim()` lock of the option it seeds again; and
 * `RequestLogsPurger::run()`'s `request_logs_retention` lock wraps
 * `NetworkJobGuard::run_once()`'s `network_job.request_logs_nightly`, inside which CSP
 * learning mode's retention (`CspLearningService::purge_expired()`) takes the
 * `security_headers` lock through `SecurityHeadersService::change_learning( …, false )`
 * — three deep, the last one without waiting.
 * Keep this list current:
 * it is the whole justification for the version floor below, so a new nesting that
 * goes unlisted is a requirement nobody can re-derive. Before 5.7, MySQL supported only one `GET_LOCK()` per
 * connection: acquiring a second silently released the first, which would
 * silently defeat the outer lock's serialization for exactly the requests it
 * exists to serialize. This is documented as a plugin requirement in
 * `readme.txt` ("Database requirements") rather than enforced here — there's
 * no cheap, reliable way to detect it from PHP short of parsing
 * `SELECT VERSION()`, and a false positive would break installs on a
 * perfectly capable server.
 */
class NamedLock {

	/**
	 * Runs `$callback` while holding an exclusive named lock, waiting up to
	 * `$timeout_seconds` to acquire it. Returns `null` (without running
	 * `$callback`) if the lock couldn't be acquired in time — the caller
	 * decides what "couldn't serialize" means for it (e.g. ask the sender to
	 * retry later instead of risking two callers running concurrently).
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T|null
	 */
	public static function with( string $name, int $timeout_seconds, callable $callback ) {
		global $wpdb;

		return self::run( self::database() . '.' . $wpdb->prefix . '.' . $name, $timeout_seconds, $callback );
	}

	/**
	 * Same as {@see self::with()}, but keyed **network-wide** instead of per blog.
	 *
	 * `with()` folds in `$wpdb->prefix`, which on multisite is the *current blog's*
	 * prefix (`base_prefix . $blog_id . '_'` for anything but blog 1) — so blog 1 and
	 * blog 7 compute two different `GET_LOCK()` names and never block each other. That
	 * is right for per-blog state ({@see \Durabl\Plugin\Access\DomainState},
	 * {@see \Durabl\Plugin\Service\WebhookService}) and wrong for a critical
	 * section guarding something the whole network shares — the `sitemeta` copy-up in
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator}, the one-shot
	 * loopback-secret rotation in {@see \Durabl\Plugin\Lifecycle\Upgrader} — where
	 * concurrent requests *from different blogs* are exactly what the lock exists to
	 * serialise, and a per-blog name makes it a no-op.
	 *
	 * Folds in the database name, `$wpdb->base_prefix` and the network id instead: one name per network,
	 * still distinct per install (and per network on a multi-network install) so the
	 * server-wide `GET_LOCK()` namespace stays collision-free.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T|null
	 */
	public static function with_network( string $name, int $timeout_seconds, callable $callback ) {
		return self::run( self::network_name( $name ), $timeout_seconds, $callback );
	}

	/**
	 * Same lock as {@see self::with_network()}, but tells the two reasons it would answer
	 * `null` apart: {@see LockAttempt::busy()} when `GET_LOCK()` answered 0 (another
	 * session held the lock for the whole wait), {@see LockAttempt::unsupported()} when it
	 * answered NULL (the database cannot take advisory locks, or the query failed).
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return LockAttempt<T>
	 */
	public static function attempt_network( string $name, int $timeout_seconds, callable $callback ): LockAttempt {
		$lock_name = md5( self::network_name( $name ) );
		$status    = self::acquire( $lock_name, $timeout_seconds );

		if ( LockAttempt::ACQUIRED !== $status ) {
			return new LockAttempt( $status );
		}

		return new LockAttempt( LockAttempt::ACQUIRED, self::run_held( $lock_name, $callback ) );
	}

	/**
	 * Whether another session holds the network-wide lock `$name` right now.
	 *
	 * `false` means either that nobody holds it or that the server cannot answer at all.
	 * Probed after a refused {@see self::with_network()}, it misreads a holder that has
	 * just released as no lock support; {@see self::attempt_network()} tells busy from
	 * unsupported by `GET_LOCK()`'s own answer instead.
	 */
	public static function held_network( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- IS_USED_LOCK() probes a session-scoped mutex, not a cacheable data read.
		$holder = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', md5( self::network_name( $name ) ) ) );

		return null !== $holder && (int) $holder > 0;
	}

	/** The scoped name {@see self::with_network()} and {@see self::attempt_network()} lock and {@see self::held_network()} probes. */
	private static function network_name( string $name ): string {
		global $wpdb;

		return self::database() . '.' . $wpdb->base_prefix . '.network-' . get_current_network_id() . '.' . $name;
	}

	/**
	 * The hashed `GET_LOCK()` name for `$name` scoped to the whole installation — one
	 * database and table prefix, every network of it — for a caller that takes the lock
	 * itself (the file installers, whose files are shared by every network).
	 */
	public static function installation_name( string $name ): string {
		global $wpdb;

		return md5( self::database() . '.' . $wpdb->base_prefix . '.installation.' . $name );
	}

	private static function database(): string {
		return defined( 'DB_NAME' ) ? (string) DB_NAME : '';
	}

	/**
	 * Shared body of {@see self::with()} and {@see self::with_network()}: everything
	 * except how the caller-supplied name gets scoped.
	 *
	 * @template T
	 * @param string        $scoped_name Already carries the install/network scope.
	 * @param callable(): T $callback
	 * @return T|null
	 */
	private static function run( string $scoped_name, int $timeout_seconds, callable $callback ) {
		// MySQL lock names are capped at 64 bytes; hash so any caller-supplied
		// name (plus the scope folded in above) is always safely within that,
		// regardless of length.
		$lock_name = md5( $scoped_name );

		if ( LockAttempt::ACQUIRED !== self::acquire( $lock_name, $timeout_seconds ) ) {
			return null;
		}

		return self::run_held( $lock_name, $callback );
	}

	/**
	 * Takes the hashed lock `$lock_name`, waiting up to `$timeout_seconds`.
	 *
	 * @return string {@see LockAttempt::ACQUIRED}, {@see LockAttempt::BUSY} or {@see LockAttempt::UNSUPPORTED}.
	 */
	private static function acquire( string $lock_name, int $timeout_seconds ): string {
		global $wpdb;

		// MySQL treats a negative GET_LOCK() timeout as "wait forever" — a foot-gun
		// for any future caller passing a computed/negative value; clamp to 0
		// (fail-fast, no wait) instead of ever blocking a request indefinitely.
		$timeout_seconds = max( 0, $timeout_seconds );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- GET_LOCK() is a session-scoped mutex primitive, not a cacheable data read.
		$answer = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, $timeout_seconds ) );

		// NULL is an error or a server without advisory locks; 0 is a timeout.
		if ( null === $answer ) {
			return LockAttempt::UNSUPPORTED;
		}

		return 1 === (int) $answer ? LockAttempt::ACQUIRED : LockAttempt::BUSY;
	}

	/**
	 * Runs `$callback` under the lock already taken, then releases it.
	 *
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private static function run_held( string $lock_name, callable $callback ) {
		global $wpdb;

		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- RELEASE_LOCK() is a mutex release, not a cacheable data read.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}
}
