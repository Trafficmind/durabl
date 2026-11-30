<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Compat\WpVersion;

defined( 'ABSPATH' ) || exit;

/**
 * `$wpdb->prepare()` with the `%i` identifier placeholder on every supported release.
 *
 * WordPress added `%i` in 6.2. An older `prepare()` does not recognise it: the
 * placeholder reaches MySQL as written and the statement fails, while the identifier
 * argument is consumed as a value by whatever placeholder comes next. Every statement
 * of the plugin that binds a table or column name therefore goes through `prepare()`
 * here instead of calling `$wpdb->prepare()` itself.
 *
 * On 6.2 and newer the call is handed to `$wpdb->prepare()` unchanged, so a current
 * site runs exactly the code it ran before. Below 6.2 each `%i` is first replaced by
 * its argument, quoted the way core 6.2 quotes it (backticks, an embedded backtick
 * doubled), and the identifier arguments are removed; the remaining placeholders and
 * arguments then go to `$wpdb->prepare()`, which binds them as it always did. The two
 * paths produce the same statement for every query shape the plugin uses —
 * `SqlTest` runs both against the 4.9.34 and 6.8.3 `prepare()` and compares (4.7.38's
 * `prepare()` is byte-for-byte 4.9.34's).
 *
 * What the fallback does not support is mixing numbered (`%1$i`) and unnumbered
 * placeholders in one statement that also carries `%i`: core itself resolves such a
 * statement inconsistently (the identifier is escaped by placeholder position, the
 * value is substituted by `vsprintf()`'s own counter), so there is no behaviour to
 * reproduce. It is refused with the same notice core gives a malformed statement.
 */
final class Sql {

	/**
	 * The formatting a placeholder may carry, as `wpdb::prepare()` 6.2+ defines it:
	 * sign, argument number (`1$`), padding, alignment and precision.
	 */
	private const ALLOWED_FORMAT = '(?:[1-9][0-9]*[$])?[-+0-9]*(?: |0|\'.)?[-+0-9]*(?:\.[0-9]+)?';

	/**
	 * Prepares a statement the way `$wpdb->prepare()` 6.2+ does, `%i` included.
	 *
	 * Takes the same arguments: the values one by one, or all of them as a single array.
	 *
	 * @param string $query   Statement with `sprintf()`-like placeholders.
	 * @param mixed  ...$args Values for the placeholders, or one array holding them.
	 * @return string|null The prepared statement, or null when `prepare()` refuses it.
	 *
	 * @phpstan-param literal-string $query The statement is written in the code, as
	 *         `$wpdb->prepare()` requires: a name goes through `%i`, a value through its
	 *         placeholder.
	 */
	public static function prepare( string $query, ...$args ) {
		global $wpdb;

		if ( WpVersion::at_least( '6.2' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the caller's statement, handed to prepare() for binding.
			return $wpdb->prepare( $query, ...$args );
		}

		$expanded = self::expand_identifiers( $query, $args );
		if ( null === $expanded ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the caller's statement, handed to prepare() for binding.
			return $wpdb->prepare( $query, ...$args );
		}

		list( $query, $values ) = $expanded;
		if ( false === $query ) {
			_doing_it_wrong( 'wpdb::prepare', esc_html( $values[0] ), '6.2.0' );
			return null;
		}

		if ( array() === $values && false === strpos( $query, '%' ) ) {
			// Nothing left to bind. prepare() would only add its "must have a placeholder" notice.
			return $query;
		}

		// One array argument: the form every release of prepare() accepts, an empty one included.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the caller's statement, handed to prepare() for binding.
		return $wpdb->prepare( $query, $values ); // @phpstan-ignore argument.type (the caller's literal-string statement with each %i replaced by its identifier, quoted the way core 6.2 quotes it; only values are left to bind.)
	}

	/**
	 * Replaces every `%i` with its quoted argument and drops that argument.
	 *
	 * Placeholders are found exactly as `wpdb::prepare()` 6.2+ finds them, after its
	 * own escaping of stray percent signs, so a `%%i` stays a literal and `%5i` is an
	 * identifier.
	 *
	 * @param string                   $query Statement.
	 * @param array<int|string, mixed> $args  Arguments as passed to prepare().
	 * @return array{0: string|false, 1: array<int, mixed>}|null The statement and the
	 *         values left to bind; null when the statement carries no `%i` (prepare()
	 *         takes it as it is); `false` and the reason when it cannot be rewritten.
	 */
	private static function expand_identifiers( string $query, array $args ) {
		$format = self::ALLOWED_FORMAT;

		// Escape any unescaped percents, as core 6.2+ does before it splits (wpdb::prepare()).
		$escaped = (string) preg_replace( "/%(?:%|$|(?!($format)?[sdfFi]))/", '%%\\1', $query );
		$parts   = preg_split( "/(^|[^%]|(?:%%)+)(%(?:$format)?[sdfFi])/", $escaped, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return null;
		}

		$placeholders = array();
		for ( $key = 2, $count = count( $parts ); $key < $count; $key += 3 ) {
			$placeholders[] = $parts[ $key ];
		}
		if ( array() === preg_grep( '/i$/', $placeholders ) ) {
			return null;
		}

		// If args were passed as an array, as in vsprintf(), move them up.
		if ( isset( $args[0] ) && is_array( $args[0] ) && 1 === count( $args ) ) {
			$args = $args[0];
		}
		$args = array_values( $args );

		$numbered = preg_grep( '/^%[1-9][0-9]*\$/', $placeholders );
		if ( false === $numbered ) {
			return null;
		}
		if ( array() !== $numbered && count( $numbered ) !== count( $placeholders ) ) {
			return array( false, array( 'Numbered and unnumbered placeholders cannot be mixed in a statement that binds an identifier.' ) );
		}

		// The argument each placeholder takes, and which of them are identifiers.
		$positions   = array();
		$identifiers = array();
		foreach ( $placeholders as $index => $placeholder ) {
			$dollar              = strpos( $placeholder, '$' );
			$positions[ $index ] = false === $dollar ? $index : (int) substr( $placeholder, 1, $dollar - 1 ) - 1;
			if ( 'i' === substr( $placeholder, -1 ) ) {
				$identifiers[ $positions[ $index ] ] = true;
			}
		}

		foreach ( $placeholders as $index => $placeholder ) {
			if ( 'i' !== substr( $placeholder, -1 ) && isset( $identifiers[ $positions[ $index ] ] ) ) {
				return array( false, array( 'Arguments cannot be prepared as both an Identifier and Value.' ) );
			}
		}

		// A value's new position: its old one, less the identifiers taken out before it.
		$values = array();
		$moved  = array();
		foreach ( $args as $position => $arg ) {
			if ( ! isset( $identifiers[ $position ] ) ) {
				$moved[ $position ] = count( $values );
				$values[]           = $arg;
			}
		}

		$rewritten = '';
		$key       = 2;
		foreach ( $placeholders as $index => $placeholder ) {
			$position = $positions[ $index ];
			$dollar   = strpos( $placeholder, '$' );
			$spec     = false === $dollar ? substr( $placeholder, 1, -1 ) : substr( $placeholder, $dollar + 1, -1 );

			if ( 'i' === substr( $placeholder, -1 ) ) {
				$identifier = array_key_exists( $position, $args ) ? (string) $args[ $position ] : '';
				// wpdb::quote_identifier() 6.2: backticks, an embedded backtick doubled.
				$quoted = '`' . sprintf( '%' . $spec . 's', str_replace( '`', '``', $identifier ) ) . '`';
				// Still a statement for prepare(): a percent sign in the name must stay a literal.
				$placeholder = str_replace( '%', '%%', $quoted );
			} elseif ( false !== $dollar && isset( $moved[ $position ] ) ) {
				$placeholder = '%' . ( $moved[ $position ] + 1 ) . '$' . $spec . substr( $placeholder, -1 );
			}

			$rewritten .= $parts[ $key - 2 ] . $parts[ $key - 1 ] . $placeholder;
			$key       += 3;
		}

		return array( $rewritten . $parts[ $key - 2 ], $values );
	}
}
