<?php
namespace Durabl\Plugin\Tools\Filesystem;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves ABSPATH to a canonical, trailing-slashed real path and confirms a
 * resolved path lives within it — the shared containment check for any code
 * that reads/writes/deletes on-disk files by a path derived from stored data.
 */
class PathGuard {

	/**
	 * Resolve the real path of the WordPress root directory.
	 *
	 * @return string|\WP_Error
	 */
	public function get_abspath() {
		$real = realpath( ABSPATH );
		if ( false === $real ) {
			return ApiError::internal( 'abspath_unresolvable', __( 'WordPress root path could not be resolved', 'durabl' ) );
		}
		return rtrim( $real, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
	}

	public function assert_within_root( string $resolved, string $abspath ): ?\WP_Error {
		if ( 0 !== strncmp( $resolved, $abspath, strlen( $abspath ) ) ) {
			return ApiError::permission( 'outside_root', __( 'The file is outside the WordPress root', 'durabl' ) );
		}
		return null;
	}
}
