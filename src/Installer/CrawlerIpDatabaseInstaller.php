<?php
namespace Durabl\Plugin\Installer;

use Durabl\Plugin\Vendor\MaxMind\Db\Reader;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\CrawlerIpsConnection;
use Durabl\Plugin\Lifecycle\SetupConsent;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads and refreshes the platform's crawler IP ranges (TM-2942): the MMDB
 * the edge verifies a crawler's claimed identity against, so the local path —
 * an unbound site, or a bound host the edge does not serve — can do the same.
 * The ranges are the vendors' own published lists, served over a public route,
 * so the file installs without an installation token and without consent: the
 * download sends no visitor data, and a lookup adds none to the logs.
 *
 * Two parts, fetched in one run. The database comes with a conditional
 * (If-Modified-Since) request and is validated before publishing, like the
 * GeoIP one. The codes it holds ranges for — which a MaxMind reader cannot
 * list — come after it, with the database's build epoch, and a new file is
 * published only once codes of its own epoch are in hand, so an answer from
 * the other side of a panel update never orphans the installed pair. They are
 * stored in a network option ({@see self::OPTION_CODES}): the file is shared by every blog,
 * and so is the answer to which crawlers it can verify. A verifier trusts the
 * pair only while the two epochs agree.
 *
 * Nothing is downloaded before the first-run setup screen is accepted
 * ({@see SetupConsent}): the events stay booked on every blog, the run declines
 * without a retry, and the acceptance books an install that is due at once.
 */
class CrawlerIpDatabaseInstaller extends AbstractScheduledFileInstaller {

	public const DIRECTORY     = 'crawler-ips';
	public const FILENAME      = 'crawler-ips.mmdb';
	public const DATABASE_TYPE = 'ai_crawler_ips';

	public const CRON_INSTALL_HOOK = DURABL_PREFIX . 'install_crawler_ips';
	public const CRON_REFRESH_HOOK = DURABL_PREFIX . 'refresh_crawler_ips';

	/**
	 * `{build_epoch: int, codes: string[]}` — network-scoped, born so: nothing
	 * to copy up, outside `NetworkOptionsMigrator::keys()` and the prime, since
	 * only a crawler request reads it.
	 */
	public const OPTION_CODES = DURABL_PREFIX . 'crawler_ips_codes';

	protected const LABEL             = 'Crawler IPs';
	protected const REFRESH_AFTER     = 23 * HOUR_IN_SECONDS;
	protected const INSTALL_LOCK_NAME = DURABL_PREFIX . 'crawler_ips_install';

	// `Last-Modified` of the installed database, for the next `If-Modified-Since`.
	private const OPTION_LAST_MODIFIED = DURABL_PREFIX . 'crawler_ips_last_modified';

	// More codes than any catalogue holds, and the shape of one.
	private const MAX_CODES    = 1000;
	private const CODE_PATTERN = '/^[a-z0-9_]{1,64}$/';

	/**
	 * Declines before the first-run setup screen is accepted, ahead of the lock, the
	 * storage directory and the freshness check, so a run booked before it creates
	 * nothing and books no retry. {@see SetupConsent::start_deferred_jobs()} books the
	 * install once it is accepted.
	 */
	public static function run_install( int $attempt = 0 ): bool {
		if ( SetupConsent::pending() ) {
			Logger::log_info( static::LABEL . ': install skipped — the first-run setup has not been accepted.' );
			return false;
		}

		return parent::run_install( $attempt );
	}

	public static function database_path(): string {
		return static::directory_path() . '/' . self::FILENAME;
	}

	protected static function snapshot_paths(): array {
		return array( static::database_path() );
	}

	/**
	 * Fresh only while the stored codes describe the installed database. A run
	 * that published the file but could not persist its codes must not be cut
	 * short by the file's mtime alone: the retries and the next tick fetch again
	 * until the two build epochs agree.
	 */
	protected static function is_fresh(): bool {
		if ( ! parent::is_fresh() ) {
			return false;
		}

		$listed = NetworkOptions::get( self::OPTION_CODES, array() );

		return is_array( $listed ) && isset( $listed['build_epoch'] )
			&& static::build_epoch_of( static::database_path() ) === (int) $listed['build_epoch'];
	}

	protected static function do_install(): bool {
		$connection = static::connection();
		$target     = static::database_path();

		$download = self::download( $connection );
		if ( null === $download ) {
			return false;
		}

		// The codes are checked against the file about to be live — the
		// downloaded one before it replaces anything — so an answer that cannot
		// describe it leaves the installed pair whole instead of orphaning its codes.
		$candidate = '' === $download['partial'] ? $target : $download['partial'];
		$listed    = self::fetch_codes( $connection, static::build_epoch_of( $candidate ) );
		if ( null === $listed ) {
			if ( '' !== $download['partial'] ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
				@unlink( $download['partial'] );
			}
			self::expire( $target );
			return false;
		}

		if ( '' !== $download['partial'] ) {
			if ( ! static::publish_atomic( $download['partial'], $target ) ) {
				return false;
			}
			if ( '' === $download['last_modified'] ) {
				delete_option( self::OPTION_LAST_MODIFIED );
			} else {
				update_option( self::OPTION_LAST_MODIFIED, $download['last_modified'], false );
			}
		}

		if ( ! self::store_codes( $listed ) ) {
			self::expire( $target );
			return false;
		}

		return true;
	}

	/** The panel connection; a seam so tests can answer without HTTP. */
	protected static function connection(): CrawlerIpsConnection {
		return new CrawlerIpsConnection( new ApiClient() );
	}

	/**
	 * Fetch the database without publishing it: a validated `.partial` with the
	 * `Last-Modified` to store once it is live, `partial: ''` for a 304 that keeps
	 * the installed file, or null on a transport or validation failure — the live
	 * file is never touched here.
	 *
	 * @return array{partial: string, last_modified: string}|null
	 */
	private static function download( CrawlerIpsConnection $connection ): ?array {
		$target = self::database_path();

		// No usable local file → unconditional request.
		if ( ! static::is_installed() ) {
			delete_option( self::OPTION_LAST_MODIFIED );
		}

		try {
			$result = $connection->download_database( self::stored_last_modified() );
		} catch ( \Throwable $e ) {
			self::log_error( 'database download failed (' . get_class( $e ) . ').' );
			return null;
		}

		if ( null === $result['body'] ) {
			if ( ! static::is_installed() ) {
				self::log_error( 'upstream returned 304 but no usable local database exists.' );
				return null;
			}
			// Restart the freshness window so the next tick doesn't re-fetch.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors.Discouraged
			@touch( $target );
			return array(
				'partial'       => '',
				'last_modified' => '',
			);
		}

		$partial = static::write_partial( $target, $result['body'], array( 'target' => $target ) );
		if ( null === $partial ) {
			return null;
		}

		if ( null === static::build_epoch_of( $partial ) ) {
			self::log_error( 'downloaded file is not a crawler IP database.', array( 'target' => $target ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $partial );
			return null;
		}

		return array(
			'partial'       => $partial,
			'last_modified' => (string) $result['last_modified'],
		);
	}

	/**
	 * Fetch the verified codes and validate them against $epoch, the build
	 * epoch of the database they are to describe. An answer of the wrong shape
	 * or epoch is null, which fails the run so it is retried.
	 *
	 * @return array{build_epoch: int, codes: string[]}|null
	 */
	private static function fetch_codes( CrawlerIpsConnection $connection, ?int $epoch ): ?array {
		try {
			$answer = $connection->get_verified_codes();
		} catch ( \Throwable $e ) {
			self::log_error( 'verified codes request failed (' . get_class( $e ) . ').' );
			return null;
		}

		$answer_epoch = $answer['build_epoch'] ?? null;
		$codes        = $answer['codes'] ?? null;
		if ( ! is_int( $answer_epoch ) || $answer_epoch <= 0 || ! is_array( $codes ) || count( $codes ) > self::MAX_CODES ) {
			self::log_error( 'verified codes answer has an unexpected shape.' );
			return null;
		}
		foreach ( $codes as $code ) {
			if ( ! is_string( $code ) || 1 !== preg_match( self::CODE_PATTERN, $code ) ) {
				self::log_error( 'verified codes answer holds an invalid code.' );
				return null;
			}
		}

		if ( $epoch !== $answer_epoch ) {
			self::log_error( 'verified codes build epoch does not match the database.' );
			return null;
		}

		return array(
			'build_epoch' => $answer_epoch,
			'codes'       => array_values( array_unique( $codes ) ),
		);
	}

	/**
	 * Store the codes; a write succeeds only when a read confirms the stored pair.
	 *
	 * @param array{build_epoch: int, codes: string[]} $listed
	 */
	private static function store_codes( array $listed ): bool {
		NetworkOptions::update( self::OPTION_CODES, $listed, false );
		if ( NetworkOptions::get( self::OPTION_CODES ) !== $listed ) {
			self::log_error( 'verified codes could not be persisted.' );
			return false;
		}

		return true;
	}

	/**
	 * Age the installed file past the freshness window, so a run that failed on
	 * the codes is retried instead of being cut short by the file's mtime alone.
	 */
	private static function expire( string $target ): void {
		if ( ! is_file( $target ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors.Discouraged
		@touch( $target, time() - static::refresh_after() );
		clearstatcache( true, $target );
	}

	/**
	 * The database's build epoch, or null when the file is not a readable
	 * crawler IP database. Protected so tests can exercise the publish flow
	 * without a real MMDB fixture.
	 */
	protected static function build_epoch_of( string $path ): ?int {
		// \Throwable so a parser \Error can't fatal the cron tick.
		try {
			$reader   = new Reader( $path );
			$metadata = $reader->metadata();
			$reader->close();
		} catch ( \Throwable $e ) {
			return null;
		}

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MaxMind's own metadata properties.
		return self::DATABASE_TYPE === $metadata->databaseType ? (int) $metadata->buildEpoch : null;
	}

	private static function stored_last_modified(): ?string {
		$value = (string) get_option( self::OPTION_LAST_MODIFIED, '' );
		return '' !== $value ? $value : null;
	}
}
