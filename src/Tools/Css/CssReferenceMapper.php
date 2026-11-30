<?php

namespace Durabl\Plugin\Tools\Css;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Finds every reference a stylesheet makes to another file and lets a caller decide
 * what each one becomes.
 *
 * The grammar half only. Two constructs carry a reference — `url(…)`, quoted or not, and
 * the string form of `@import` — and everything in CSS that names a file goes through one
 * of them (`src:`, `image-set()`, `mask`, `@font-face`). This class owns those patterns,
 * the `?query`/`#fragment` tail and the `../` resolution; **what** a reference should
 * point at is the policy the caller passes in, because the same grammar serves opposite
 * intentions: the CDN ({@see \Durabl\Plugin\Service\CdnCssRewriter}) rewrites
 * outward to the origin, a disk-serving proxy rewrites inward through its own prefix.
 *
 * Deliberately not applied to JavaScript: a `url()` token is a delimited, unambiguous
 * grammar, while a path in JS may be concatenated, templated or built at runtime, and a
 * regex hitting the wrong one corrupts the script rather than mis-routing an asset.
 */
final class CssReferenceMapper {

	/**
	 * Largest stylesheet this will parse. Past it the source is returned untouched: a
	 * multi-megabyte "stylesheet" is not one, and holding it in memory to regex it is
	 * the one cost this class can actually impose.
	 */
	public const MAX_BYTES = 2097152;

	/** The reference was written as a full `scheme://host/path` URL on this site. */
	public const KIND_ABSOLUTE = 'absolute';

	/** The reference was written root-relative (`/wp-content/…`), i.e. in origin space. */
	public const KIND_ROOT = 'root';

	/** The reference was relative and has been resolved against the caller's base. */
	public const KIND_RELATIVE = 'relative';

	/**
	 * Schemes and forms that are already final — nothing here is a path this site can
	 * serve, and `//` is protocol-relative, i.e. someone else's host.
	 */
	private const OPAQUE_PREFIXES = array( 'data:', 'blob:', 'about:', 'mailto:', '#', '//' );

	/**
	 * Rewrites every same-site reference in `$css` through `$emit`.
	 *
	 * @param string   $css       Stylesheet source.
	 * @param string   $base_dir  Directory the **relative** references resolve against,
	 *                            trailing slash included. Which space that is belongs to
	 *                            the caller (origin-URL space, or a storage's own space).
	 * @param string   $origin    `scheme://host[:port]` of this site — used only to tell a
	 *                            reference pointing back here from a third-party one.
	 * @param callable(string, string): ?string $emit
	 *                            `fn( string $path, string $kind ): ?string` — the
	 *                            replacement for one reference, or null to leave it as
	 *                            written. `$kind` is a `KIND_*` constant and says which
	 *                            space `$path` is in; the `?query`/`#fragment` tail is
	 *                            re-appended here, so `$emit` never sees it and must not
	 *                            add one.
	 * @param int|null $unhandled Out-param: how many same-site references were recognised
	 *                            but refused. A caller that cannot ship a partially
	 *                            rewritten stylesheet needs "nothing to do" and "could not
	 *                            do it" apart. Always an int on return.
	 * @param-out int $unhandled
	 */
	public static function map( string $css, string $base_dir, string $origin, callable $emit, ?int &$unhandled = null ): string {
		$unhandled = 0;

		if ( '' === $css || strlen( $css ) > self::MAX_BYTES ) {
			return $css;
		}

		$rewrite = static function ( string $raw ) use ( $base_dir, $origin, $emit, &$unhandled ): ?string {
			return self::reference( $raw, $base_dir, $origin, $emit, $unhandled );
		};

		// Quoted and unquoted forms are separate alternatives, not one optional-quote
		// pattern: a quoted value may legitimately contain parentheses (`logo(1).png`),
		// an unquoted one may not.
		$css = (string) ( preg_replace_callback(
			'#url\(\s*(?:(["\'])(.*?)\1|([^"\'()\s]+))\s*\)#i',
			static function ( array $m ) use ( $rewrite ): string {
				$quote     = $m[1];
				$rewritten = $rewrite( '' !== $quote ? $m[2] : ( $m[3] ?? '' ) );

				return null === $rewritten ? $m[0] : 'url(' . $quote . $rewritten . $quote . ')';
			},
			$css
		) ?? $css );

		// `@import url(…)` is already handled by the pass above, so this one only has
		// to cover the bare-string form.
		return (string) ( preg_replace_callback(
			'#(@import\s+)(["\'])([^"\']+)\2#i',
			static function ( array $m ) use ( $rewrite ): string {
				$rewritten = $rewrite( $m[3] );

				return null === $rewritten ? $m[0] : $m[1] . $m[2] . $rewritten . $m[2];
			},
			$css
		) ?? $css );
	}

	/** The stylesheet's own directory, with its trailing slash — the base for a relative reference. */
	public static function directory_of( string $path ): string {
		$position = strrpos( $path, '/' );

		return false === $position ? '/' : (string) substr( $path, 0, $position + 1 );
	}

	/**
	 * One reference, classified and handed to the policy — or null when this class refuses
	 * to touch it at all: an empty value, an opaque scheme, an absolute URL on a foreign
	 * host, and — once the reference is known to be same-site — anything carrying a CSS
	 * escape. Only that last case counts towards `$unhandled`; it is the one refusal that
	 * leaves a *same-site* reference untouched.
	 *
	 * @param callable(string, string): ?string $emit `fn( string $path, string $kind ): ?string`
	 */
	private static function reference( string $raw, string $base_dir, string $origin, callable $emit, int &$unhandled ): ?string {
		$value = trim( $raw );

		if ( '' === $value ) {
			return null;
		}

		foreach ( self::OPAQUE_PREFIXES as $prefix ) {
			if ( 0 === stripos( $value, $prefix ) ) {
				return null;
			}
		}

		$kind = self::KIND_RELATIVE;

		if ( 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $value ) ) {
			// An absolute URL is ours only if it is on this origin; anything else is a
			// third-party asset and stays put.
			if ( '' === $origin || 0 !== stripos( $value, $origin . '/' ) ) {
				return null;
			}

			$value = (string) substr( $value, strlen( $origin ) );
			$kind  = self::KIND_ABSOLUTE;
		} elseif ( '/' === $value[0] ) {
			$kind = self::KIND_ROOT;
		}

		// A backslash in CSS is an escape (`url(a\)b.png)`); rewriting the token would mean
		// re-escaping it correctly, and these are too rare to earn that. Tested only once
		// the reference is known to be same-site — an inline `data:` SVG carries escaped
		// quotes by the dozen, and counting those condemned whole stylesheets.
		if ( Str::contains( $value, '\\' ) ) {
			++$unhandled;

			return null;
		}

		[ $path, $tail ] = self::split_tail( $value );

		if ( self::KIND_RELATIVE === $kind ) {
			$path = self::resolve( $path, $base_dir );
		}

		if ( '' === $path ) {
			return null;
		}

		$replacement = $emit( $path, $kind );

		return null === $replacement ? null : $replacement . $tail;
	}

	/**
	 * Splits `?query` / `#fragment` off, so a policy testing the extension sees a
	 * filename and anything it appends lands on the path rather than after `?ver=2`.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function split_tail( string $value ): array {
		$length = strcspn( $value, '?#' );

		return array( (string) substr( $value, 0, $length ), (string) substr( $value, $length ) );
	}

	/**
	 * Resolves a relative reference against `$base_dir`, the way a browser will. `..` is
	 * applied rather than left in the string — the policy builds a URL (or a lookup) from
	 * the result, and a path that still climbed is neither comparable nor addressable.
	 */
	private static function resolve( string $path, string $base_dir ): string {
		if ( '' === $path ) {
			return '';
		}

		$out = array();
		foreach ( explode( '/', $base_dir . $path ) as $segment ) {
			if ( '.' === $segment || '' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				array_pop( $out );
				continue;
			}

			$out[] = $segment;
		}

		return '/' . implode( '/', $out );
	}
}
