<?php

namespace Durabl\Plugin\Tools;

defined( 'ABSPATH' ) || exit;

final class UrlUtil {
	/**
	 * Return `$url` only when it parses as a syntactically valid http/https
	 * URL — anything else (empty, `javascript:`, `data:`, relative path)
	 * collapses to null so the caller falls back to the safe default.
	 */
	public static function safe_url( string $url ): ?string {
		if ( '' === $url ) {
			return null;
		}
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = (string) ( $parts['host'] ?? '' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return null;
		}
		return $url;
	}

	/**
	 * Reduce an absolute URL to its path plus query, so the platform can
	 * resolve it against a site URL it already holds instead of trusting a full
	 * address from the request. Keeps working regardless of permalink style
	 * (`/wp-json/...` vs `/index.php?rest_route=...`) or a subdirectory install.
	 *
	 * The single source of this derivation: every panel contract that pushes a
	 * path (the connect callback and ownership-probe paths, the domain-verify
	 * token path, the checkout return path) must produce it identically, or the
	 * panel's exact-match checks drift apart per caller.
	 */
	public static function relative_route( string $url ): string {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return '' !== $query ? $path . '?' . $query : $path;
	}
}
