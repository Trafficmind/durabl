<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\Settings\ScanAdvanced;

defined( 'ABSPATH' ) || exit;

/**
 * Matches file paths against the user-defined "exclude files from scan" wildcard list.
 *
 * Semantics:
 *   - patterns are case-insensitive, suffix-anchored ('/...$/iD');
 *   - '*' becomes '.*' and crosses directory separators;
 *   - the bare '*' pattern is rejected at validation time as a footgun;
 *   - backslashes and duplicated slashes are normalized on entry.
 *
 * Durabl file scans pass both a relative path (relative to the iterator's base —
 * which for plugin/theme checks is the plugin/theme dir, not ABSPATH) and the absolute
 * path. To make patterns like "wp-content/plugins/foo/*" work in every stage, the
 * matcher tests the relative path, the absolute path, and the absolute path with
 * ABSPATH stripped.
 */
class ScanExclusionMatcher {

	private const PATTERNS_PER_REGEX = 100;

	/**
	 * User-entered wildcard patterns after normalization.
	 *
	 * @var string[]
	 */
	private $patterns;

	/**
	 * Combined regex chunks covering all patterns.
	 *
	 * @var string[]
	 */
	private $regexes;

	/**
	 * Builds a matcher from user-entered wildcard patterns.
	 *
	 * @param string[] $patterns
	 */
	public function __construct( array $patterns ) {
		$this->patterns = self::sanitize_patterns( $patterns );
		$this->regexes  = self::compile_regexes( $this->patterns );
	}

	public static function from_options(): self {
		$advanced = ScanAdvanced::get();
		return new self( isset( $advanced['exclude_patterns'] ) ? (array) $advanced['exclude_patterns'] : array() );
	}

	/**
	 * Normalizes raw wildcard pattern input for storage and matching.
	 *
	 * Each incoming element is itself split on line breaks so that a REST client
	 * which posts the full textarea contents as a single string still produces
	 * one pattern per line.
	 *
	 * @param array<mixed> $patterns Raw input: strings, each possibly holding several lines.
	 * @return string[]
	 */
	public static function sanitize_patterns( array $patterns ): array {
		$out = array();

		foreach ( $patterns as $pattern ) {
			$lines = preg_split( '/\R/', (string) $pattern );
			if ( false === $lines ) {
				continue;
			}
			foreach ( $lines as $line ) {
				$line = self::normalize_path( $line );
				if ( '' === $line ) {
					continue;
				}
				$out[] = $line;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Validates raw wildcard pattern input.
	 *
	 * @param array<mixed> $patterns Raw input: strings, each possibly holding several lines.
	 */
	public static function validate_patterns( array $patterns ): ?\WP_Error {
		foreach ( self::sanitize_patterns( $patterns ) as $pattern ) {
			if ( '' === str_replace( '*', '', $pattern ) ) {
				return ApiError::validation(
					'invalid_scan_exclusion',
					__( 'A wildcard cannot be used to exclude all files from the scan', 'durabl' )
				);
			}
		}

		return null;
	}

	public function is_excluded( string $relative_path, ?string $absolute_path = null ): bool {
		if ( empty( $this->regexes ) ) {
			return false;
		}

		foreach ( $this->path_candidates( $relative_path, $absolute_path ) as $candidate ) {
			foreach ( $this->regexes as $regex ) {
				if ( 1 === preg_match( $regex, $candidate ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Returns normalized patterns, useful for settings payloads and tests.
	 *
	 * @return string[]
	 */
	public function patterns(): array {
		return $this->patterns;
	}

	/**
	 * Compiles patterns into alternation regex chunks of 100 to avoid oversized
	 * PCRE patterns and ensure predictable behavior with large lists.
	 *
	 * @param string[] $patterns
	 * @return string[]
	 */
	private static function compile_regexes( array $patterns ): array {
		if ( empty( $patterns ) ) {
			return array();
		}

		$parts = array();
		foreach ( $patterns as $pattern ) {
			$quoted  = preg_quote( $pattern, '/' );
			$parts[] = str_replace( '\*', '.*', $quoted );
		}

		$regexes = array();
		foreach ( array_chunk( $parts, self::PATTERNS_PER_REGEX ) as $chunk ) {
			// 'D' anchors $ at the true end of the subject (not before a trailing \n).
			$regexes[] = '/(?:' . implode( '|', $chunk ) . ')$/iD';
		}

		return $regexes;
	}

	private static function normalize_path( string $path ): string {
		$path = trim( $path );
		$path = str_replace( '\\', '/', $path );
		$path = preg_replace( '#/+#', '/', $path );
		$path = null === $path ? '' : $path;
		$path = preg_replace( '#^\./+#', '', $path );
		$path = null === $path ? '' : $path;
		$path = preg_replace( '/\*+/', '*', $path );
		$path = null === $path ? '' : $path;

		return ltrim( $path, '/' );
	}

	/**
	 * Builds relative, absolute, and root-relative candidates for matching.
	 *
	 * @return string[]
	 */
	private function path_candidates( string $relative_path, ?string $absolute_path ): array {
		$candidates = array( self::normalize_path( $relative_path ) );

		if ( null !== $absolute_path ) {
			$absolute = self::normalize_path( $absolute_path );
			if ( '' !== $absolute ) {
				$candidates[] = $absolute;
			}

			$root = defined( 'ABSPATH' ) ? self::trailingslash( self::normalize_path( ABSPATH ) ) : '/';
			if ( '/' !== $root && Str::starts_with( $absolute, $root ) ) {
				$candidates[] = (string) substr( $absolute, strlen( $root ) );
			}
		}

		$non_empty = array_filter(
			$candidates,
			function ( $c ) {
				return '' !== $c;
			}
		);
		return array_values( array_unique( $non_empty ) );
	}

	private static function trailingslash( string $path ): string {
		return rtrim( $path, '/' ) . '/';
	}
}
