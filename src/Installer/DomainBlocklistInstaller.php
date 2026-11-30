<?php
namespace Durabl\Plugin\Installer;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\BlocklistConnection;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Scanner\DomainBlocklistProvider;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads and refreshes the local domain blocklist prefix-hash blob.
 *
 * **Both options are network-scoped**, unlike the sibling installers' per-blog
 * conditional-request validators: they describe the one shared snapshot file, and
 * `OPTION_PREFIX_BYTES` is read outside this class by {@see DomainBlocklistProvider}.
 * The freshness gate in `run_install()` is a filesystem check on that shared file, so
 * only the blog that performs a real download reaches `store_meta()` — per blog, every
 * other blog would keep a prefix width of 0 and the provider would report the engine
 * unavailable with the blob sitting on disk.
 */
class DomainBlocklistInstaller extends AbstractScheduledFileInstaller {

	public const DIRECTORY = 'domain_blocklist';
	public const FILENAME  = 'hashes.bin';

	public const CRON_INSTALL_HOOK = DURABL_PREFIX . 'install_domain_blocklist';
	public const CRON_REFRESH_HOOK = DURABL_PREFIX . 'refresh_domain_blocklist';

	public const OPTION_ETAG         = DURABL_PREFIX . 'domain_blocklist_etag';
	public const OPTION_PREFIX_BYTES = DURABL_PREFIX . 'domain_blocklist_prefix_bytes';

	protected const LABEL                = 'Domain blocklist';
	protected const REQUIRES_CREDENTIALS = true;
	protected const REFRESH_AFTER        = 23 * HOUR_IN_SECONDS;
	protected const INSTALL_LOCK_NAME    = DURABL_PREFIX . 'domain_blocklist_install';

	private const MIN_PREFIX_BYTES = 4;
	private const MAX_PREFIX_BYTES = 32;

	public static function purge(): void {
		PrivateStorage::delete_tree( static::directory_path() );
		NetworkOptions::delete( self::OPTION_ETAG );
		NetworkOptions::delete( self::OPTION_PREFIX_BYTES );
	}

	public static function snapshot_path(): string {
		return static::directory_path() . '/' . self::FILENAME;
	}

	protected static function snapshot_paths(): array {
		return array( static::snapshot_path() );
	}

	protected static function do_install(): bool {
		if ( ! AccessGate::feature( FeaturesState::DOMAIN_BLOCKLIST ) ) {
			Logger::log_info( static::LABEL . ': install skipped — the domain blocklist is not included in the subscription.' );
			return false;
		}

		$client = new ApiClient();
		if ( ! $client->has_credentials() ) {
			Logger::log_info( static::LABEL . ': install skipped — installation token is not configured.' );
			return false;
		}

		return self::download( new BlocklistConnection( $client ) );
	}

	/**
	 * Unlike its `connected()`-gated siblings this download is paid, so
	 * do_install() bails without the domain blocklist capability. Gate the retry
	 * chain on the same capability: a site without it would otherwise book two
	 * doomed retries behind every failed run.
	 */
	protected static function retry_allowed(): bool {
		return AccessGate::feature( FeaturesState::DOMAIN_BLOCKLIST );
	}

	private static function download( BlocklistConnection $connection ): bool {
		$target = static::snapshot_path();

		if ( ! file_exists( $target ) ) {
			NetworkOptions::delete( self::OPTION_ETAG );
		}

		try {
			$response = $connection->download_domain_blocklist( self::stored_etag() );
		} catch ( \Throwable $e ) {
			self::log_error(
				get_class( $e ) . ': ' . $e->getMessage(),
				array( 'exception' => get_class( $e ) )
			);
			return false;
		}

		if ( null === $response['body'] ) {
			if ( ! file_exists( $target ) ) {
				self::log_error( 'upstream returned 304 but no local snapshot exists.' );
				return false;
			}
			// Keep the mtime fresh so the next daily tick does not immediately
			// repeat a conditional request for an unchanged snapshot.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors.Discouraged
			@touch( $target );
			self::store_meta( $response['etag'], $response['prefix_bytes'] );
			return true;
		}

		$bytes        = $response['body'];
		$prefix_bytes = $response['prefix_bytes'];
		if ( ! self::looks_like_hash_blob( $bytes, $prefix_bytes ) ) {
			self::log_error(
				sprintf(
					'upstream payload rejected (size=%d, prefix_bytes=%d).',
					strlen( $bytes ),
					$prefix_bytes
				),
				array(
					'size'         => strlen( $bytes ),
					'prefix_bytes' => $prefix_bytes,
				)
			);
			return false;
		}

		if ( ! static::write_atomic( $target, $bytes ) ) {
			return false;
		}

		// A new snapshot without an ETag must not keep the old one: the content
		// pass fingerprints the snapshot by it, and a same-size list would read as
		// unchanged. Without it the fingerprint falls back to a digest of the blob.
		if ( '' === $response['etag'] ) {
			NetworkOptions::delete( self::OPTION_ETAG );
		}
		self::store_meta( $response['etag'], $prefix_bytes );
		DomainBlocklistProvider::clear_cache();

		return true;
	}

	private static function stored_etag(): ?string {
		$value = (string) NetworkOptions::get( self::OPTION_ETAG, '' );
		return '' !== $value ? $value : null;
	}

	private static function store_meta( string $etag, int $prefix_bytes ): void {
		if ( '' !== $etag ) {
			NetworkOptions::update( self::OPTION_ETAG, $etag, false );
		}
		if ( $prefix_bytes >= self::MIN_PREFIX_BYTES && $prefix_bytes <= self::MAX_PREFIX_BYTES ) {
			NetworkOptions::update( self::OPTION_PREFIX_BYTES, $prefix_bytes, false );
		}
	}

	private static function looks_like_hash_blob( string $bytes, int $prefix_bytes ): bool {
		if ( '' === $bytes ) {
			return false;
		}
		if ( strlen( $bytes ) > DomainBlocklistProvider::MAX_BLOB_BYTES ) {
			// The provider would refuse to load anything above its in-memory
			// cap, so publishing the snapshot would only silently disable the
			// scan — reject it here instead.
			return false;
		}
		if ( $prefix_bytes < self::MIN_PREFIX_BYTES || $prefix_bytes > self::MAX_PREFIX_BYTES ) {
			return false;
		}
		return 0 === strlen( $bytes ) % $prefix_bytes;
	}
}
