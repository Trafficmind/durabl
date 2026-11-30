<?php

namespace Durabl\Plugin\Tools\Filesystem;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the plugin's private filesystem tree under wp-content/durabl/.
 *
 * Every subdirectory created via ensure_dir() is protected by a single
 * .htaccess + index.html at the tree root (Apache only — nginx operators
 * must add a server-level deny rule for /wp-content/durabl/, which the
 * Site Health test {@see \Durabl\Plugin\Admin\PrivateStorageHealthCheck}
 * shows them). The log tree does not rely on that rule: its directory name is
 * random ({@see \Durabl\Plugin\Logging\LogsDirectory}).
 */
class PrivateStorage {

	private const PLUGIN_DIR = 'durabl';

	/** File the access guard writes at the tree root; always present once the tree exists. */
	public const GUARD_INDEX = 'index.html';

	/**
	 * Whether {@see self::purge()} ran in this request. A request that still has the
	 * plugin loaded when it is uninstalled (`wp plugin uninstall --deactivate`) goes on
	 * running its hooks until it ends, and a log line written after the purge would
	 * create the tree, and the `durabl_logs_dir` option with it, again;
	 * {@see \Durabl\Plugin\Logging\Logger} reads this before it touches the disk.
	 *
	 * @var bool
	 */
	private static $purged = false;

	/**
	 * Absolute path to the plugin's private root: {wp-content}/durabl
	 */
	public static function root(): string {
		return WP_CONTENT_DIR . '/' . self::PLUGIN_DIR;
	}

	/**
	 * Ensure a private subdirectory exists under the plugin root and that
	 * the root-level access guard is in place. Safe to call repeatedly —
	 * directory creation and guard writes are both idempotent.
	 *
	 * @param string $subpath Relative path under root (e.g. 'geoip'); '' for the root alone.
	 * @return string Absolute filesystem path to the requested subdirectory.
	 */
	public static function ensure_dir( string $subpath ): string {
		$root = self::root();
		$path = $root . '/' . ltrim( $subpath, '/' );

		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}

		self::write_access_guard( $root );

		return $path;
	}

	/**
	 * Recursively delete $path and everything inside it.
	 *
	 * Uses direct PHP — plugin-owned files under wp-content/durabl/ are
	 * always created by PHP at runtime, so no WP_Filesystem credentials are needed.
	 */
	public static function delete_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		$iter = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iter as $entry ) {
			if ( $entry->isLink() || ! $entry->isDir() ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $entry->getPathname() );
			} else {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				@rmdir( $entry->getPathname() );
			}
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $path );
	}

	/**
	 * Remove the entire wp-content/durabl/ tree. Call only on plugin
	 * uninstall — deactivation must not destroy user data.
	 */
	public static function purge(): void {
		self::$purged = true;
		self::delete_tree( self::root() );
	}

	/** Whether the tree was removed in this request; see {@see self::$purged}. */
	public static function purged(): bool {
		return self::$purged;
	}

	/** Test seam: forgets a purge, which in production lasts until the request ends. */
	public static function reset_cache(): void {
		self::$purged = false;
	}

	/**
	 * Write .htaccess + index.html into $dir to deny direct web access.
	 * Covers all subdirectories when placed at the tree root.
	 * Apache only — nginx requires a server-level location block.
	 * Idempotent: skips files that already exist.
	 */
	private static function write_access_guard( string $dir ): void {
		$index = $dir . '/' . self::GUARD_INDEX;
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
			@file_put_contents( $index, '<!-- silence is golden -->' );
		}

		$ht = $dir . '/.htaccess';
		if ( ! file_exists( $ht ) ) {
			$content = "# durabl: private plugin data — not for direct web access.\n" .
				"<IfModule mod_authz_core.c>\n" .
				"\tRequire all denied\n" .
				"</IfModule>\n" .
				"<IfModule !mod_authz_core.c>\n" .
					"\tOrder deny,allow\n" .
					"\tDeny from all\n" .
				"</IfModule>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged
			@file_put_contents( $ht, $content );
		}
	}
}
