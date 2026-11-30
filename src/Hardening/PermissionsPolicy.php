<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The Permissions Policy card on Settings → Security headers: one row per browser
 * feature (`FEATURES`), each allowed everywhere, to this site only or blocked, and an
 * `other` row of further `Permissions-Policy` items as text. Together they send one
 * `Permissions-Policy` header.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`. The rules are the same as
 * the frontend's in `pages/settings/headers/securityHeaders.js`. An unticked row is a
 * draft and is never checked.
 */
final class PermissionsPolicy extends HeaderPolicy {

	public const HEADER = 'Permissions-Policy';

	/** The feature rows, named after the feature they send, in the order the card lists them. */
	public const FEATURES = array(
		'accelerometer',
		'autoplay',
		'camera',
		'encrypted-media',
		'fullscreen',
		'geolocation',
		'microphone',
		'midi',
		'payment',
		'display-capture',
	);

	/** The row of further items, written as they are sent. */
	public const OTHER = 'other';

	/** Each value a feature row accepts and the allowlist it sends. */
	public const ALLOWLISTS = array(
		'allowed' => '*',
		'self'    => '(self)',
		'blocked' => '()',
	);

	/** The value every feature row starts with. */
	public const DEFAULT_VALUE = 'self';

	public const ERROR_CHOICE            = 'choice';
	public const ERROR_REQUIRED          = 'required';
	public const ERROR_CHARACTER         = 'character';
	public const ERROR_SYNTAX            = 'syntax';
	public const ERROR_DUPLICATE_FEATURE = 'duplicate_feature';

	/**
	 * A `Permissions-Policy` item: `feature=*` or `feature=( … )`. The feature is a
	 * structured-field key (RFC 8941) narrowed to the characters registered features use:
	 * a lowercase letter, then lowercase letters, digits and hyphens.
	 */
	private const PERMISSION_ITEM = '/^([a-z][a-z0-9-]*)=(?:(\*)|\(([^()]*)\))$/D';

	/** The largest TCP port. */
	private const PORT_LIMIT = 65535;

	/**
	 * The policy a new installation starts with: switched off, every feature unticked on
	 * `self`, and no further items. Nothing is blocked until the administrator ticks it:
	 * a blocked feature is denied to every script and frame on the page, the site's own
	 * included, so a site feature that uses it (an embedded map, a video player's
	 * fullscreen) stops working.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function defaults(): array {
		$fields = array();
		foreach ( self::FEATURES as $feature ) {
			$fields[ $feature ] = array(
				'send'  => false,
				'value' => self::DEFAULT_VALUE,
			);
		}

		$fields[ self::OTHER ] = array(
			'send'  => false,
			'value' => '',
		);

		return array(
			'enabled' => false,
			'fields'  => $fields,
		);
	}

	/**
	 * The header a policy sends, `{ name: value }`: the ticked, valid features in the
	 * card's order, then the items of a ticked, valid `other` row in one spacing, joined
	 * by `, `. Nothing while the policy is off or nothing is ticked.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @param bool                                                                         $https Unused: the header is sent over HTTP too.
	 * @return array<string, string>
	 */
	public static function headers( array $policy, bool $https ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$items = array();
		foreach ( self::sent_values( $policy ) as $key => $value ) {
			if ( self::OTHER === $key ) {
				$items = array_merge( $items, self::items( (string) $value ) ?? array() );
				continue;
			}

			if ( is_string( $value ) && isset( self::ALLOWLISTS[ $value ] ) ) {
				$items[] = $key . '=' . self::ALLOWLISTS[ $value ];
			}
		}

		return array() === $items ? array() : array( self::HEADER => implode( ', ', $items ) );
	}

	/**
	 * Why one ticked row would be refused, or null. A feature row: a value off
	 * `ALLOWLISTS`. The `other` row: empty, a character other than printable ASCII, a
	 * space or a tab, an item outside the grammar ({@see self::items()}), or a feature
	 * that has its own row or is listed twice.
	 *
	 * @param mixed $value
	 */
	protected static function field_error( string $key, $value ): ?string {
		if ( self::OTHER !== $key ) {
			return is_string( $value ) && isset( self::ALLOWLISTS[ $value ] ) ? null : self::ERROR_CHOICE;
		}

		$value = (string) $value;
		if ( '' === trim( $value ) ) {
			return self::ERROR_REQUIRED;
		}

		if ( 1 === preg_match( '/[^\x09\x20-\x7E]/', $value ) ) {
			return self::ERROR_CHARACTER;
		}

		$items = self::items( $value );
		if ( null === $items ) {
			return self::ERROR_SYNTAX;
		}

		$features = array();
		foreach ( $items as $item ) {
			$feature = substr( $item, 0, (int) strpos( $item, '=' ) );
			if ( in_array( $feature, self::FEATURES, true ) || in_array( $feature, $features, true ) ) {
				return self::ERROR_DUPLICATE_FEATURE;
			}
			$features[] = $feature;
		}

		return null;
	}

	/**
	 * Whether a submitted row value has its row's type: a string.
	 *
	 * @param mixed $value
	 */
	protected static function accepts( string $key, $value ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		return is_string( $value );
	}

	/**
	 * One row's value as text with its control characters folded into spaces, so no
	 * stored value can split a header line. A value is kept as stored: a refused one is
	 * reported, never rewritten.
	 *
	 * @param mixed $value
	 * @param mixed $fallback
	 * @return mixed
	 */
	protected static function value( string $key, $value, $fallback ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		if ( ! is_string( $value ) ) {
			return $fallback;
		}

		return ResponseHeaders::fold_control_characters( $value );
	}

	/**
	 * The items of a `Permissions-Policy` text in one spacing, or null when one is
	 * outside the grammar: comma-separated `feature=allowlist`, the feature
	 * `[a-z][a-z0-9-]*`, the allowlist `*` or a parenthesised, space-separated list of
	 * `self` and double-quoted origins (`"https://example.com"`). `()` denies the feature
	 * everywhere.
	 *
	 * @return string[]|null
	 */
	private static function items( string $value ): ?array {
		$items = array();

		foreach ( explode( ',', $value ) as $item ) {
			if ( 1 !== preg_match( self::PERMISSION_ITEM, trim( $item, " \t" ), $match ) ) {
				return null;
			}

			if ( '*' === ( $match[2] ?? '' ) ) {
				$items[] = $match[1] . '=*';
				continue;
			}

			$members = preg_split( '/[\x09\x20]+/', $match[3] ?? '', -1, PREG_SPLIT_NO_EMPTY );
			$members = is_array( $members ) ? $members : array();
			foreach ( $members as $member ) {
				if ( 'self' !== $member && ! self::is_quoted_origin( $member ) ) {
					return null;
				}
			}

			$items[] = $match[1] . '=(' . implode( ' ', $members ) . ')';
		}

		return $items;
	}

	/**
	 * Whether an allowlist member is a double-quoted origin: `scheme://host[:port]` in
	 * the grammar the CORS origins use ({@see CorsPolicy::ORIGIN_PARTS}).
	 */
	private static function is_quoted_origin( string $member ): bool {
		if ( 1 !== preg_match( '/^"([^"]*)"$/D', $member, $quoted ) ) {
			return false;
		}

		return 1 === preg_match( CorsPolicy::ORIGIN_PARTS, $quoted[1], $parts )
			&& ( ! isset( $parts[3] ) || (int) $parts[3] <= self::PORT_LIMIT );
	}
}
