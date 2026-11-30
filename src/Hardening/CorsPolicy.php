<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The CORS (cross-origin resource sharing) policy on Settings → Security headers: its
 * rows, their defaults, the shape a stored or submitted policy is coerced into, and the
 * rules a ticked row must meet.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`: `enabled` is the
 * policy's switch, `send` a row's tick. The rules are the same as `fieldError()`/
 * `policyErrors()` in the frontend's `pages/settings/headers/securityHeaders.js`. An
 * unticked row is a draft and is never checked.
 */
final class CorsPolicy extends HeaderPolicy {

	public const ALLOW_ORIGIN      = 'allow_origin';
	public const EXPOSE_HEADERS    = 'expose_headers';
	public const ALLOW_METHODS     = 'allow_methods';
	public const ALLOW_HEADERS     = 'allow_headers';
	public const ALLOW_CREDENTIALS = 'allow_credentials';
	public const MAX_AGE           = 'max_age';

	/** Each row and the header it sends, in the order the card lists them. */
	public const HEADERS = array(
		self::ALLOW_ORIGIN      => 'Access-Control-Allow-Origin',
		self::EXPOSE_HEADERS    => 'Access-Control-Expose-Headers',
		self::ALLOW_METHODS     => 'Access-Control-Allow-Methods',
		self::ALLOW_HEADERS     => 'Access-Control-Allow-Headers',
		self::ALLOW_CREDENTIALS => 'Access-Control-Allow-Credentials',
		self::MAX_AGE           => 'Access-Control-Max-Age',
	);

	/** The methods the card offers; anything else is dropped. */
	public const METHODS = array( 'GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH', 'HEAD', 'TRACE', 'CONNECT' );

	/** The largest preflight cache time the card accepts (a signed 32-bit integer). */
	public const MAX_AGE_LIMIT = 2147483647;

	public const ERROR_REQUIRED             = 'required';
	public const ERROR_ORIGIN               = 'origin';
	public const ERROR_SECONDS              = 'seconds';
	public const ERROR_HEADER_NAME          = 'header_name';
	public const ERROR_CREDENTIALS_WILDCARD = 'credentials_wildcard';

	/**
	 * `scheme://host[:port]` with an ASCII DNS name or a bracketed IPv6 address — the
	 * grammar the request's `Origin` is matched in, so a listed origin that passes can
	 * match. No wildcard, userinfo, `_`, path, query or fragment; the frontend's
	 * `ORIGIN` is the same pattern.
	 */
	public const ORIGIN_PARTS = '~^(https?)://([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::([0-9]{1,5}))?$~iD';

	/** The largest TCP port. */
	private const PORT_LIMIT = 65535;

	/** An RFC 7230 token: what a header name may consist of (`*` included). */
	private const TOKEN_PATTERN = '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D';

	/**
	 * The policy a new installation starts with: switched off, nothing ticked.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function defaults(): array {
		return array(
			'enabled' => false,
			'fields'  => array(
				self::ALLOW_ORIGIN      => array(
					'send'  => false,
					'value' => '*',
				),
				self::EXPOSE_HEADERS    => array(
					'send'  => false,
					'value' => '',
				),
				self::ALLOW_METHODS     => array(
					'send'  => false,
					'value' => array(),
				),
				self::ALLOW_HEADERS     => array(
					'send'  => false,
					'value' => '',
				),
				self::ALLOW_CREDENTIALS => array(
					'send'  => false,
					'value' => false,
				),
				self::MAX_AGE           => array(
					'send'  => false,
					'value' => '86400',
				),
			),
		);
	}

	/**
	 * Why each ticked row would be refused, `{ key: error }` — empty when the policy can
	 * be stored. Takes a policy {@see self::normalize()} returned.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array<string, string>
	 */
	public static function errors( array $policy ): array {
		$errors = parent::errors( $policy );

		// Browsers refuse a credentialed response whose allowed origin is `*`.
		$origin      = $policy['fields'][ self::ALLOW_ORIGIN ];
		$credentials = $policy['fields'][ self::ALLOW_CREDENTIALS ];
		if ( ! isset( $errors[ self::ALLOW_ORIGIN ] )
			&& $origin['send']
			&& '*' === trim( (string) $origin['value'] )
			&& $credentials['send']
			&& true === $credentials['value']
		) {
			$errors[ self::ALLOW_ORIGIN ] = self::ERROR_CREDENTIALS_WILDCARD;
		}

		return $errors;
	}

	/**
	 * The words of a text row: split on ASCII whitespace and commas, empties dropped.
	 * Any other space (a no-break space) stays inside its word, which the rules then
	 * refuse.
	 *
	 * @return string[]
	 */
	public static function words( string $value ): array {
		$words = preg_split( '/[\x09-\x0D\x20,]+/', $value, -1, PREG_SPLIT_NO_EMPTY );

		return is_array( $words ) ? $words : array();
	}

	/**
	 * Whether an origin is the bare `scheme://host[:port]` form the policy lists.
	 */
	public static function is_origin( string $origin ): bool {
		return null !== self::origin_parts( $origin );
	}

	/**
	 * An origin's scheme, host and port, lowercase, the port `null` when absent; null for
	 * anything that is not an origin {@see self::ORIGIN_PARTS} accepts with a port
	 * within range.
	 *
	 * @return array{0: 'http'|'https', 1: string, 2: int|null}|null
	 */
	public static function origin_parts( string $origin ): ?array {
		if ( 1 !== preg_match( self::ORIGIN_PARTS, $origin, $parts ) ) {
			return null;
		}

		$port = isset( $parts[3] ) ? (int) $parts[3] : null;
		if ( null !== $port && $port > self::PORT_LIMIT ) {
			return null;
		}

		// The pattern accepts no scheme but these two, in any case.
		$scheme = 'https' === strtolower( $parts[1] ) ? 'https' : 'http';

		return array( $scheme, strtolower( $parts[2] ), $port );
	}

	/**
	 * Why one ticked row would be refused, or null.
	 *
	 * @param mixed $value
	 */
	protected static function field_error( string $key, $value ): ?string {
		if ( self::ALLOW_METHODS === $key ) {
			return array() === $value ? self::ERROR_REQUIRED : null;
		}

		if ( self::MAX_AGE === $key ) {
			return null === self::seconds( (string) $value ) ? self::ERROR_SECONDS : null;
		}

		if ( self::ALLOW_CREDENTIALS === $key ) {
			return null;
		}

		$text = trim( (string) $value );
		if ( '' === $text ) {
			return self::ERROR_REQUIRED;
		}

		if ( self::ALLOW_ORIGIN === $key ) {
			if ( '*' === $text ) {
				return null;
			}

			foreach ( self::words( $text ) as $origin ) {
				if ( ! self::is_origin( $origin ) ) {
					return self::ERROR_ORIGIN;
				}
			}

			return null;
		}

		foreach ( self::words( $text ) as $name ) {
			if ( 1 !== preg_match( self::TOKEN_PATTERN, $name ) ) {
				return self::ERROR_HEADER_NAME;
			}
		}

		return null;
	}

	/**
	 * Whether a submitted row value has its row's type: a flag for credentials, a list
	 * of strings for methods, a string or an integer for the preflight cache time, a
	 * string for every other row.
	 *
	 * @param mixed $value
	 */
	protected static function accepts( string $key, $value ): bool {
		if ( self::ALLOW_CREDENTIALS === $key ) {
			return self::is_flag( $value );
		}

		if ( self::ALLOW_METHODS === $key ) {
			return self::is_string_list( $value );
		}

		if ( self::MAX_AGE === $key ) {
			return is_string( $value ) || is_int( $value );
		}

		return is_string( $value );
	}

	/**
	 * A preflight cache time as whole seconds within the limit, or null.
	 */
	public static function seconds( string $value ): ?int {
		$text = trim( $value );
		if ( '' === $text || ! ctype_digit( $text ) ) {
			return null;
		}

		// Compared as text first, so a long string never reaches a float.
		$digits = ltrim( $text, '0' );
		if ( strlen( $digits ) > strlen( (string) self::MAX_AGE_LIMIT ) ) {
			return null;
		}

		$seconds = (int) $digits;

		return $seconds <= self::MAX_AGE_LIMIT ? $seconds : null;
	}

	/**
	 * One row's value in its row's type: methods keep only the ones the card offers, and
	 * text loses its control characters, so no stored value can split a header line.
	 *
	 * @param mixed $value
	 * @param mixed $fallback
	 * @return mixed
	 */
	protected static function value( string $key, $value, $fallback ) {
		if ( self::ALLOW_CREDENTIALS === $key ) {
			return self::boolean( $value );
		}

		if ( self::ALLOW_METHODS === $key ) {
			if ( ! is_array( $value ) ) {
				return $fallback;
			}

			$methods = array();
			foreach ( $value as $method ) {
				if ( is_string( $method ) && in_array( $method, self::METHODS, true ) && ! in_array( $method, $methods, true ) ) {
					$methods[] = $method;
				}
			}

			return $methods;
		}

		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return $fallback;
		}

		return ResponseHeaders::fold_control_characters( (string) $value );
	}
}
