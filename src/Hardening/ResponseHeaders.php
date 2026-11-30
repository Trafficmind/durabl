<?php

namespace Durabl\Plugin\Hardening;

defined( 'ABSPATH' ) || exit;

/**
 * The response headers the Hardening senders read and write: what the response already
 * carries, and a guarded `header()` call.
 */
final class ResponseHeaders {

	/**
	 * The header functions in use; null until first needed.
	 *
	 * @var HeaderOutput|null
	 */
	private static $output = null;

	/** Whether the headers were already sent, so none can be set any more. */
	public static function sent(): bool {
		return self::output()->sent();
	}

	/**
	 * The headers already set on this response, values by lowercase name.
	 *
	 * @return array<string, string[]>
	 */
	public static function present(): array {
		return self::parse( self::output()->lines() );
	}

	/**
	 * Header lines as values by lowercase name; a line without a colon is skipped.
	 *
	 * @param string[] $lines `Name: value` lines, as `headers_list()` returns them.
	 * @return array<string, string[]>
	 */
	public static function parse( array $lines ): array {
		$present = array();
		foreach ( $lines as $line ) {
			$parts = explode( ':', (string) $line, 2 );
			if ( 2 === count( $parts ) ) {
				$present[ strtolower( trim( $parts[0] ) ) ][] = trim( $parts[1] );
			}
		}

		return $present;
	}

	/**
	 * Send one header. Every value is built from validated input; this only guards the
	 * header line, so a value holding a control character is never sent.
	 */
	public static function send( string $name, string $value, bool $replace = true ): void {
		if ( ! self::has_control_character( $value ) ) {
			self::output()->add( $name . ': ' . $value, $replace );
		}
	}

	/**
	 * Exchange one value this plugin sent for another ('' to remove it), keeping every
	 * other value of that header as it is. Whether it was exchanged: false when the value
	 * is no longer on the response (another component replaced it), which is then left
	 * alone.
	 */
	public static function swap( string $name, string $old, string $replacement ): bool {
		$values = self::swapped( self::present()[ strtolower( $name ) ] ?? array(), $old, $replacement );
		if ( null === $values ) {
			return false;
		}

		// `header()` can replace every value of a name or add one, not remove one.
		self::output()->remove( $name );
		foreach ( $values as $value ) {
			self::send( $name, $value, false );
		}

		return true;
	}

	/**
	 * The values a header carries once one of them is exchanged ({@see self::swap()}),
	 * in their order; null when `$old` is not among them.
	 *
	 * @param string[] $values
	 * @return string[]|null
	 */
	public static function swapped( array $values, string $old, string $replacement ): ?array {
		$index = array_search( $old, $values, true );
		if ( false === $index ) {
			return null;
		}

		if ( '' === $replacement ) {
			unset( $values[ $index ] );
		} else {
			$values[ $index ] = $replacement;
		}

		return array_values( $values );
	}

	/**
	 * Test seam: replaces PHP's header functions; null restores them. Production code
	 * never calls this.
	 */
	public static function override_output_for_testing( ?HeaderOutput $output ): void {
		self::$output = $output;
	}

	/**
	 * Whether a text holds a character that could end or split a header line.
	 */
	public static function has_control_character( string $value ): bool {
		return 1 === preg_match( '/[\x00-\x1F\x7F]/', $value );
	}

	/**
	 * A text with each run of control characters folded into one space, so no stored
	 * value can split a header line.
	 */
	public static function fold_control_characters( string $value ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $value );
	}

	private static function output(): HeaderOutput {
		if ( null === self::$output ) {
			self::$output = new HeaderOutput();
		}

		return self::$output;
	}
}
