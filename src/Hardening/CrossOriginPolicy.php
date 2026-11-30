<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The cross-origin policy card on Settings → Security headers:
 * `Cross-Origin-Opener-Policy`, `Cross-Origin-Resource-Policy` and
 * `Cross-Origin-Embedder-Policy`, one row each, every row a value picked from a fixed
 * list.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`. The rules are the same as
 * the frontend's in `pages/settings/headers/securityHeaders.js`. An unticked row is a
 * draft and is never checked.
 */
final class CrossOriginPolicy extends HeaderPolicy {

	public const OPENER_POLICY   = 'opener_policy';
	public const RESOURCE_POLICY = 'resource_policy';
	public const EMBEDDER_POLICY = 'embedder_policy';

	/** Each row and the header it sends, in the order the card lists them. */
	public const HEADERS = array(
		self::OPENER_POLICY   => 'Cross-Origin-Opener-Policy',
		self::RESOURCE_POLICY => 'Cross-Origin-Resource-Policy',
		self::EMBEDDER_POLICY => 'Cross-Origin-Embedder-Policy',
	);

	/** The values each row accepts; the first is its default. */
	public const CHOICES = array(
		self::OPENER_POLICY   => array( 'same-origin', 'same-origin-allow-popups', 'unsafe-none' ),
		self::RESOURCE_POLICY => array( 'same-origin', 'same-site', 'cross-origin' ),
		self::EMBEDDER_POLICY => array( 'require-corp', 'credentialless', 'unsafe-none' ),
	);

	public const ERROR_CHOICE = 'choice';

	/**
	 * The policy a new installation starts with: switched off, every row unticked on its
	 * first value.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function defaults(): array {
		$fields = array();
		foreach ( self::CHOICES as $key => $choices ) {
			$fields[ $key ] = array(
				'send'  => false,
				'value' => $choices[0],
			);
		}

		return array(
			'enabled' => false,
			'fields'  => $fields,
		);
	}

	/**
	 * The headers a policy sends, `{ name: value }` in the card's order: each ticked,
	 * valid row. Empty while the policy is off.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @param bool                                                                         $https Unused: every row is sent over HTTP too.
	 * @return array<string, string>
	 */
	public static function headers( array $policy, bool $https ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$values  = self::sent_values( $policy );
		$headers = array();
		foreach ( self::HEADERS as $key => $name ) {
			if ( array_key_exists( $key, $values ) ) {
				$headers[ $name ] = (string) $values[ $key ];
			}
		}

		return $headers;
	}

	/**
	 * Why one ticked row would be refused, or null: a value off the row's list (exact
	 * case).
	 *
	 * @param mixed $value
	 */
	protected static function field_error( string $key, $value ): ?string {
		return in_array( $value, self::CHOICES[ $key ] ?? array(), true ) ? null : self::ERROR_CHOICE;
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
}
