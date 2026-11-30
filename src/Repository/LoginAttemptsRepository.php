<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TableMaintenance;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the IN () lists are built from %s placeholders only.

/**
 * The table is one per installation (`base_prefix`), so every row carries the network
 * it was made on and every read or trim a network's administrator triggers names it:
 * on a multi-network install each network is a tenant of its own. The age purge and
 * the account-keyed privacy requests stay installation-wide — one cutoff for every
 * row, and an account belongs to the whole installation.
 */
class LoginAttemptsRepository {

	public function insert( string $status, string $username, string $ip, string $country, string $site, string $origin = '', bool $credential_failure = false, string $reason = '', string $user_agent = '' ): void {
		global $wpdb;

		// Runs inside a sign-in: a failed write must not print over the login form.
		$suppress = $wpdb->suppress_errors();
		$inserted = $wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`network_id`, `status`, `username`, `ip`, `country`, `site`, `origin`, `created_at`, `credential_failure`, `reason`, `user_agent`) VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %d, %s, %s)',
				LoginAttempt::table(),
				get_current_network_id(),
				$status,
				$username,
				$ip,
				$country,
				$site,
				$origin,
				current_time( 'mysql', true ),
				$credential_failure ? 1 : 0,
				$reason,
				$user_agent
			)
		);
		$wpdb->suppress_errors( $suppress );

		if ( false === $inserted ) {
			self::log_failure( 'Insert' );
		}
	}

	/**
	 * One page of this network's attempts, newest first, and how many there are in all —
	 * of `$status` alone, or of every status when it is `null`. `null` when a query failed.
	 *
	 * The count and the page share one predicate, so the total always describes the rows
	 * being paged; leaving out the status narrows nothing else — the network stays named.
	 *
	 * @return array{data: LoginAttempt[], total: int}|null
	 */
	public function find_page( ?string $status, int $page, int $per_page ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$limit = max( 1, $per_page );
		$where = '`network_id` = %d';
		$args  = array( LoginAttempt::table(), get_current_network_id() );
		if ( null !== $status ) {
			$where .= ' AND `status` = %s';
			$args[] = $status;
		}

		$total = $wpdb->get_var(
			Sql::prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", ...$args )
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Count' );
			return null;
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				"SELECT `id`, `status`, `username`, `ip`, `country`, `site`, `created_at`, `credential_failure`, `reason`, `user_agent` FROM %i WHERE {$where} ORDER BY `id` DESC LIMIT %d OFFSET %d",
				...array_merge( $args, array( $limit, ( max( 1, $page ) - 1 ) * $limit ) )
			),
			ARRAY_A
		);

		// get_results() answers [] for a refused statement too.
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Listing' );
			return null;
		}

		return array(
			'data'  => is_array( $rows ) ? array_map( array( LoginAttempt::class, 'from_row' ), $rows ) : array(),
			'total' => (int) $total,
		);
	}

	/**
	 * This network's failed attempts with an id above `$after_id`, oldest first. `null` when the query failed.
	 *
	 * @return array<int, array{id: string, ip: string, country: string, created_at: string, credential_failure: bool}>|null
	 */
	public function find_failed_after( int $after_id, int $limit ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `ip`, `country`, `created_at`, `credential_failure` FROM %i WHERE `network_id` = %d AND `status` = %s AND `id` > %d ORDER BY `id` LIMIT %d',
				LoginAttempt::table(),
				get_current_network_id(),
				LoginAttempt::STATUS_FAILED,
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);

		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Failed attempts' );
			return null;
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		// Every column is NOT NULL and wpdb reads each as a string; the map states the row shape.
		return array_map(
			static function ( array $row ): array {
				return array(
					'id'                 => (string) $row['id'],
					'ip'                 => (string) $row['ip'],
					'country'            => (string) $row['country'],
					'created_at'         => (string) $row['created_at'],
					'credential_failure' => ! empty( $row['credential_failure'] ),
				);
			},
			$rows
		);
	}

	/**
	 * The highest id in the table, every network's attempts included, 0 when it is
	 * empty. The whole table on purpose: the next id comes from one counter, which a
	 * restart on an emptied table or a restored backup can set back. `null` when the
	 * query failed.
	 */
	public function max_id(): ?int {
		global $wpdb;

		$max = $wpdb->get_var( Sql::prepare( 'SELECT MAX(`id`) FROM %i', LoginAttempt::table() ) );
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Highest id' );
			return null;
		}

		return (int) $max;
	}

	/**
	 * The time of this network's oldest attempt with an id above `$after_id` (UTC
	 * `Y-m-d H:i:s`), `''` when there is none. `null` when the query failed.
	 */
	public function oldest_after( int $after_id ): ?string {
		global $wpdb;

		$oldest = $wpdb->get_var(
			Sql::prepare(
				'SELECT MIN(`created_at`) FROM %i WHERE `network_id` = %d AND `id` > %d',
				LoginAttempt::table(),
				get_current_network_id(),
				$after_id
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Oldest after' );
			return null;
		}

		return is_string( $oldest ) ? $oldest : '';
	}

	/**
	 * This network's attempts, successful and failed, with an id above `$after_id`, in id
	 * order. `null` when the query failed.
	 *
	 * @return LoginAttempt[]|null
	 */
	public function find_after( int $after_id, int $limit ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `status`, `username`, `ip`, `country`, `site`, `origin`, `created_at` FROM %i WHERE `network_id` = %d AND `id` > %d ORDER BY `id` LIMIT %d',
				LoginAttempt::table(),
				get_current_network_id(),
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);

		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Attempts after' );
			return null;
		}

		return array_map( array( LoginAttempt::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The id of this network's newest failed attempt, 0 when there is none. `null` when the query failed.
	 */
	public function find_last_failed_id(): ?int {
		global $wpdb;

		$last = $wpdb->get_var(
			Sql::prepare(
				'SELECT MAX(`id`) FROM %i WHERE `network_id` = %d AND `status` = %s',
				LoginAttempt::table(),
				get_current_network_id(),
				LoginAttempt::STATUS_FAILED
			)
		);

		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Last failed attempt' );
			return null;
		}

		return (int) $last;
	}

	/**
	 * How many of this network's attempts failed in `[$since, $until)`, both UTC
	 * `Y-m-d H:i:s`. `null` when the query failed.
	 */
	public function count_failed_between( string $since, string $until ): ?int {
		global $wpdb;

		$count = $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i WHERE `network_id` = %d AND `status` = %s AND `created_at` >= %s AND `created_at` < %s',
				LoginAttempt::table(),
				get_current_network_id(),
				LoginAttempt::STATUS_FAILED,
				$since,
				$until
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Failed attempts count' );
			return null;
		}

		return (int) $count;
	}

	/**
	 * This network's failed attempts per UTC hour or day in `[$since, $until)`, both
	 * UTC `Y-m-d H:i:s`. The returned map is keyed by the bucket's UTC start.
	 * `null` when the grouping is unsupported or the query failed.
	 *
	 * @return array<string,int>|null
	 */
	public function failed_counts_between( string $grouping, string $since, string $until ): ?array {
		global $wpdb;

		if ( ! in_array( $grouping, array( 'hour', 'day' ), true ) ) {
			return null;
		}
		$format = 'hour' === $grouping ? '%Y-%m-%d %H:00:00' : '%Y-%m-%d 00:00:00';

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT DATE_FORMAT(`created_at`, %s) AS `bucket`, COUNT(*) AS `count` FROM %i WHERE `network_id` = %d AND `status` = %s AND `created_at` >= %s AND `created_at` < %s GROUP BY `bucket` ORDER BY `bucket` ASC',
				$format,
				LoginAttempt::table(),
				get_current_network_id(),
				LoginAttempt::STATUS_FAILED,
				$since,
				$until
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Failed attempts grouped count' );
			return null;
		}

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['bucket'] ] = max( 0, (int) $row['count'] );
		}

		return $counts;
	}

	/**
	 * This network's failed attempts in `[$since, $until)` (UTC `Y-m-d H:i:s`) by the
	 * username that was tried, most attempts first, with the time of the last one.
	 * `null` when the query failed.
	 *
	 * @return array<int, array{username: string, attempts: int, last_attempt: string}>|null
	 */
	public function failed_by_username( string $since, string $until, int $limit ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `username`, COUNT(*) AS `attempts`, MAX(`created_at`) AS `last_attempt` FROM %i WHERE `network_id` = %d AND `status` = %s AND `created_at` >= %s AND `created_at` < %s GROUP BY `username` ORDER BY `attempts` DESC, `last_attempt` DESC LIMIT %d',
				LoginAttempt::table(),
				get_current_network_id(),
				LoginAttempt::STATUS_FAILED,
				$since,
				$until,
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Failed attempts by username' );
			return null;
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'username'     => (string) $row['username'],
					'attempts'     => (int) $row['attempts'],
					'last_attempt' => (string) $row['last_attempt'],
				);
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * This network's failed attempts from `$ip` in `[$since, $until)` (UTC `Y-m-d H:i:s`)
	 * by the username that was tried, most attempts first, with the time of the last one.
	 * `null` when the query failed.
	 *
	 * @return array<int, array{username: string, attempts: int, last_attempt: string}>|null
	 */
	public function failed_by_username_for_ip( string $ip, string $since, string $until, int $limit ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `username`, COUNT(*) AS `attempts`, MAX(`created_at`) AS `last_attempt` FROM %i WHERE `network_id` = %d AND `status` = %s AND `created_at` >= %s AND `created_at` < %s AND `ip` = %s GROUP BY `username` ORDER BY `attempts` DESC, `last_attempt` DESC LIMIT %d',
				LoginAttempt::table(),
				get_current_network_id(),
				LoginAttempt::STATUS_FAILED,
				$since,
				$until,
				$ip,
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Failed attempts by username for an IP address' );
			return null;
		}

		return array_map(
			static function ( array $row ): array {
				return array(
					'username'     => (string) $row['username'],
					'attempts'     => (int) $row['attempts'],
					'last_attempt' => (string) $row['last_attempt'],
				);
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * How many of this network's attempts under any of `$usernames` failed in
	 * `[$since, $until)`, both UTC `Y-m-d H:i:s`. `null` when the query failed.
	 *
	 * @param string[] $usernames
	 */
	public function count_failed_for_usernames( array $usernames, string $since, string $until ): ?int {
		global $wpdb;

		if ( array() === $usernames ) {
			return 0;
		}

		$in    = implode( ', ', array_fill( 0, count( $usernames ), '%s' ) );
		$count = $wpdb->get_var(
			Sql::prepare(
				"SELECT COUNT(*) FROM %i WHERE `network_id` = %d AND `status` = %s AND `created_at` >= %s AND `created_at` < %s AND `username` IN ({$in})",
				LoginAttempt::table(),
				...array_merge( array( get_current_network_id(), LoginAttempt::STATUS_FAILED, $since, $until ), array_values( $usernames ) )
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Failed attempts count for usernames' );
			return null;
		}

		return (int) $count;
	}

	/**
	 * Deletes up to `$limit` attempts older than `$cutoff` (UTC). `null` when the statement failed.
	 */
	public function delete_older_than( string $cutoff, int $limit ): ?int {
		global $wpdb;

		$deleted = $wpdb->query(
			Sql::prepare( 'DELETE FROM %i WHERE `created_at` < %s LIMIT %d', LoginAttempt::table(), $cutoff, $limit )
		);

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Deletes up to `$limit` of this network's oldest attempts beyond its newest `$keep`:
	 * the cap is per network, so one tenant under attack cannot evict another's history.
	 * `null` when a statement failed.
	 */
	public function delete_beyond_newest( int $keep, int $limit ): ?int {
		global $wpdb;

		$table   = LoginAttempt::table();
		$network = get_current_network_id();
		$last    = $wpdb->get_var(
			Sql::prepare( 'SELECT `id` FROM %i WHERE `network_id` = %d ORDER BY `id` DESC LIMIT 1 OFFSET %d', $table, $network, max( 0, $keep ) )
		);

		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		if ( null === $last ) {
			return 0;
		}

		$deleted = $wpdb->query(
			Sql::prepare( 'DELETE FROM %i WHERE `network_id` = %d AND `id` <= %d ORDER BY `id` LIMIT %d', $table, $network, (int) $last, max( 1, $limit ) )
		);

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Successful sign-ins under any of `$usernames`, newest first. `null` when the query failed.
	 *
	 * @param string[] $usernames
	 * @return LoginAttempt[]|null
	 */
	public function find_success_for_usernames( array $usernames, int $offset, int $limit ): ?array {
		global $wpdb;

		if ( array() === $usernames ) {
			return array();
		}

		$in   = implode( ', ', array_fill( 0, count( $usernames ), '%s' ) );
		$rows = $wpdb->get_results(
			Sql::prepare(
				"SELECT `id`, `status`, `username`, `ip`, `country`, `site`, `created_at`, `user_agent` FROM %i WHERE `username` IN ({$in}) AND `status` = %s ORDER BY `id` DESC LIMIT %d OFFSET %d",
				LoginAttempt::table(),
				...array_merge( $usernames, array( LoginAttempt::STATUS_SUCCESS, max( 1, $limit ), max( 0, $offset ) ) )
			),
			ARRAY_A
		);

		// get_results() answers [] for a refused statement too.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return is_array( $rows ) ? array_map( array( LoginAttempt::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * This network's latest attempts of either status under any of `$usernames`, newest first.
	 * `null` when the query failed.
	 *
	 * @param string[] $usernames
	 * @return LoginAttempt[]|null
	 */
	public function latest_for_usernames( array $usernames, int $limit ): ?array {
		global $wpdb;

		if ( array() === $usernames ) {
			return array();
		}

		$in   = implode( ', ', array_fill( 0, count( $usernames ), '%s' ) );
		$rows = $wpdb->get_results(
			Sql::prepare(
				"SELECT `id`, `status`, `username`, `ip`, `country`, `site`, `created_at` FROM %i WHERE `network_id` = %d AND `username` IN ({$in}) ORDER BY `id` DESC LIMIT %d",
				LoginAttempt::table(),
				...array_merge( array( get_current_network_id() ), $usernames, array( max( 1, $limit ) ) )
			),
			ARRAY_A
		);

		// get_results() answers [] for a refused statement too.
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return is_array( $rows ) ? array_map( array( LoginAttempt::class, 'from_row' ), $rows ) : array();
	}

	/**
	 * Deletes up to `$limit` attempts of either status under any of `$usernames`.
	 * `null` when the statement failed, so a caller can tell it from "nothing left".
	 *
	 * @param string[] $usernames
	 */
	public function delete_for_usernames( array $usernames, int $limit ): ?int {
		global $wpdb;

		if ( array() === $usernames ) {
			return 0;
		}

		$in      = implode( ', ', array_fill( 0, count( $usernames ), '%s' ) );
		$deleted = $wpdb->query(
			Sql::prepare(
				"DELETE FROM %i WHERE `username` IN ({$in}) LIMIT %d",
				LoginAttempt::table(),
				...array_merge( $usernames, array( max( 1, $limit ) ) )
			)
		);

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Logs a refused statement with the server's reason, which no caller can recover.
	 *
	 * @param string $what What failed, as the sentence's subject.
	 */
	private static function log_failure( string $what ): void {
		global $wpdb;

		Logger::log_error(
			'[login_attempts] ' . $what . ' query failed.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
