<?php

namespace Durabl\Plugin\CacheHeaders;

use Durabl\Plugin\Access\NetworkOptions;

defined( 'ABSPATH' ) || exit;

/**
 * The one cache rule the Page caching card creates in the bound zone: it lets the edge
 * store HTML pages, for exactly as long as the site's own `Cache-Control` says, and
 * leaves that header to the browser untouched.
 *
 * - `edge_ttl: bypass_dy_default` — the lifetime comes from the site's header, and a
 *   response without one is not stored, so the rule caches nothing the plugin (or the
 *   site) did not mark cacheable.
 * - `origin_cache_control: true` — the edge honours `no-store`/`private` and leaves the
 *   headers alone, so neither the zone's Browser TTL nor `browser_ttl` replaces them.
 * - The expression matches every request except the static files the edge already
 *   caches by default (the same 56 extensions as go-web-server's default list) and the
 *   requests of a signed-in user, which carry `wordpress_logged_in_*` (or the site's own
 *   `LOGGED_IN_COOKIE`): those go to the site, so a user who signs in is never served the
 *   anonymous copy this rule stored. Another zone rule that caches pages without that
 *   test can still serve it to them.
 *
 * Every parameter is a constant: the route that creates the rule takes no body.
 * Which rule is ours is remembered per zone in a born-network option, read only by
 * the admin (never on the request path, so outside `keys()` and the prime).
 */
final class EdgeRule {

	public const OPTION = DURABL_PREFIX . 'cache_headers_edge_rule';

	public const NAME = 'Durabl: Cache headers';

	/** The extensions the edge caches without a rule (go-web-server `isRequestCacheableByDefault`). */
	public const STATIC_EXTENSIONS = array(
		'7z',
		'avi',
		'avif',
		'apk',
		'bin',
		'bmp',
		'bz2',
		'class',
		'css',
		'csv',
		'doc',
		'docx',
		'dmg',
		'ejs',
		'eot',
		'eps',
		'exe',
		'flac',
		'gif',
		'gz',
		'ico',
		'iso',
		'jar',
		'jpg',
		'jpeg',
		'js',
		'mid',
		'midi',
		'mkv',
		'mp3',
		'mp4',
		'ogg',
		'otf',
		'pdf',
		'pict',
		'pls',
		'png',
		'ppt',
		'pptx',
		'ps',
		'rar',
		'svg',
		'svgz',
		'swf',
		'tar',
		'tif',
		'tiff',
		'ttf',
		'webm',
		'webp',
		'woff',
		'woff2',
		'xls',
		'xlsx',
		'zip',
		'zst',
	);

	/** The longest rule id stored; the panel's are UUIDs. */
	private const ID_MAX_LENGTH = 64;

	/** The cookie name prefix WordPress sets for a signed-in user (`LOGGED_IN_COOKIE`). */
	public const SIGNED_IN_COOKIE = 'wordpress_logged_in_';

	/**
	 * What a `LOGGED_IN_COOKIE` set in wp-config.php may hold to be quoted in the expression:
	 * an RFC 6265 token, which never holds the `"` or `\` the expression's string would need escaped.
	 */
	private const COOKIE_NAME_PATTERN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/';

	/** The rule's expression: every request but the edge's default static files and a signed-in user's. */
	public static function expression(): string {
		return 'not (file_extension in ["' . implode( '","', self::STATIC_EXTENSIONS ) . '"])'
			. ' and not (cookie contains "' . self::signed_in_cookie() . '")';
	}

	/**
	 * The sign-in cookie name the expression tests for: the default prefix, or the name a
	 * site set in wp-config.php in its place, which carries no such prefix.
	 */
	public static function signed_in_cookie(): string {
		if ( defined( 'LOGGED_IN_COOKIE' ) ) {
			$name = (string) LOGGED_IN_COOKIE;
			if ( 0 !== strpos( $name, self::SIGNED_IN_COOKIE ) && 1 === preg_match( self::COOKIE_NAME_PATTERN, $name ) ) {
				return $name;
			}
		}

		return self::SIGNED_IN_COOKIE;
	}

	/**
	 * The action parameters that make the rule follow the site's headers: store, for as
	 * long as `Cache-Control` says, honouring `no-store`/`private`. A rule without any one
	 * of them stores what the site marked personal, so the plugin never switches on or
	 * adopts such a rule. `browser_ttl` is not among them — the edge ignores it while
	 * `origin_cache_control` is on. Sent to the tab by `GET /cache-headers`, which flags
	 * a rule that lost one of them.
	 */
	public const REQUIRED_PARAMETERS = array(
		'cache'                => true,
		'edge_ttl'             => array( 'mode' => 'bypass_dy_default' ),
		'origin_cache_control' => true,
	);

	/**
	 * The rule's action parameters, in the panel's create shape.
	 *
	 * @return array<string, mixed>
	 */
	public static function action_parameters(): array {
		return self::REQUIRED_PARAMETERS + array( 'browser_ttl' => array( 'mode' => 'respect_origin' ) );
	}

	/**
	 * Whether a panel rule row has our name and expression. How a rule created before
	 * its id was recorded is recognised; whether it may be used is {@see self::follows_headers()}.
	 *
	 * @param array<string, mixed> $rule
	 */
	public static function matches( array $rule ): bool {
		return self::NAME === ( $rule['name'] ?? null ) && self::keeps_expression( $rule );
	}

	/**
	 * Whether a panel rule row still carries our expression. A rule recorded as ours whose
	 * expression changed — on the Rules tab, or by an earlier build — may match a signed-in
	 * user's requests, so it is treated as changed by hand.
	 *
	 * @param array<string, mixed> $rule
	 */
	public static function keeps_expression( array $rule ): bool {
		return self::expression() === ( $rule['expression'] ?? null );
	}

	/**
	 * Whether a panel rule row still carries every {@see self::REQUIRED_PARAMETERS} value.
	 *
	 * @param array<string, mixed> $rule
	 */
	public static function follows_headers( array $rule ): bool {
		$params = isset( $rule['action_parameters'] ) && is_array( $rule['action_parameters'] ) ? $rule['action_parameters'] : array();

		return self::contains( $params, self::REQUIRED_PARAMETERS );
	}

	/** The id of our rule in `$zone`, or null when none is recorded for that zone. */
	public static function id_for_zone( string $zone ): ?string {
		$stored = NetworkOptions::get( self::OPTION, null );

		if ( ! is_array( $stored ) || ( $stored['zone'] ?? null ) !== $zone ) {
			return null;
		}

		$id = $stored['id'] ?? null;

		return is_string( $id ) && self::valid_id( $id ) ? $id : null;
	}

	/** Record `$id` as our rule in `$zone`. */
	public static function remember( string $zone, string $id ): bool {
		if ( ! self::valid_id( $id ) ) {
			return false;
		}

		return NetworkOptions::put(
			self::OPTION,
			array(
				'zone' => $zone,
				'id'   => $id,
			),
			false
		);
	}

	/**
	 * Whether `$actual` holds every value of `$expected`, nested arrays compared the same
	 * way; keys `$expected` does not name are ignored.
	 *
	 * @param array<mixed> $actual
	 * @param array<mixed> $expected
	 */
	private static function contains( array $actual, array $expected ): bool {
		foreach ( $expected as $key => $value ) {
			if ( ! array_key_exists( $key, $actual ) ) {
				return false;
			}
			if ( is_array( $value ) ) {
				if ( ! is_array( $actual[ $key ] ) || ! self::contains( $actual[ $key ], $value ) ) {
					return false;
				}
			} elseif ( $actual[ $key ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/** A non-empty id the `caching/rules/{id}` route can address. */
	public static function valid_id( string $id ): bool {
		return '' !== $id && strlen( $id ) <= self::ID_MAX_LENGTH && false === strpos( $id, '/' );
	}
}
