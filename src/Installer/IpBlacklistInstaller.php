<?php
namespace Durabl\Plugin\Installer;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\BlocklistConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\BlacklistCacheRepository;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Tools\Ip\BlacklistChecker;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;
use Durabl\Plugin\Waf\IpBlacklist\IpBlacklistFirewall;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads and refreshes the IPv4 / IPv6 blacklist snapshots from the
 * Trafficmind blacklist service.
 *
 * The cron/lock/atomic-publish lifecycle lives in the base class; this
 * subclass downloads the snapshot pair via BlocklistConnection and keeps
 * the dependent caches honest after a publish.
 *
 * Storage: PrivateStorage::root() . '/blacklist_ip/{ipv4,ipv6}.bin'. The
 * root .htaccess put down by PrivateStorage prevents direct HTTP access.
 *
 * Gated on the layer's own switch ({@see IpBlacklistFirewall::is_enabled()}: the
 * IP blacklist consent and a credential — the account's token, or without an
 * account the restricted key whose registration {@see IpBlacklistRegistration}
 * schedules): a
 * snapshot the layer does not read is never fetched. The credential is chosen by
 * {@see BlocklistConnection::ip_blacklist_client()}. The panel serves it once a
 * day with the `threat_intel_daily` capability and once in 30 days without it,
 * which {@see self::refresh_after()} follows.
 *
 * The consent drives the jobs ({@see self::on_consent_granted()},
 * {@see self::on_consent_revoked()}), and a run re-reads it before each further
 * request and before it publishes, so a consent withdrawn while a download is in
 * flight stops the run at its next stage. Withdrawing it keeps the files on disk
 * for a later re-enable; nothing reads or refreshes them meanwhile.
 */
class IpBlacklistInstaller extends AbstractScheduledFileInstaller {

	public const DIRECTORY   = 'blacklist_ip';
	public const FILENAME_V4 = 'ipv4.bin';
	public const FILENAME_V6 = 'ipv6.bin';

	public const CRON_INSTALL_HOOK = DURABL_PREFIX . 'install_blacklist_ip';
	public const CRON_REFRESH_HOOK = DURABL_PREFIX . 'refresh_blacklist_ip';

	protected const LABEL                = 'IP blacklist';
	protected const REQUIRES_CREDENTIALS = true;

	// Slightly under 24h so the daily cron tick never finds the file "still fresh"
	// and skips the refresh because of a few seconds of clock drift. This is the
	// window with the `threat_intel_daily` capability; the panel serves the
	// snapshot once a day with it and once in 30 days without it.
	protected const REFRESH_AFTER     = 23 * HOUR_IN_SECONDS;
	protected const INSTALL_LOCK_NAME = DURABL_PREFIX . 'blacklist_install';

	/**
	 * Freshness window without the `threat_intel_daily` capability: exactly the
	 * panel's quota window for it, never under it. The panel also charges such a
	 * download to the account's budget, which many installations share, so a
	 * refresh must never land in the window the previous download opened. The files' mtime is taken
	 * once the first response of that download arrived ({@see self::do_install()}),
	 * after the panel opened its window, so a file this old is past the window.
	 * The daily tick before the window end books a single run at that end
	 * ({@see self::book_free_window_end()}), so the refresh is not a day late.
	 */
	public const FREE_REFRESH_AFTER = 30 * DAY_IN_SECONDS;

	/**
	 * Network-wide pause after the panel refused a download with a quota 429 (the
	 * installation's quota window is still open). Network-wide because the quota
	 * is per installation and every blog books its own daily tick; without it a
	 * network would repeat the refused pair once per blog per day. Public so
	 * {@see \Durabl\Plugin\Lifecycle\Uninstaller} can drop it by key.
	 */
	public const QUOTA_BACKOFF_TRANSIENT = DURABL_PREFIX . 'ip_blacklist_quota_backoff';

	/**
	 * The longest `Retry-After` the panel's per-minute route limiter sends. A 429
	 * asking for no more than this (or carrying no delta-seconds `Retry-After`) is
	 * the limiter, not the quota: it sets no pause, and the retry chain asks again
	 * a minute later. Read as the quota, a burst of retries would pause the daily
	 * refresh of a site with `threat_intel_daily` for the length of the pause.
	 */
	private const ROUTE_LIMIT_RETRY_AFTER = MINUTE_IN_SECONDS;

	// Lower bound on a plausible snapshot — anything smaller than this is
	// almost certainly an error envelope, empty list, or truncated transfer.
	// 16 = exactly the BLIPSNAP header (magic + version + reserved + lengths + count).
	private const MIN_SNAPSHOT_BYTES = 16;

	// Authoritative wire markers. Stays in sync with BlacklistChecker /
	// the upstream Go service's `snapshotMagic` + `snapshotVersion`.
	private const SNAPSHOT_MAGIC   = 'BLIPSNAP';
	private const SNAPSHOT_VERSION = 2;

	// Per-version Last-Modified timestamp persisted between cron ticks so
	// the next refresh can send a conditional `If-Modified-Since` header
	// and avoid re-downloading an unchanged snapshot.
	private const OPTION_LAST_MODIFIED_V4 = DURABL_PREFIX . 'blacklist_last_modified_v4';
	private const OPTION_LAST_MODIFIED_V6 = DURABL_PREFIX . 'blacklist_last_modified_v6';

	public static function register_hooks(): void {
		parent::register_hooks();
		add_action( ConsentService::CONSENT_GRANTED_HOOK, array( static::class, 'on_consent_granted' ), 10, 1 );
		add_action( ConsentService::CONSENT_REVOKED_HOOK, array( static::class, 'on_consent_revoked' ), 10, 1 );
	}

	/**
	 * The consent was granted: book a download now and re-arm the daily refresh a
	 * revocation cleared, and — with no account — schedule the registration of the
	 * restricted key ({@see IpBlacklistRegistration}). Nudges WP-Cron only when
	 * one of them can run.
	 */
	public static function on_consent_granted( string $agreement ): void {
		if ( ConsentService::AGREEMENT_IP_BLACKLIST !== $agreement ) {
			return;
		}

		static::schedule_install_now();
		static::schedule();
		// Without an account the download needs a registered key first; the
		// registration books the download itself once it lands.
		IpBlacklistRegistration::schedule_if_needed();
		if ( IpBlacklistFirewall::is_enabled() || IpBlacklistRegistration::needed() ) {
			spawn_cron();
		}
	}

	/**
	 * The consent was withdrawn: clear the download jobs and the decisions the layer
	 * wrote — the verdict cache and the `ip_blacklist` rows in `access_rules` — and
	 * keep the snapshot files for a re-enable. Manual and other automatic rules are
	 * untouched.
	 *
	 * Best-effort, and it never throws into the consent write that fired it. The
	 * cleanup is not what makes the withdrawal effective: while the consent is off,
	 * {@see \Durabl\Plugin\Waf\AccessRules\AccessRulesFirewall} ignores the
	 * `ip_blacklist` rows and the layer itself does not run, so a failed delete
	 * only leaves inert rows behind.
	 */
	public static function on_consent_revoked( string $agreement ): void {
		if ( ConsentService::AGREEMENT_IP_BLACKLIST !== $agreement ) {
			return;
		}

		static::unschedule();
		IpBlacklistRegistration::unschedule();

		try {
			static::purge_cached_decisions();
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				static::LABEL . ': could not drop the cached decisions after the consent was withdrawn; they are not enforced while it is off.',
				array( 'exception' => get_class( $e ) )
			);
		}
	}

	/**
	 * Cron entry point. Without an account the key may still need registering, and
	 * this — the daily tick included — is what books that again once the
	 * registration's own retries ran out. Before the parent's freshness
	 * short-circuit: a pair on disk is fresh for up to 30 days without the
	 * `threat_intel_daily` capability, and the layer is off until the key is
	 * registered.
	 */
	public static function run_install( int $attempt = 0 ): bool {
		IpBlacklistRegistration::schedule_if_needed();
		$installed = parent::run_install( $attempt );
		self::book_free_window_end();
		return $installed;
	}

	/**
	 * Without the `threat_intel_daily` capability, books a single install run a
	 * minute past the end of the 30-day window when that comes before the next
	 * daily refresh tick. The minute is a margin for clock drift between the site
	 * and the panel. The tick on the window's last day usually finds the pair a
	 * little younger than the window and skips it, and the next tick is a day
	 * later. With the capability the daily tick runs alone.
	 */
	private static function book_free_window_end(): void {
		if ( AccessGate::feature( FeaturesState::THREAT_INTEL_DAILY ) ) {
			return;
		}

		$updated = self::updated_at();
		if ( null === $updated ) {
			return;
		}

		$due  = $updated + static::refresh_after() + MINUTE_IN_SECONDS;
		$tick = wp_next_scheduled( static::CRON_REFRESH_HOOK );
		if ( $due <= time() || false === $tick || $due >= (int) $tick ) {
			return;
		}

		if ( false === wp_next_scheduled( static::CRON_INSTALL_HOOK ) ) {
			wp_schedule_single_event( $due, static::CRON_INSTALL_HOOK );
		}
	}

	/**
	 * Drop both snapshot files and their directory. Safe to call when
	 * nothing was ever downloaded — missing paths are silently skipped.
	 */
	public static function purge(): void {
		PrivateStorage::delete_tree( static::directory_path() );
	}

	/**
	 * Absolute path to the snapshot file for the given IP version (4 or 6).
	 * Any other value defaults to the v4 file path.
	 */
	public static function snapshot_path( int $version ): string {
		$filename = ( 6 === $version ) ? self::FILENAME_V6 : self::FILENAME_V4;
		return static::directory_path() . '/' . $filename;
	}

	protected static function snapshot_paths(): array {
		return array(
			static::snapshot_path( 4 ),
			static::snapshot_path( 6 ),
		);
	}

	/**
	 * When the list on disk was last replaced, as a Unix timestamp: the older of the
	 * pair, since the list is as fresh as its staler half. Null without a complete
	 * pair. A refresh answered 304 replaces nothing, so it does not move this.
	 */
	public static function updated_at(): ?int {
		if ( ! self::is_installed() ) {
			return null;
		}

		$oldest = null;
		foreach ( static::snapshot_paths() as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mtime = @filemtime( $path );
			if ( false === $mtime ) {
				return null;
			}
			$oldest = null === $oldest ? $mtime : min( $oldest, $mtime );
		}

		return $oldest;
	}

	/**
	 * When the next refresh can run, as a Unix timestamp. Without the
	 * `threat_intel_daily` capability a window that is still open ends at the
	 * refresh: the run is booked at its end ({@see self::book_free_window_end()}).
	 * Otherwise the end of the plan's window ({@see self::refresh_after()}) or the
	 * next booked refresh tick, whichever is later, and never in the past — a
	 * window already over waits for the tick alone. Null without a list on disk.
	 */
	public static function next_update_at(): ?int {
		$updated = self::updated_at();
		if ( null === $updated ) {
			return null;
		}

		$due = $updated + static::refresh_after();
		if ( $due > time() && ! AccessGate::feature( FeaturesState::THREAT_INTEL_DAILY ) ) {
			return $due;
		}

		$scheduled = wp_next_scheduled( static::CRON_REFRESH_HOOK );

		return max( $due, false === $scheduled ? $due : (int) $scheduled, time() );
	}

	/**
	 * Pulls both snapshots and publishes them only once BOTH arrived; returns
	 * true only when both were published. Each half is staged in a partial first, so a failed or
	 * refused half leaves the pair already on disk untouched — the layer keeps
	 * matching against it instead of losing one address family until the next
	 * window, which without the `threat_intel_daily` capability is a month away.
	 */
	protected static function do_install(): bool {
		if ( ! IpBlacklistFirewall::is_enabled() ) {
			Logger::log_info( static::LABEL . ': install skipped — the consent is not granted, or there is no account and no registered key.' );
			return false;
		}

		if ( self::quota_paused() ) {
			Logger::log_info( static::LABEL . ': install skipped — the download quota is spent; waiting for the pause to end.' );
			return false;
		}

		$client = BlocklistConnection::ip_blacklist_client();
		if ( ! $client->has_credentials() ) {
			Logger::log_info( static::LABEL . ': install skipped — no credential to download with.' );
			return false;
		}

		$connection = new BlocklistConnection( $client );

		// v6 is not asked for once v4 failed: a refused or failed half discards
		// the pair anyway, so the second request would only spend quota.
		// The consent is read again before the second request and before publishing:
		// a withdrawal during the first download stops the run there.
		// Both published files are dated once the v4 response arrived: the panel
		// opens its window when that request arrives, so the files are never
		// older than the window they opened.
		$staged    = array();
		$published = false;
		$ok        = self::stage( $connection, 4, $staged );
		$stamp     = time();
		$ok        = $ok
			&& self::still_enabled()
			&& self::stage( $connection, 6, $staged )
			&& self::still_enabled();
		if ( $ok ) {
			foreach ( $staged as $version => $partial ) {
				// publish_atomic() consumes the partial whether or not it succeeds.
				unset( $staged[ $version ] );
				if ( ! static::publish_atomic( $partial, static::snapshot_path( $version ), array( 'version' => $version ) ) ) {
					$ok = false;
					break;
				}
				$published = true;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors.Discouraged
				@touch( static::snapshot_path( $version ), $stamp );
				// The next refresh sends this as If-Modified-Since; the server's own
				// Last-Modified is always ≤ it, so an unchanged upstream answers 304.
				self::store_last_modified( $version, time() );
			}
		}
		foreach ( $staged as $partial ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $partial );
		}
		if ( $published ) {
			// A new snapshot is live — normally both; one if the second rename
			// failed. Every cached decision IpBlacklistFirewall wrote against the
			// *previous* snapshot is now stale (both the blacklist_cache
			// memoisation table and any access_rules block rows it triggered) —
			// drop them so the next request re-evaluates against the new binary
			// instead of serving a cached decision from yesterday.
			static::purge_cached_decisions();
			// Force the BlacklistChecker to drop any stale handles and
			// re-open the new inode; preloads the header into the OS
			// page cache so the next WAF request doesn't pay the cold I/O.
			static::warm_caches();
		}
		return $ok;
	}

	/**
	 * The plan decides how often the snapshot may be refreshed: daily with the
	 * daily threat intelligence capability, every 30 days without it. Read per
	 * call, so the capability granted or lost moves the next tick onto the other
	 * window.
	 */
	protected static function refresh_after(): int {
		return AccessGate::feature( FeaturesState::THREAT_INTEL_DAILY ) ? static::REFRESH_AFTER : self::FREE_REFRESH_AFTER;
	}

	/**
	 * Gate the retry chain on the same switch as do_install(). A quota refusal
	 * books none — the window it reports does not close within the chain's five
	 * minutes. A route-limiter 429 opens no pause, so the chain retries it.
	 */
	protected static function retry_allowed(): bool {
		return IpBlacklistFirewall::is_enabled() && ! self::quota_paused();
	}

	/**
	 * The `threat_intel_daily` capability was granted: its daily window is a
	 * separate quota upstream, so a pause left by a refusal without it must not
	 * hold the first download.
	 */
	public static function on_subscription_granted(): void {
		delete_site_transient( self::QUOTA_BACKOFF_TRANSIENT );
		static::schedule_install_now();
	}

	/**
	 * {@see IpBlacklistFirewall::is_enabled()} on a fresh read of the consent. A run
	 * reads the consent when it starts; a download takes up to
	 * {@see BlocklistConnection::SNAPSHOT_TIMEOUT_SECONDS}, and a withdrawal saved in
	 * another request meanwhile is invisible to this one's cached copy.
	 */
	private static function still_enabled(): bool {
		NetworkOptions::flush_cache( ConsentService::OPTION_CONSENTS );
		if ( IpBlacklistFirewall::is_enabled() ) {
			return true;
		}

		Logger::log_info( static::LABEL . ': install stopped — the consent was withdrawn during the run.' );
		return false;
	}

	private static function quota_paused(): bool {
		return false !== get_site_transient( self::QUOTA_BACKOFF_TRANSIENT );
	}

	/**
	 * The pause a 429 opens, in seconds; 0 for none. Only a `Retry-After` longer
	 * than the route limiter's ({@see self::ROUTE_LIMIT_RETRY_AFTER}) is the quota,
	 * and its pause is exactly that long — the panel refuses every download until
	 * then — capped at the 30-day window, the longest quota the panel has. A 429
	 * without one is read as the limiter: a missed quota answer costs the retry
	 * chain's two refused requests before the next daily tick, while a misread
	 * limiter answer would stop a daily refresh for the whole pause.
	 */
	private static function quota_pause_seconds( ?int $retry_after ): int {
		if ( null === $retry_after || $retry_after <= self::ROUTE_LIMIT_RETRY_AFTER ) {
			return 0;
		}
		return min( $retry_after, self::FREE_REFRESH_AFTER );
	}

	/**
	 * Fetches one snapshot into a validated partial next to its target and
	 * records it in $staged (version => partial path). A 304 stages nothing and
	 * succeeds: the file on disk is current. Returns false on any failure.
	 *
	 * @param array<int,string> $staged
	 */
	private static function stage( BlocklistConnection $connection, int $version, array &$staged ): bool {
		$target = static::snapshot_path( $version );

		// If the on-disk snapshot is missing, the stored Last-Modified stamp
		// is meaningless: a 304 here would leave us with no file on disk and
		// no way to recover until the upstream is rebuilt. Drop the stamp so
		// the request goes out unconditional.
		if ( ! file_exists( $target ) ) {
			self::clear_last_modified( $version );
		}

		$since = self::stored_last_modified( $version );

		try {
			$bytes = ( 4 === $version )
				? $connection->download_snapshot_ip_v4( $since )
				: $connection->download_snapshot_ip_v6( $since );
		} catch ( \Throwable $e ) {
			if ( $e instanceof ApiException && 429 === $e->status ) {
				// A 429 is a normal answer, not a failure: nothing to report to an
				// admin, and the message (which carries a body snippet) stays out.
				$pause = self::quota_pause_seconds( $e->retry_after );
				if ( $pause > 0 ) {
					set_site_transient( self::QUOTA_BACKOFF_TRANSIENT, time(), $pause );
				}
				Logger::log_info(
					$pause > 0
						? static::LABEL . ': download refused by the panel quota; next attempt after the pause.'
						: static::LABEL . ': download refused by the panel rate limit; the retry chain asks again.',
					array(
						'version' => $version,
						'status'  => 429,
					)
				);
				return false;
			}
			// Catch \Throwable, not just ApiException: anything bubbling out
			// of the WP HTTP stack (TypeError from a misbehaving filter, an
			// exception from a third-party http_api_curl plugin, etc.) would
			// otherwise turn this cron callback into a hard fatal.
			self::log_error(
				"v{$version}: " . get_class( $e ) . ': ' . $e->getMessage(),
				array(
					'version'   => $version,
					'exception' => get_class( $e ),
				)
			);
			return false;
		}

		// 304 Not Modified — keep the existing snapshot, treat as success
		// for this version. The other half may still need fetching.
		if ( null === $bytes ) {
			return true;
		}

		if ( ! self::looks_like_binary_snapshot( $bytes ) ) {
			self::log_error(
				sprintf(
					'v%d: upstream payload rejected as not a complete snapshot (size=%d, head=%s).',
					$version,
					strlen( $bytes ),
					bin2hex( (string) substr( $bytes, 0, 8 ) )
				),
				array(
					'version' => $version,
					'size'    => strlen( $bytes ),
					'head'    => bin2hex( (string) substr( $bytes, 0, 8 ) ),
				)
			);
			return false;
		}

		$partial = static::write_partial( $target, $bytes, array( 'version' => $version ) );
		if ( null === $partial ) {
			return false;
		}
		$staged[ $version ] = $partial;

		return true;
	}

	private static function stored_last_modified( int $version ): ?int {
		$key   = ( 6 === $version ) ? self::OPTION_LAST_MODIFIED_V6 : self::OPTION_LAST_MODIFIED_V4;
		$value = (int) get_option( $key, 0 );
		return $value > 0 ? $value : null;
	}

	private static function store_last_modified( int $version, int $timestamp ): void {
		$key = ( 6 === $version ) ? self::OPTION_LAST_MODIFIED_V6 : self::OPTION_LAST_MODIFIED_V4;
		update_option( $key, $timestamp, false );
	}

	/**
	 * Deletes the persisted Last-Modified stamp for the given version. Called
	 * when the on-disk snapshot is missing, so the next request goes out
	 * unconditional instead of being pinned to a 304 against no file.
	 */
	private static function clear_last_modified( int $version ): void {
		$key = ( 6 === $version ) ? self::OPTION_LAST_MODIFIED_V6 : self::OPTION_LAST_MODIFIED_V4;
		delete_option( $key );
	}

	/**
	 * Positive-magic guard: rejects any payload that is not a valid
	 * BLIPSNAP v2 file. Closes every class of fake 2xx responses (CDN
	 * error pages, captive portals, JSON envelopes, custom binaries of
	 * an unsupported version) before they get persisted as a snapshot.
	 *
	 * It also holds the records the header announces, by the rule
	 * {@see \Durabl\Plugin\Tools\Ip\BlacklistChecker} applies on every
	 * lookup: a body cut short arrives as a 200 (ApiClient caps a raw
	 * response at MAX_RAW_RESPONSE_BYTES, and WordPress truncates past that
	 * cap without an error), and published, it would be a file the checker
	 * refuses — the layer matching nothing, in place of the pair it replaced,
	 * for a whole quota window.
	 */
	private static function looks_like_binary_snapshot( string $bytes ): bool {
		if ( strlen( $bytes ) < self::MIN_SNAPSHOT_BYTES ) {
			return false;
		}
		if ( self::SNAPSHOT_MAGIC !== substr( $bytes, 0, 8 ) ) {
			return false;
		}
		if ( self::SNAPSHOT_VERSION !== ord( $bytes[8] ) ) {
			return false;
		}
		$prefix_length = ord( $bytes[10] );
		if ( $prefix_length <= 0 || ord( $bytes[11] ) <= 0 ) {
			return false;
		}
		$count = unpack( 'V', (string) substr( $bytes, 12, 4 ) );
		if ( false === $count || ! isset( $count[1] ) ) {
			return false;
		}
		return strlen( $bytes ) >= self::MIN_SNAPSHOT_BYTES + (int) $count[1] * $prefix_length;
	}

	/**
	 * Wipes both layers of cached blacklist decisions written against the
	 * previous snapshot: the per-IP memoisation in `durabl_blacklist_cache`
	 * AND the block rows IpBlacklistFirewall promoted into
	 * `durabl_access_rules`. Both are evaluated against the old binary,
	 * so leaving either layer in place would serve stale verdicts after the
	 * new snapshot publishes. Pulled into its own protected method so tests
	 * can override with a spy/no-op without instantiating a real $wpdb.
	 *
	 * Override point for tests.
	 *
	 * Verdicts go first: two best-effort statements, and the survivable failure is a block
	 * row with no verdict (re-evaluated on the next request), not a verdict with no row.
	 */
	protected static function purge_cached_decisions(): void {
		( new BlacklistCacheRepository() )->delete_all();
		( new AccessRulesRepository() )->delete_by_source( AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST );
	}

	/**
	 * Pre-loads BlacklistChecker's open file handles + OS page cache for
	 * the freshly published snapshot pair. Override point for tests.
	 */
	protected static function warm_caches(): void {
		BlacklistChecker::clear_cache();
		BlacklistChecker::warm_cache();
	}
}
