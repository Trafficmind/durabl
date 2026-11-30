<?php
namespace Durabl\Plugin\Installer;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\LicenseService;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Template for installers that download and refresh file assets kept in
 * private storage. The base class owns the full lifecycle:
 *
 *   - schedule()/unschedule() book an immediately-due single-shot install and a daily
 *     refresh on the subclass cron hooks (called on activation/deactivation).
 *   - on_cron() is the cron callback registered by register_hooks(); it
 *     runs run_install(), which also reports the outcome to direct callers.
 *     It short-circuits when every snapshot is present on disk AND younger
 *     than REFRESH_AFTER, so the daily tick is a cheap mtime check.
 *   - install() wraps the subclass do_install() in the optional MySQL
 *     GET_LOCK, ensures the storage directory and sweeps orphaned
 *     `.partial` files, so concurrent installs (e.g. the activation
 *     single-event firing in the same minute as the daily-refresh tick)
 *     cannot race on publish. The loser of the lock just bails.
 *   - Publishing goes through write_atomic()/publish_atomic(): bytes land
 *     in a random-suffix `.partial` file that is atomically renamed over
 *     the live target, so a concurrent reader never sees a half-written file.
 *   - Failures go through log_error(), which only logs — these are
 *     background refreshes an admin cannot act on, so nothing is
 *     surfaced in wp-admin. A bounded retry chain runs after 1 minute and
 *     then 5 minutes; credential-backed installers do not retry until the
 *     installation is connected.
 *
 * Every concrete installer must override:
 *   LABEL             — human-readable prefix for log messages.
 *   DIRECTORY         — directory name under PrivateStorage::root().
 *   CRON_INSTALL_HOOK — single-shot install hook booked by schedule().
 *   CRON_REFRESH_HOOK — daily refresh hook booked by schedule().
 *   REFRESH_AFTER     — freshness window in seconds for run_install()
 *                       (or override refresh_after() when it varies).
 * and implement snapshot_paths() + do_install(). Optionally:
 *   INSTALL_LOCK_NAME — lock name serialising install(), scoped to the installation
 *                       by NamedLock::installation_name();
 *                       null disables locking.
 */
abstract class AbstractScheduledFileInstaller {

	protected const LABEL     = '';
	protected const DIRECTORY = '';

	public const CRON_INSTALL_HOOK = '';
	public const CRON_REFRESH_HOOK = '';

	protected const REFRESH_AFTER     = 0;
	protected const INSTALL_LOCK_NAME = null;
	private const RETRY_DELAYS        = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS );

	/**
	 * Set to true in subclasses that require platform credentials to install.
	 * When true, the installer replaces its pending one-shot event on
	 * {@see LicenseService::LICENSE_ACTIVATED_HOOK}. Replacing (rather than merely
	 * checking for an existing event) closes the race where the activation-time
	 * event is already being consumed by a credential-less cron worker while the
	 * credential is saved in a concurrent request.
	 */
	protected const REQUIRES_CREDENTIALS = false;

	/**
	 * Absolute paths of every file this installer maintains. The asset
	 * counts as installed only when all of them exist non-empty, and as
	 * fresh only when all of them are younger than REFRESH_AFTER.
	 *
	 * @return string[]
	 */
	abstract protected static function snapshot_paths(): array;

	/**
	 * Downloads and publishes the asset. Runs with the install lock held,
	 * the storage directory ensured writable and orphaned partials swept —
	 * install() owns that plumbing.
	 */
	abstract protected static function do_install(): bool;

	public static function register_hooks(): void {
		add_action( static::CRON_INSTALL_HOOK, array( static::class, 'on_cron' ), 10, 1 );
		add_action( static::CRON_REFRESH_HOOK, array( static::class, 'on_cron' ), 10, 1 );
		if ( static::REQUIRES_CREDENTIALS ) {
			add_action( LicenseService::LICENSE_ACTIVATED_HOOK, array( static::class, 'schedule_install_now' ) );
		}
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( static::CRON_INSTALL_HOOK ) ) {
			wp_schedule_single_event( time(), static::CRON_INSTALL_HOOK );
		}
		if ( false === wp_next_scheduled( static::CRON_REFRESH_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', static::CRON_REFRESH_HOOK );
		}
	}

	/**
	 * Replace any pending one-shot with an event that is due now.
	 *
	 * Runtime prerequisites may become available after the activation event was
	 * booked (installation credentials, GeoIP consent, an enabled scan engine).
	 * Clearing first is intentional: WordPress otherwise rejects same-hook events
	 * inside its ten-minute duplicate window, and an old event may concurrently be
	 * running with the previous prerequisites.
	 *
	 * The download remains asynchronous. WP-Cron will execute the due event on its
	 * next spawn; sites with disabled or traffic-driven cron still depend on their
	 * configured cron runner.
	 */
	public static function schedule_install_now(): void {
		Cron::unschedule_hook( static::CRON_INSTALL_HOOK );
		wp_schedule_single_event( time(), static::CRON_INSTALL_HOOK );
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( static::CRON_INSTALL_HOOK );
		Cron::unschedule_hook( static::CRON_REFRESH_HOOK );
	}

	/**
	 * The action callback of both cron hooks. It returns nothing because WordPress
	 * discards an action callback's return value; {@see static::run_install()} reports it.
	 *
	 * @param int $attempt The retry number carried as the cron argument; 0 on the first run.
	 */
	public static function on_cron( int $attempt = 0 ): void {
		static::run_install( $attempt );
	}

	/**
	 * Cron entry point. Skips network I/O while the on-disk asset is fresh.
	 */
	public static function run_install( int $attempt = 0 ): bool {
		if ( static::is_installed() && static::is_fresh() ) {
			return true;
		}

		$installed = static::install();
		if ( ! $installed ) {
			self::schedule_retry( $attempt );
		}

		return $installed;
	}

	/**
	 * Schedule the next bounded retry after a failed install/refresh.
	 *
	 * The attempt number is carried as the cron argument, so no persistent retry
	 * state is needed and a successful later run naturally ends the chain.
	 */
	private static function schedule_retry( int $attempt ): void {
		if ( ! static::retry_allowed() || ! isset( self::RETRY_DELAYS[ $attempt ] ) ) {
			return;
		}

		$next_attempt = $attempt + 1;
		$args         = array( $next_attempt );
		if ( false !== wp_next_scheduled( static::CRON_INSTALL_HOOK, $args ) ) {
			return;
		}

		wp_schedule_single_event(
			time() + self::RETRY_DELAYS[ $attempt ],
			static::CRON_INSTALL_HOOK,
			$args
		);
	}

	/** Do not poll authenticated endpoints before an installation token exists. */
	protected static function retry_allowed(): bool {
		return ! static::REQUIRES_CREDENTIALS || AccessGate::connected();
	}

	/**
	 * Synchronous install/refresh. Idempotent: safe to call repeatedly.
	 */
	public static function install(): bool {
		if ( ! static::acquire_install_lock() ) {
			Logger::log_info( static::LABEL . ': install skipped — another worker holds the lock.' );
			return false;
		}

		try {
			if ( ! static::ensure_directory() ) {
				static::log_error(
					'directory not writable.',
					array( 'directory' => static::directory_path() )
				);
				return false;
			}

			static::sweep_orphan_partials();

			return static::do_install();
		} finally {
			static::release_install_lock();
		}
	}

	public static function is_installed(): bool {
		foreach ( static::snapshot_paths() as $path ) {
			if ( ! is_file( $path ) || filesize( $path ) <= 0 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Removes only this installer's own {@see snapshot_paths()} files. Not
	 * `directory_path()`'s whole tree: DIRECTORY may be shared with a sibling
	 * installer (GeoIP country + ASN both live under `geoip/`), and deleting the
	 * tree would take the sibling's database and orphan its stored validator with
	 * it. A `purge()` implementation calls this rather than
	 * `PrivateStorage::delete_tree()`.
	 */
	protected static function delete_snapshot_files(): void {
		foreach ( static::snapshot_paths() as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $path );
		}
	}

	protected static function is_fresh(): bool {
		return static::are_paths_fresh( static::snapshot_paths() );
	}

	protected static function directory_path(): string {
		return PrivateStorage::root() . '/' . static::DIRECTORY;
	}

	protected static function ensure_directory(): bool {
		$dir = PrivateStorage::ensure_dir( static::DIRECTORY );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
		return is_dir( $dir ) && is_writable( $dir );
	}

	/**
	 * Freshness window in seconds. REFRESH_AFTER by default; an installer whose
	 * window depends on runtime state (the plan) overrides this instead.
	 */
	protected static function refresh_after(): int {
		return static::REFRESH_AFTER;
	}

	protected static function is_path_fresh( string $path ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mtime = @filemtime( $path );
		if ( false === $mtime ) {
			return false;
		}
		return ( time() - $mtime ) < static::refresh_after();
	}

	/**
	 * Checks whether all paths are within the configured freshness window.
	 *
	 * @param string[] $paths
	 */
	protected static function are_paths_fresh( array $paths ): bool {
		foreach ( $paths as $path ) {
			if ( ! static::is_path_fresh( $path ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Removes stale `.partial` files left behind by interrupted installs.
	 */
	protected static function sweep_orphan_partials(): void {
		$matches = glob( static::directory_path() . '/*.partial' );
		if ( false === $matches || empty( $matches ) ) {
			return;
		}

		$cutoff = time() - HOUR_IN_SECONDS;
		foreach ( $matches as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mtime = @filemtime( $path );
			if ( false === $mtime || $mtime >= $cutoff ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $path );
		}
	}

	/**
	 * Random-suffix partial path next to the target. The suffix keeps two
	 * concurrent writers from interleaving into the same partial file.
	 */
	protected static function partial_path( string $target ): string {
		return $target . '.' . wp_generate_password( 8, false ) . '.partial';
	}

	/**
	 * Writes bytes to a fresh random partial next to the target. Returns the
	 * partial path on success, or null after logging and removing it on
	 * failure. Callers that must validate the bytes before going live write
	 * here first, then call publish_atomic() once the partial checks out.
	 *
	 * @param array<string,mixed> $context
	 */
	protected static function write_partial( string $target, string $bytes, array $context = array() ): ?string {
		$partial = static::partial_path( $target );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		$written = @file_put_contents( $partial, $bytes );
		if ( false === $written || strlen( $bytes ) !== $written ) {
			static::log_error(
				'failed to write partial file.',
				array_merge(
					$context,
					array(
						'partial' => $partial,
						'written' => $written,
					)
				)
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $partial );
			return null;
		}

		return $partial;
	}

	/**
	 * Writes bytes to a random partial file and atomically renames it over
	 * the target. Returns false after logging and removing the partial.
	 *
	 * @param array<string,mixed> $context
	 */
	protected static function write_atomic( string $target, string $bytes, array $context = array() ): bool {
		$partial = static::write_partial( $target, $bytes, $context );
		if ( null === $partial ) {
			return false;
		}

		return static::publish_atomic( $partial, $target, $context );
	}

	/**
	 * Atomically renames a fully-written partial over the live target so a
	 * concurrent reader never sees a half-written file. Returns false after
	 * logging and removing the partial.
	 *
	 * @param array<string,mixed> $context
	 */
	protected static function publish_atomic( string $partial, string $target, array $context = array() ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! @rename( $partial, $target ) ) {
			static::log_error(
				'failed to publish snapshot.',
				array_merge(
					$context,
					array(
						'partial' => $partial,
						'target'  => $target,
					)
				)
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $partial );
			return false;
		}

		return true;
	}

	protected static function acquire_install_lock(): bool {
		$lock_name = static::INSTALL_LOCK_NAME;
		if ( null === $lock_name ) {
			return true;
		}

		/** @var \wpdb $wpdb */
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return true;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', NamedLock::installation_name( $lock_name ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		return '1' === (string) $result;
	}

	protected static function release_install_lock(): void {
		$lock_name = static::INSTALL_LOCK_NAME;
		if ( null === $lock_name ) {
			return;
		}

		/** @var \wpdb $wpdb */
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$sql = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', NamedLock::installation_name( $lock_name ) );
		if ( null !== $sql ) {
			$wpdb->query( $sql );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Records an installer failure in logs. The message is automatically
	 * prefixed with LABEL — callers pass only the failure description.
	 * These are unattended background refreshes an admin cannot act on,
	 * so failures are logged only, never surfaced in wp-admin.
	 *
	 * @param array<string,mixed> $context
	 */
	protected static function log_error( string $message, array $context = array() ): void {
		Logger::log_warning( static::LABEL . ': ' . $message, $context );
	}
}
