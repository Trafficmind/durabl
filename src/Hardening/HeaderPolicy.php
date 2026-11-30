<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * What the Settings → Security headers policies share: the policy shape, how a
 * stored or submitted value is coerced into it, and how ticked rows are checked.
 *
 * A policy is `{ enabled, fields: { key: { send, value } } }`: `enabled` is the
 * policy's switch, `send` a row's tick. A subclass names its rows and defaults
 * (`defaults()`), coerces one row's value (`value()`), checks the type of a submitted
 * row value (`accepts()`) and checks one ticked row (`field_error()`). An unticked row is a draft and is never checked.
 */
abstract class HeaderPolicy {

	/**
	 * The policy a new installation starts with.
	 *
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	abstract public static function defaults(): array;

	/**
	 * One row's value in its row's type.
	 *
	 * @param mixed $value
	 * @param mixed $fallback The row's default, for a value of the wrong type.
	 * @return mixed
	 */
	abstract protected static function value( string $key, $value, $fallback );

	/**
	 * Why one ticked row would be refused, or null.
	 *
	 * @param mixed $value
	 */
	abstract protected static function field_error( string $key, $value ): ?string;

	/**
	 * Whether a submitted row value has its row's type. Checks the type only; the
	 * rules ({@see self::field_error()}) check the content.
	 *
	 * @param mixed $value
	 */
	abstract protected static function accepts( string $key, $value ): bool;

	/**
	 * Where a submitted policy departs from the policy's shape, or null when it has it:
	 * `enabled` or `fields` for the body, a row key for a row. `enabled` must be a flag
	 * ({@see self::is_flag()}), `fields` an object, and each row it names an object with
	 * a `send` flag and a `value` of the row's type. A row left out takes its default
	 * and a row the policy does not have is ignored, as {@see self::normalize()} does.
	 * For a submitted body only: a stored value is read through `normalize()`.
	 *
	 * @param mixed $value
	 */
	public static function malformed( $value ): ?string {
		if ( ! is_array( $value ) || ! array_key_exists( 'enabled', $value ) || ! self::is_flag( $value['enabled'] ) ) {
			return 'enabled';
		}

		$fields = $value['fields'] ?? null;
		if ( ! is_array( $fields ) || self::is_list( $fields ) ) {
			return 'fields';
		}

		foreach ( array_keys( static::defaults()['fields'] ) as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}

			$entry = $fields[ $key ];
			if ( ! is_array( $entry )
				|| ! array_key_exists( 'send', $entry )
				|| ! array_key_exists( 'value', $entry )
				|| ! self::is_flag( $entry['send'] )
				|| ! static::accepts( $key, $entry['value'] )
			) {
				return $key;
			}
		}

		return null;
	}

	/**
	 * Any stored or submitted value as a complete policy. A value that is not an array
	 * (a policy never stored) reads as the defaults, ticks included. Inside a policy, a
	 * missing or malformed row reads unticked with its default value, so a body that
	 * leaves a row out never ticks it, and unknown rows are dropped.
	 *
	 * @param mixed $value
	 * @return array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}
	 */
	public static function normalize( $value ): array {
		$policy = static::defaults();
		if ( ! is_array( $value ) ) {
			return $policy;
		}

		$fields = isset( $value['fields'] ) && is_array( $value['fields'] ) ? $value['fields'] : array();

		$policy['enabled'] = self::boolean( $value['enabled'] ?? false );

		foreach ( $policy['fields'] as $key => $default ) {
			$entry = isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ? $fields[ $key ] : array();

			$policy['fields'][ $key ] = array(
				'send'  => self::boolean( $entry['send'] ?? false ),
				'value' => array_key_exists( 'value', $entry )
					? static::value( $key, $entry['value'], $default['value'] )
					: $default['value'],
			);
		}

		return $policy;
	}

	/**
	 * Why each ticked row would be refused, `{ key: error }` — empty when the policy can
	 * be stored. Takes a policy {@see self::normalize()} returned.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array<string, string>
	 */
	public static function errors( array $policy ): array {
		$errors = array();

		foreach ( $policy['fields'] as $key => $entry ) {
			$error = $entry['send'] ? static::field_error( $key, $entry['value'] ) : null;
			if ( null !== $error ) {
				$errors[ $key ] = $error;
			}
		}

		return $errors;
	}

	/**
	 * The value of each ticked row the rules accept, `{ key: value }` in the card's
	 * order; empty while the policy is off. Takes a policy {@see self::normalize()}
	 * returned.
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 * @return array<string, mixed>
	 */
	protected static function sent_values( array $policy ): array {
		if ( true !== $policy['enabled'] ) {
			return array();
		}

		$errors = static::errors( $policy );
		$values = array();
		foreach ( $policy['fields'] as $key => $entry ) {
			if ( $entry['send'] && ! isset( $errors[ $key ] ) ) {
				$values[ $key ] = $entry['value'];
			}
		}

		return $values;
	}

	/**
	 * A submitted whole number as an integer: an integer, or a string of up to ten
	 * digits; null for anything else.
	 *
	 * @param mixed $value
	 */
	protected static function whole_number( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,10}$/D', $value ) ) {
			return (int) $value;
		}

		return null;
	}

	/**
	 * A submitted flag as a boolean: only `true`, `1`, `'1'` and `'true'` read as on.
	 *
	 * @param mixed $value
	 */
	public static function boolean( $value ): bool {
		return true === $value || 1 === $value || '1' === $value || 'true' === $value;
	}

	/**
	 * Whether a submitted value is a flag: a boolean, or one of `0`, `1`, `'0'`, `'1'`,
	 * `'false'`, `'true'`. Anything else would read as off ({@see self::boolean()}).
	 *
	 * @param mixed $value
	 */
	public static function is_flag( $value ): bool {
		return is_bool( $value ) || in_array( $value, array( 0, 1, '0', '1', 'false', 'true' ), true );
	}

	/**
	 * Whether a value is a list of strings (an empty list included).
	 *
	 * @param mixed $value
	 */
	protected static function is_string_list( $value ): bool {
		if ( ! is_array( $value ) || ( array() !== $value && ! self::is_list( $value ) ) ) {
			return false;
		}

		foreach ( $value as $item ) {
			if ( ! is_string( $item ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a non-empty array is a list (keys 0…n-1 in order), i.e. a JSON array
	 * rather than an object.
	 *
	 * @param array<mixed> $value
	 */
	private static function is_list( array $value ): bool {
		return array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
