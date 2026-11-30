<?php
namespace Durabl\Plugin\Tools\ConfigFiles;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Tools\Filesystem\Stream;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only snapshot of the site's root `.htaccess` or active `wp-config.php`.
 *
 * The target is resolved the way WordPress itself resolves it, never from client input.
 * The snapshot is bounded ({@see self::MAX_BYTES}) and integrity-checked: the file must be
 * a regular, single-linked file reached without a symbolic link, and its identity and
 * size must not change between the first check, the open handle and the end of the read.
 * Every failure is a fixed `WP_Error` that carries no path, file name or PHP warning text.
 */
class ConfigFiles {

	/** Largest file that is read: 1 MiB. */
	public const MAX_BYTES = 1048576;

	/** Read chunk size. */
	private const CHUNK = 65536;

	/**
	 * Read one file. The `path` is the resolved absolute path of the file; it is for the
	 * restore service only and is never sent to a client.
	 *
	 * An empty `wp-config.php` is refused unless `$allow_empty` is set: only the restore asks, to
	 * tell a write it cut short. A missing `.htaccess` is `config_file_missing` unless `$allow_missing`
	 * is set: only the restore asks, since it can create the file. Then the answer has empty `bytes`,
	 * the path the file would have and `exists` false; `exists` is true for every file that was read.
	 *
	 * @param string $kind          A {@see ConfigFileKind} identifier.
	 * @param bool   $allow_empty   Whether an empty `wp-config.php` is read rather than refused.
	 * @param bool   $allow_missing Whether a missing `.htaccess` in its resolved folder is an absent file rather than an error.
	 * @return array{filename: string, bytes: string, path: string, exists: bool}|\WP_Error
	 */
	public function snapshot( string $kind, bool $allow_empty = false, bool $allow_missing = false ) {
		if ( ! ConfigFileKind::is_valid( $kind ) ) {
			return ApiError::validation( 'config_file_invalid_request', __( 'Choose a valid file', 'durabl' ) );
		}

		if ( ConfigFileKind::HTACCESS === $kind ) {
			$home = $this->home_path();
			return $this->snapshot_at( $kind, ABSPATH, array(), $home, false, $allow_missing );
		}

		return $this->snapshot_at( $kind, ABSPATH, get_included_files(), '', $allow_empty );
	}

	/**
	 * Resolve and read a file against explicit directories.
	 *
	 * @param string   $kind     A {@see ConfigFileKind} identifier.
	 * @param string   $abspath  The WordPress core directory, with a trailing slash.
	 * @param string[] $included Files PHP loaded in this request ({@see get_included_files()}).
	 * @param string   $home          The WordPress home directory (`.htaccess` only).
	 * @param bool     $allow_empty   Whether an empty `wp-config.php` is read rather than refused.
	 * @param bool     $allow_missing Whether a missing `.htaccess` is an absent file rather than an error.
	 * @return array{filename: string, bytes: string, path: string, exists: bool}|\WP_Error
	 */
	public function snapshot_at( string $kind, string $abspath, array $included, string $home, bool $allow_empty = false, bool $allow_missing = false ) {
		$filename = ConfigFileKind::filename( $kind );
		$dir      = ConfigFileKind::WP_CONFIG === $kind
			? $this->wp_config_dir( $abspath, $included )
			: $this->htaccess_dir( $home, $abspath );
		if ( null === $dir ) {
			return self::unavailable();
		}

		$bytes  = $this->read( $dir, $filename, $allow_empty || ConfigFileKind::HTACCESS === $kind );
		$absent = $allow_missing && ConfigFileKind::HTACCESS === $kind
			&& $bytes instanceof \WP_Error && 'config_file_missing' === $bytes->get_error_code();
		if ( $bytes instanceof \WP_Error && ! $absent ) {
			return $bytes;
		}

		return array(
			'filename' => $filename,
			'bytes'    => $absent ? '' : (string) $bytes,
			'path'     => rtrim( (string) realpath( $dir ), '/\\' ) . DIRECTORY_SEPARATOR . $filename,
			'exists'   => ! $absent,
		);
	}

	/**
	 * The directory of the active `wp-config.php`, following core's `wp-load.php`: the
	 * core directory first; the parent only when it holds no `wp-settings.php`, which
	 * would make it another installation. The file must also have been loaded by this
	 * request.
	 *
	 * @param string[] $included
	 */
	private function wp_config_dir( string $abspath, array $included ): ?string {
		$root = rtrim( $abspath, '/\\' );
		$dir  = $root;
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can forbid the parent folder.
		if ( ! @file_exists( $root . '/wp-config.php' ) ) {
			$parent = dirname( $root );
			if ( ! @file_exists( $parent . '/wp-config.php' ) || @file_exists( $parent . '/wp-settings.php' ) ) {
				return null;
			}
			$dir = $parent;
		}

		$real = @realpath( $dir . '/wp-config.php' );
		if ( false === $real ) {
			return null;
		}
		foreach ( $included as $file ) {
			if ( @realpath( (string) $file ) === $real ) {
				return $dir;
			}
		}
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged

		return null;
	}

	/**
	 * The `.htaccess` directory: the home directory, which must be the core directory or
	 * one of its ancestors (a subdirectory install). Anything else is an ambiguous layout.
	 */
	private function htaccess_dir( string $home, string $abspath ): ?string {
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir can forbid the folder.
		$home_real = '' === $home ? false : @realpath( $home );
		$core_real = @realpath( $abspath );
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $home_real || false === $core_real ) {
			return null;
		}
		if ( $home_real !== $core_real && 0 !== strpos( $core_real, rtrim( $home_real, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return $home_real;
	}

	/**
	 * Core's `get_home_path()`, evaluated in the main site's context on a network.
	 */
	private function home_path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$main     = (int) Network::main_site_id();
		$switched = is_multisite() && 0 < $main && (int) get_current_blog_id() !== $main;
		if ( $switched ) {
			switch_to_blog( $main );
		}
		try {
			return (string) get_home_path();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Read `$dir/$filename` through one handle, checking its identity before, during and after.
	 *
	 * @param string $dir         The directory, resolved with `realpath()`.
	 * @param string $filename    The fixed file name.
	 * @param bool   $allow_empty Whether a zero-byte file is a valid snapshot.
	 * @return string|\WP_Error
	 */
	private function read( string $dir, string $filename, bool $allow_empty ) {
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- Warnings must not reach a later attachment; the file is read directly on purpose.
		$dir  = @realpath( $dir );
		$path = false === $dir ? '' : rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . $filename;
		if ( '' === $path || ( ! @file_exists( $path ) && ! @is_link( $path ) ) ) {
			return ApiError::not_found( 'config_file_missing', __( 'The selected file could not be found', 'durabl' ) );
		}

		$before = @lstat( $path );
		if ( false === $before || ( $before['mode'] & 0170000 ) !== 0100000 || $before['nlink'] > 1 || @realpath( $path ) !== $path ) {
			return self::unavailable();
		}
		if ( $before['size'] > self::MAX_BYTES ) {
			return self::too_large();
		}
		if ( 0 === $before['size'] && ! $allow_empty ) {
			return self::unavailable();
		}

		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return self::unavailable();
		}

		try {
			$open = @fstat( $handle );
			if ( false === $open || ! self::same( $before, $open ) ) {
				return self::conflict();
			}

			$bytes = '';
			$read  = 0;
			while ( $read <= self::MAX_BYTES && ! feof( $handle ) ) {
				$chunk = Stream::read( $handle, min( self::CHUNK, self::MAX_BYTES + 1 - $read ) );
				if ( false === $chunk || ( '' === $chunk && ! feof( $handle ) ) ) {
					return self::failed();
				}
				$bytes .= $chunk;
				$read  += strlen( $chunk );
			}
			if ( $read > self::MAX_BYTES ) {
				return self::too_large();
			}

			clearstatcache( true, $path );
			$after = @fstat( $handle );
			$link  = @lstat( $path );
			if ( false === $after || false === $link || ! self::same( $before, $after ) || ! self::same( $before, $link ) || $before['mtime'] !== $after['mtime'] || $before['mtime'] !== $link['mtime'] || $read !== $before['size'] ) {
				return self::conflict();
			}
		} finally {
			fclose( $handle );
		}
		// phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions

		return $bytes;
	}

	/**
	 * Whether two `stat()` results describe the same, unchanged file.
	 *
	 * @param array<string|int, int> $a
	 * @param array<string|int, int> $b
	 */
	private static function same( array $a, array $b ): bool {
		return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'] && $a['size'] === $b['size'];
	}

	private static function unavailable(): \WP_Error {
		return ApiError::precondition( 'config_file_unavailable', __( 'The selected file is not available in this environment', 'durabl' ) );
	}

	private static function conflict(): \WP_Error {
		return ApiError::precondition( 'config_file_conflict', Sentences::join( __( 'The selected file changed while it was read', 'durabl' ), __( 'Try again', 'durabl' ) ) );
	}

	private static function too_large(): \WP_Error {
		return ApiError::too_large( 'config_file_too_large', __( 'The selected file exceeds the 1 MiB limit', 'durabl' ) );
	}

	private static function failed(): \WP_Error {
		return ApiError::internal( 'config_file_failed', __( 'The operation could not be completed', 'durabl' ) );
	}
}
