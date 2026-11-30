<?php

namespace Durabl\Plugin\Tools\Cdn;

defined( 'ABSPATH' ) || exit;

/**
 * Where a tracked file lives on the CDN storage: its ABSPATH-relative path with a
 * content fingerprint folded into the filename —
 * `wp-content/themes/x/css/app.css` at content `4f2a…` becomes
 * `wp-content/themes/x/css/app.4f2a1b9c3d5e.css`.
 *
 * **Cache busting without a purge.** Uploading under the plain `rel_path` replaced the
 * bytes at a URL browsers and edge nodes had already cached — a stale asset a purge call
 * cannot reach, since it only addresses caches we command. With the hash in the key a
 * changed file is a *different* URL: cold everywhere, at every layer.
 *
 * **A pure function of `rel_path` + `content_hash`**, both already columns, so the public
 * request path stores no key — it derives the one the uploader used. Every producer and
 * consumer goes through here (uploader, delete phase, URL rewriter): a second definition
 * of the layout would mint URLs pointing at objects that do not exist.
 *
 * Nothing parses a key back apart — the reverse is ambiguous (a filename may contain a
 * dot-delimited hex segment) and needless, since the table holds both halves.
 */
final class CdnObjectKey {

	/**
	 * Hex characters of `content_hash` folded into the name.
	 *
	 * Twelve, not the full 32: the string sits in every asset URL on the page, and what
	 * has to stay distinct is one path against *its own previous version*, so 48 bits is
	 * an enormous margin. A collision costs one stale asset until the next change, never
	 * a wrong file — the key still carries the full path.
	 */
	public const HASH_LENGTH = 12;

	/**
	 * The storage key for `$rel_path` at `$content_hash`.
	 *
	 * Falls back to the plain `$rel_path` whenever the hash cannot carry a version (empty,
	 * too short or non-hex — a file the scan could not read, or a pre-column row). That
	 * fallback *is* the legacy layout, so an un-versioned object keeps resolving.
	 *
	 * The fingerprint goes **before the extension**, never after: the extension is what
	 * the edge and the browser type the response by, and what
	 * {@see \Durabl\Plugin\Service\CdnAssetPolicyService} matches on. A name with no
	 * extension takes the fingerprint at the end.
	 */
	public static function for( string $rel_path, string $content_hash ): string {
		$path = ltrim( $rel_path, '/' );

		if ( '' === $path ) {
			return '';
		}

		$version = self::version( $content_hash );
		if ( '' === $version ) {
			return $path;
		}

		$extension = (string) pathinfo( $path, PATHINFO_EXTENSION );

		if ( '' === $extension ) {
			return $path . '.' . $version;
		}

		return substr( $path, 0, -( strlen( $extension ) + 1 ) ) . '.' . $version . '.' . $extension;
	}

	/**
	 * The fingerprint for a content hash, or '' when there is none to use.
	 *
	 * Hex-checked rather than trusted: this string is concatenated into a public URL and
	 * into a remote path, so a malformed column value must degrade to the un-versioned
	 * layout instead of travelling.
	 */
	private static function version( string $content_hash ): string {
		$hash = strtolower( trim( $content_hash ) );

		if ( strlen( $hash ) < self::HASH_LENGTH ) {
			return '';
		}

		$version = substr( $hash, 0, self::HASH_LENGTH );

		return 1 === preg_match( '/^[0-9a-f]+$/', $version ) ? $version : '';
	}
}
