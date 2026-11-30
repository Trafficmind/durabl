<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Installer\DomainBlocklistInstaller;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * In-memory binary-search provider over the downloaded domain prefix-hash blob.
 */
class DomainBlocklistProvider {

	/**
	 * Local safety cap on the snapshot size. The blob is held in memory for
	 * the duration of the request, so the cap must leave room under typical
	 * PHP memory limits (128–256 MB); 32 MB still fits 4M domains at 8-byte
	 * prefixes. Public because DomainBlocklistInstaller enforces the same cap
	 * at download time — an oversized payload must be rejected loudly there,
	 * not published and then silently refused on every load here.
	 */
	public const MAX_BLOB_BYTES = 32 * 1024 * 1024;

	/**
	 * Per-request blob cache keyed by absolute snapshot path.
	 *
	 * @var array<string,array{blob:string,mtime:int,size:int}|null>
	 */
	private static $cache = array();

	public static function clear_cache(): void {
		self::$cache = array();
	}

	public function is_available(): bool {
		$width = $this->prefix_bytes();
		if ( $width <= 0 ) {
			return false;
		}
		$blob = $this->blob();
		// A blob whose size is not a multiple of the prefix width is corrupt:
		// report it as unavailable so the scan surfaces a degraded-coverage
		// finding instead of silently matching nothing.
		return null !== $blob && '' !== $blob && 0 === strlen( $blob ) % $width;
	}

	/**
	 * Identifies the snapshot's content for {@see ContentRulesets}: the download's ETag
	 * with the width and size, or — without an ETag — a digest of the blob already held
	 * in memory. Not the mtime: a 304 refresh touches the file every day. Null when there
	 * is no usable snapshot.
	 */
	public function fingerprint(): ?string {
		$blob = $this->is_available() ? $this->blob() : null;
		if ( null === $blob ) {
			return null;
		}

		$etag = (string) NetworkOptions::get( DomainBlocklistInstaller::OPTION_ETAG, '' );

		return ContentRulesets::domain_fingerprint(
			'' !== $etag ? $etag : 'sha256:' . hash( 'sha256', $blob ),
			$this->prefix_bytes(),
			strlen( $blob )
		);
	}

	public function prefix_bytes(): int {
		$value = (int) NetworkOptions::get( DomainBlocklistInstaller::OPTION_PREFIX_BYTES, 0 );
		return ( $value >= 4 && $value <= 32 ) ? $value : 0;
	}

	public function contains_domain( string $normalized_domain ): bool {
		$width = $this->prefix_bytes();
		if ( $width <= 0 ) {
			return false;
		}

		$blob = $this->blob();
		if ( null === $blob || '' === $blob || 0 !== strlen( $blob ) % $width ) {
			return false;
		}

		$needle = (string) substr( hash( 'sha256', $normalized_domain, true ), 0, $width );
		$count  = intdiv( strlen( $blob ), $width );
		$low    = 0;
		$high   = $count - 1;

		while ( $low <= $high ) {
			$mid    = intdiv( $low + $high, 2 );
			$record = (string) substr( $blob, $mid * $width, $width );
			$cmp    = strcmp( $record, $needle );
			if ( 0 === $cmp ) {
				return true;
			}
			if ( $cmp < 0 ) {
				$low = $mid + 1;
			} else {
				$high = $mid - 1;
			}
		}

		return false;
	}

	private function blob(): ?string {
		$path = DomainBlocklistInstaller::snapshot_path();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$mtime = @filemtime( $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$size = @filesize( $path );

		if ( false === $mtime || false === $size || $size <= 0 ) {
			self::$cache[ $path ] = null;
			return null;
		}

		$existing = self::$cache[ $path ] ?? null;
		if ( is_array( $existing ) && $existing['mtime'] === $mtime && $existing['size'] === $size ) {
			return $existing['blob'];
		}

		if ( $size > self::MAX_BLOB_BYTES ) {
			Logger::log_warning(
				'Domain blocklist snapshot skipped because it is larger than the local safety cap.',
				array(
					'path' => $path,
					'size' => $size,
				)
			);
			self::$cache[ $path ] = null;
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged
		$blob = @file_get_contents( $path );
		if ( false === $blob || '' === $blob ) {
			self::$cache[ $path ] = null;
			return null;
		}

		self::$cache[ $path ] = array(
			'blob'  => $blob,
			'mtime' => $mtime,
			'size'  => $size,
		);

		return $blob;
	}
}
