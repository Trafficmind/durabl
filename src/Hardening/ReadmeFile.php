<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The `readme.html` WordPress ships in its root, which confirms to anyone who requests
 * it that the site runs WordPress. Every core update puts it back.
 */
final class ReadmeFile {

	public static function path(): string {
		return ABSPATH . 'readme.html';
	}

	/**
	 * Delete the file; true when it is gone, including when it never existed.
	 */
	public static function remove(): bool {
		$path = self::path();

		if ( ! file_exists( $path ) ) {
			return true;
		}

		wp_delete_file( $path );
		clearstatcache( true, $path );

		return ! file_exists( $path );
	}

	/**
	 * `_core_updated_successfully`: delete the copy the update restored. Nobody is there
	 * to see a failure, so it is logged.
	 */
	public static function remove_again(): void {
		if ( ! self::remove() ) {
			Logger::log_warning( 'readme.html was restored by a core update and could not be deleted again.', array( 'path' => self::path() ) );
		}
	}

	/**
	 * `upgrader_process_complete`: the same once a core upgrade has finished, so the
	 * deletion does not rest on `_core_updated_successfully` alone, a private hook that
	 * the new release's own `update_core()` fires.
	 *
	 * @param mixed $upgrader
	 * @param mixed $extra
	 */
	public static function remove_after_upgrade( $upgrader, $extra = null ): void {
		if ( is_array( $extra ) && isset( $extra['type'] ) && 'core' === $extra['type'] ) {
			self::remove_again();
		}
	}
}
