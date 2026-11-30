<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * Cuts an event's free-text `data` strings to the contract's limits.
 *
 * The panel counts UTF-8 **bytes**, so a title or a name that fits in characters can still be refused (400) and the
 * owner loses the email. The limits come from {@see EventCatalogue::cut_limits()}; a string within its limit, a number,
 * a URL or a timestamp is never touched.
 */
final class EventDataCut {

	/** The fields of a delivery test: the site identity only. */
	public const TEST_LIMITS = array( 'site_name' => 200 );

	/**
	 * The data with each string cut to its byte limit, without splitting a character.
	 *
	 * @param array<string,mixed> $limits {@see EventCatalogue::cut_limits()}.
	 * @param array<string,mixed> $data   The event's data.
	 * @return array<string,mixed>
	 */
	public static function apply( array $limits, array $data ): array {
		foreach ( $limits as $name => $limit ) {
			if ( ! array_key_exists( $name, $data ) ) {
				continue;
			}
			$data[ $name ] = self::value( $limit, $data[ $name ] );
		}

		return $data;
	}

	/**
	 * One value against its limit: a string, a list of strings (`*`), an object or a list of objects.
	 *
	 * @param int|array<string,mixed> $limit
	 * @param mixed                   $value
	 * @return mixed
	 */
	private static function value( $limit, $value ) {
		if ( is_int( $limit ) ) {
			return is_string( $value ) ? self::string( $value, $limit ) : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( isset( $limit['*'] ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = self::value( $limit['*'], $item );
			}

			return $value;
		}
		if ( array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = is_array( $item ) ? self::apply( $limit, $item ) : $item;
			}

			return $value;
		}

		return self::apply( $limit, $value );
	}

	/** $value cut to $max bytes, its end trimmed; never empty when it was not. */
	private static function string( string $value, int $max ): string {
		$cut = Utf8::cut( $value, $max );
		if ( $cut === $value ) {
			return $value;
		}
		$trimmed = rtrim( $cut );

		return '' === $trimmed ? $cut : $trimmed;
	}
}
