<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\UserEnrollmentScope;

defined( 'ABSPATH' ) || exit;

/**
 * The accounts Login Security lists, a page at a time.
 *
 * Reads `wp_users` directly rather than through `WP_User_Query`: the list is every
 * account of the installation — the population the User Summary counts, narrowed by
 * {@see UserEnrollmentScope} — while `WP_User_Query` either filters by one blog's
 * capability row or, network-wide, keeps spam and deleted accounts.
 *
 * A page is the most recent sign-ins first: the `durabl_last_login` stamp is joined, not
 * required, so an account with no recorded sign-in is still listed, after every account
 * with one. Sorting by a meta value cannot use an index, so each page sorts the listed
 * accounts' ids — the cost `users.php` pays for any meta-ordered view.
 */
class LoginSecurityUsersRepository {

	/**
	 * One page of account ids, the latest recorded sign-in first; accounts without one
	 * follow, and ties go by id.
	 *
	 * @return int[]
	 */
	public function page_ids( int $offset, int $limit ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names via %i, predicate built from literals.
		$sql = Sql::prepare(
			'SELECT `u`.`ID` FROM %i AS `u`'
				. ' LEFT JOIN %i AS `l` ON `l`.`user_id` = `u`.`ID` AND `l`.`meta_key` = %s'
				. UserEnrollmentScope::countable_where( 'u' )
				// A missing stamp is NULL, which a descending sort puts last.
				. ' ORDER BY CAST( `l`.`meta_value` AS UNSIGNED ) DESC, `u`.`ID` ASC'
				. ' LIMIT %d OFFSET %d',
			$wpdb->users,
			$wpdb->usermeta,
			DURABL_LAST_LOGIN_META_KEY,
			max( 1, $limit ),
			max( 0, $offset )
		);

		$ids = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/** Capability keys one membership statement names; a large network is read in several. */
	private const KEYS_PER_STATEMENT = 500;

	/**
	 * The accounts holding each of `$roles` on any of `$blog_ids`, each account listed
	 * once per role however many of those blogs grant it.
	 *
	 * One statement per {@see self::KEYS_PER_STATEMENT} blogs over the blogs' capability
	 * rows, narrowed in SQL to the rows naming one of the roles, instead of a
	 * `WP_User_Query` per blog and role. A role is read from the capability **key**, its
	 * value ignored — the way `count_users()` and {@see UserEnrollmentScope::tally_roles()}
	 * count — so these members are the population a per-role total describes. Bounded by
	 * the caller: it is meant for an installation below core's large-user threshold.
	 *
	 * @param string[] $roles    Role slugs.
	 * @param int[]    $blog_ids Blogs whose roles count ({@see \Durabl\Plugin\LoginSecurity\RoleReach::blog_ids()}).
	 * @return array<string, int[]> role slug => user IDs, ascending; a role nobody holds is absent
	 */
	public function members_by_role( array $roles, array $blog_ids ): array {
		$roles = array_values(
			array_unique(
				array_filter(
					array_map( 'strval', $roles ),
					static function ( string $value ): bool {
						return '' !== $value && '0' !== $value;
					}
				)
			)
		);
		$keys  = array();

		foreach ( $blog_ids as $blog_id ) {
			$keys[ UserEnrollmentScope::capabilities_key_for( (int) $blog_id ) ] = true;
		}

		if ( array() === $roles || array() === $keys ) {
			return array();
		}

		global $wpdb;

		$likes = array();
		foreach ( $roles as $role ) {
			// A serialised key reads `s:<n>:"<role>";`, so the quoted slug finds the rows.
			$likes[] = '%' . $wpdb->esc_like( '"' . $role . '"' ) . '%';
		}
		$role_clause = implode( ' OR ', array_fill( 0, count( $likes ), '`meta_value` LIKE %s' ) );
		$members     = array();

		foreach ( array_chunk( array_keys( $keys ), self::KEYS_PER_STATEMENT ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i, one %s per key and per role.
			$sql  = Sql::prepare(
				'SELECT `user_id`, `meta_value` FROM %i WHERE `meta_key` IN (' . $placeholders . ') AND ( ' . $role_clause . ' )',
				$wpdb->usermeta,
				...array_merge( $chunk, $likes )
			);
			$rows = $wpdb->get_results( $sql, ARRAY_A );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$capabilities = maybe_unserialize( (string) ( $row['meta_value'] ?? '' ) );
				$user_id      = (int) ( $row['user_id'] ?? 0 );

				if ( ! is_array( $capabilities ) || $user_id <= 0 ) {
					continue;
				}

				foreach ( $roles as $role ) {
					if ( array_key_exists( $role, $capabilities ) ) {
						$members[ $role ][ $user_id ] = true;
					}
				}
			}
		}

		$ids = array();
		foreach ( $members as $role => $users ) {
			$list = array_keys( $users );
			sort( $list );
			$ids[ $role ] = $list;
		}

		return $ids;
	}

	/** Every listed account — an exact `COUNT(*)`, for an installation below core's large-user threshold. */
	public function count(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i, predicate built from literals.
		$sql = Sql::prepare(
			'SELECT COUNT(*) FROM %i AS `u`' . UserEnrollmentScope::countable_where( 'u' ),
			$wpdb->users
		);

		$total = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $total;
	}
}
