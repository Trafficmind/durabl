<?php
namespace Durabl\Plugin\Installer;

use Durabl\Plugin\Vendor\MaxMind\Db\Reader;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\GeoIpConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads and refreshes the platform-served DB-IP Country Lite MMDB used for
 * per-request country lookups. DB-IP Lite is CC-BY licensed and freely
 * redistributable, so the platform serves it in place of MaxMind's GeoLite2
 * (which may not be redistributed) over a public endpoint — no installation
 * token needed, so the database installs even before the site is connected,
 * once the administrator grants GeoIP country-detection consent.
 * Like the IP/domain blocklist installers, the cron/lock/atomic-publish
 * lifecycle lives in the base class; this class pulls the file via
 * GeoIpConnection with a conditional (If-Modified-Since) request and validates
 * it before publishing. The "country-lite" filename matches the DB-IP Lite edition and is
 * kept stable so upgrades don't orphan the existing file.
 */
class GeoIpDatabaseInstaller extends AbstractScheduledFileInstaller {

	public const DIRECTORY = 'geoip';
	public const FILENAME  = 'country-lite.mmdb';

	public const CRON_INSTALL_HOOK = DURABL_PREFIX . 'install_geoip';
	public const CRON_REFRESH_HOOK = DURABL_PREFIX . 'refresh_geoip';

	protected const LABEL             = 'GeoIP';
	protected const REFRESH_AFTER     = 25 * DAY_IN_SECONDS;
	protected const INSTALL_LOCK_NAME = DURABL_PREFIX . 'geoip_install';

	// `Last-Modified` of the installed database, persisted so the next refresh can
	// send `If-Modified-Since` and skip an unchanged file. The platform serves the
	// MMDB straight from disk and offers no ETag.
	private const OPTION_LAST_MODIFIED = DURABL_PREFIX . 'geoip_last_modified';

	// Pre-Last-Modified validator key, dropped on the first refresh after the
	// upgrade so it does not linger in wp_options.
	private const OPTION_LEGACY_ETAG = DURABL_PREFIX . 'geoip_etag';

	/** @var Reader|null */
	private static $reader;
	/** @var string|null */
	private static $reader_path;

	public static function register_hooks(): void {
		parent::register_hooks();
		add_action( ConsentService::CONSENT_GRANTED_HOOK, array( static::class, 'schedule_for_consent' ), 10, 1 );
		add_action( ConsentService::CONSENT_REVOKED_HOOK, array( static::class, 'unschedule_for_revoked_consent' ), 10, 1 );
	}

	/**
	 * Re-arm GeoIP maintenance and nudge WP-Cron when country detection is
	 * explicitly enabled. The spawn is best-effort; the due install event remains
	 * scheduled for the next available cron runner if loopback cannot start it.
	 */
	public static function schedule_for_consent( string $agreement ): void {
		if ( ConsentService::AGREEMENT_GEO_IP !== $agreement ) {
			return;
		}

		static::schedule_install_now();
		// A previous revoke cleared the daily refresh, so re-book it. schedule()
		// is idempotent and leaves the due-now install event above untouched.
		static::schedule();
		spawn_cron();
	}

	/**
	 * Consent withdrawn: stop the install and refresh cron while retaining the
	 * downloaded database and its validator for a future re-enable. Without consent
	 * {@see \Durabl\Plugin\Tools\Ip\GeoIpResolver} never reads the file and
	 * {@see do_install} refuses to download. {@see schedule_for_consent} re-arms
	 * both events if consent comes back.
	 */
	public static function unschedule_for_revoked_consent( string $agreement ): void {
		if ( ConsentService::AGREEMENT_GEO_IP !== $agreement ) {
			return;
		}

		static::unschedule();
	}

	/**
	 * Drop the downloaded database and its stored validator. Safe when nothing was
	 * ever installed. Removes only this file, not the shared `geoip/` directory —
	 * {@see AsnDatabaseInstaller}'s ASN database lives there too.
	 */
	public static function purge(): void {
		self::invalidate_reader();
		delete_option( self::OPTION_LAST_MODIFIED );
		delete_option( self::OPTION_LEGACY_ETAG );
		static::delete_snapshot_files();
	}

	public static function database_path(): string {
		return static::directory_path() . '/' . self::FILENAME;
	}

	protected static function snapshot_paths(): array {
		return array( static::database_path() );
	}

	/** Process-wide cached Reader for lookups; null when missing/unreadable. */
	public static function reader(): ?Reader {
		$path = self::database_path();
		if ( ! file_exists( $path ) ) {
			return null;
		}
		if ( null !== self::$reader && self::$reader_path === $path ) {
			return self::$reader;
		}
		try {
			self::$reader      = new Reader( $path );
			self::$reader_path = $path;
			return self::$reader;
		} catch ( \Exception $e ) {
			self::log_error( 'failed to open MMDB: ' . $e->getMessage() );
			return null;
		}
	}

	protected static function do_install(): bool {
		// No consent → no download; the resolver won't read the DB without it
		// (Tools\Ip\GeoIpResolver). The consent-granted hook re-runs install.
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_GEO_IP ) ) {
			Logger::log_info( static::LABEL . ': install skipped — GeoIP country detection consent is not granted.' );
			return false;
		}

		// Public endpoint — no installation token required, so the database
		// installs even on a disconnected site once consent is granted.
		return self::download( new GeoIpConnection( new ApiClient() ) );
	}

	/**
	 * Do not retry (or keep ticking the retry chain) until GeoIP consent is
	 * granted; {@see schedule_for_consent} books an immediate install when it is.
	 */
	protected static function retry_allowed(): bool {
		return ConsentService::granted( ConsentService::AGREEMENT_GEO_IP );
	}

	/**
	 * Fetch and publish the database. A 304 keeps the current file; any transport
	 * or validation failure returns false without touching the live file.
	 */
	private static function download( GeoIpConnection $connection ): bool {
		$target = self::database_path();

		// No usable local file → unconditional request. is_installed() rather than
		// file_exists(): an empty file plus a stored validator would 304 forever.
		if ( ! static::is_installed() ) {
			delete_option( self::OPTION_LAST_MODIFIED );
		}

		try {
			$result = $connection->download_country_db( self::stored_last_modified() );
		} catch ( \Throwable $e ) {
			self::log_error( get_class( $e ) . ': ' . $e->getMessage() );
			return false;
		}

		$bytes = $result['body'];

		if ( null === $bytes ) {
			// Not modified.
			if ( ! static::is_installed() ) {
				self::log_error( 'upstream returned 304 but no usable local database exists.' );
				return false;
			}
			// Restart the freshness window so the next tick doesn't re-fetch.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors.Discouraged
			@touch( $target );
			return true;
		}

		// Validate in a partial before it can replace the live file: a payload
		// that isn't a real MMDB would make every reader() open throw.
		$partial = static::write_partial( $target, $bytes, array( 'target' => $target ) );
		if ( null === $partial ) {
			return false;
		}

		if ( ! static::is_valid_mmdb( $partial ) ) {
			self::log_error( 'downloaded file is not a valid MMDB.', array( 'target' => $target ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.PHP.NoSilencedErrors.Discouraged
			@unlink( $partial );
			return false;
		}

		if ( ! static::publish_atomic( $partial, $target ) ) {
			return false;
		}

		self::invalidate_reader();
		self::store_last_modified( $result['last_modified'] );

		return true;
	}

	/**
	 * Reject anything the MaxMind Reader can't parse. Protected so tests can
	 * exercise the publish flow without a real MMDB fixture.
	 */
	protected static function is_valid_mmdb( string $path ): bool {
		// \Throwable so a parser \Error can't fatal the cron tick.
		try {
			( new Reader( $path ) )->close();
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function stored_last_modified(): ?string {
		$value = (string) get_option( self::OPTION_LAST_MODIFIED, '' );
		return '' !== $value ? $value : null;
	}

	private static function store_last_modified( string $last_modified ): void {
		delete_option( self::OPTION_LEGACY_ETAG );

		if ( '' === $last_modified ) {
			delete_option( self::OPTION_LAST_MODIFIED );
			return;
		}
		update_option( self::OPTION_LAST_MODIFIED, $last_modified, false );
	}

	private static function invalidate_reader(): void {
		self::$reader      = null;
		self::$reader_path = null;
	}
}
