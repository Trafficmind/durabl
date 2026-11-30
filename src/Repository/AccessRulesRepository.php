<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class AccessRulesRepository {

	private const SELECT_COLS = 'LOWER(HEX(id)) AS id, `action`, `config_type`, `value`, `country_code`, `source`, `trigger_details`, `notes`, `expires_at`, `created_at`, `updated_at`';

	// Cap on rows removed per DELETE statement in delete_by_source(); chosen
	// to keep any single statement's lock window short on InnoDB.
	private const DELETE_BATCH_SIZE = 1000;

	/**
	 * One page of the rules in force, newest first, with the total they are a page of.
	 *
	 * @param array<string, mixed> $filters Optional search, action, source and config_type.
	 * @return array{data: AccessRule[], total: int}
	 */
	public function find_all( array $filters, int $page, int $per_page ): array {
		global $wpdb;

		$table  = AccessRule::table();
		$offset = max( 0, ( $page - 1 ) * $per_page );

		$where  = array( '`deleted_at` IS NULL', '(`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())' );
		$params = array( $table );

		if ( ! empty( $filters['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[]  = '(`value` LIKE %s OR `notes` LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		if ( ! empty( $filters['action'] ) ) {
			$where[]  = '`action` = %s';
			$params[] = $filters['action'];
		}
		if ( ! empty( $filters['source'] ) ) {
			$where[]  = '`source` = %s';
			$params[] = $filters['source'];
		}
		if ( ! empty( $filters['config_type'] ) ) {
			$where[]  = '`config_type` = %s';
			$params[] = $filters['config_type'];
		}

		$where_sql = ' WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i' . $where_sql . ' ORDER BY `created_at` DESC LIMIT %d OFFSET %d',
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => array_map( array( AccessRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Active, manually-created rules — what the move into the zone pushes and the
	 * local copy replaces: source `manual`, not soft-deleted, not expired, ordered
	 * by creation. Auto (trigger) bans
	 * and blocklist-derived rules are enforcement artifacts the panel owns
	 * itself, so they are never exported. Rules carrying a future `expires_at`
	 * are still returned — the caller skips them because the panel create
	 * endpoint has no expiry field.
	 *
	 * @return AccessRule[]
	 */
	public function all_manual(): array {
		global $wpdb;

		$table = AccessRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i; literal WHERE.
		$sql  = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . " FROM %i WHERE `source` = 'manual' AND `deleted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP()) ORDER BY `created_at` ASC",
			$table
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( AccessRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Count of the rules {@see self::all_manual()} would export (same WHERE).
	 * Used by the move into the zone as a cheap pre-flight count against its
	 * per-run item cap.
	 */
	public function count_manual(): int {
		global $wpdb;

		$table = AccessRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i; literal WHERE.
		$sql   = Sql::prepare(
			"SELECT COUNT(*) FROM %i WHERE `source` = 'manual' AND `deleted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())",
			$table
		);
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Distinct IP addresses auto-banned in `[$since, $until)`, both UTC
	 * `Y-m-d H:i:s`. Expired and soft-deleted bans still count because the report
	 * describes when the ban was created, not whether it remains in force.
	 * `null` when the query failed.
	 */
	public function count_auto_blocked_ips_between( string $since, string $until ): ?int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$count = $wpdb->get_var(
			Sql::prepare(
				"SELECT COUNT(DISTINCT `value`) FROM %i WHERE `source` = 'auto' AND `action` = 'block' AND `config_type` = 'ips' AND `created_at` >= %s AND `created_at` < %s",
				AccessRule::table(),
				$since,
				$until
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return '' !== $wpdb->last_error ? null : (int) $count;
	}

	/**
	 * Distinct auto-banned IP addresses per UTC hour or day in `[$since, $until)`,
	 * under the same population rules as {@see self::count_auto_blocked_ips_between()}.
	 * The returned map is keyed by the bucket's UTC `Y-m-d H:i:s` start. `null` when
	 * the grouping is unsupported or the query failed.
	 *
	 * @return array<string,int>|null
	 */
	public function auto_blocked_ip_counts_between( string $grouping, string $since, string $until ): ?array {
		global $wpdb;

		if ( ! in_array( $grouping, array( 'hour', 'day' ), true ) ) {
			return null;
		}
		$format = 'hour' === $grouping ? '%Y-%m-%d %H:00:00' : '%Y-%m-%d 00:00:00';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i; grouping is whitelisted.
		$rows = $wpdb->get_results(
			Sql::prepare(
				"SELECT DATE_FORMAT(`created_at`, %s) AS `bucket`, COUNT(DISTINCT `value`) AS `count` FROM %i WHERE `source` = 'auto' AND `action` = 'block' AND `config_type` = 'ips' AND `created_at` >= %s AND `created_at` < %s GROUP BY `bucket` ORDER BY `bucket` ASC",
				$format,
				AccessRule::table(),
				$since,
				$until
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['bucket'] ] = max( 0, (int) $row['count'] );
		}

		return $counts;
	}

	/**
	 * Counts access rules that are currently in force AND actually protect the
	 * site: not soft-deleted, not expired, and with a blocking action
	 * (`block` / `challenge`). `allow` rules are whitelists that block nothing,
	 * so they are excluded. Used by WafStatusCheck to decide whether this layer
	 * offers any active protection.
	 *
	 * @param bool $include_countries Whether country rules count. The caller passes
	 *                                false while the visitor country cannot be
	 *                                resolved (the `geo_ip` consent is off), since
	 *                                such a rule then never matches.
	 * @param bool $include_ip_blacklist Whether the IP blacklist layer's own rows
	 *                                   count. False while its consent is withdrawn,
	 *                                   since the access-rule layer ignores them then.
	 */
	public function count_active_protective( bool $include_countries = true, bool $include_ip_blacklist = true ): int {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare(
			"SELECT COUNT(*) FROM %i WHERE `action` IN ( 'block', 'challenge' ) AND `deleted_at` IS NULL AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())"
				. ( $include_countries ? '' : " AND `config_type` <> 'countries'" )
				. ( $include_ip_blacklist ? '' : " AND `source` <> '" . AccessRule::ACCESS_RULE_SOURCE_IP_BLACKLIST . "'" ),
			$table
		);
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return $count;
	}

	public function find( string $hex ): ?AccessRule {
		global $wpdb;

		$table = AccessRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare(
			'SELECT ' . self::SELECT_COLS . ' FROM %i WHERE id = UNHEX(%s) AND `deleted_at` IS NULL',
			$table,
			$hex
		);
		$row = $wpdb->get_row( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? AccessRule::from_row( $row ) : null;
	}

	/**
	 * Insert an access rule under a newly generated UUID, or under the id passed in
	 * `$data['id']` for a rule mirrored from the cloud.
	 *
	 * @param array<string, mixed> $data
	 * @return AccessRule|\WP_Error
	 */
	public function create( array $data ) {
		global $wpdb;

		$table = AccessRule::table();
		// A mirrored cloud rule keeps the panel's id, so the two copies stay one rule
		// ({@see \Durabl\Plugin\Service\WafLocalMirror}); anything else gets a new one.
		$hex = self::row_id( $data );
		$now = current_time( 'mysql', true );

		$columns      = array( '`id`', '`action`', '`config_type`', '`value`', '`source`', '`created_at`', '`updated_at`' );
		$placeholders = array( 'UNHEX(%s)', '%s', '%s', '%s', '%s', '%s', '%s' );
		$params       = array(
			$table,
			$hex,
			$data['action'],
			$data['config_type'],
			$data['value'],
			$data['source'] ?? 'manual',
			$now,
			$now,
		);

		if ( ! empty( $data['country_code'] ) ) {
			$columns[]      = '`country_code`';
			$placeholders[] = '%s';
			$params[]       = $data['country_code'];
		}
		if ( ! empty( $data['trigger_details'] ) ) {
			$columns[]      = '`trigger_details`';
			$placeholders[] = '%s';
			$params[]       = wp_json_encode( $data['trigger_details'] );
		}
		if ( ! empty( $data['notes'] ) ) {
			$columns[]      = '`notes`';
			$placeholders[] = '%s';
			$params[]       = $data['notes'];
		}
		if ( ! empty( $data['expires_at'] ) ) {
			$columns[]      = '`expires_at`';
			$placeholders[] = '%s';
			$params[]       = $data['expires_at'];
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql    = Sql::prepare(
			'INSERT INTO %i (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $placeholders ) . ')',
			...$params
		);
		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( false === $result ) {
			if ( '' !== $wpdb->last_error && false !== stripos( $wpdb->last_error, 'duplicate' ) ) {
				return ApiError::precondition(
					'duplicate_rule',
					__( 'An access rule with these values already exists', 'durabl' )
				);
			}
			return ApiError::internal( 'db_error', __( 'The firewall access rule could not be saved to the database', 'durabl' ) );
		}

		wp_cache_delete( 'access_rules', DURABL_PREFIX . 'waf' );

		$rule = $this->find( $hex );
		return null !== $rule ? $rule : ApiError::internal( 'db_error', __( 'The firewall access rule could not be saved to the database', 'durabl' ) );
	}

	/**
	 * Bring a soft-deleted row back under its own id with the given fields, for a
	 * rule mirrored from the cloud ({@see \Durabl\Plugin\Service\WafLocalMirror})
	 * that this server once retired: the retired row still holds the primary key, so
	 * an insert under the same id would be refused. The row comes back permanent.
	 *
	 * @param array<string, mixed> $data `action`, `config_type`, `value`, `source`, `notes`, `country_code`.
	 * @return bool True when a retired row was restored; false when there was none.
	 */
	public function restore( string $hex, array $data ): bool {
		global $wpdb;

		$table = AccessRule::table();
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- literal SQL, table name via %i.
		$sql    = Sql::prepare(
			"UPDATE %i
			    SET `deleted_at` = NULL, `expires_at` = NULL, `trigger_details` = NULL,
			        `action` = %s, `config_type` = %s, `value` = %s, `source` = %s,
			        `notes` = NULLIF(%s, ''), `country_code` = NULLIF(%s, ''), `updated_at` = %s
			  WHERE id = UNHEX(%s) AND `deleted_at` IS NOT NULL",
			$table,
			$data['action'],
			$data['config_type'],
			$data['value'],
			$data['source'] ?? 'manual',
			(string) ( $data['notes'] ?? '' ),
			(string) ( $data['country_code'] ?? '' ),
			$now,
			$hex
		);
		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ok = is_int( $result ) && $result > 0;

		if ( $ok ) {
			wp_cache_delete( 'access_rules', DURABL_PREFIX . 'waf' );
		}

		return $ok;
	}

	/**
	 * True if there is an active (non-expired, non-deleted) auto-block on `$value` under
	 * `$config_type`. The guard exists to stop a second row for a ban that is already in place.
	 */
	public function has_active_auto_block( string $config_type, string $value ): bool {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare(
			"SELECT COUNT(*) FROM %i
			  WHERE `action` = 'block' AND `config_type` = %s AND `value` = %s
			    AND `source` = 'auto' AND `deleted_at` IS NULL
			    AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())",
			$table,
			$config_type,
			$value
		);
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return $count > 0;
	}

	/**
	 * Removes the `ips` rules `$source` wrote for exactly `$ip`. IpBlacklistFirewall
	 * calls it when the panel answers that a candidate it once listed is clean:
	 * the block row has no `expires_at`, and the only other sweep
	 * ({@see self::delete_by_source()}, on a snapshot publish) can be a 30-day
	 * quota window away.
	 *
	 * @return bool False on a database error, true otherwise (also when nothing matched).
	 */
	public function delete_by_ip_source( string $ip, string $source ): bool {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql     = Sql::prepare(
			"DELETE FROM %i WHERE `config_type` = 'ips' AND `value` = %s AND `source` = %s",
			$table,
			$ip,
			$source
		);
		$deleted = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		if ( is_int( $deleted ) && $deleted > 0 ) {
			wp_cache_delete( 'access_rules', DURABL_PREFIX . 'waf' );
		}

		return false !== $deleted;
	}

	/**
	 * True if there is an active (non-expired, non-deleted) rule on $ip
	 * whose `source` matches $source. Used by IpBlacklistFirewall as a
	 * defensive guard against duplicate-insert noise: when the cache row
	 * has expired but the access_rules block row is still in place (no
	 * snapshot rollover yet), skip re-inserting the same `block`.
	 */
	public function has_rule_for_ip_source( string $ip, string $source ): bool {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare(
			"SELECT COUNT(*) FROM %i
			  WHERE `config_type` = 'ips' AND `value` = %s
			    AND `source` = %s AND `deleted_at` IS NULL
			    AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())",
			$table,
			$ip,
			$source
		);
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return $count > 0;
	}

	/**
	 * The addresses and subnets of the active (non-expired, non-deleted) `allow`
	 * rules. An exemption that has run out exempts nobody, so the expiry is a
	 * liveness test here, where find_duplicates() below compares it for equality.
	 *
	 * @return string[]
	 */
	public function active_allow_values(): array {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql    = Sql::prepare(
			"SELECT `value` FROM %i
			  WHERE `action` = 'allow' AND `config_type` IN ('ips', 'subnets')
			    AND `deleted_at` IS NULL
			    AND (`expires_at` IS NULL OR `expires_at` > UTC_TIMESTAMP())",
			$table
		);
		$values = $wpdb->get_col( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return is_array( $values ) ? array_map( 'strval', $values ) : array();
	}

	/**
	 * Hard-DELETE every rule whose `source` matches $source — soft delete
	 * is wrong here because the rows are an automated cache (rebuilt on
	 * the next request) and `deleted_at` markers would just accumulate.
	 *
	 * Used by BlacklistInstaller after a fresh snapshot is published: the
	 * previously cached decisions are now stale against the new binary,
	 * so the next request must re-evaluate.
	 *
	 * Mirrors `BlacklistCacheRepository::delete_all()`, which sweeps the
	 * verdict cache beside it.
	 *
	 * Batched with LIMIT to keep row-level locks short on a busy
	 * durabl_access_rules table — a single 100k-row DELETE could
	 * stall the WAF read path for the duration of the statement.
	 *
	 * @return int Number of rows removed.
	 */
	public function delete_by_source( string $source ): int {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		$total = 0;
		do {
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
			$sql   = Sql::prepare(
				'DELETE FROM %i WHERE `source` = %s LIMIT %d',
				$table,
				$source,
				self::DELETE_BATCH_SIZE
			);
			$batch = $wpdb->query( $sql );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( ! is_int( $batch ) || $batch <= 0 ) {
				break;
			}
			$total += $batch;
		} while ( self::DELETE_BATCH_SIZE === $batch );

		$wpdb->suppress_errors( $suppress );

		// `waf` is not a global cache group, so each blog keys its own copy: with a
		// persistent object cache another blog can serve purged rules until its 300s entry
		// lapses. The rows are gone, so it self-heals.
		wp_cache_delete( 'access_rules', DURABL_PREFIX . 'waf' );

		return $total;
	}

	/**
	 * Insert an auto-block row for `$value` under `$config_type` (`ips` or `subnets`),
	 * expiring in $expires_in_sec seconds. $trigger_details is the JSON-encoded context
	 * (e.g. rate_limit_rule_id).
	 */
	public function create_auto_block( string $config_type, string $value, string $trigger_details, int $expires_in_sec ): void {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql = Sql::prepare(
			"INSERT INTO %i (`id`, `action`, `config_type`, `value`, `source`, `trigger_details`, `expires_at`, `created_at`, `updated_at`)
			 VALUES (UNHEX(REPLACE(UUID(), '-', '')), 'block', %s, %s, 'auto', %s, DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
			$table,
			$config_type,
			$value,
			$trigger_details,
			$expires_in_sec
		);
		$wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		wp_cache_delete( 'access_rules', DURABL_PREFIX . 'waf' );
	}

	/**
	 * Every rule ever stored for a value, deleted ones included, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function find_history_by_value( string $config_type, string $value ): array {
		global $wpdb;

		$table = AccessRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `action`, `config_type`, `value`, `source`, `expires_at`, `created_at`, `deleted_at`
			 FROM %i
			 WHERE `config_type` = %s AND `value` = %s
			 ORDER BY `created_at` DESC',
			$table,
			$config_type,
			$value
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/** Soft-delete one rule. */
	public function soft_delete( string $hex ): bool {
		global $wpdb;

		$table = AccessRule::table();
		$now   = current_time( 'mysql', true );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- literal SQL and placeholders.
		$sql = Sql::prepare(
			'UPDATE %i SET `deleted_at` = %s WHERE id = UNHEX(%s) AND `deleted_at` IS NULL',
			$table,
			$now,
			$hex
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		$ok = is_int( $result ) && $result > 0;

		if ( $ok ) {
			wp_cache_delete( 'access_rules', DURABL_PREFIX . 'waf' );
		}

		return $ok;
	}

	/**
	 * Rules matching the given value/action/config_type and expiry.
	 *
	 * The expiry is part of the comparison because `uq_access_rule` carries it:
	 * a row that has run out holds nothing in force and may not stand in the way
	 * of a new rule on the same value.
	 *
	 * @param array<string, mixed> $data
	 * @return array<int, array<string, mixed>>
	 */
	public function find_duplicates( array $data ): array {
		global $wpdb;

		$table  = AccessRule::table();
		$fields = array(
			'value',
			'action',
			'config_type',
		);

		$where_parts  = array();
		$where_values = array();

		foreach ( $fields as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$where_parts[]  = "`$field` = %s";
				$where_values[] = $data[ $field ];
			}
		}

		// With nothing to compare, the answer is "no duplicates", not "every rule there is".
		if ( empty( $where_parts ) ) {
			return array();
		}

		// NULL is a value here and not the absence of one: two rules that never
		// expire are the same rule, which SQL equality would not say.
		if ( empty( $data['expires_at'] ) ) {
			$where_parts[] = '`expires_at` IS NULL';
		} else {
			$where_parts[]  = '`expires_at` = %s';
			$where_values[] = $data['expires_at'];
		}

		$sql = 'SELECT * FROM %i WHERE ' . implode( ' AND ', $where_parts ) . ' AND `deleted_at` IS NULL';

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql = Sql::prepare( $sql, $table, ...$where_values );

		$rows = $wpdb->get_results( $sql, ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The id a new row is stored under: the 32-hex id the caller passed (a rule
	 * mirrored from the cloud), or a fresh UUID.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function row_id( array $data ): string {
		$id = strtolower( (string) ( $data['id'] ?? '' ) );

		return 1 === preg_match( '/^[0-9a-f]{32}$/', $id ) ? $id : str_replace( '-', '', wp_generate_uuid4() );
	}
}
