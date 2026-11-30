<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ActionLog;
use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Model\LoginAttempt;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TableMaintenance;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

class ActionLogsRepository {

	/** A sign-in's event type in the list, and the category it is filed under. */
	private const TYPE_LOGGED_IN          = 'user_logged_in';
	private const TYPE_LOGIN_FAILED       = 'login_failed';
	private const CATEGORY_AUTHENTICATION = 'authentication';

	/** What an erasure blanks, and the records that still hold any of it. */
	private const ERASE_SET  = "SET `email` = '', `ip` = '', `user_agent` = '', `referer` = '', `country` = '', `params` = '[]'";
	private const ERASE_LEFT = "( `email` <> '' OR `ip` <> '' OR `user_agent` <> '' OR `referer` <> '' OR `country` <> '' OR ( `params` IS NOT NULL AND `params` <> '[]' ) )";

	private const COLUMNS = '`id`, `user_id`, `email`, `ip`, `method`, `host`, `path`, `request_action`, `content_type`, `referer`, `http_status`, `role`, `login_method`, `country`, `user_agent`, `params`, `origin`, `created_at`';

	/**
	 * Store one record with its events. The new record's id, or `null` when it failed.
	 *
	 * @param array<string, mixed>             $log    Column => value, without `params` encoded.
	 * @param array<int, array<string, mixed>> $events Each with `category`, `type`, `subject`, `data`.
	 */
	public function insert( array $log, array $events ): ?int {
		global $wpdb;

		$log['network_id'] = get_current_network_id();
		$log['params']     = (string) wp_json_encode( $log['params'] ?? array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$log['created_at'] = current_time( 'mysql', true );

		// Parameters too large for their column must not cost the record: it is kept without them.
		if ( false === $wpdb->insert( ActionLog::table(), $log ) ) {
			$log['params'] = '[]';
			if ( false === $wpdb->insert( ActionLog::table(), $log ) ) {
				self::log_failure( 'Insert' );
				return null;
			}
		}

		$id = (int) $wpdb->insert_id;

		foreach ( $events as $event ) {
			$row = array(
				'log_id'   => $id,
				'category' => (string) $event['category'],
				'type'     => (string) $event['type'],
				'subject'  => (string) $event['subject'],
				'data'     => (string) wp_json_encode( $event['data'] ),
			);
			if ( false === $wpdb->insert( ActionLogEvent::table(), $row, array( '%d', '%s', '%s', '%s', '%s' ) ) ) {
				self::log_failure( 'Event insert' );
			}
		}

		return $id;
	}

	/**
	 * One page of the records an account made or that carry its address, newest first,
	 * across every network. `null` when a query failed.
	 *
	 * Each half of the match reads its own index, then the page is loaded by id.
	 *
	 * @return ActionLog[]|null
	 */
	public function find_for_account( int $user_id, string $email, int $offset, int $limit ): ?array {
		global $wpdb;

		$table = ActionLog::table();
		$limit = max( 1, $limit );
		$end   = max( 0, $offset ) + $limit;

		$ids = $wpdb->get_col(
			Sql::prepare(
				'( SELECT `id` FROM %i WHERE `user_id` = %d ORDER BY `id` DESC LIMIT %d )'
				. ' UNION ( SELECT `id` FROM %i WHERE `email` = %s AND `email` <> \'\' ORDER BY `id` DESC LIMIT %d )'
				. ' ORDER BY `id` DESC LIMIT %d OFFSET %d',
				$table,
				$user_id,
				$end,
				$table,
				$email,
				$end,
				$limit,
				max( 0, $offset )
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Account listing' );
			return null;
		}

		$ids  = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		$logs = $this->logs_by_id( $ids );
		if ( null === $logs ) {
			return null;
		}

		$page = array();
		foreach ( $ids as $id ) {
			if ( isset( $logs[ $id ] ) ) {
				$page[] = $logs[ $id ];
			}
		}

		return $page;
	}

	/**
	 * Remove what identifies a person from up to `$limit` of an account's records: the
	 * email and IP address, the browser, the referring page, the country and the request
	 * parameters. The record stays — who acted (the account id and role), what happened
	 * and when is the network's record.
	 *
	 * @return int|null Records changed, or `null` when a statement failed.
	 */
	public function anonymize_for_account( int $user_id, string $email, int $limit ): ?int {
		global $wpdb;

		$table = ActionLog::table();
		$limit = max( 1, $limit );

		// Two statements, so each reads its own index.
		$by_id = $wpdb->query( Sql::prepare( 'UPDATE %i ' . self::ERASE_SET . ' WHERE `user_id` = %d AND ' . self::ERASE_LEFT . ' LIMIT %d', $table, $user_id, $limit ) );
		if ( false === $by_id ) {
			self::log_failure( 'Anonymize' );
			return null;
		}
		if ( '' === $email || $by_id >= $limit ) {
			return (int) $by_id;
		}

		$by_email = $wpdb->query( Sql::prepare( 'UPDATE %i ' . self::ERASE_SET . ' WHERE `email` = %s AND ' . self::ERASE_LEFT . ' LIMIT %d', $table, $email, $limit - (int) $by_id ) );
		if ( false === $by_email ) {
			self::log_failure( 'Anonymize' );
			return null;
		}

		return (int) $by_id + (int) $by_email;
	}

	/**
	 * Delete up to `$limit` of this network's oldest records created before `$cutoff`
	 * (UTC `Y-m-d H:i:s`), with their events. The records deleted, or `null` when a
	 * statement failed.
	 */
	public function delete_older_than( string $cutoff, int $limit ): ?int {
		global $wpdb;

		$ids = $wpdb->get_col(
			Sql::prepare(
				'SELECT `id` FROM %i WHERE `network_id` = %d AND `created_at` < %s ORDER BY `created_at` ASC LIMIT %d',
				ActionLog::table(),
				get_current_network_id(),
				$cutoff,
				max( 1, $limit )
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Retention listing' );
			return null;
		}

		$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
		if ( array() === $ids ) {
			return 0;
		}

		// Events first: a record left without them is still listed, an event without its record never is.
		if ( false === $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `log_id` IN (' . self::placeholders( $ids ) . ')', ActionLogEvent::table(), ...$ids ) ) ) {
			self::log_failure( 'Retention events delete' );
			return null;
		}

		$deleted = $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` IN (' . self::placeholders( $ids ) . ')', ActionLog::table(), ...$ids ) );
		if ( false === $deleted ) {
			self::log_failure( 'Retention delete' );
			return null;
		}

		return (int) $deleted;
	}

	/**
	 * The latest event of one of `$types` in `$category` about a subject, as a UTC MySQL
	 * timestamp; '' when there is none, or `null` when the query failed.
	 *
	 * @param string[] $types
	 */
	public function latest_for_subject( string $category, array $types, string $subject ): ?string {
		global $wpdb;

		if ( array() === $types || '' === $subject ) {
			return '';
		}
		$at = $wpdb->get_var(
			Sql::prepare(
				'SELECT `l`.`created_at` FROM %i AS `l` JOIN %i AS `e` ON `e`.`log_id` = `l`.`id` WHERE `e`.`category` = %s AND `l`.`network_id` = %d AND `e`.`subject` = %s AND `e`.`type` IN ( '
					. implode( ', ', array_fill( 0, count( $types ), '%s' ) )
					. ' ) ORDER BY `e`.`log_id` DESC LIMIT 1',
				ActionLog::table(),
				ActionLogEvent::table(),
				$category,
				get_current_network_id(),
				$subject,
				...array_values( $types )
			)
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Latest event for a subject' );
			return null;
		}

		return is_string( $at ) ? $at : '';
	}

	/**
	 * The highest id in the table, every network's records included, 0 when it is empty.
	 * The whole table on purpose: the next id comes from one counter, which a restart on
	 * an emptied table or a restored backup can set back. `null` when the query failed.
	 */
	public function max_id(): ?int {
		global $wpdb;

		$max = $wpdb->get_var( Sql::prepare( 'SELECT MAX(`id`) FROM %i', ActionLog::table() ) );
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Highest id' );
			return null;
		}

		return (int) $max;
	}

	/**
	 * The time of this network's oldest record with an id above `$after_id` (UTC
	 * `Y-m-d H:i:s`), `''` when there is none. `null` when the query failed.
	 */
	public function oldest_after( int $after_id ): ?string {
		global $wpdb;

		$oldest = $wpdb->get_var(
			Sql::prepare(
				'SELECT MIN(`created_at`) FROM %i WHERE `network_id` = %d AND `id` > %d',
				ActionLog::table(),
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
	 * Up to `$limit` of this network's records with an id above `$after_id`, in id order,
	 * with their events. `null` when a query failed.
	 *
	 * @return ActionLog[]|null
	 */
	public function find_after( int $after_id, int $limit ): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . self::COLUMNS . ' FROM %i WHERE `network_id` = %d AND `id` > %d ORDER BY `id` ASC LIMIT %d',
				ActionLog::table(),
				get_current_network_id(),
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Shipping listing' );
			return null;
		}

		return $this->with_events( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One page of this network's records together with its sign-ins from `login_attempts`,
	 * newest first. `null` when a query failed.
	 *
	 * Filters, each optional: `from`/`to` (UTC `Y-m-d H:i:s`, inclusive), `category` (a
	 * record with at least one event in it; a sign-in is `authentication`) and `search`
	 * (IP, path, the account's login or email, an event's type or subject). `logins` false
	 * leaves the sign-ins out; `hide_ip` and `hide_failed_names` keep the search off a
	 * sign-in's address and a failed sign-in's typed name.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string, logins?: bool, hide_ip?: bool, hide_failed_names?: bool} $filters
	 * @return array{data: array<int, ActionLog|LoginAttempt>, total: int}|null
	 */
	public function find_page( array $filters, int $page, int $per_page ): ?array {
		/** @var \wpdb $wpdb */
		global $wpdb;

		$limit  = max( 1, $per_page );
		$offset = ( max( 1, $page ) - 1 ) * $limit;

		$logs   = self::logs_query( $filters );
		$logins = self::logins_query( $filters );

		$total = $wpdb->get_var(
			Sql::prepare( 'SELECT ( SELECT COUNT(*) ' . $logs[0] . ' ) + ( SELECT COUNT(*) ' . $logins[0] . ' )', ...array_merge( $logs[1], $logins[1] ) )
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Count' );
			return null;
		}

		// Each half stops at the end of the page, so neither table is sorted in full.
		$keys = $wpdb->get_results(
			Sql::prepare(
				'( SELECT \'log\' AS `source`, `l`.`id`, `l`.`created_at` ' . $logs[0] . ' ORDER BY `l`.`created_at` DESC, `l`.`id` DESC LIMIT %d )'
				. ' UNION ALL ( SELECT \'login\' AS `source`, `a`.`id`, `a`.`created_at` ' . $logins[0] . ' ORDER BY `a`.`created_at` DESC, `a`.`id` DESC LIMIT %d )'
				. ' ORDER BY `created_at` DESC, `id` DESC LIMIT %d OFFSET %d',
				...array_merge( $logs[1], array( $offset + $limit ), $logins[1], array( $offset + $limit, $limit, $offset ) )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Listing' );
			return null;
		}
		$keys = is_array( $keys ) ? $keys : array();

		$found = array(
			'log'   => $this->logs_by_id( self::ids( $keys, 'log' ) ),
			'login' => $this->logins_by_id( self::ids( $keys, 'login' ) ),
		);
		if ( null === $found['log'] || null === $found['login'] ) {
			return null;
		}

		$data = array();
		foreach ( $keys as $key ) {
			if ( isset( $found[ $key['source'] ][ (int) $key['id'] ] ) ) {
				$data[] = $found[ $key['source'] ][ (int) $key['id'] ];
			}
		}

		return array(
			'data'  => $data,
			'total' => (int) $total,
		);
	}

	/**
	 * The `FROM … WHERE …` of this network's records matching the filters, and its arguments.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string} $filters
	 * @return array{0: string, 1: array<int, mixed>}
	 * @phpstan-return array{0: literal-string, 1: array<int, mixed>}
	 */
	private static function logs_query( array $filters ): array {
		global $wpdb;

		$where = array( '`l`.`network_id` = %d' );
		$args  = array( ActionLog::table(), $wpdb->users, get_current_network_id() );

		if ( ! empty( $filters['from'] ) ) {
			$where[] = '`l`.`created_at` >= %s';
			$args[]  = $filters['from'];
		}
		if ( ! empty( $filters['to'] ) ) {
			$where[] = '`l`.`created_at` <= %s';
			$args[]  = $filters['to'];
		}
		if ( ! empty( $filters['category'] ) ) {
			$where[] = 'EXISTS ( SELECT 1 FROM %i `e` WHERE `e`.`log_id` = `l`.`id` AND `e`.`category` = %s )';
			$args[]  = ActionLogEvent::table();
			$args[]  = $filters['category'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$type    = '%' . $wpdb->esc_like( self::as_type( $filters['search'] ) ) . '%';
			$where[] = '( `l`.`ip` LIKE %s OR `l`.`path` LIKE %s OR `l`.`email` LIKE %s OR `u`.`user_login` LIKE %s'
				. ' OR EXISTS ( SELECT 1 FROM %i `s` WHERE `s`.`log_id` = `l`.`id` AND ( `s`.`subject` LIKE %s OR `s`.`type` LIKE %s ) ) )';
			array_push( $args, $like, $like, $like, $like, ActionLogEvent::table(), $like, $type );
		}

		return array( 'FROM %i `l` LEFT JOIN %i `u` ON `u`.`ID` = `l`.`user_id` WHERE ' . implode( ' AND ', $where ), $args );
	}

	/**
	 * The same for this network's sign-ins. They are all `authentication`, so another
	 * category matches none; their event type is `user_logged_in` or `login_failed`.
	 * `hide_ip` leaves the address out of the search, `hide_failed_names` a failed
	 * sign-in's typed name.
	 *
	 * @param array{from?: string, to?: string, category?: string, search?: string, logins?: bool, hide_ip?: bool, hide_failed_names?: bool} $filters
	 * @return array{0: string, 1: array<int, mixed>}
	 * @phpstan-return array{0: literal-string, 1: array<int, mixed>}
	 */
	private static function logins_query( array $filters ): array {
		global $wpdb;

		$where = array( '`a`.`network_id` = %d' );
		$args  = array( LoginAttempt::table(), get_current_network_id() );

		if ( false === ( $filters['logins'] ?? true ) || ( ! empty( $filters['category'] ) && self::CATEGORY_AUTHENTICATION !== $filters['category'] ) ) {
			$where[] = '0 = 1';
		}
		if ( ! empty( $filters['from'] ) ) {
			$where[] = '`a`.`created_at` >= %s';
			$args[]  = $filters['from'];
		}
		if ( ! empty( $filters['to'] ) ) {
			$where[] = '`a`.`created_at` <= %s';
			$args[]  = $filters['to'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$like  = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$type  = '%' . $wpdb->esc_like( self::as_type( $filters['search'] ) ) . '%';
			$match = array();
			// The stored address and a failed sign-in's typed name are whole, but the list
			// shows them shortened or left out; matching them would confirm what is hidden.
			if ( empty( $filters['hide_ip'] ) ) {
				$match[] = '`a`.`ip` LIKE %s';
				$args[]  = $like;
			}
			if ( ! empty( $filters['hide_failed_names'] ) ) {
				$match[] = '( `a`.`status` = %s AND `a`.`username` LIKE %s )';
				array_push( $args, LoginAttempt::STATUS_SUCCESS, $like );
			} else {
				$match[] = '`a`.`username` LIKE %s';
				$args[]  = $like;
			}
			$match[] = '`a`.`site` LIKE %s OR ( `a`.`status` = %s AND %s LIKE %s ) OR ( `a`.`status` = %s AND %s LIKE %s )';
			array_push( $args, $like, LoginAttempt::STATUS_SUCCESS, self::TYPE_LOGGED_IN, $type, LoginAttempt::STATUS_FAILED, self::TYPE_LOGIN_FAILED, $type );
			$where[] = '( ' . implode( ' OR ', $match ) . ' )';
		}

		return array( 'FROM %i `a` WHERE ' . implode( ' AND ', $where ), $args );
	}

	/**
	 * Records by id, with their events. `null` when a query failed.
	 *
	 * @param int[] $ids
	 * @return array<int, ActionLog>|null
	 */
	private function logs_by_id( array $ids ): ?array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE `id` IN (' . self::placeholders( $ids ) . ')', ActionLog::table(), ...$ids ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Listing' );
			return null;
		}

		$logs = $this->with_events( is_array( $rows ) ? $rows : array() );
		if ( null === $logs ) {
			return null;
		}

		return array_column( $logs, null, 'id' );
	}

	/**
	 * Sign-ins by id. `null` when the query failed.
	 *
	 * @param int[] $ids
	 * @return array<int, LoginAttempt>|null
	 */
	private function logins_by_id( array $ids ): ?array {
		global $wpdb;

		if ( array() === $ids ) {
			return array();
		}

		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT `id`, `status`, `username`, `ip`, `country`, `site`, `origin`, `created_at` FROM %i WHERE `id` IN (' . self::placeholders( $ids ) . ')', LoginAttempt::table(), ...$ids ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Sign-in listing' );
			return null;
		}

		$logins = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$logins[ (int) $row['id'] ] = LoginAttempt::from_row( $row );
		}

		return $logins;
	}

	/**
	 * The ids of one source among the page's keys.
	 *
	 * @param array<int, array<string, mixed>> $keys
	 * @return int[]
	 */
	private static function ids( array $keys, string $source ): array {
		$ids = array();
		foreach ( $keys as $key ) {
			if ( $source === $key['source'] ) {
				$ids[] = (int) $key['id'];
			}
		}

		return $ids;
	}

	/**
	 * One `%d` per id, for an `IN (…)` list.
	 *
	 * @param int[] $ids
	 * @phpstan-return literal-string
	 */
	private static function placeholders( array $ids ): string {
		return implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
	}

	/** A search term the way an event type is spelled: "User created" → "user_created". */
	private static function as_type( string $search ): string {
		return str_replace( ' ', '_', strtolower( $search ) );
	}

	/**
	 * Hydrate the rows and attach each record's events. `null` when the events read failed.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 * @return ActionLog[]|null
	 */
	private function with_events( array $rows ): ?array {
		global $wpdb;

		$logs = array();
		foreach ( $rows as $row ) {
			$log              = ActionLog::from_row( $row );
			$logs[ $log->id ] = $log;
		}
		if ( array() === $logs ) {
			return array();
		}

		$ids    = array_keys( $logs );
		$events = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `log_id`, `category`, `type`, `subject`, `data` FROM %i WHERE `log_id` IN (' . self::placeholders( $ids ) . ') ORDER BY `id` ASC',
				ActionLogEvent::table(),
				...$ids
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Events listing' );
			return null;
		}

		foreach ( is_array( $events ) ? $events : array() as $row ) {
			$event                            = ActionLogEvent::from_row( $row );
			$logs[ $event->log_id ]->events[] = $event;
		}

		return array_values( $logs );
	}

	private static function log_failure( string $what ): void {
		global $wpdb;

		Logger::log_error(
			'[action_logs] ' . $what . ' query failed.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
