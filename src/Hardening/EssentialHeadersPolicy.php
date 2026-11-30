<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The essential security headers card on Settings → Security headers:
 * `X-Content-Type-Options`, `X-Frame-Options`, `X-XSS-Protection` and
 * `Referrer-Policy`, one row each, every row a value picked from a fixed list.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`. The rules are the same as
 * the frontend's in `pages/settings/headers/securityHeaders.js`. An unticked row is a
 * draft and is never checked.
 */
final class EssentialHeadersPolicy extends HeaderPolicy {

	public const CONTENT_TYPE_OPTIONS = 'content_type_options';
	public const FRAME_OPTIONS        = 'frame_options';
	public const XSS_PROTECTION       = 'xss_protection';
	public const REFERRER_POLICY      = 'referrer_policy';

	/** Each row and the header it sends, in the order the card lists them. */
	public const HEADERS = array(
		self::CONTENT_TYPE_OPTIONS => 'X-Content-Type-Options',
		self::FRAME_OPTIONS        => 'X-Frame-Options',
		self::XSS_PROTECTION       => 'X-XSS-Protection',
		self::REFERRER_POLICY      => 'Referrer-Policy',
	);

	/** The values each row accepts; the first is its default. */
	public const CHOICES = array(
		self::CONTENT_TYPE_OPTIONS => array( 'nosniff' ),
		self::FRAME_OPTIONS        => array( 'SAMEORIGIN', 'DENY' ),
		self::XSS_PROTECTION       => array( '0', '1', '1; mode=block' ),
		self::REFERRER_POLICY      => array(
			'strict-origin-when-cross-origin',
			'no-referrer',
			'origin',
			'origin-when-cross-origin',
			'strict-origin',
			'same-origin',
		),
	);

	/**
	 * The rows Settings → General's Getting started step "Turn on recommended security
	 * headers" ticks. `X-XSS-Protection` is left out: modern browsers ignore it.
	 */
	public const RECOMMENDED = array( self::CONTENT_TYPE_OPTIONS, self::FRAME_OPTIONS, self::REFERRER_POLICY );

	/** Referrer policies that send the full page address to other sites; refused. */
	public const UNSAFE_REFERRER_POLICIES = array( 'unsafe-url', 'no-referrer-when-downgrade' );

	public const ERROR_CHOICE          = 'choice';
	public const ERROR_UNSAFE_REFERRER = 'unsafe_referrer';

	/**
	 * The policy a new installation starts with: switched off, every row on its first
	 * value, all but `X-XSS-Protection` ticked.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function defaults(): array {
		$fields = array();
		foreach ( self::CHOICES as $key => $choices ) {
			$fields[ $key ] = array(
				'send'  => in_array( $key, self::RECOMMENDED, true ),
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
	 * Whether a policy sends every recommended header ({@see self::RECOMMENDED}): switched
	 * on, with each of those rows ticked and holding a value the rules accept. Takes a
	 * policy {@see self::normalize()} returned.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 */
	public static function recommended_on( array $policy ): bool {
		if ( true !== $policy['enabled'] ) {
			return false;
		}

		foreach ( self::RECOMMENDED as $key ) {
			$entry = $policy['fields'][ $key ];
			if ( true !== $entry['send'] || null !== self::field_error( $key, $entry['value'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A policy switched on with every recommended header ticked
	 * ({@see self::RECOMMENDED}). Each of those rows keeps its value while the rules
	 * accept it, so a chosen `DENY` or referrer policy stays; a refused value is replaced
	 * by the row's default.
	 *
	 * When the policy is off, every other row is unticked with its value kept, so
	 * switching it on sends exactly the recommended headers and never a row ticked as a
	 * draft. When the policy is already on, every other row is returned as given. Takes a
	 * policy {@see self::normalize()} returned.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function with_recommended( array $policy ): array {
		$defaults = self::defaults()['fields'];

		if ( true !== $policy['enabled'] ) {
			foreach ( array_keys( $policy['fields'] ) as $key ) {
				if ( ! in_array( $key, self::RECOMMENDED, true ) ) {
					$policy['fields'][ $key ]['send'] = false;
				}
			}
		}

		$policy['enabled'] = true;

		foreach ( self::RECOMMENDED as $key ) {
			$value = $policy['fields'][ $key ]['value'];

			$policy['fields'][ $key ] = array(
				'send'  => true,
				'value' => null === self::field_error( $key, $value ) ? $value : $defaults[ $key ]['value'],
			);
		}

		return $policy;
	}

	/**
	 * Why one ticked row would be refused, or null: a value off the row's list (exact
	 * case), or a referrer policy that sends full addresses.
	 *
	 * @param mixed $value
	 */
	protected static function field_error( string $key, $value ): ?string {
		if ( self::REFERRER_POLICY === $key && in_array( $value, self::UNSAFE_REFERRER_POLICIES, true ) ) {
			return self::ERROR_UNSAFE_REFERRER;
		}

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
