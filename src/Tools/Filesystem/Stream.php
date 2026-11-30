<?php
namespace Durabl\Plugin\Tools\Filesystem;

defined( 'ABSPATH' ) || exit;

/**
 * Stream reads typed for every supported PHP version.
 *
 * From PHP 7.4 `fread()` returns `false` on a read error; on PHP 7.1 to 7.3 it
 * returns the bytes read, an empty string on an error. The static analysis takes
 * the PHP 7.1 signature (`string`) for the whole supported range, so it reports
 * every `false` check after `fread()` as redundant. Reading through this method
 * keeps those checks, which PHP 7.4 and later need.
 *
 * The class is not final on purpose: in a final class the analysis reports
 * `false` in the declared return type as never returned, because under the
 * PHP 7.1 signature the body cannot return it.
 *
 * It is a static call with no state, so the request-path callers (the static asset
 * proxy, the IP blacklist lookup) pay only for the call itself.
 */
class Stream {

	/**
	 * Read up to `$length` bytes from an open stream.
	 *
	 * @param resource     $handle An open, readable stream.
	 * @param positive-int $length The maximum number of bytes to read.
	 * @return string|false The bytes read (an empty string at the end of the stream), or false on a read error (PHP 7.4 and later).
	 */
	public static function read( $handle, int $length ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- The callers stream local files they opened themselves.
		return fread( $handle, $length );
	}
}
