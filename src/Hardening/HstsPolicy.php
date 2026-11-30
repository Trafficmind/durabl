<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The HSTS (HTTP Strict Transport Security) card on Settings → Security headers: one
 * `Strict-Transport-Security` header built from three rows — `max-age`, and the
 * `includeSubDomains` and `preload` flags.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`. A flag row's value is
 * always `true`: the tick alone decides. The rules are the same as the frontend's in
 * `pages/settings/headers/securityHeaders.js`. An unticked row is a draft and is never
 * checked.
 */
final class HstsPolicy extends HeaderPolicy {

	public const HEADER = 'Strict-Transport-Security';

	public const MAX_AGE            = 'max_age';
	public const INCLUDE_SUBDOMAINS = 'include_subdomains';
	public const PRELOAD            = 'preload';

	/** Each row and the directive it adds, in the order the card lists them. */
	public const DIRECTIVES = array(
		self::MAX_AGE            => 'max-age',
		self::INCLUDE_SUBDOMAINS => 'includeSubDomains',
		self::PRELOAD            => 'preload',
	);

	/**
	 * The `max-age` values the card offers, in seconds: 5 minutes, 1 day, 1 week,
	 * 30 days, 6 months, 1 year, 2 years.
	 */
	public const MAX_AGES = array( 300, 86400, 604800, 2592000, 15768000, 31536000, 63072000 );

	/**
	 * The default `max-age`: one day. Browsers restart the period on every response and,
	 * once the header stops, keep HTTPS only until the last period they received ends.
	 */
	public const DEFAULT_MAX_AGE = 86400;

	/** The shortest `max-age` the browsers' preload lists accept: one year. */
	public const PRELOAD_MIN_MAX_AGE = 31536000;

	/**
	 * The `max-age` a malformed stored value reads as: off `MAX_AGES`, so the rules
	 * refuse the row and it is never sent, and an integer, so the card can submit it back.
	 */
	private const MALFORMED_MAX_AGE = 0;

	public const ERROR_CHOICE               = 'choice';
	public const ERROR_PRELOAD_REQUIREMENTS = 'preload_requirements';

	/**
	 * The policy a new installation starts with: switched off, `max-age` ticked on one
	 * day (the header's one required part), both flags unticked.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function defaults(): array {
		return array(
			'enabled' => false,
			'fields'  => array(
				self::MAX_AGE            => array(
					'send'  => true,
					'value' => self::DEFAULT_MAX_AGE,
				),
				self::INCLUDE_SUBDOMAINS => array(
					'send'  => false,
					'value' => true,
				),
				self::PRELOAD            => array(
					'send'  => false,
					'value' => true,
				),
			),
		);
	}

	/**
	 * Why each ticked row would be refused, `{ key: error }` — empty when the policy can
	 * be stored. A ticked `preload` also needs `includeSubDomains` ticked and a ticked,
	 * valid `max-age` of at least one year, as the preload lists require. Takes a policy
	 * {@see self::normalize()} returned.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array<string, string>
	 */
	public static function errors( array $policy ): array {
		$errors = parent::errors( $policy );

		$fields  = $policy['fields'];
		$max_age = $fields[ self::MAX_AGE ];
		if ( $fields[ self::PRELOAD ]['send']
			&& ! ( $fields[ self::INCLUDE_SUBDOMAINS ]['send']
				&& $max_age['send']
				&& ! isset( $errors[ self::MAX_AGE ] )
				&& $max_age['value'] >= self::PRELOAD_MIN_MAX_AGE )
		) {
			$errors[ self::PRELOAD ] = self::ERROR_PRELOAD_REQUIREMENTS;
		}

		return $errors;
	}

	/**
	 * The header a policy sends over HTTPS, `{ name: value }`: `max-age=N`, then
	 * `; includeSubDomains` and `; preload` for the ticked, valid flags. Nothing while
	 * the policy is off, `max-age` is unticked or refused, or the page is served over
	 * HTTP (browsers ignore the header there).
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array<string, string>
	 */
	public static function headers( array $policy, bool $https ): array {
		$values = self::sent_values( $policy );
		if ( ! $https || ! isset( $values[ self::MAX_AGE ] ) ) {
			return array();
		}

		$header = self::DIRECTIVES[ self::MAX_AGE ] . '=' . (int) $values[ self::MAX_AGE ];
		foreach ( array( self::INCLUDE_SUBDOMAINS, self::PRELOAD ) as $flag ) {
			if ( isset( $values[ $flag ] ) ) {
				$header .= '; ' . self::DIRECTIVES[ $flag ];
			}
		}

		return array( self::HEADER => $header );
	}

	/**
	 * Why one ticked row would be refused, or null: a `max-age` off the offered list. A
	 * flag is never wrong on its own ({@see self::errors()} checks `preload`).
	 *
	 * @param mixed $value
	 */
	protected static function field_error( string $key, $value ): ?string {
		if ( self::MAX_AGE !== $key ) {
			return null;
		}

		return in_array( $value, self::MAX_AGES, true ) ? null : self::ERROR_CHOICE;
	}

	/**
	 * Whether a submitted row value has its row's type: a whole number (an integer or
	 * digits) for `max-age`, a flag for the others.
	 *
	 * @param mixed $value
	 */
	protected static function accepts( string $key, $value ): bool {
		if ( self::MAX_AGE === $key ) {
			return null !== self::whole_number( $value );
		}

		return self::is_flag( $value );
	}

	/**
	 * One row's value in its row's type: a flag row reads `true`, and a `max-age` that
	 * is not a whole number reads as one the rules refuse — so a malformed stored value
	 * is never sent as the default length, and the card shows the error.
	 *
	 * @param mixed $value
	 * @param mixed $fallback
	 * @return mixed
	 */
	protected static function value( string $key, $value, $fallback ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( self::MAX_AGE !== $key ) {
			return true;
		}

		$max_age = self::whole_number( $value );

		return null === $max_age ? self::MALFORMED_MAX_AGE : $max_age;
	}
}
