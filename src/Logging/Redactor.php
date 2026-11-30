<?php

namespace Durabl\Plugin\Logging;

defined( 'ABSPATH' ) || exit;

/**
 * The one vocabulary of secrets every log sink shares: the request log, the action
 * log, the scan log, the visitor metric log, the file logger with its fatal handler,
 * and the OWASP match evidence.
 *
 * Two kinds of match. A **name** hides a value wherever it travels — a query or form
 * parameter, a JSON field, a context key. A **shape** hides a value whatever it is
 * called — an `Authorization` value, a bearer token, a JWT, a WooCommerce or OAuth
 * 1.0a key, a long hex string — and is what catches a secret interpolated into a
 * message, an exception or a URL path.
 *
 * Two scopes decide how far the name heuristic reaches. {@see self::CREDENTIALS} hides
 * credentials and payment data, and is what the plugin's own tables store: Live Traffic,
 * the audit log, the scan log, the visitor metric log and the OWASP evidence, all read
 * on this installation's own admin screens, where an attack sent in an ordinary field
 * has to stay readable. {@see self::PERSONAL}, the default, also hides personal contact data, and is
 * what leaves those screens: the file log shipped to the platform, the fatal handler and
 * the server's PHP error log.
 *
 * Only the secret changes: names, order, separators and every other byte stay as they
 * were, and the replacement is one constant marker that reveals neither the content
 * nor the length. Redaction runs before a sink stores or cuts anything, so a cut can
 * never land inside an unredacted value.
 *
 * Every pattern runs in linear time, since the text is often attacker-controlled (a
 * request body inside OWASP evidence), and redaction fails closed: when the regex
 * engine gives up, the whole text is replaced by the marker rather than kept.
 */
final class Redactor {

	/** Replacement value: constant, so it reveals neither content nor length. */
	public const MARKER = '[REDACTED]';

	/** Credentials and payment data: what the plugin's own tables are redacted for. */
	public const CREDENTIALS = 'credentials';

	/** Credentials, payment data and personal contact data: what leaves the site's screens. */
	public const PERSONAL = 'personal';

	/**
	 * Parameter names whose values are always hidden, matched exactly once the name is
	 * read the way PHP files it ({@see self::php_name()}). The word heuristic of
	 * {@see self::is_secret_name()} applies on top, to a URL's query as to any field.
	 */
	public const SENSITIVE_PARAMS = array(
		// Sign-in, password reset and confirmation links.
		'key',
		'pwd',
		'password',
		'pass1',
		'pass2',
		'user_pass',
		'post_password',
		'confirm_key',
		'newuseremail',
		'adminhash',
		'token',
		// Nonces.
		'_wpnonce',
		'_ajax_nonce',
		'security',
		// API keys: WooCommerce REST keys, OAuth 1.0a and OAuth 2.0.
		'consumer_key',
		'consumer_secret',
		'oauth_consumer_key',
		'oauth_token',
		'oauth_signature',
		'oauth_verifier',
		'access_token',
		'refresh_token',
		'id_token',
		'client_secret',
		'api_key',
		'secret',
		'signature',
		'code',
		'state',
		// The plugin's own CAPTCHA email proof.
		'tm_rc_verify',
		// The plugin's own custom sign-in and registration addresses.
		'login_path',
		'registration_path',
	);

	/** Words that mark a secret field wherever they appear in a part of its name. */
	private const SECRET_WORDS = array( 'pass', 'pwd', 'secret', 'token', 'nonce', 'credential', 'authorization', 'jwt', 'bearer', 'proof', 'license', 'signature', 'cookie', 'session', 'sessid', 'captcha', 'card', 'cvc', 'csc' );

	/** Short words that mark a secret field only as a whole part: inside a word they are too common. */
	private const SECRET_PARTS = array( 'key', 'auth', 'code', 'card', 'hash', 'pin', 'otp', 'cvv', 'iban', 'verify', 'salt', 'cc', 'ccnum', 'exp', 'expiry' );

	/** Whole parts that mark personal contact data, hidden only in the {@see self::PERSONAL} scope. */
	private const PERSONAL_PARTS = array( 'phone', 'number' );

	/** Parts that make a `number` a bank account's in either scope (`account_number`). */
	private const ACCOUNT_PARTS = array( 'account', 'acct' );

	/**
	 * Shapes of a secret, hidden in any text. Order matters: an `Authorization` value
	 * is hidden whole before its scheme is looked at, and a WooCommerce key before the
	 * long-hex rule would leave its `ck_` prefix behind.
	 */
	private const SHAPES = array(
		'/\b((?:Proxy-)?Authorization\s*+[:=]\s*+)[^\r\n]++/i' => '$1' . self::MARKER,
		'/\b(Bearer\s++)[A-Za-z0-9._~+\/-]{16,}+=*+/i' => '$1' . self::MARKER,
		'/\b(oauth_(?:consumer_key|consumer_secret|token|token_secret|signature|verifier)\s*+=\s*+"?)[^"&,\s]++/i' => '$1' . self::MARKER,
		// Anchored at the start of a run: a run of `eyJ-` repeated is one attempt, not one per repeat.
		'/(?<![A-Za-z0-9_-])eyJ[A-Za-z0-9_-]{8,}+\.[A-Za-z0-9_-]{8,}+\.[A-Za-z0-9_-]*+/' => self::MARKER,
		'/\b(?:ck|cs)_[0-9a-f]{40}\b/i'                => self::MARKER,
	);

	/**
	 * A key or a digest: 32+ hex characters mixing digits and letters (a run of one of
	 * them is not one). Its own pattern, because in a URL path it is also how a cache
	 * file or the plugin's own rule id is named ({@see self::redact_path()}).
	 */
	private const HEX_SHAPE = '/(?<![0-9a-f])(?=[a-f]*+[0-9])(?=[0-9]*+[a-f])[0-9a-f]{32,}+(?![0-9a-f])/i';

	/** A path segment that names a file: a hex run in it is a content hash, not a secret. */
	private const FILE_NAME = '/\.[A-Za-z0-9]{1,8}$/';

	/** The plugin's own REST namespace, whose hex segments are rule and entity ids. */
	private const OWN_ROUTE = '#/durabl/v1(?:/|$)#';

	/**
	 * MySQL error texts that quote the value a statement carried: a duplicate key, a
	 * value the column refused, and the statement text after a syntax error. Each is an
	 * opening and a closing pattern, and whether the quote runs to the first closing
	 * text after the opening or to the last one ({@see self::mask_between()}).
	 *
	 * @var array<array{0: string, 1: string, 2: bool}>
	 */
	private const DB_ERROR_VALUES = array(
		array( "/\bDuplicate entry '/", "/' for key/", false ),
		array( "/\bIncorrect [a-z]{1,20} value: '/i", "/' for column/", false ),
		array( "/\bnear '/", "/' at line \d/", true ),
	);

	/**
	 * A JSON field with a scalar value: its name, then either a string up to the closing
	 * quote or the end of a cut text, or a bare number, `true` or `false`. Possessive, so
	 * an unterminated string is one pass.
	 */
	private const JSON_FIELD = '/("([^"\\\\]{1,64})"\s*+:\s*+)(?:"((?:[^"\\\\]++|\\\\.)*+)|(-?+[0-9][0-9.eE+-]*+|true|false))/';

	/** How deep a URL inside a parameter, or a nested array, is followed. */
	private const MAX_DEPTH = 4;

	/** Whether a parameter, as the client spelt it, is one of {@see self::SENSITIVE_PARAMS}. */
	public static function is_sensitive_param( string $raw_name ): bool {
		return in_array( self::php_name( $raw_name ), self::SENSITIVE_PARAMS, true );
	}

	/**
	 * Whether a field name marks a secret: a listed parameter, or a name with a secret
	 * word in it. camelCase names are split into words first, as if written with
	 * underscores.
	 *
	 * @param string $scope {@see self::CREDENTIALS} or {@see self::PERSONAL}.
	 */
	public static function is_secret_name( string $name, string $scope = self::PERSONAL ): bool {
		if ( self::is_sensitive_param( $name ) ) {
			return true;
		}

		$name  = strtolower( (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $name ) );
		$parts = preg_split( '/[_\-.\[\]]+/', $name, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $parts ) {
			return false;
		}
		if ( in_array( 'number', $parts, true ) && array() !== array_intersect( self::ACCOUNT_PARTS, $parts ) ) {
			return true;
		}
		foreach ( $parts as $part ) {
			if ( in_array( $part, self::SECRET_PARTS, true ) || 'key' === substr( $part, -3 ) ) {
				return true;
			}
			if ( self::PERSONAL === $scope && in_array( $part, self::PERSONAL_PARTS, true ) ) {
				return true;
			}
			foreach ( self::SECRET_WORDS as $word ) {
				if ( false !== strpos( $part, $word ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Redact a URL or a request URI: the path's secret shapes, the query, and a
	 * fragment written as a query (`#access_token=…`).
	 *
	 * @param string $scope {@see self::CREDENTIALS} or {@see self::PERSONAL}.
	 */
	public static function redact_uri( string $uri, string $scope = self::PERSONAL, int $depth = 0 ): string {
		$fragment = '';
		$hash     = strpos( $uri, '#' );
		if ( false !== $hash ) {
			$fragment = '#' . self::redact_query( (string) substr( $uri, $hash + 1 ), $scope, $depth );
			$uri      = (string) substr( $uri, 0, $hash );
		}

		$pos = strpos( $uri, '?' );
		if ( false === $pos ) {
			return self::redact_path( $uri ) . $fragment;
		}

		return self::redact_path( (string) substr( $uri, 0, $pos ) ) . '?' . self::redact_query( (string) substr( $uri, $pos + 1 ), $scope, $depth ) . $fragment;
	}

	/**
	 * Replace the non-empty value of every parameter with a secret name — repeated ones
	 * included — and redact a URL carried inside any other one (`redirect_to`). Malformed
	 * and empty pairs stay byte-identical. Also redacts a form body, whose first pair has
	 * no `?` or `&` before it.
	 *
	 * @param string $scope {@see self::CREDENTIALS} or {@see self::PERSONAL}.
	 */
	public static function redact_query( string $query, string $scope = self::PERSONAL, int $depth = 0 ): string {
		$segments = explode( '&', $query );

		foreach ( $segments as $i => $segment ) {
			$eq = strpos( $segment, '=' );
			if ( false === $eq || strlen( $segment ) - 1 === $eq ) {
				continue;
			}

			$name           = (string) substr( $segment, 0, $eq );
			$segments[ $i ] = $name . '=' . ( self::is_secret_name( urldecode( $name ), $scope )
				? self::MARKER
				: self::redact_value( (string) substr( $segment, $eq + 1 ), $scope, $depth ) );
		}

		return implode( '&', $segments );
	}

	/**
	 * A URL path, or anything before a query: secret shapes, and a segment that can
	 * only be an opaque token — a sign-in link's, an unsubscribe link's. A long hex run
	 * is kept in a file name (`autoptimize_<hash>.css`, a content hash that keeps cache
	 * files apart in Live Traffic) and in the plugin's own routes (`/durabl/v1/custom-
	 * rules/<id>`), and hidden in any other segment (`/confirm/<key>`).
	 */
	public static function redact_path( string $path ): string {
		$own      = 1 === preg_match( self::OWN_ROUTE, $path );
		$segments = explode( '/', self::redact_shapes( $path, false ) );
		foreach ( $segments as $i => $segment ) {
			if ( self::is_opaque_token( $segment ) ) {
				$segments[ $i ] = self::MARKER;
			} elseif ( ! $own && 1 !== preg_match( self::FILE_NAME, $segment ) ) {
				$segments[ $i ] = self::redact_hex( $segment );
			}
		}

		return implode( '/', $segments );
	}

	/**
	 * Free text — a log message, an exception, a database error, a request body: stack-
	 * trace arguments, parameters with a secret name in any URL, form or JSON in it and in
	 * a `name=value` pair standing in the text itself, quoted database values and secret
	 * shapes. A `name: value` pair is left alone: "Error code: 42" is not a secret.
	 *
	 * @param bool   $hex   Whether a long hex run is a secret; false for a value known to be
	 *                      an identifier, such as the plugin's own rule id.
	 * @param string $scope {@see self::CREDENTIALS} or {@see self::PERSONAL}.
	 */
	public static function redact_text( string $text, bool $hex = true, string $scope = self::PERSONAL ): string {
		if ( '' === $text ) {
			return $text;
		}

		$text = self::strip_trace_args( $text );

		$text = preg_replace_callback(
			// A value ends at a `;` or `,` that opens the next pair (`host=db;password=…`),
			// and runs through one that does not (`ids=1,2,3`).
			'/(^|[?&\s;,(])([^=&\s#?"\'<>;,()]++)=((?:[^&\s#"\'<>;,]++|[;,](?![^=&\s#?"\'<>;,()]++=))++)/',
			static function ( array $m ) use ( $scope ): string {
				if ( self::is_secret_name( urldecode( $m[2] ), $scope ) ) {
					return $m[1] . $m[2] . '=' . self::MARKER;
				}

				// A URL inside the value (`redirect_to`) is redacted as one.
				return false !== strpos( urldecode( $m[3] ), '?' ) ? $m[1] . $m[2] . '=' . self::redact_value( $m[3], $scope, 0 ) : $m[0];
			},
			$text
		);
		if ( null === $text ) {
			return self::MARKER;
		}

		$text = preg_replace_callback(
			self::JSON_FIELD,
			static function ( array $m ) use ( $scope ): string {
				// The bare-scalar group is set only when it matched; the string group then reads ''.
				$bare  = isset( $m[4] );
				$value = $bare ? $m[4] : ( $m[3] ?? '' );
				if ( '' === $value || ! self::is_secret_name( $m[2], $scope ) ) {
					return $m[0];
				}

				return $m[1] . ( $bare ? '' : '"' ) . self::MARKER;
			},
			$text
		);
		if ( null === $text ) {
			return self::MARKER;
		}

		foreach ( self::DB_ERROR_VALUES as $quote ) {
			$text = self::mask_between( $text, $quote[0], $quote[1], $quote[2] );
			if ( null === $text ) {
				return self::MARKER;
			}
		}

		return self::redact_shapes( $text, $hex );
	}

	/**
	 * Every value of a structure: a field with a secret name is replaced whole, a string
	 * is redacted as text, and nested arrays are followed to a bound.
	 *
	 * @param array<mixed> $data
	 * @param string       $scope {@see self::CREDENTIALS} or {@see self::PERSONAL}.
	 * @return array<mixed>
	 */
	public static function redact_array( array $data, string $scope = self::PERSONAL, int $depth = 0 ): array {
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && self::is_secret_name( $key, $scope ) && null !== $value && '' !== $value ) {
				$data[ $key ] = self::MARKER;
			} elseif ( is_string( $value ) ) {
				$data[ $key ] = self::redact_text( $value, true, $scope );
			} elseif ( is_array( $value ) ) {
				$data[ $key ] = $depth < self::MAX_DEPTH ? self::redact_array( $value, $scope, $depth + 1 ) : array();
			}
		}

		return $data;
	}

	/**
	 * A PHP stack trace without its call arguments: `#0 file.php(12): f('secret')` keeps
	 * the frame and loses what was passed. The arguments are where a password or a key
	 * travels, and a frame says where the failure was without them. A frame cut short —
	 * PHP 7 cuts `error_get_last()`'s message at `log_errors_max_len` — loses the rest of
	 * its line all the same.
	 */
	public static function strip_trace_args( string $text ): string {
		// Atomic: a frame line is tried once, however many `(n): f(` it repeats.
		$stripped = preg_replace( '/^(#\d+ (?>[^\n]*?(?:\(\d+\)|\[internal function\]): [^\s(]++))\([^\n]*+/m', '$1()', $text );

		return null !== $stripped ? $stripped : self::MARKER;
	}

	/**
	 * Replace the quoted text between each match of an opening pattern and the first
	 * match of a closing pattern after it — or the last one, for a quote that may itself
	 * contain the closing text (a statement after a syntax error). Done with two linear
	 * scans rather than one backtracking regex, so many openings with no closing cost no
	 * more than one.
	 *
	 * @return string|null Null when the regex engine gave up.
	 */
	private static function mask_between( string $text, string $open, string $close, bool $to_last ): ?string {
		$opens = preg_match_all( $open, $text, $o, PREG_OFFSET_CAPTURE );
		if ( false === $opens ) {
			return null;
		}
		if ( 0 === $opens ) {
			return $text;
		}
		if ( false === preg_match_all( $close, $text, $c, PREG_OFFSET_CAPTURE ) ) {
			return null;
		}

		$closes = array_column( $c[0], 1 );
		$total  = count( $closes );
		$out    = '';
		$from   = 0;
		$next   = 0;
		foreach ( $o[0] as $match ) {
			$start = $match[1] + strlen( $match[0] );
			if ( $match[1] < $from ) {
				continue;
			}
			while ( $next < $total && $closes[ $next ] < $start ) {
				++$next;
			}
			if ( $next >= $total ) {
				break;
			}
			$end  = $to_last ? end( $closes ) : $closes[ $next ];
			$out .= substr( $text, $from, $start - $from ) . self::MARKER;
			$from = $end;
		}

		return $out . substr( $text, $from );
	}

	/**
	 * A value of a parameter without a secret name: a URL or a query inside it is redacted
	 * as one, and a path (`rest_route=/durabl/v1/…`) as a path, so the plugin's own route
	 * keeps its ids.
	 */
	private static function redact_value( string $value, string $scope, int $depth ): string {
		$decoded = urldecode( $value );
		if ( $depth < self::MAX_DEPTH && 0 === strpos( $decoded, '/' ) ) {
			$redacted = self::redact_uri( $decoded, $scope, $depth + 1 );
		} else {
			// Shapes first, on the decoded value: `Bearer%20…` and `Authorization%3A…` are
			// shapes only once decoded, and base64 padding (`Basic …==`) would read as a
			// pair to the nested pass and leave the token in its name.
			$redacted = self::redact_shapes( $decoded );
			if ( $depth < self::MAX_DEPTH && false !== strpbrk( $redacted, '?#=' ) ) {
				$redacted = false !== strpbrk( $redacted, '?#' )
					? self::redact_uri( $redacted, $scope, $depth + 1 )
					: self::redact_query( $redacted, $scope, $depth + 1 );
			}
		}

		if ( $redacted === $decoded ) {
			return $value;
		}

		return $decoded === $value ? $redacted : str_replace( rawurlencode( self::MARKER ), self::MARKER, rawurlencode( $redacted ) );
	}

	private static function redact_shapes( string $text, bool $hex = true ): string {
		$redacted = preg_replace( array_keys( self::SHAPES ), array_values( self::SHAPES ), $text );
		if ( null === $redacted ) {
			return self::MARKER;
		}

		return $hex ? self::redact_hex( $redacted ) : $redacted;
	}

	private static function redact_hex( string $text ): string {
		$redacted = preg_replace( self::HEX_SHAPE, self::MARKER, $text );

		return null !== $redacted ? $redacted : self::MARKER;
	}

	/**
	 * A random token: long, unbroken, and mixing upper case, lower case and digits. A
	 * slug is lower case and a hex string is caught by its own shape.
	 */
	private static function is_opaque_token( string $segment ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{32,}$/', $segment )
			&& 1 === preg_match( '/[a-z]/', $segment )
			&& 1 === preg_match( '/[A-Z]/', $segment )
			&& 1 === preg_match( '/[0-9]/', $segment );
	}

	/**
	 * The name the way PHP files it into `$_GET` — percent/plus-decoded, leading
	 * spaces dropped, cut at a NUL byte (PHP reads the name as a C string) and at
	 * the array suffix, `.` and space turned into `_` — so every spelling WordPress
	 * would read as `key` is caught. Lower-cased on top: an over-redacted `KEY`
	 * costs nothing.
	 */
	private static function php_name( string $raw ): string {
		$name = ltrim( urldecode( $raw ), ' ' );
		$name = (string) substr( $name, 0, strcspn( $name, "[\0" ) );

		return strtolower( strtr( $name, ' .', '__' ) );
	}
}
