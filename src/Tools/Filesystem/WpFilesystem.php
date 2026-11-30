<?php

namespace Durabl\Plugin\Tools\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around the WordPress Filesystem API.
 *
 * Initialises WP_Filesystem without prompting for credentials — succeeds when
 * the filesystem method is 'direct' (most shared hosts) or when FTP/SSH
 * constants are defined in wp-config.php. Returns null when credentials would
 * be required but are unavailable, letting callers fall back gracefully.
 */
class WpFilesystem {

	/**
	 * Initialise and return the global $wp_filesystem instance.
	 *
	 * Output is buffered to prevent any credential form HTML from leaking into
	 * REST responses or WP-Cron output. The buffer is always cleaned via
	 * try/finally so a thrown exception cannot corrupt the output stack.
	 *
	 * When $home_path is null, get_home_path() is used if available (loaded
	 * from wp-admin/includes/file.php), keeping the value consistent with
	 * ScannerCredentialsHandler for consistent path resolution.
	 *
	 * @param string|null $home_path WordPress root for FTP/SSH path resolution.
	 * @return \WP_Filesystem_Base|null Null when initialisation requires
	 *                                  interactive credential entry.
	 */
	public static function init( ?string $home_path = null ): ?\WP_Filesystem_Base {
		global $wp_filesystem;

		if ( $wp_filesystem instanceof \WP_Filesystem_Base ) {
			// Only reuse a cached instance that has no errors. WP_Filesystem() sets
			// the global before calling connect(), so a failed initialisation by any
			// caller (WP core, another plugin) leaves a broken instance behind.
			if ( array() === $wp_filesystem->errors->get_error_codes() ) {
				return $wp_filesystem;
			}
			$wp_filesystem = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			$file = ABSPATH . 'wp-admin/includes/file.php';
			if ( ! file_exists( $file ) ) {
				return null;
			}
			require_once $file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
		}

		if ( null === $home_path && function_exists( 'get_home_path' ) ) {
			$home_path = get_home_path();
		}

		$context = null !== $home_path ? $home_path : '';

		// try/finally ensures the buffer is always popped even if
		// request_filesystem_credentials() throws.
		$credentials = false;
		ob_start();
		try {
			$credentials = request_filesystem_credentials( '', '', false, $context, null, true );
		} finally {
			ob_end_clean();
		}

		if ( false === $credentials ) {
			return null;
		}

		if ( true !== WP_Filesystem( $credentials, $context, true ) ) {
			// WP_Filesystem() sets the global before connect() — clear the broken
			// instance so a subsequent init() call does not reuse it.
			$wp_filesystem = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			return null;
		}

		// WP_Filesystem() has just replaced the global, so read it again rather than
		// trusting what the guard at the top of this method found.
		$filesystem = $GLOBALS['wp_filesystem'];

		if ( ! ( $filesystem instanceof \WP_Filesystem_Base ) ) {
			return null;
		}

		if ( array() !== $filesystem->errors->get_error_codes() ) {
			$wp_filesystem = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			return null;
		}

		return $filesystem;
	}

	/**
	 * Whether the site lets plugin and core files be changed — `DISALLOW_FILE_MODS` and
	 * core's `file_mod_allowed` filter, which arrived in 4.8; below it the constant alone.
	 */
	public static function mods_allowed( string $context ): bool {
		if ( function_exists( 'wp_is_file_mod_allowed' ) ) {
			return wp_is_file_mod_allowed( $context );
		}

		// @phpstan-ignore phpstanWP.wpConstant.fetch (the fallback for WordPress before 4.8, which has no wp_is_file_mod_allowed().)
		return ! defined( 'DISALLOW_FILE_MODS' ) || ! DISALLOW_FILE_MODS;
	}
}
