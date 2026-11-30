<?php
namespace Durabl\Plugin\Tools\Ip;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Installer\IpBlacklistInstaller;
use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

/**
 * Coarse first-stage lookup against the IPv4 / IPv6 snapshot files
 * maintained by IpBlacklistInstaller.
 *
 * Wire format (BLIPSNAP v2):
 *   bytes  0..7   magic "BLIPSNAP" (ASCII)
 *   byte   8      version (= 2)
 *   byte   9      reserved
 *   byte  10      prefix_length  — bytes-per-record stored on disk
 *   byte  11      input_length   — bytes of the IP to hash (e.g. 3 for v4 → /24, 8 for v6 → /64)
 *   bytes 12..15  count (uint32, little-endian)
 *   bytes 16..    count * prefix_length bytes — sorted ascending
 *
 * Each record is `SHA-256( ip_packed[0..input_length] )[0..prefix_length]`.
 * Lookup hashes the candidate IP the same way and binary-searches the
 * packed records. With prefix_length = 4 expect ~0.1 % false positives —
 * callers MUST treat a true result as "candidate, ask the authoritative
 * source" rather than as a confirmed match.
 *
 * I/O strategy: file is opened once per PHP process and the handle is
 * kept on a static. Binary search is done via fseek + fread on log2(n)
 * 4-byte chunks — total ~26 syscalls per lookup for a 50M-record
 * snapshot. PHP heap holds only the open fd + a handful of ints; the OS
 * page cache (shared across PHP-FPM workers) carries the hot pages, so
 * a 50 MB snapshot doesn't multiply by the worker count the way an
 * in-memory file_get_contents would.
 *
 * Refresh detection: filemtime() is checked on every open() call. When
 * IpBlacklistInstaller atomically renames a new snapshot over the old
 * file, the next lookup observes a different mtime and reopens the
 * fresh inode — workers don't need to be restarted.
 *
 * SHA-256 cache: results are memoised by packed-input bytes so repeated
 * lookups from the same IP within one PHP process skip the hash.
 */
final class BlacklistChecker {

	private const MAGIC          = 'BLIPSNAP';
	private const SUPPORTED_VER  = 2;
	private const HEADER_BYTES   = 16;
	private const V4_MAPPED_PREF = "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff";

	/**
	 * Per-process snapshot handles, keyed by file path. A null value
	 * means "tried, file missing or malformed at last check" — the next
	 * call still re-checks mtime so a freshly published snapshot is
	 * picked up immediately.
	 *
	 * Open handle shape:
	 *   array{
	 *     fh: resource,
	 *     prefix_length: int,
	 *     input_length: int,
	 *     count: int,
	 *     mtime: int,
	 *   }
	 *
	 * @var array<string, array{fh:resource,prefix_length:positive-int,input_length:int,count:int,mtime:int}|null>
	 */
	private static $handles = array();

	/**
	 * Test override of the path resolved from IpBlacklistInstaller. When
	 * non-null, supersedes the production path for the matching version.
	 *
	 * @var array{4: ?string, 6: ?string}
	 */
	private static $path_override = array(
		4 => null,
		6 => null,
	);

	/**
	 * SHA-256 digest memo, keyed by the exact input bytes that were
	 * hashed. Bounded by the number of distinct (truncated IP) values
	 * the worker sees during its lifetime.
	 *
	 * @var array<string, string>
	 */
	private static $digest_cache = array();

	/**
	 * True when the IP is a candidate match against the snapshot pair.
	 * Auto-routes IPv4 (incl. ::ffff:1.2.3.4 mapped form) to the v4 file
	 * and pure IPv6 to the v6 file.
	 */
	public static function is_listed( string $ip ): bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- inet_pton emits a warning on malformed input; falsy return is the signal we use.
		$packed = @inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}

		$v4 = self::extract_v4_bytes( $packed );
		if ( null !== $v4 ) {
			return self::contains( self::open( self::snapshot_path_for( 4 ) ), $v4 );
		}

		// inet_pton returned 16 bytes that isn't a v4-mapped wrapper → real IPv6.
		return self::contains( self::open( self::snapshot_path_for( 6 ) ), $packed );
	}

	/**
	 * Pre-loads the snapshot headers without performing a lookup. Called
	 * by IpBlacklistInstaller after a successful refresh so the OS page
	 * cache holds the file before the first real WAF request. No-op when
	 * the files aren't present.
	 */
	public static function warm_cache(): void {
		self::open( self::snapshot_path_for( 4 ) );
		self::open( self::snapshot_path_for( 6 ) );
	}

	/**
	 * Closes any open handles and drops cached digests. Test seam +
	 * called by IpBlacklistInstaller after publishing a new snapshot so
	 * the next lookup reopens the fresh inode in the current process.
	 */
	public static function clear_cache(): void {
		foreach ( self::$handles as $handle ) {
			if ( is_array( $handle ) && isset( $handle['fh'] ) && is_resource( $handle['fh'] ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $handle['fh'] );
			}
		}
		self::$handles      = array();
		self::$digest_cache = array();
	}

	/**
	 * Test seam — overrides the path resolved from IpBlacklistInstaller for
	 * the given IP version. Passing null restores the production default.
	 * Production code never calls this.
	 */
	public static function override_snapshot_path_for_testing( int $version, ?string $path ): void {
		if ( 4 !== $version && 6 !== $version ) {
			return;
		}
		self::$path_override[ $version ] = $path;
		self::clear_cache();
	}

	private static function snapshot_path_for( int $version ): string {
		$version = ( 6 === $version ) ? 6 : 4;
		return self::$path_override[ $version ] ?? IpBlacklistInstaller::snapshot_path( $version );
	}

	/**
	 * Returns the 4 packed v4 bytes when `$packed` is either a literal
	 * IPv4 address (4 bytes) or an IPv4-mapped IPv6 address
	 * (`::ffff:a.b.c.d`); null for any other v6 address.
	 */
	private static function extract_v4_bytes( string $packed ): ?string {
		if ( 4 === strlen( $packed ) ) {
			return $packed;
		}
		if ( 16 === strlen( $packed ) && Str::starts_with( $packed, self::V4_MAPPED_PREF ) ) {
			return (string) substr( $packed, 12 );
		}
		return null;
	}

	/**
	 * Hashes `$full_ip[0..input_length]` with SHA-256 and binary-searches
	 * the snapshot for the first `prefix_length` bytes of that digest.
	 *
	 * @param array{fh:resource,prefix_length:positive-int,input_length:int,count:int,mtime:int}|null $snapshot
	 */
	private static function contains( ?array $snapshot, string $full_ip ): bool {
		if ( null === $snapshot ) {
			return false;
		}
		if ( $snapshot['input_length'] > strlen( $full_ip ) ) {
			return false;
		}

		$key    = (string) substr( $full_ip, 0, $snapshot['input_length'] );
		$digest = self::$digest_cache[ $key ] ?? null;
		if ( null === $digest ) {
			$digest                     = hash( 'sha256', $key, true );
			self::$digest_cache[ $key ] = $digest;
		}
		$needle = (string) substr( $digest, 0, $snapshot['prefix_length'] );

		return self::binary_search( $snapshot, $needle );
	}

	/**
	 * Returns the parsed snapshot handle at `$path`, opening (or
	 * reopening) the file as needed. Detects an atomic-rename refresh by
	 * comparing mtime against the cached value — when they differ, the
	 * old handle is closed and a fresh one is opened against the new
	 * inode.
	 *
	 * @return array{fh:resource,prefix_length:positive-int,input_length:int,count:int,mtime:int}|null
	 */
	private static function open( string $path ): ?array {
		$existing = self::$handles[ $path ] ?? null;

		$current_mtime = false;
		if ( is_file( $path ) && is_readable( $path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- filemtime returns false on missing/permission issues; treat as no-snapshot.
			$current_mtime = @filemtime( $path );
		}

		if ( null !== $existing
			&& isset( $existing['fh'] )
			&& is_resource( $existing['fh'] )
			&& false !== $current_mtime
			&& $current_mtime === $existing['mtime'] ) {
			return $existing;
		}

		// Either the file moved (atomic rename) or we never opened it.
		if ( null !== $existing && isset( $existing['fh'] ) && is_resource( $existing['fh'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $existing['fh'] );
		}
		self::$handles[ $path ] = null;

		if ( false === $current_mtime ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged
		$fh = @fopen( $path, 'rb' );
		if ( false === $fh ) {
			return null;
		}

		$handle = self::read_header_and_validate( $fh, $current_mtime, $path );
		if ( null === $handle ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fh );
			return null;
		}

		self::$handles[ $path ] = $handle;
		return $handle;
	}

	/**
	 * Reads the 16-byte header from `$fh`, validates magic/version, and
	 * sanity-checks the file size against the declared record count.
	 *
	 * @param resource $fh
	 * @return array{fh:resource,prefix_length:positive-int,input_length:int,count:int,mtime:int}|null
	 */
	private static function read_header_and_validate( $fh, int $mtime, string $path ): ?array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$header = Stream::read( $fh, self::HEADER_BYTES );
		if ( false === $header || strlen( $header ) !== self::HEADER_BYTES ) {
			return null;
		}
		if ( self::MAGIC !== substr( $header, 0, 8 ) ) {
			return null;
		}
		if ( self::SUPPORTED_VER !== ord( $header[8] ) ) {
			return null;
		}

		$prefix_length = ord( $header[10] );
		$input_length  = ord( $header[11] );
		if ( $prefix_length <= 0 || $input_length <= 0 ) {
			return null;
		}

		$count_unpacked = unpack( 'V', (string) substr( $header, 12, 4 ) );
		if ( false === $count_unpacked || ! isset( $count_unpacked[1] ) ) {
			return null;
		}
		$count = (int) $count_unpacked[1];

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$size = @filesize( $path );
		if ( false === $size ) {
			return null;
		}
		if ( $size < self::HEADER_BYTES + $count * $prefix_length ) {
			return null;
		}

		return array(
			'fh'            => $fh,
			'prefix_length' => $prefix_length,
			'input_length'  => $input_length,
			'count'         => $count,
			'mtime'         => $mtime,
		);
	}

	/**
	 * Half-open binary search across `$snapshot['count']` fixed-width
	 * records, each read via fseek + fread. log2(count) reads of
	 * `prefix_length` bytes per lookup.
	 *
	 * @param array{fh:resource,prefix_length:positive-int,input_length:int,count:int,mtime:int} $snapshot
	 */
	private static function binary_search( array $snapshot, string $needle ): bool {
		$count = $snapshot['count'];
		if ( 0 === $count ) {
			return false;
		}

		$fh          = $snapshot['fh'];
		$record_size = $snapshot['prefix_length'];

		$lo = 0;
		$hi = $count - 1;
		while ( $lo <= $hi ) {
			$mid    = intdiv( $lo + $hi, 2 );
			$offset = self::HEADER_BYTES + $mid * $record_size;

			if ( 0 !== fseek( $fh, $offset, SEEK_SET ) ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$record = Stream::read( $fh, $record_size );
			if ( false === $record || strlen( $record ) !== $record_size ) {
				return false;
			}

			$cmp = strcmp( $record, $needle );
			if ( 0 === $cmp ) {
				return true;
			}
			if ( $cmp < 0 ) {
				$lo = $mid + 1;
			} else {
				$hi = $mid - 1;
			}
		}
		return false;
	}
}
