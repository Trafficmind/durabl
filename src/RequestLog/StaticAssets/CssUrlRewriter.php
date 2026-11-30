<?php
namespace Durabl\Plugin\RequestLog\StaticAssets;

use Durabl\Plugin\RequestLog\StaticAssetProxy;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the references **inside** a stylesheet the proxy is about to serve — the half
 * no URL filter can reach.
 *
 * `url(../fonts/a.woff)` is resolved by the browser against the stylesheet's own address
 * and never passes through PHP, so the font is answered by the web server and goes
 * unlogged — or 404s outright on a server that matches static extensions, since
 * {@see StaticAssetProxy::OPTION_COMPAT_SUFFIX} cannot reach a URL this plugin never
 * emits. The stylesheet's bytes are the only place that reference exists, and the proxy
 * is already holding them. Eligible references are root-relative; protected references
 * use the original origin so they do not resolve under the proxy prefix.
 *
 * Deliberately not applied to JavaScript: a `url()` token is an unambiguous grammar,
 * while a path in JS may be concatenated or built at runtime, and rewriting the wrong
 * string would corrupt the script rather than mis-route an asset.
 */
final class CssUrlRewriter {

	/** Largest stylesheet this will parse; past it the file is served untouched. */
	public const MAX_BYTES = 2097152;

	/** Already-final forms; `//` is protocol-relative, i.e. someone else's host. */
	private const OPAQUE_PREFIXES = array( 'data:', 'blob:', 'about:', 'mailto:', '#', '//' );

	/**
	 * Rewrites every servable reference in `$css`.
	 *
	 * @param string $css       Stylesheet source.
	 * @param string $base_path The stylesheet's own **canonical** URL path, which is what
	 *                          its relative references are written against — see
	 *                          {@see StaticAssetProxy::canonical_path()}.
	 * @param string $origin    `scheme://host[:port]` of this site, to recognise absolute
	 *                          URLs pointing back here.
	 * @param callable(string):bool|null $eligible Optional path eligibility check.
	 */
	public static function rewrite( string $css, string $base_path, string $origin, ?callable $eligible = null ): string {
		if ( '' === $css || strlen( $css ) > self::MAX_BYTES ) {
			return $css;
		}

		$directory = self::directory_of( $base_path );
		$origin    = self::valid_origin( $origin ) ? $origin : '';
		$eligible  = $eligible ?? array( StaticAssetProxy::class, 'is_proxyable_url_path' );

		// Two grammars carry a reference: `url(…)` and the string form of `@import`.
		// Everything else that names a file (`src:`, `image-set()`, `mask`) goes through
		// one of them.
		$css = (string) ( preg_replace_callback(
			'#url\(\s*(["\']?)([^"\'()]+)\1\s*\)#i',
			static function ( array $m ) use ( $directory, $origin, $eligible ): string {
				$rewritten = self::reference( $m[2], $directory, $origin, $eligible );

				return null === $rewritten ? $m[0] : 'url(' . $m[1] . $rewritten . $m[1] . ')';
			},
			$css
		) ?? $css );

		return (string) ( preg_replace_callback(
			'#(@import\s+)(["\'])([^"\']+)\2#i',
			static function ( array $m ) use ( $directory, $origin, $eligible ): string {
				$rewritten = self::reference( $m[3], $directory, $origin, $eligible );

				return null === $rewritten ? $m[0] : $m[1] . $m[2] . $rewritten . $m[2];
			},
			$css
		) ?? $css );
	}

	/**
	 * One reference, rewritten — or null when it must be left as it was: another host, a
	 * `data:` URI, a bare fragment, or a path already carrying the prefix. Ineligible
	 * relative references are made absolute against the original stylesheet path.
	 *
	 * @param callable(string):bool $eligible Path eligibility check.
	 */
	private static function reference( string $raw, string $directory, string $origin, callable $eligible ): ?string {
		$value = trim( $raw );

		// A backslash in CSS is an escape (`url(a\)b.png)`) and re-escaping correctly is
		// not worth it for how rare these are.
		if ( '' === $value || false !== strpos( $value, '\\' ) || 0 !== preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
			return null;
		}

		foreach ( self::OPAQUE_PREFIXES as $prefix ) {
			if ( 0 === stripos( $value, $prefix ) ) {
				return null;
			}
		}

		$absolute = 1 === preg_match( '#^https?://#i', $value );
		if ( $absolute ) {
			if ( '' === $origin || 0 !== stripos( $value, $origin . '/' ) ) {
				return null;
			}
			$value = (string) substr( $value, strlen( $origin ) );
		} elseif ( 1 === preg_match( '/^[a-z][a-z0-9+.-]*:/i', $value ) ) {
			return null;
		}

		[ $path, $tail ] = self::split_tail( $value );
		$path            = self::absolute_path( $path, $directory );
		if ( '' === $path || StaticAssetProxy::has_proxy_prefix( $path )
			|| ! StaticAssetProxy::is_servable_extension( $path ) ) {
			return null;
		}
		if ( ! call_user_func( $eligible, $path ) ) {
			// Absolute references already resolve against the intended origin. Relative
			// references must not resolve against the prefixed stylesheet URL.
			return $absolute ? null : $origin . $path . $tail;
		}

		$suffix = StaticAssetProxy::is_compat_suffix_enabled() ? StaticAssetProxy::COMPAT_SUFFIX : '';

		return StaticAssetProxy::url_prefix() . ltrim( $path, '/' ) . $suffix . $tail;
	}

	/** Accept only an origin that is safe to place in a CSS URL. */
	private static function valid_origin( string $origin ): bool {
		return 1 === preg_match( '~^https?://(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])(?::[0-9]{1,5})?$~iD', $origin )
			&& false !== filter_var( $origin, FILTER_VALIDATE_URL );
	}

	/**
	 * Splits `?query` / `#fragment` off, so the extension test sees a filename and the
	 * suffix lands on the path rather than after `?ver=2`.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function split_tail( string $value ): array {
		$length = strcspn( $value, '?#' );

		return array( (string) substr( $value, 0, $length ), (string) substr( $value, $length ) );
	}

	/**
	 * Resolves a reference against the stylesheet's directory, the way a browser will.
	 * `..` is applied rather than left in the string, since {@see StaticAssetProxy::match()}
	 * refuses a path that still climbs.
	 */
	private static function absolute_path( string $path, string $directory ): string {
		if ( '' === $path ) {
			return '';
		}

		$path = '/' === $path[0] ? $path : $directory . $path;

		$out = array();
		foreach ( explode( '/', $path ) as $segment ) {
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

	/** The stylesheet's directory, with its trailing slash. */
	private static function directory_of( string $base_path ): string {
		$position = strrpos( $base_path, '/' );

		return false === $position ? '/' : (string) substr( $base_path, 0, $position + 1 );
	}
}
