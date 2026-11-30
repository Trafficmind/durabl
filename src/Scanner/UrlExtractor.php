<?php
namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts URLs/hosts from database text and produces server-normalized
 * domain candidates for local blocklist lookup.
 */
class UrlExtractor {

	/** Parent-suffix candidates per host are capped to the last N labels. */
	private const MAX_CANDIDATE_LABELS = 7;

	/**
	 * File extensions that masquerade as a TLD: a `//`-anchored token like
	 * "//cdn/logo.png" parses to a host whose rightmost label is one of these, but
	 * is not a domain, so it yields no candidates.
	 *
	 * A deny list, not a TLD allowlist — an allowlist goes stale as new gTLDs are
	 * delegated, turning a miss into a false negative on a real domain. Extensions
	 * that are also delegated gTLDs (zip, mov) are intentionally absent.
	 */
	private const DENY_LISTED_TLD_EXTENSIONS = 'png jpg jpeg gif svg webp ico bmp tif tiff '
		. 'css js mjs map woff woff2 ttf eot otf '
		. 'mp3 mp4 webm avi wav ogg flv m4a '
		. 'pdf doc docx xls xlsx ppt pptx csv txt '
		. 'gz tar rar 7z '
		. 'php html htm xml json';

	/**
	 * Cached own-site hosts and www/non-www variants.
	 *
	 * @var string[]|null
	 */
	private $own_hosts;

	/**
	 * Token patterns scanned ([regex, capture group]). Matches only URLs anchored
	 * by `//` — scheme (`https://`) or scheme-relative (`//host`). Bare scheme-less
	 * domains are deliberately ignored: a `word.word` token (`bundle.min.js`, a
	 * version string) is rarely a link, so it was mostly noise. An optional
	 * userinfo segment is consumed first so a "user@host" URL resolves to the
	 * host, not the credentials label.
	 */
	private const URL_PATTERNS = array(
		array( '~(?:https?:)?//(?:[^\s/@<>"\']+@)?[a-z0-9][a-z0-9.-]{0,252}(?::\d{1,5})?(?:/[^\s<>"\']*)?~i', 0 ),
	);

	/**
	 * Extract URL-like tokens from free-form text and HTML attributes.
	 *
	 * Matching is incremental (preg_match + advancing offset, not preg_match_all)
	 * so a huge field can't force PCRE to allocate every match at once; with
	 * $limit > 0 collection stops once that many tokens are gathered.
	 *
	 * @param int $limit Maximum raw tokens to collect; 0 means unbounded.
	 * @return string[]
	 */
	public function extract_urls( string $text, int $limit = 0 ): array {
		if ( '' === $text ) {
			return array();
		}

		$urls    = array();
		$total   = 0;
		$length  = strlen( $text );
		$bounded = $limit > 0;
		foreach ( self::URL_PATTERNS as $spec ) {
			list( $pattern, $group ) = $spec;
			$offset                  = 0;

			while ( $offset < $length ) {
				if ( $bounded && $total >= $limit ) {
					break;
				}
				// Search from $offset instead of slicing $text — avoids copying a
				// large tail each iteration.
				if ( 1 !== preg_match( $pattern, $text, $matches, PREG_OFFSET_CAPTURE, $offset ) ) {
					break;
				}

				$urls[] = $matches[ $group ][0];
				++$total;

				// Advance past the whole match; max(1, …) guards against a
				// pathological zero-width match looping forever.
				$offset = $matches[0][1] + max( 1, strlen( $matches[0][0] ) );
			}

			if ( $bounded && $total >= $limit ) {
				break;
			}
		}

		$urls = array_values( array_unique( array_map( array( $this, 'trim_url' ), $urls ) ) );

		if ( $limit > 0 && count( $urls ) > $limit ) {
			$urls = array_slice( $urls, 0, $limit );
		}

		return $urls;
	}

	public function host_from_url( string $url ): ?string {
		$url = $this->trim_url( $url );
		if ( '' === $url || Str::starts_with( $url, '#' ) ) {
			return null;
		}

		$parse_url = Str::starts_with( $url, '//' ) ? 'http:' . $url : $url;
		if ( 1 !== preg_match( '~^[a-z][a-z0-9+.-]*://~i', $parse_url ) ) {
			$parse_url = 'http://' . ltrim( $parse_url, '/' );
		}

		$host = wp_parse_url( $parse_url, PHP_URL_HOST );

		return is_string( $host ) && '' !== $host ? $host : null;
	}

	/**
	 * Candidates for one host: the host plus its parent suffixes (≥2 labels each),
	 * limited to the last MAX_CANDIDATE_LABELS labels. IPv4 yields only itself —
	 * dot-suffixes of an IP are not domains.
	 *
	 * @return string[]
	 */
	public function candidate_domains( string $host ): array {
		$normalized = self::normalize_domain( $host );
		if ( null === $normalized ) {
			return array();
		}

		if ( 1 === preg_match( '/^\d{1,3}(?:\.\d{1,3}){3}$/', $normalized ) ) {
			return $this->is_own_host( $normalized ) ? array() : array( $normalized );
		}

		$parts = explode( '.', $normalized );
		$count = count( $parts );

		// Rightmost label is a file extension, not a TLD — not a domain.
		if ( isset( self::deny_listed_tld_extensions()[ $parts[ $count - 1 ] ] ) ) {
			return array();
		}

		$out = array();
		for ( $i = 0; $i <= $count - 2; $i++ ) {
			if ( $i > 0 && ( $count - $i ) > self::MAX_CANDIDATE_LABELS ) {
				continue;
			}
			$candidate = implode( '.', array_slice( $parts, $i ) );
			if ( ! $this->is_own_host( $candidate ) ) {
				$out[] = $candidate;
			}
		}

		return array_values( array_unique( $out ) );
	}

	public static function normalize_domain( string $raw ): ?string {
		$domain = trim( $raw );
		if ( '' === $domain ) {
			return null;
		}

		$comment = strpos( $domain, '#' );
		if ( false !== $comment ) {
			$domain = trim( (string) substr( $domain, 0, $comment ) );
		}
		$domain = rtrim( strtolower( $domain ), '.' );
		if ( '' === $domain || strlen( $domain ) > 253 ) {
			return null;
		}

		foreach ( explode( '.', $domain ) as $label ) {
			if ( '' === $label || strlen( $label ) > 63 ) {
				return null;
			}
			if ( 1 !== preg_match( '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label ) ) {
				return null;
			}
		}

		return $domain;
	}

	/**
	 * DENY_LISTED_TLD_EXTENSIONS as an extension => true map for O(1) lookup,
	 * cached for the request.
	 *
	 * @return array<string,true>
	 */
	private static function deny_listed_tld_extensions(): array {
		static $set = null;
		if ( null === $set ) {
			$set = array_fill_keys( explode( ' ', self::DENY_LISTED_TLD_EXTENSIONS ), true );
		}
		return $set;
	}

	private function trim_url( string $url ): string {
		return trim( $url, " \t\n\r\0\x0B\"'<>(),;" );
	}

	private function is_own_host( string $candidate ): bool {
		foreach ( $this->own_hosts() as $host ) {
			if ( $candidate === $host ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolve home/site hosts and their www/non-www variants.
	 *
	 * @return string[]
	 */
	private function own_hosts(): array {
		if ( null !== $this->own_hosts ) {
			return $this->own_hosts;
		}

		$hosts = array();
		foreach ( array( 'home_url', 'site_url' ) as $fn ) {
			if ( ! function_exists( $fn ) ) {
				continue;
			}
			$url  = (string) $fn();
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( ! is_string( $host ) || '' === $host ) {
				continue;
			}
			$normalized = self::normalize_domain( $host );
			if ( null === $normalized ) {
				continue;
			}
			$hosts[] = $normalized;
			if ( Str::starts_with( $normalized, 'www.' ) ) {
				$hosts[] = (string) substr( $normalized, 4 );
			} else {
				$hosts[] = 'www.' . $normalized;
			}
		}
		$this->own_hosts = array_values( array_unique( $hosts ) );
		return $this->own_hosts;
	}
}
