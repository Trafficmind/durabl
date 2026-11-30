<?php
namespace Durabl\Plugin\Scanner\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Confirms that a 2xx loopback response actually exposes a sensitive file,
 * rather than being a blank 200 / soft-404 stub.
 *
 * The loopback probe checks (PublicConfigCheck, SuspectedFilesCheck) used to
 * report exposure on HTTP status alone — a server that answers filtered paths
 * with an empty 200 or a "denied" page that still returns 200 produced false
 * positives. This gate inspects the response body before a finding is emitted:
 *
 *  - MATCH_RAW   — the served bytes must match the real local file's leading
 *                  bytes. Used for files that leak their *content* when served
 *                  raw (configs, backups, .env, .git, logs, composer.json, …).
 *                  A .php config served by the server executes to an empty body
 *                  and therefore does NOT match — which is correct, nothing leaks.
 *  - MATCH_REGEX — a signature must match the body. Used for files whose risk is
 *                  *behavioural*, where the served output is the execution result
 *                  rather than the source (phpinfo.php, searchreplacedb2.php).
 *
 * In every mode an empty / whitespace-only body never confirms exposure.
 */
final class ExposureConfirmation {

	const MATCH_RAW   = 'raw';
	const MATCH_REGEX = 'regex';

	// Leading bytes compared in MATCH_RAW mode.
	const COMPARE_BYTES = 700;

	// Hard cap on the loopback response body so probes never download large
	// files. Wide enough that MATCH_REGEX signatures (e.g. phpinfo's "PHP
	// Version") still fall inside the captured window.
	const RESPONSE_CAP_BYTES = 8192;

	/**
	 * Decides whether the served response confirms the sensitive file is exposed.
	 *
	 * @param string $body      Response body (already capped to RESPONSE_CAP_BYTES).
	 * @param string $mode      MATCH_RAW or MATCH_REGEX.
	 * @param string $real_file Absolute path of the local file (MATCH_RAW only).
	 * @param string $matcher   Regex pattern incl. delimiters (MATCH_REGEX only).
	 */
	public static function confirmed( string $body, string $mode, string $real_file = '', string $matcher = '' ): bool {
		// Blank 200 / empty stub — the case the body gate exists to suppress.
		if ( '' === trim( $body ) ) {
			return false;
		}

		if ( self::MATCH_REGEX === $mode ) {
			return '' !== $matcher && 1 === preg_match( $matcher, $body );
		}

		// MATCH_RAW: confirm the body begins with the real file's leading bytes.
		//
		// Limitation (conservative): this only confirms exposure
		// of a file that exists locally at $real_file. A file served from OUTSIDE
		// ABSPATH via an alias/symlink/rewrite, or from a different vhost document
		// root, reads as unverifiable here and is NOT reported.
		$local = self::read_head( $real_file, self::COMPARE_BYTES );
		if ( null === $local || '' === $local ) {
			// Local file absent/unreadable → exposure is unverifiable. A 2xx for a
			// file that is not on disk is almost certainly a catch-all/soft-404, so
			// we do NOT report (conservative).
			return false;
		}

		// Compare after stripping a leading BOM / whitespace on BOTH sides: a PHP
		// wrapper or proxy may prepend bytes that would otherwise shift the match
		// and defeat a strict byte comparison.
		$served = self::strip_leading( $body );
		$source = self::strip_leading( $local );

		return '' !== $source && 0 === strncmp( $served, $source, strlen( $source ) );
	}

	/**
	 * Removes a leading UTF-8 BOM and any leading whitespace, so a few prepended
	 * bytes do not shift an otherwise-matching body out of alignment.
	 */
	private static function strip_leading( string $s ): string {
		if ( 0 === strncmp( $s, "\xEF\xBB\xBF", 3 ) ) {
			$s = (string) substr( $s, 3 );
		}
		return ltrim( $s );
	}

	/**
	 * Reads up to $bytes leading bytes of $path, or null when it cannot be read.
	 *
	 * @param int<0, max> $bytes
	 */
	private static function read_head( string $path, int $bytes ): ?string {
		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$contents = file_get_contents( $path, false, null, 0, $bytes );
		return false === $contents ? null : $contents;
	}
}
