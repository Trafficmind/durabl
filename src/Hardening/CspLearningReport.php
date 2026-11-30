<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Logging\Redactor;

defined( 'ABSPATH' ) || exit;

/**
 * The packet CSP (Content Security Policy) learning mode's collector posts, read and
 * checked: `{ "p": "<hex>", "i": [ [ d, k, v, n ], … ] }`.
 *
 * The packet carries no URL and no text a firewall rule reads as an anomaly: `p` is the
 * page path's bytes in lowercase hexadecimal; in an item, `d` is an index into
 * {@see self::DIRECTIVES}, `k` an index into {@see self::KINDS}, `v` the host's bytes in
 * lowercase hexadecimal for a host kind or an index into {@see self::KEYWORDS} /
 * {@see self::SCHEMES} for `keyword` / `scheme`, and `n` the port (0 for none). The
 * source is built here, on the server, from closed lists and a strict host grammar; the
 * client is never trusted. Anyone can post one, so nothing that fails a check is kept.
 *
 * `assets/js/csp-learning.js` holds copies of the four lists, in the same order.
 */
final class CspLearningReport {

	/** The largest body parsed, in bytes: a larger one is ignored. */
	public const MAX_BYTES = 8192;

	/** The most items one packet may carry. */
	public const MAX_ITEMS = 50;

	/** The longest source or page stored: the width of their columns. */
	public const MAX_LENGTH = 191;

	/**
	 * The directives a browser reports that learning mode records, by index. The entry at
	 * {@see self::RESERVED_DIRECTIVE} is never recorded.
	 */
	public const DIRECTIVES = array(
		'default-src',
		'script-src',
		'script-src-elem',
		'script-src-attr',
		'style-src',
		'style-src-elem',
		'style-src-attr',
		'img-src',
		'font-src',
		'connect-src',
		'media-src',
		'object-src',
		'manifest-src',
		'frame-src',
		'child-src',
		'worker-src',
		'base-uri',
		'form-action',
	);

	/**
	 * The index of `default-src` in {@see self::DIRECTIVES}, kept so every other index keeps
	 * its meaning, and refused: a browser reports the specific directive a resource needed,
	 * so `default-src` comes only from an old browser's fallback or a forged packet, and
	 * learning mode never allows a source into `default-src`.
	 */
	public const RESERVED_DIRECTIVE = 0;

	/** Host kinds and their default ports, which a source never carries. */
	public const HOST_KINDS = array(
		'https' => 443,
		'http'  => 80,
		'wss'   => 443,
		'ws'    => 80,
	);

	public const KIND_KEYWORD = 'keyword';
	public const KIND_SCHEME  = 'scheme';

	/** The kinds an item names by index: the host kinds of {@see self::HOST_KINDS}, then the keyword and the scheme. */
	public const KINDS = array( 'https', 'http', 'wss', 'ws', self::KIND_KEYWORD, self::KIND_SCHEME );

	/** The keywords a report can name, written without their quotes. */
	public const KEYWORDS = array( 'unsafe-inline', 'unsafe-eval', 'wasm-unsafe-eval' );

	/** The schemes a report can name, written without their colon. */
	public const SCHEMES = array( 'data', 'blob', 'filesystem', 'mediastream' );

	/** The largest TCP port. */
	private const PORT_LIMIT = 65535;

	/** The longest host name. */
	private const HOST_LIMIT = 253;

	/** One label of a host name: letters, digits and inner hyphens, 63 at most. */
	private const LABEL = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

	/** A page: a path of printable ASCII without a query or a fragment. */
	private const PAGE = '~^/[\x21-\x22\x24-\x3E\x40-\x7E]*$~D';

	/** Bytes as the collector writes them: lowercase hexadecimal, two digits each. */
	private const HEX = '/^(?:[0-9a-f]{2})+$/D';

	/**
	 * The page and the `[ directive, source ]` pairs of a packet, repeats removed, or null
	 * when the packet has no valid page or is not a packet at all. An item failing a
	 * check is left out; the others stay.
	 *
	 * @param mixed  $packet    The decoded JSON body.
	 * @param string $home      This blog's `home_url()`: its origin reads as `'self'`.
	 * @param bool   $multisite Whether the page is stored with the blog's host in front.
	 * @return array{page: string, sources: list<array{0: string, 1: string}>}|null
	 */
	public static function parse( $packet, string $home, bool $multisite ): ?array {
		if ( ! is_array( $packet ) || ! isset( $packet['p'], $packet['i'] ) || ! is_array( $packet['i'] ) ) {
			return null;
		}
		if ( count( $packet['i'] ) > self::MAX_ITEMS || array_values( $packet['i'] ) !== $packet['i'] ) {
			return null;
		}

		$page = self::page( self::bytes( $packet['p'] ), $home, $multisite );
		if ( null === $page ) {
			return null;
		}

		$home_origin = self::home_origin( $home );
		$sources     = array();
		foreach ( $packet['i'] as $item ) {
			$pair = self::item( $item, $home_origin );
			if ( null !== $pair ) {
				$sources[ $pair[0] . ' ' . $pair[1] ] = $pair;
			}
		}

		return array(
			'page'    => $page,
			'sources' => array_values( $sources ),
		);
	}

	/**
	 * The bytes a hexadecimal value names, or null for anything but lowercase pairs of
	 * hexadecimal digits.
	 *
	 * @param mixed $value
	 */
	private static function bytes( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( self::HEX, $value ) ) {
			return null;
		}

		$bytes = hex2bin( $value );

		return false === $bytes ? null : $bytes;
	}

	/**
	 * The page as stored: the path redacted as the request log redacts its paths
	 * ({@see Redactor::redact_path()}: a sign-in or unsubscribe token in a segment), with
	 * the blog's host in front on a network.
	 */
	private static function page( ?string $path, string $home, bool $multisite ): ?string {
		if ( null === $path || 1 !== preg_match( self::PAGE, $path ) ) {
			return null;
		}

		// A redaction the regex engine gave up on is the bare marker, which is no path.
		$path = Redactor::redact_path( $path );
		if ( 1 !== preg_match( self::PAGE, $path ) ) {
			return null;
		}

		if ( $multisite ) {
			$host = wp_parse_url( $home, PHP_URL_HOST );
			if ( ! is_string( $host ) || '' === $host ) {
				return null;
			}
			$path = strtolower( $host ) . $path;
		}

		return strlen( $path ) <= self::MAX_LENGTH ? $path : null;
	}

	/**
	 * One item as `[ directive, source ]`, or null.
	 *
	 * @param mixed $item
	 * @return array{0: string, 1: string}|null
	 */
	private static function item( $item, ?string $home_origin ): ?array {
		if ( ! is_array( $item ) || array( 0, 1, 2, 3 ) !== array_keys( $item ) ) {
			return null;
		}

		list( $directive, $kind, $value, $port ) = $item;
		if ( ! is_int( $directive ) || self::RESERVED_DIRECTIVE === $directive || ! isset( self::DIRECTIVES[ $directive ] ) ) {
			return null;
		}
		if ( ! is_int( $kind ) || ! isset( self::KINDS[ $kind ] ) || ! is_int( $port ) || $port < 0 || $port > self::PORT_LIMIT ) {
			return null;
		}

		$source = self::source( self::KINDS[ $kind ], $value, $port, $home_origin );

		return null === $source ? null : array( self::DIRECTIVES[ $directive ], $source );
	}

	/**
	 * The source an item names, or null when it fails its kind's grammar.
	 *
	 * @param mixed $value An index into the kind's list, or the host's bytes in hexadecimal.
	 */
	private static function source( string $kind, $value, int $port, ?string $home_origin ): ?string {
		if ( self::KIND_KEYWORD === $kind ) {
			return 0 === $port && is_int( $value ) && isset( self::KEYWORDS[ $value ] ) ? "'" . self::KEYWORDS[ $value ] . "'" : null;
		}
		if ( self::KIND_SCHEME === $kind ) {
			return 0 === $port && is_int( $value ) && isset( self::SCHEMES[ $value ] ) ? self::SCHEMES[ $value ] . ':' : null;
		}

		$bytes = self::bytes( $value );
		$host  = null === $bytes ? null : self::host( $bytes );
		if ( null === $host ) {
			return null;
		}

		$source = self::origin( $kind, $host, $port );
		if ( $source === $home_origin ) {
			return "'self'";
		}

		return strlen( $source ) <= self::MAX_LENGTH ? $source : null;
	}

	/**
	 * The host in lowercase when it passes the grammar CORS origins use
	 * ({@see CorsPolicy::ORIGIN_PARTS}: letters, digits, dots and hyphens, or a bracketed
	 * IPv6 address) and every label is well formed; null otherwise.
	 */
	private static function host( string $value ): ?string {
		$parts = CorsPolicy::origin_parts( 'https://' . $value );
		if ( null === $parts || null !== $parts[2] ) {
			return null;
		}

		$host = $parts[1];
		if ( '[' === $host[0] ) {
			return false !== filter_var( substr( $host, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? $host : null;
		}

		if ( strlen( $host ) > self::HOST_LIMIT ) {
			return null;
		}
		foreach ( explode( '.', $host ) as $label ) {
			if ( 1 !== preg_match( self::LABEL, $label ) ) {
				return null;
			}
		}

		return $host;
	}

	/** `kind://host[:port]`, the kind's default port left out. */
	private static function origin( string $kind, string $host, int $port ): string {
		return $kind . '://' . $host . ( 0 === $port || ( self::HOST_KINDS[ $kind ] ?? 0 ) === $port ? '' : ':' . $port );
	}

	/**
	 * Whether a request's `Origin` header names this blog's origin: the scheme, host and
	 * port of `$home`, compared as {@see self::parse()} compares a host with it for
	 * `'self'` (lowercase, default port dropped). `null` and anything unparsed is not.
	 */
	public static function is_home_origin( string $origin, string $home ): bool {
		$own = self::home_origin( $home );

		return null !== $own && self::home_origin( trim( $origin ) ) === $own;
	}

	/** This blog's origin as {@see self::origin()} writes it, or null without one. */
	private static function home_origin( string $home ): ?string {
		$parts = wp_parse_url( $home );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! isset( self::HOST_KINDS[ $scheme ] ) ) {
			return null;
		}

		return self::origin( $scheme, strtolower( (string) $parts['host'] ), isset( $parts['port'] ) ? (int) $parts['port'] : 0 );
	}
}
