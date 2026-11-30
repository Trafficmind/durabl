<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\UserEnrollmentScope;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Which accounts hold an active second factor, in aggregate.
 *
 * The only place 2FA is read with SQL: everything else goes through
 * {@see TwoFactorService}, which works one account at a time through the user-meta
 * functions. A per-account walk cannot answer the User Summary, nor find the few
 * members of a large role a setup reminder is for, and `wp_usermeta` is
 * installation-wide, which is the scope both ask for.
 *
 * **The predicate mirrors `TwoFactorService::active_method()` and must keep doing so**:
 * a bound email address *or* a stored secret, because the two meta rows are alternatives
 * — an email factor has no secret, and a TOTP factor records no method. Testing either
 * one alone silently reports half the enrolled accounts. A *pending* setup is deliberately
 * not counted: it is not asked for at sign-in, so it protects nobody.
 *
 * The predicate is written out in every method rather than built by a helper — the
 * placeholders have to sit in the string `prepare()` receives, or the values are bound
 * by a call that cannot see them and the static analysis that checks the two agree goes
 * blind (`Repository/CLAUDE.md`: a fragment is assembled where it is interpolated).
 */
class TwoFactorEnrollmentRepository {

	/** Accounts with an active factor, across the whole installation. */
	public function count_enrolled_users(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i, join fragment built from literals.
		$sql = Sql::prepare(
			'SELECT COUNT(DISTINCT `m`.`user_id`) FROM %i AS `m`'
				. UserEnrollmentScope::countable_join( 'm' )
				. ' WHERE ( ( `m`.`meta_key` = %s AND `m`.`meta_value` = %s )'
				. " OR ( `m`.`meta_key` = %s AND `m`.`meta_value` <> '' ) )",
			$wpdb->usermeta,
			TwoFactorService::META_METHOD,
			TwoFactorService::METHOD_EMAIL,
			TwoFactorService::META_SECRET
		);

		$total = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $total;
	}

	/**
	 * Every account with an active factor, across the whole installation — unnarrowed by
	 * {@see UserEnrollmentScope}, since this is an exclusion list and not a figure: the
	 * setup reminder hands it to its membership query (`exclude`), so the query returns
	 * only the members who still owe a factor instead of every member of the role.
	 *
	 * @return int[]
	 */
	public function enrolled_user_ids(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			'SELECT DISTINCT `m`.`user_id` FROM %i AS `m`'
				. ' WHERE ( ( `m`.`meta_key` = %s AND `m`.`meta_value` = %s )'
				. " OR ( `m`.`meta_key` = %s AND `m`.`meta_value` <> '' ) )",
			$wpdb->usermeta,
			TwoFactorService::META_METHOD,
			TwoFactorService::METHOD_EMAIL,
			TwoFactorService::META_SECRET
		);

		$rows = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? array_map( 'intval', $rows ) : array();
	}

	/**
	 * This blog's capability row for every account with an active factor.
	 *
	 * @return array<int, string> Serialised capability rows.
	 */
	public function enrolled_role_capabilities(): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table name via %i, join fragment built from literals.
		$sql = Sql::prepare(
			'SELECT `c`.`meta_value` FROM %i AS `c`'
				. ' WHERE `c`.`meta_key` = %s AND `c`.`user_id` IN ('
				. ' SELECT DISTINCT `m`.`user_id` FROM %i AS `m`'
				. UserEnrollmentScope::countable_join( 'm' )
				. ' WHERE ( ( `m`.`meta_key` = %s AND `m`.`meta_value` = %s )'
				. " OR ( `m`.`meta_key` = %s AND `m`.`meta_value` <> '' ) )"
				. ' )',
			$wpdb->usermeta,
			UserEnrollmentScope::capabilities_key(),
			$wpdb->usermeta,
			TwoFactorService::META_METHOD,
			TwoFactorService::METHOD_EMAIL,
			TwoFactorService::META_SECRET
		);

		$rows = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}
}
