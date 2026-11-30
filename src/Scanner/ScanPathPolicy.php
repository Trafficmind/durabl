<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;

defined( 'ABSPATH' ) || exit;

/**
 * The trust boundary for paths entering the incremental pipeline. Hooks, the
 * delta walk and the queue all carry paths as data; nothing opens, uploads or
 * resolves a finding for a path that has not passed through here.
 *
 * Two levels, because a missing file has no realpath():
 *   A. validate_logical() — lexical and scope checks, no filesystem access
 *      beyond the classification of the name; works for a file that is gone.
 *   B. resolve_existing() / confirm_missing() — filesystem checks without
 *      reading content: the real path of an existing file must lie inside the
 *      allowed roots, and absence is only confirmed under an allowed root.
 */
class ScanPathPolicy {

	/** Longest supported ABSPATH-relative path (the new tables' varchar(1000)). */
	public const MAX_PATH_LENGTH = 1000;

	public const REASON_INVALID      = 'invalid';
	public const REASON_OUT_OF_SCOPE = 'out_of_scope';

	/** Details of an out_of_scope answer (status counters and logs, never the path). */
	public const DETAIL_PATH_TOO_LONG = 'path_too_long';
	public const DETAIL_TOP_LEVEL     = 'outside_top_level';
	public const DETAIL_NOT_SCANNABLE = 'not_scannable';
	public const DETAIL_OUTSIDE_ROOTS = 'outside_roots';

	/** Answers of confirm_missing(). */
	public const MISSING_CONFIRMED    = 'missing';
	public const MISSING_EXISTS       = 'exists';
	public const MISSING_UNVERIFIABLE = 'unverifiable';

	/** @var ScanFileClassifier */
	private $classifier;

	public function __construct( ScanFileClassifier $classifier ) {
		$this->classifier = $classifier;
	}

	/**
	 * Normalises an ABSPATH-relative path: `\` → `/`, repeated slashes collapsed.
	 * Null for anything that is not a plain relative path — empty, absolute or
	 * drive-prefixed, containing NUL or control characters, or a `.`/`..` segment.
	 */
	public function normalize_rel( string $rel ): ?string {
		if ( '' === $rel || 1 === preg_match( '/[\x00-\x1F\x7F]/', $rel ) ) {
			return null;
		}
		$rel = preg_replace( '#/+#', '/', str_replace( '\\', '/', $rel ) );
		if ( null === $rel || '' === $rel || '/' === $rel[0] || 1 === preg_match( '/^[A-Za-z]:/', $rel ) ) {
			return null;
		}
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		return rtrim( $rel, '/' );
	}

	/**
	 * The ABSPATH-relative form of an absolute path WordPress handed us, or null
	 * when it lies outside the install root (not walked, as in the full scan).
	 */
	public function rel_from_abs( string $abs ): ?string {
		$abs  = str_replace( '\\', '/', $abs );
		$root = $this->classifier->abspath_root();
		if ( ! Str::starts_with( $abs, $root ) ) {
			return null;
		}
		return $this->normalize_rel( (string) substr( $abs, strlen( $root ) ) );
	}

	/**
	 * Level A: is this a path the pipeline monitors? Nothing is read or listed,
	 * no component is resolved, and the file need not exist. `reason` is
	 * `invalid` (malformed or injected) or `out_of_scope` (a valid path outside
	 * the current monitoring policy, with `detail` saying why).
	 *
	 * @return array{ok:bool,rel:string,logical_abs:string,reason:string,detail:string}
	 */
	public function validate_logical( string $rel ): array {
		$normalized = $this->normalize_rel( $rel );
		if ( null === $normalized ) {
			return $this->verdict( '', self::REASON_INVALID, '' );
		}
		if ( strlen( $normalized ) > self::MAX_PATH_LENGTH ) {
			return $this->verdict( '', self::REASON_OUT_OF_SCOPE, self::DETAIL_PATH_TOO_LONG );
		}

		$first = explode( '/', $normalized )[0];
		if ( ! ScanGeneral::is_enabled( ScanGeneral::OPTION_SCAN_OUTSIDE_WORDPRESS ) && ! isset( $this->classifier->walk_top_level()[ $first ] ) ) {
			return $this->verdict( $normalized, self::REASON_OUT_OF_SCOPE, self::DETAIL_TOP_LEVEL );
		}

		$logical_abs = $this->classifier->abspath_root() . $normalized;
		if ( ! $this->classifier->content_scannable( $logical_abs ) ) {
			return $this->verdict( $normalized, self::REASON_OUT_OF_SCOPE, self::DETAIL_NOT_SCANNABLE );
		}

		return array(
			'ok'          => true,
			'rel'         => $normalized,
			'logical_abs' => $logical_abs,
			'reason'      => '',
			'detail'      => '',
		);
	}

	/**
	 * Level B, before any read: the real path of an existing regular file, when
	 * it resolves inside the allowed roots. Null means "do not open".
	 */
	public function resolve_existing( string $logical_abs ): ?string {
		$real = realpath( $logical_abs );
		if ( false === $real || ! is_file( $real ) ) {
			return null;
		}
		$real = str_replace( '\\', '/', $real );
		return $this->within_allowed_roots( $real ) ? $real : null;
	}

	/**
	 * Level B for a path that may be gone, without reading or listing anything.
	 *
	 * `exists` when the path is present (a dangling symlink included). `missing`
	 * only when absence is proven under an allowed root: the nearest existing
	 * ancestor is a readable, searchable directory whose real path lies inside the allowed
	 * roots, and the next path component below it does not exist — a file cannot
	 * exist beneath a component that does not. Anything else is `unverifiable`.
	 *
	 * Walking up to the nearest existing ancestor (rather than requiring the
	 * direct parent) is what lets a removed plugin or theme directory confirm
	 * the deletion of the files it held.
	 */
	public function confirm_missing( string $logical_abs ): string {
		if ( file_exists( $logical_abs ) || is_link( $logical_abs ) ) {
			return self::MISSING_EXISTS;
		}

		// Ascend to the nearest ancestor that exists; every component passed on
		// the way was checked absent. Never above the install root.
		$root_len = strlen( rtrim( $this->classifier->abspath_root(), '/' ) );
		$dir      = dirname( $logical_abs );
		$dir_len  = strlen( $dir );
		while ( $dir_len >= $root_len && ! file_exists( $dir ) && ! is_link( $dir ) ) {
			$parent = dirname( $dir );
			if ( $parent === $dir ) {
				break;
			}
			$dir     = $parent;
			$dir_len = strlen( $dir );
		}
		if ( $dir_len < $root_len ) {
			return self::MISSING_UNVERIFIABLE;
		}

		$real = realpath( $dir );
		if ( false === $real || ! is_dir( $real ) || ! is_readable( $real ) ) {
			return self::MISSING_UNVERIFIABLE;
		}
		$real = rtrim( str_replace( '\\', '/', $real ), '/' ) . '/';
		// The ancestor must also be searchable: without the execute bit every child
		// stats as absent (EACCES), and `dir/.` is the portable way to tell.
		if ( ! file_exists( $real . '.' ) ) {
			return self::MISSING_UNVERIFIABLE;
		}

		return $this->within_allowed_roots( $real ) ? self::MISSING_CONFIRMED : self::MISSING_UNVERIFIABLE;
	}

	/**
	 * Whether a real path (forward slashes) lies inside one of the allowed roots.
	 * Also the delta walk's symlinked-directory policy.
	 */
	public function within_allowed_roots( string $real ): bool {
		foreach ( $this->classifier->allowed_real_roots() as $allowed ) {
			if ( Str::starts_with( $real, $allowed ) || $real . '/' === $allowed ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A rejection.
	 *
	 * @return array{ok:bool,rel:string,logical_abs:string,reason:string,detail:string}
	 */
	private function verdict( string $rel, string $reason, string $detail ): array {
		return array(
			'ok'          => false,
			'rel'         => $rel,
			'logical_abs' => '' !== $rel ? $this->classifier->abspath_root() . $rel : '',
			'reason'      => $reason,
			'detail'      => $detail,
		);
	}
}
