<?php

namespace Durabl\Plugin\Migration;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the plugin's database migrations and tracks the applied schema version.
 *
 * Pure schema concern: it knows nothing about default-option seeding or plugin
 * activation flow. The lifecycle orchestrators drive it —
 * {@see \Durabl\Plugin\Lifecycle\Activator} runs pending migrations on
 * activation (and {@see \Durabl\Plugin\Plugin} re-checks on every request),
 * {@see \Durabl\Plugin\Lifecycle\Uninstaller} rolls them back on removal.
 *
 * **One schema per network.** The tables live on `$wpdb->base_prefix`
 * ({@see \Durabl\Plugin\Model\Tables}), so the chain must run once per network
 * rather than once per blog: the version stamp is therefore a *network* option, and the
 * chain itself runs inside a network-wide {@see NamedLock}. Without the lock two blogs
 * receiving their first request at the same moment would both run the same DDL against
 * the same tables.
 *
 * **The version key is `schema_version`, not the old `db_version`.** Both the rename and
 * the guard below exist for one reason: the pre-network chain reached version 38, while
 * this one is far shorter. Reusing the key would make a pre-network install read
 * `38 >= 9` and skip every migration in silence — and on single-site
 * `get_site_option()` falls through to `get_option()`, so the stale value would be found
 * there too. A stored `db_version` is therefore read as "this database predates the
 * network schema" and blocks the chain outright; the tables are not adopted or
 * converted, because there is no released version to upgrade from.
 */
class Migrator {

	/**
	 * Whether {@see self::drop_all_tables()} ran in this request. Uninstall drops the
	 * schema, and a request that still has the plugin loaded goes on running its hooks
	 * until it ends: a write at `shutdown` would only fail against the missing table,
	 * and its failure would be logged into the private tree uninstall also removed.
	 * Writers that run at `shutdown` read {@see self::tables_dropped()} first.
	 *
	 * @var bool
	 */
	private static $tables_dropped = false;

	/**
	 * Network-scoped version of the schema this code base expects.
	 *
	 * Written with `autoload = true`, which on single-site is what keeps
	 * {@see self::maybe_upgrade_db()} free on the `init` hot path — it reads this value
	 * on every request, and a non-autoloaded row would cost a dedicated SELECT each
	 * time. On multisite the flag is ignored (`sitemeta` has no autoload column) and the
	 * key rides along in the bulk prime instead, which is why it is listed in
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}.
	 */
	public const OPTION_SCHEMA_VERSION = DURABL_PREFIX . 'schema_version';

	/**
	 * Version key of the pre-network, per-blog schema. Never written any more; its
	 * presence is the "this database predates the network schema" marker.
	 */
	public const OPTION_LEGACY_DB_VERSION = DURABL_PREFIX . 'db_version';

	/**
	 * The migration that failed last: `{version, class, message, at}`, or absent while the
	 * chain completes. The chain is retried on every request, so this is what an
	 * administrator sees ({@see \Durabl\Plugin\Plugin::upgrade_schema()},
	 * {@see \Durabl\Plugin\Admin\MigrationHealthCheck}) and what keeps the retries from
	 * logging the same failure each time. Born network-scoped, like the schema it
	 * describes; not autoloaded, since it is read only after a failed run.
	 */
	public const OPTION_FAILURE = DURABL_PREFIX . 'migration_failure';

	/** Serialises the chain across blogs of one network. */
	private const LOCK_NAME = 'schema_migrate';

	/**
	 * Maximum wait for lifecycle, CLI, cron and ordinary administrative requests.
	 */
	private const LOCK_TIMEOUT_SECONDS = 30;

	/**
	 * All registered migrations indexed by version number.
	 *
	 * The chain opens with the schema as it stands rather than its history: it was squashed
	 * to the eight `Create*` migrations below before 1.0.0 shipped. **That was a one-off.**
	 * From here on the rule in `Migration/CLAUDE.md` applies unconditionally: never edit a
	 * registered migration, always add the next number — 0009 onwards play by it, and they
	 * are `ALTER`-only because a released `CREATE TABLE` can no longer change. Three of them
	 * drop an owner column the squashed baseline created: `cdn_files` (0009), the four rule
	 * tables (0010), `scan_issues` (0011); 0012 adds a key, 0013 creates the incremental scan tables, 0014 `passkeys`, 0015 `login_attempts`, 0016 adds its `country` column, 0017 `recaptcha_scores`, 0018 adds `passkeys.rp_id`, 0019 the SHA-256 file identity columns, 0020 moves the ignore-rule and incremental-finding file fingerprints to SHA-256, 0021 withdraws a file-index completion marker set before the index carried SHA-256, 0022 rewrites stored WAF rule expressions that use a removed operator, 0023 creates minimal local Crawl Control inputs, 0024 creates independent AI referral aggregates, 0025 adds the bounded per-blog robots observation history, 0026 adds narrow request observations and historical report results, 0027 adds `scan_issues.component`, and 0028 adds `scan_file_entries.content_verdict` with the two content rule set fingerprints beside it.
	 *
	 * @return array<int, class-string>
	 */
	private static function migrations(): array {
		return array(
			1  => Migration0001CreateOwaspTables::class,
			2  => Migration0002CreateRuleTables::class,
			3  => Migration0003CreateRequestLogs::class,
			4  => Migration0004CreateMetricLogs::class,
			5  => Migration0005CreateScannerTables::class,
			6  => Migration0006CreateTrafficAggregates::class,
			7  => Migration0007CreateCdnFiles::class,
			8  => Migration0008CreateBlacklistCache::class,
			9  => Migration0009RefactorCdnFiles::class,
			10 => Migration0010DropRuleBlogIds::class,
			11 => Migration0011ScanIssuesNetworkScope::class,
			12 => Migration0012RequestLogsUserIndex::class,
			13 => Migration0013CreateIncrementalScanTables::class,
			14 => Migration0014CreatePasskeys::class,
			15 => Migration0015CreateLoginAttempts::class,
			16 => Migration0016LoginAttemptsCountry::class,
			17 => Migration0017CreateRecaptchaScores::class,
			18 => Migration0018PasskeysRpId::class,
			19 => Migration0019MalwareSha256::class,
			20 => Migration0020FileFingerprintSha256::class,
			21 => Migration0021InvalidateFileIndexRun::class,
			22 => Migration0022RewriteLegacyExpressionOperators::class,
			23 => Migration0023CreateCrawlEvents::class,
			24 => Migration0024CreateTrafficReferrals::class,
			25 => Migration0025CreateRobotsSnapshots::class,
			26 => Migration0026CreateRobotsEvents::class,
			27 => Migration0027ScanIssuesComponent::class,
			28 => Migration0028ScanFileContentVerdict::class,
			29 => Migration0029CreateActionLogs::class,
			30 => Migration0030CreatePendingMessages::class,
			31 => Migration0031ActionLogRequests::class,
			32 => Migration0032AuditLogOrigin::class,
			33 => Migration0033CreateIgnoreRules::class,
			34 => Migration0034CreateCdnRetiredObjects::class,
			35 => Migration0035DropCustomRuleLogContextHash::class,
			36 => Migration0036CreateTrafficVisitorSketches::class,
			37 => Migration0037CreateTrafficPageLoadDays::class,
			38 => Migration0038TrafficTotalsBytesByScore::class,
			39 => Migration0039CreateCdnPurgeTasks::class,
			40 => Migration0040AddCdnFileRemoteMd5::class,
			41 => Migration0041LoginAttemptCredentialFailure::class,
			42 => Migration0042AddCdnRetiredObjectAttempts::class,
			43 => Migration0043CreateScanFileBackups::class,
			44 => Migration0044AlignOwaspCatalogueWithCrs::class,
			45 => Migration0045LoginAttemptUserAgent::class,
			46 => Migration0046TrafficVisitorsBlocked::class,
			47 => Migration0047TrafficVisitorsBlockedIp::class,
			48 => Migration0048CreateCspLearning::class,
			49 => Migration0049CreateScanHistory::class,
		);
	}

	public static function db_version(): int {
		$m = self::migrations();
		return empty( $m ) ? 0 : max( array_keys( $m ) );
	}

	/** Installed schema version, network-scoped. */
	public static function installed_version(): int {
		return (int) NetworkOptions::get( self::OPTION_SCHEMA_VERSION, 0 );
	}

	/**
	 * Whether this database was created by the pre-network chain.
	 *
	 * Checked in both scopes: on single-site the two are the same row, while on a
	 * network the stale value sits in some blog's `wp_options` — the current blog's if
	 * the plugin ever ran there, and the main site's on a network that was converted
	 * from a single site. Either is enough to refuse.
	 */
	public static function has_legacy_schema(): bool {
		if ( '' !== (string) get_option( self::OPTION_LEGACY_DB_VERSION, '' ) ) {
			return true;
		}

		return is_multisite()
			&& 0 !== Network::main_site_id()
			&& '' !== (string) get_blog_option( Network::main_site_id(), self::OPTION_LEGACY_DB_VERSION, '' );
	}

	/**
	 * How to get out of {@see self::has_legacy_schema()}. Surfaced to the admin, so it
	 * names the action rather than the cause.
	 */
	public static function legacy_schema_message(): string {
		return __(
			'Durabl: this database was created by a pre-release build whose schema has been replaced. Recreate the database (development stands: make wp-fresh-single | wp-fresh-subfolder | wp-fresh-subdomain), then reactivate the plugin.',
			'durabl'
		);
	}

	/**
	 * Reverse the chain down to `$to`, one `down()` at a time.
	 *
	 * **No caller today.** Uninstall was the only one and now drops the inventory by
	 * name instead ({@see self::drop_all_tables()}): this reverses only what
	 * `schema_version` claims, and every `down()` rebuilds a table the uninstall drops
	 * on the next statement. Kept as the chain's declared inverse — the rule that a
	 * migration ships with a working `down()` is what makes a development build
	 * downgradable — not as part of teardown.
	 */
	public static function rollback( int $to = 0 ): void {
		$installed = self::installed_version();

		foreach ( array_reverse( self::migrations(), true ) as $version => $class ) {
			if ( $version > $installed || $version <= $to ) {
				continue;
			}
			try {
				$class::down();
			} catch ( \Throwable $e ) {
				Logger::log_error(
					"Migration {$version} rollback failed.",
					array(
						'class'   => $class,
						'message' => $e->getMessage(),
					)
				);
				return;
			}
			Logger::log_info( "Migration {$version} rolled back.", array( 'class' => $class ) );
			NetworkOptions::update( self::OPTION_SCHEMA_VERSION, $version - 1, true );
		}
	}

	/**
	 * Drop every table in the inventory, whatever the stored version says.
	 *
	 * How uninstall removes the schema, in place of the descending chain: that one
	 * reverses only what `schema_version` claims is installed, so a pre-network database
	 * (no `schema_version` at all), a run abandoned by a throwing `down()`, or any stamp
	 * that no longer describes the tables left them behind — and the option sweep that
	 * follows deletes the markers that described them, so the next activation runs the
	 * chain over whatever survived. The pre-network chain's final table set is a subset
	 * of {@see Tables::all()}, which is why the inventory reaches it.
	 *
	 * Names only, `IF EXISTS`, no reads: idempotent, and free of the ordering constraint
	 * a version-driven rollback carries. Installation-wide, so it is uninstall's alone —
	 * never blog deletion, where the names would resolve to the whole network's tables.
	 */
	public static function drop_all_tables(): void {
		self::$tables_dropped = true;
		Schema::drop( ...array_map( array( Tables::class, 'name' ), Tables::all() ) );
	}

	/** Whether the schema was dropped in this request; see {@see self::$tables_dropped}. */
	public static function tables_dropped(): bool {
		return self::$tables_dropped;
	}

	/** Test seam: forgets a drop, which in production lasts until the request ends. */
	public static function reset_cache(): void {
		self::$tables_dropped = false;
	}

	/**
	 * Bring the schema up to {@see self::db_version()}.
	 *
	 * Returns false without touching anything when the chain cannot run: a legacy
	 * database, or a lock another blog of the network holds. Neither is logged as a
	 * failure of a migration — the first is reported by the caller that can reach the
	 * admin ({@see \Durabl\Plugin\Lifecycle\Activator}, {@see \Durabl\Plugin\Plugin}),
	 * the second simply resolves on a later request.
	 *
	 * @param bool $activation Trusted activation context, never a request parameter.
	 */
	public static function maybe_upgrade_db( bool $activation = false ): bool {
		if ( self::installed_version() >= self::db_version() ) {
			return true;
		}

		if ( self::has_legacy_schema() ) {
			return false;
		}

		// Not "run it anyway" on a failed acquire, unlike the option copy-ups: repeating
		// an idempotent option write costs nothing, while two concurrent chains issue the
		// same DDL against the same tables.
		$upgraded = NamedLock::with_network(
			self::LOCK_NAME,
			self::lock_timeout_seconds( $activation ),
			static function (): bool {
				return self::run_pending();
			}
		);

		return true === $upgraded;
	}

	/** Select a bounded wait without delaying visitors, REST or admin-ajax requests. */
	private static function lock_timeout_seconds( bool $activation ): int {
		if ( $activation ) {
			return self::LOCK_TIMEOUT_SECONDS;
		}

		// `REST_REQUEST` is defined on `parse_request`, after `init`, so a REST call is not
		// seen here: it is no wp-admin URL and waits 0 seconds by the last branch below.
		if (
			( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'DOING_AJAX' ) && DOING_AJAX ) // @phpstan-ignore phpstanWP.wpConstant.fetch (the unfiltered flag keeps admin-ajax nonblocking when wp_doing_ajax is filtered off.)
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
		) {
			return 0;
		}

		// `is_admin()` names the URL, not the caller: `wp-admin/admin.php` fires `init`
		// before `auth_redirect()`, and `admin-post.php` serves guests too, so a guest
		// there is a visitor and does not wait.
		if (
			( defined( 'WP_CLI' ) && WP_CLI ) || Cron::doing_cron()
			|| ( function_exists( 'is_admin' ) && is_admin() && is_user_logged_in() )
		) {
			return self::LOCK_TIMEOUT_SECONDS;
		}

		return 0;
	}

	/**
	 * The chain itself, always under the lock.
	 *
	 * Re-reads the installed version: the request that waited for the lock is usually
	 * one whose own check said "pending", taken before the holder finished. `unprime()`
	 * first — the primed network-option snapshot is request-local and older than the
	 * holder's commit ({@see NetworkOptions::unprime()}).
	 */
	private static function run_pending(): bool {
		NetworkOptions::unprime( self::OPTION_SCHEMA_VERSION );

		$installed = self::installed_version();

		foreach ( self::migrations() as $version => $class ) {
			if ( $version <= $installed ) {
				continue;
			}
			try {
				$class::up();
			} catch ( \Throwable $e ) {
				self::record_failure( $version, $class, $e->getMessage() );
				return false;
			}
			Logger::log_info( "Migration {$version} applied.", array( 'class' => $class ) );
			NetworkOptions::update( self::OPTION_SCHEMA_VERSION, $version, true );
		}

		if ( null !== NetworkOptions::get( self::OPTION_FAILURE, null ) ) {
			NetworkOptions::delete( self::OPTION_FAILURE );
		}

		return true;
	}

	/**
	 * The failure on record ({@see self::OPTION_FAILURE}), or null while the chain completes.
	 *
	 * A record of a step that is no longer pending is ignored: one at or below the
	 * installed version (the schema version was fixed by hand), or above the newest
	 * migration (the plugin was downgraded). Only {@see self::run_pending()} deletes the
	 * record, and {@see self::maybe_upgrade_db()} does not reach it once nothing is pending.
	 *
	 * @return array{version: int, class: string, message: string, at: int}|null
	 */
	public static function failure(): ?array {
		$failure = NetworkOptions::get( self::OPTION_FAILURE, null );
		if ( ! is_array( $failure ) || ! isset( $failure['version'] ) ) {
			return null;
		}

		$version = (int) $failure['version'];
		if ( $version <= self::installed_version() || $version > self::db_version() ) {
			return null;
		}

		return array(
			'version' => (int) $failure['version'],
			'class'   => (string) ( $failure['class'] ?? '' ),
			'message' => (string) ( $failure['message'] ?? '' ),
			'at'      => (int) ( $failure['at'] ?? 0 ),
		);
	}

	/**
	 * Record a failed migration. Logged only when it differs from the failure already on
	 * record: the chain is retried on every request, and the same failure each time would
	 * bury everything else in the log.
	 */
	private static function record_failure( int $version, string $migration, string $message ): void {
		$previous = self::failure();
		if ( null !== $previous && $version === $previous['version'] && $message === $previous['message'] ) {
			return;
		}

		Logger::log_error(
			"Migration {$version} failed.",
			array(
				'class'   => $migration,
				'message' => $message,
			)
		);
		NetworkOptions::update(
			self::OPTION_FAILURE,
			array(
				'version' => $version,
				'class'   => $migration,
				'message' => $message,
				'at'      => time(),
			),
			false
		);
	}
}
