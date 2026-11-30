<?php

namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

/**
 * Which accounts an enrollment count may include, and how their roles are tallied.
 *
 * Shared by every {@see \Durabl\Plugin\LoginSecurity\EnrollmentStatsProvider},
 * because the User Summary divides one method's figure by a total it did not compute:
 * a provider that counts a different population than `get_user_count()` reports a
 * percentage nobody measured — and over 100% is the one that shows.
 */
final class UserEnrollmentScope {

	/**
	 * The `INNER JOIN` that narrows a user-keyed table to the accounts
	 * `get_user_count()` counts, or `''` where there is nothing to narrow.
	 *
	 * **The `is_multisite()` here is a schema fact, not a scope decision.** Core adds
	 * `spam` and `deleted` to `wp_users` only on a network (`wp_get_db_schema()`), so
	 * the predicate cannot be written unconditionally — and `wp_update_network_user_counts()`
	 * is what makes it necessary: the total every provider is divided by excludes both,
	 * so a spam account holding a passkey would otherwise push the method above 100%.
	 *
	 * The alias is this class's own literal, never a caller's string, so nothing
	 * interpolated here can come from a request.
	 *
	 * @param string $alias Alias of the enrollment table, whose `user_id` is joined.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function countable_join( string $alias ): string {
		global $wpdb;

		if ( ! is_multisite() ) {
			return '';
		}

		// @phpstan-ignore return.type (not written here: `$wpdb->users`, core's table name, and the caller's literal alias; neither comes from a caller's value.)
		return sprintf(
			' INNER JOIN `%s` AS `tm_u` ON `tm_u`.`ID` = `%s`.`user_id`'
				. ' AND `tm_u`.`spam` = 0 AND `tm_u`.`deleted` = 0',
			self::escaped( $wpdb->users ),
			self::escaped( $alias )
		);
	}

	/**
	 * The same narrowing as {@see self::countable_join()} for a statement reading
	 * `wp_users` itself: a ` WHERE` clause, or `''` where there is nothing to narrow.
	 *
	 * @param string $alias Alias of `wp_users` in the caller's statement.
	 *
	 * @phpstan-param literal-string $alias
	 * @phpstan-return literal-string
	 */
	public static function countable_where( string $alias ): string {
		if ( ! is_multisite() ) {
			return '';
		}

		// @phpstan-ignore return.type (not written here: the caller's literal alias, which no caller's value can supply.)
		return sprintf(
			' WHERE `%1$s`.`spam` = 0 AND `%1$s`.`deleted` = 0',
			self::escaped( $alias )
		);
	}

	/**
	 * The user-meta key holding **this blog's** roles. Roles are per blog, which is
	 * why the summary presents the breakdown as narrower than the total.
	 */
	public static function capabilities_key(): string {
		global $wpdb;

		return $wpdb->get_blog_prefix() . 'capabilities';
	}

	/**
	 * The user-meta key holding the roles of `$blog_id` — {@see self::capabilities_key()}
	 * for a named blog, for a read that has to cover the roles an account holds on every
	 * blog of the network ({@see \Durabl\Plugin\LoginSecurity\RoleReach}).
	 */
	public static function capabilities_key_for( int $blog_id ): string {
		global $wpdb;

		return $wpdb->get_blog_prefix( $blog_id ) . 'capabilities';
	}

	/**
	 * Enrolled accounts per role, from the capability rows of the enrolled accounts.
	 *
	 * Mirrors `count_users()`' own 'time' strategy, including the part that looks
	 * wrong: a capability's **value is ignored** and the key alone is counted. That is
	 * how core builds the per-role totals this breakdown is shown against, so testing
	 * the value here would put a stricter count over a looser denominator. A user
	 * holding several roles counts under each.
	 *
	 * @param array<int, string> $capabilities Serialised capability rows, one per enrolled account.
	 * @return array<string, int> role slug => accounts
	 */
	public static function tally_roles( array $capabilities ): array {
		$tally = array();

		foreach ( $capabilities as $row ) {
			$roles = maybe_unserialize( (string) $row );

			if ( ! is_array( $roles ) ) {
				continue;
			}

			foreach ( array_keys( $roles ) as $role ) {
				if ( ! is_string( $role ) || '' === $role ) {
					continue;
				}

				$tally[ $role ] = ( $tally[ $role ] ?? 0 ) + 1;
			}
		}

		return $tally;
	}

	/**
	 * `esc_sql()` for a single string, which core returns escaped and still a string
	 * (PHPStan reads that from szepeviktor/phpstan-wordpress's esc_sql() return type).
	 */
	private static function escaped( string $value ): string {
		return esc_sql( $value );
	}
}
