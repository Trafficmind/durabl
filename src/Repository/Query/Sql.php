<?php

namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

/**
 * `$wpdb->prepare()` under the name the plugin's statements that bind a table or column
 * name with `%i` have always used.
 *
 * Every supported release (WordPress 6.2 and later) substitutes `%i` itself, so the call
 * is handed to `$wpdb->prepare()` unchanged. The method keeps the call sites and the
 * `literal-string` contract PHPStan checks on them.
 */
final class Sql {

	/**
	 * `$wpdb->prepare()`, `%i` included.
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

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the caller's statement, handed to prepare() for binding.
		return $wpdb->prepare( $query, ...$args );
	}
}
