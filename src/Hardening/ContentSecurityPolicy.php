<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The CSP (Content Security Policy) on Settings → Security headers: its rows, their
 * defaults, the shape a stored or submitted policy is coerced into, and the rules a
 * ticked row must meet.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`, each source row named
 * after the directive it sends. Source rows and `embedding_domains` hold a list of
 * sources, `frame-ancestors` one of `FRAME_ANCESTORS_CHOICES`, the sandbox row a list
 * of tokens, the upgrade row a flag. The rules are the same as `fieldError()`/
 * `policyErrors()` in the frontend's `pages/settings/headers/securityHeaders.js`. An
 * unticked row is a draft and is never checked.
 */
final class ContentSecurityPolicy extends HeaderPolicy {

	public const SANDBOX                   = 'sandbox';
	public const UPGRADE_INSECURE_REQUESTS = 'upgrade-insecure-requests';
	public const FRAME_ANCESTORS           = 'frame-ancestors';

	/**
	 * The origins besides `frame-ancestors`' choice that may embed a page. Never a
	 * directive of its own: {@see CspHeaders::value()} adds them to `frame-ancestors`.
	 */
	public const EMBEDDING_DOMAINS = 'embedding_domains';

	/** The source-list directives, in the order the card lists them. */
	public const SOURCE_DIRECTIVES = array(
		'default-src',
		'script-src',
		'style-src',
		'img-src',
		'font-src',
		'connect-src',
		'media-src',
		'object-src',
		'child-src',
		'worker-src',
		'manifest-src',
		'script-src-elem',
		'script-src-attr',
		'style-src-elem',
		'style-src-attr',
		'base-uri',
		'form-action',
	);

	/** The values the `frame-ancestors` row offers, the first its default. */
	public const FRAME_ANCESTORS_CHOICES = array( 'self', 'none' );

	/** The sandbox tokens the card offers; anything else is dropped. */
	public const SANDBOX_TOKENS = array(
		'allow-downloads',
		'allow-forms',
		'allow-modals',
		'allow-orientation-lock',
		'allow-pointer-lock',
		'allow-popups',
		'allow-popups-to-escape-sandbox',
		'allow-presentation',
		'allow-same-origin',
		'allow-scripts',
		'allow-top-navigation',
	);

	/**
	 * The recommended source rows and their sources, offered unticked: what a clean
	 * WordPress with a default theme loads (inline scripts and styles, avatars from
	 * Gravatar, emoji images from `s.w.org`, data URLs in images and fonts, and the
	 * `blob:` worker that core's emoji loader starts on every front-end page since
	 * WordPress 6.3).
	 */
	public const DEFAULT_SOURCES = array(
		'default-src' => array( "'self'" ),
		'script-src'  => array( "'self'", "'unsafe-inline'" ),
		'style-src'   => array( "'self'", "'unsafe-inline'" ),
		'img-src'     => array( "'self'", 'data:', 'https://secure.gravatar.com', 'https://s.w.org' ), // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- a CSP source allowing core's own emoji images, not a file this plugin loads.
		'font-src'    => array( "'self'", 'data:' ),
		'connect-src' => array( "'self'" ),
		'object-src'  => array( "'none'" ),
		'worker-src'  => array( "'self'", 'blob:' ),
		'base-uri'    => array( "'self'" ),
		'form-action' => array( "'self'" ),
	);

	/**
	 * The unticked source rows whose draft is not `'self'`. `'self'` names no origin an
	 * attribute could come from, so the two attribute rows say `'none'` (no inline
	 * event handlers) and `'unsafe-inline'` (inline styles, which WordPress core and
	 * themes print).
	 */
	public const DRAFT_SOURCES = array(
		'script-src-attr' => array( "'none'" ),
		'style-src-attr'  => array( "'unsafe-inline'" ),
	);

	/** The most sources a row holds. */
	public const MAX_SOURCES = 100;

	/** The longest source a submitted row may hold, in bytes. */
	public const MAX_SOURCE_LENGTH = 255;

	/**
	 * The keywords a source list may hold, written without their quotes. Compared
	 * case-insensitively, as browsers do.
	 */
	public const KEYWORDS = array(
		'self',
		'none',
		'unsafe-inline',
		'unsafe-eval',
		'strict-dynamic',
		'unsafe-hashes',
		'report-sample',
		'wasm-unsafe-eval',
	);

	public const ERROR_REQUIRED         = 'required';
	public const ERROR_SEPARATOR        = 'separator';
	public const ERROR_CHARACTER        = 'character';
	public const ERROR_NONE_COMBINED    = 'none_combined';
	public const ERROR_UNQUOTED_KEYWORD = 'unquoted_keyword';
	public const ERROR_TOO_MANY         = 'too_many';
	public const ERROR_ANCESTOR_SOURCE  = 'ancestor_source';

	/** A nonce or a hash source without its quotes: `nonce-…`, `sha256-…`, `sha384-…`, `sha512-…`. */
	private const NONCE_OR_HASH = '/^(?:nonce|sha256|sha384|sha512)-[A-Za-z0-9+\/_-]+={0,2}$/iD';

	/**
	 * An origin allowed to embed a page: `http(s)://` and an ASCII host, optionally
	 * starting with `*.`, or a bracketed IPv6 address, then an optional port. No path,
	 * query or userinfo. The frontend's `ANCESTOR_SOURCE` is the same pattern.
	 */
	private const ANCESTOR_SOURCE = '~^https?://(?:(?:\*\.)?[a-z0-9.-]+|\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?$~iD';

	/** The largest TCP port. */
	private const PORT_LIMIT = 65535;

	/**
	 * The policy a new installation starts with: switched off and nothing ticked, so
	 * nothing is sent until the administrator ticks a row — the rows of
	 * `DEFAULT_SOURCES` on their sources, every other source row on `'self'` (or its
	 * `DRAFT_SOURCES` entry), `frame-ancestors` on `self`, no embedding domains, an
	 * empty sandbox and the upgrade switch off.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function defaults(): array {
		$fields = array();
		foreach ( self::SOURCE_DIRECTIVES as $directive ) {
			$fields[ $directive ] = array(
				'send'  => false,
				'value' => self::DEFAULT_SOURCES[ $directive ]
					?? self::DRAFT_SOURCES[ $directive ]
					?? array( "'self'" ),
			);
		}

		$fields[ self::FRAME_ANCESTORS ]           = array(
			'send'  => false,
			'value' => self::FRAME_ANCESTORS_CHOICES[0],
		);
		$fields[ self::EMBEDDING_DOMAINS ]         = array(
			'send'  => false,
			'value' => array(),
		);
		$fields[ self::SANDBOX ]                   = array(
			'send'  => false,
			'value' => array(),
		);
		$fields[ self::UPGRADE_INSECURE_REQUESTS ] = array(
			'send'  => false,
			'value' => false,
		);

		return array(
			'enabled' => false,
			'fields'  => $fields,
		);
	}

	/**
	 * Any stored or submitted value as a complete policy ({@see HeaderPolicy::normalize()}).
	 * A `frame-ancestors` row stored as a source list moves the origins in it that
	 * {@see self::is_ancestor_source()} accepts to `embedding_domains`, with the same
	 * tick, while that row is not stored yet; its keyword becomes the row's choice
	 * ({@see self::value()}).
	 *
	 * @param mixed $value
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function normalize( $value ): array {
		$policy = parent::normalize( $value );

		$fields = is_array( $value ) && isset( $value['fields'] ) && is_array( $value['fields'] ) ? $value['fields'] : array();
		$stored = isset( $fields[ self::FRAME_ANCESTORS ] ) && is_array( $fields[ self::FRAME_ANCESTORS ] ) ? $fields[ self::FRAME_ANCESTORS ] : array();
		$list   = $stored['value'] ?? null;

		if ( array_key_exists( self::EMBEDDING_DOMAINS, $fields )
			|| ! is_string( $list )
			|| in_array( $list, self::FRAME_ANCESTORS_CHOICES, true )
		) {
			return $policy;
		}

		$domains = array_values( array_filter( self::source_list( $list ), array( self::class, 'is_ancestor_source' ) ) );
		if ( array() !== $domains ) {
			$policy['fields'][ self::EMBEDDING_DOMAINS ] = array(
				'send'  => $policy['fields'][ self::FRAME_ANCESTORS ]['send'],
				'value' => $domains,
			);
		}

		return $policy;
	}

	/**
	 * The sources of a source list written as text: split on ASCII whitespace,
	 * empties dropped.
	 *
	 * @return string[]
	 */
	public static function sources( string $value ): array {
		$sources = preg_split( '/[\x09-\x0D\x20]+/', $value, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $sources ) ? $sources : array();
	}

	/**
	 * Whether a source is an origin `frame-ancestors` may name beside its choice:
	 * `http(s)://host[:port]`, the host optionally starting with `*.`.
	 */
	public static function is_ancestor_source( string $source ): bool {
		return 1 === preg_match( self::ANCESTOR_SOURCE, $source, $parts )
			&& ( ! isset( $parts[1] ) || (int) $parts[1] <= self::PORT_LIMIT );
	}

	/**
	 * Why one ticked row would be refused, or null. The sandbox may be empty (the
	 * strictest sandbox), the upgrade switch is never wrong and `frame-ancestors` is
	 * always one of its choices once read.
	 *
	 * @param mixed $value
	 */
	protected static function field_error( string $key, $value ): ?string {
		if ( self::SANDBOX === $key || self::UPGRADE_INSECURE_REQUESTS === $key || self::FRAME_ANCESTORS === $key ) {
			return null;
		}

		$sources = is_array( $value ) ? $value : array();
		if ( array() === $sources ) {
			return self::ERROR_REQUIRED;
		}

		if ( self::EMBEDDING_DOMAINS === $key ) {
			foreach ( $sources as $source ) {
				if ( ! self::is_ancestor_source( (string) $source ) ) {
					return self::ERROR_ANCESTOR_SOURCE;
				}
			}

			return null;
		}

		if ( count( $sources ) > self::MAX_SOURCES ) {
			return self::ERROR_TOO_MANY;
		}

		// Whitespace ends a source, a semicolon the directive and a comma the policy.
		foreach ( $sources as $source ) {
			if ( 1 === preg_match( '/[\x09-\x0D\x20;,]/', (string) $source ) ) {
				return self::ERROR_SEPARATOR;
			}
		}

		// A source is printable ASCII; an internationalized domain name is entered in
		// its punycode form.
		foreach ( $sources as $source ) {
			if ( 1 === preg_match( '/[^\x21-\x7E]/', (string) $source ) ) {
				return self::ERROR_CHARACTER;
			}
		}

		// A keyword without its quotes is read as a host name.
		foreach ( $sources as $source ) {
			if ( self::is_unquoted_keyword( (string) $source ) ) {
				return self::ERROR_UNQUOTED_KEYWORD;
			}
		}

		// Browsers ignore `'none'` beside any other source.
		if ( count( $sources ) > 1 ) {
			foreach ( $sources as $source ) {
				if ( "'none'" === strtolower( (string) $source ) ) {
					return self::ERROR_NONE_COMBINED;
				}
			}
		}

		return null;
	}

	/**
	 * Whether a submitted row value has its row's type: a flag for the upgrade switch,
	 * a list of strings for the sandbox, one of `FRAME_ANCESTORS_CHOICES` for
	 * `frame-ancestors`, and for the source rows and `embedding_domains` a list of at
	 * most `MAX_SOURCES` strings of at most `MAX_SOURCE_LENGTH` bytes each.
	 *
	 * @param mixed $value
	 */
	protected static function accepts( string $key, $value ): bool {
		if ( self::UPGRADE_INSECURE_REQUESTS === $key ) {
			return self::is_flag( $value );
		}

		if ( self::SANDBOX === $key ) {
			return self::is_string_list( $value );
		}

		if ( self::FRAME_ANCESTORS === $key ) {
			return is_string( $value ) && in_array( $value, self::FRAME_ANCESTORS_CHOICES, true );
		}

		if ( ! self::is_string_list( $value ) || count( $value ) > self::MAX_SOURCES ) {
			return false;
		}

		foreach ( $value as $source ) {
			if ( strlen( $source ) > self::MAX_SOURCE_LENGTH ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * One row's value in its row's type. The sandbox keeps only the tokens the card
	 * offers. A source list reads tolerantly ({@see self::source_list()}).
	 * `frame-ancestors` stored as a source list reads `self` when it holds `'self'`,
	 * else `none` when it holds `'none'` or an origin {@see self::is_ancestor_source()}
	 * accepts, else its default. A list of origins alone allowed only those sites, so it
	 * reads `none` and the moved embedding domains are sent alone, as before.
	 *
	 * @param mixed $value
	 * @param mixed $fallback
	 * @return mixed
	 */
	protected static function value( string $key, $value, $fallback ) {
		if ( self::UPGRADE_INSECURE_REQUESTS === $key ) {
			return self::boolean( $value );
		}

		if ( self::SANDBOX === $key ) {
			if ( ! is_array( $value ) ) {
				return $fallback;
			}

			$tokens = array();
			foreach ( $value as $token ) {
				if ( is_string( $token ) && in_array( $token, self::SANDBOX_TOKENS, true ) && ! in_array( $token, $tokens, true ) ) {
					$tokens[] = $token;
				}
			}

			return $tokens;
		}

		if ( self::FRAME_ANCESTORS === $key ) {
			if ( ! is_string( $value ) ) {
				return $fallback;
			}

			if ( in_array( $value, self::FRAME_ANCESTORS_CHOICES, true ) ) {
				return $value;
			}

			$keywords = array_map( 'strtolower', self::source_list( $value ) );
			if ( in_array( "'self'", $keywords, true ) ) {
				return 'self';
			}

			if ( in_array( "'none'", $keywords, true ) ) {
				return 'none';
			}

			foreach ( self::source_list( $value ) as $source ) {
				if ( self::is_ancestor_source( $source ) ) {
					return 'none';
				}
			}

			return $fallback;
		}

		if ( ! is_string( $value ) && ! is_array( $value ) ) {
			return $fallback;
		}

		return self::source_list( $value );
	}

	/**
	 * A stored source list as a list: text split on ASCII whitespace, a list's strings
	 * kept as they are (other items dropped), control characters folded into spaces so
	 * no stored value can split a header line, empties and repeats dropped. Keywords
	 * repeat whatever their case.
	 *
	 * @param string|array<mixed> $value
	 * @return string[]
	 */
	private static function source_list( $value ): array {
		$items = is_string( $value )
			? self::sources( ResponseHeaders::fold_control_characters( $value ) )
			: array_filter( $value, 'is_string' );

		$sources = array();
		$seen    = array();
		foreach ( $items as $item ) {
			$item = ResponseHeaders::fold_control_characters( $item );
			$key  = self::is_keyword( $item ) ? strtolower( $item ) : $item;
			if ( '' === $item || isset( $seen[ $key ] ) ) {
				continue;
			}

			$seen[ $key ] = true;
			$sources[]    = $item;
		}

		return $sources;
	}

	/**
	 * Whether a source is a quoted keyword (`KEYWORDS`), whatever its case.
	 */
	private static function is_keyword( string $source ): bool {
		return 1 === preg_match( "/^'([a-z-]+)'$/iD", $source, $match )
			&& in_array( strtolower( $match[1] ), self::KEYWORDS, true );
	}

	/**
	 * Whether a source is a keyword, a nonce or a hash written without its single
	 * quotes, whatever its case.
	 */
	private static function is_unquoted_keyword( string $source ): bool {
		return in_array( strtolower( $source ), self::KEYWORDS, true )
			|| 1 === preg_match( self::NONCE_OR_HASH, $source );
	}
}
