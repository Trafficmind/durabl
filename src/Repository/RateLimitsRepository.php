<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\AccessRule;
use Durabl\Plugin\Model\RateLimit;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class RateLimitsRepository {

	/**
	 * Hourly counts of auto-bans grouped by rate-limit rule id over the last 24h.
	 *
	 * Reads `access_rules`, not the rules table: the bans are the effect, the rule ids come
	 * out of their `trigger_details`.
	 *
	 * @return array<string, array<int, array{hour:string, count:int}>>
	 */
	public function stats_auto_bans_last_24h(): array {
		global $wpdb;

		$table    = AccessRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only analytics query; table name passed via %i.
		$sql  = Sql::prepare(
			"SELECT
				JSON_UNQUOTE(JSON_EXTRACT(`trigger_details`, '$.rate_limit_rule_id')) AS rule_id,
				DATE_FORMAT(`created_at`, '%%Y-%%m-%%dT%%H:00:00') AS hour,
				COUNT(*) AS count
			 FROM %i
			 WHERE `source` = 'auto'
			   AND `action` = 'block'
			   AND `created_at` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)
			   AND JSON_EXTRACT(`trigger_details`, '$.rate_limit_rule_id') IS NOT NULL
			 GROUP BY rule_id, hour",
			$table
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		$stats = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$rule_id = (string) $row['rule_id'];
			if ( ! isset( $stats[ $rule_id ] ) ) {
				$stats[ $rule_id ] = array();
			}
			$stats[ $rule_id ][] = array(
				'hour'  => (string) $row['hour'],
				'count' => (int) $row['count'],
			);
		}

		return $stats;
	}

	/**
	 * Enabled rate-limit rules, used by the WAF firewall layer.
	 *
	 * @return array<int, RateLimit>
	 */
	public function find_enabled(): array {
		global $wpdb;

		$table    = RateLimit::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `scope_type`, `threshold`, `threshold_interval`, `threshold_action`, `action_duration`, `content_types`, `expression`, `enabled`, `created_at`, `updated_at` FROM %i WHERE `enabled` = 1',
			$table
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return array_map( array( RateLimit::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Counts enabled rate-limit rules. Used by WafStatusCheck to decide
	 * whether this layer offers any active protection.
	 */
	public function count_enabled(): int {
		global $wpdb;

		$table    = RateLimit::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare( 'SELECT COUNT(*) FROM %i WHERE `enabled` = 1', $table );
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return $count;
	}

	/**
	 * One page of the rate limits, newest first, with the total they are a page of.
	 *
	 * @param array<string, mixed> $filters Optional search and action.
	 * @return array{data: RateLimit[], total: int}
	 */
	public function find_all( array $filters, int $page, int $per_page ): array {
		global $wpdb;

		$table  = RateLimit::table();
		$offset = max( 0, ( $page - 1 ) * $per_page );

		$where  = array();
		$params = array( $table );

		if ( ! empty( $filters['search'] ) ) {
			$where[]  = '`name` LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
		}
		if ( ! empty( $filters['action'] ) ) {
			$where[]  = '`threshold_action` = %s';
			$params[] = $filters['action'];
		}

		$where_sql = empty( $where ) ? '' : ' WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql is built from literal strings; placeholders correspond to $params via variadic spread.
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `scope_type`, `threshold`, `threshold_interval`, `threshold_action`, `action_duration`, `content_types`, `expression`, `enabled`, `created_at`, `updated_at` FROM %i' . $where_sql . ' ORDER BY `created_at` DESC LIMIT %d OFFSET %d',
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => array_map( array( RateLimit::class, 'from_row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Every rule in creation order, unpaginated and unfiltered. Used by the move into
	 * the zone and by the local copy's sync.
	 *
	 * @return RateLimit[]
	 */
	public function all(): array {
		global $wpdb;

		$table = RateLimit::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `scope_type`, `threshold`, `threshold_interval`, `threshold_action`, `action_duration`, `content_types`, `expression`, `enabled`, `created_at`, `updated_at` FROM %i ORDER BY `created_at` ASC',
			$table
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( RateLimit::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Total rules (mirrors {@see self::all()}). Used by the move into the zone as a cheap
	 * pre-flight count against its per-run item cap.
	 */
	public function count(): int {
		global $wpdb;

		$table = RateLimit::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare( 'SELECT COUNT(*) FROM %i', $table );
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	public function find( string $hex ): ?RateLimit {
		global $wpdb;

		$table = RateLimit::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- literal strings and placeholders.
		$sql = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `scope_type`, `threshold`, `threshold_interval`, `threshold_action`, `action_duration`, `content_types`, `expression`, `enabled`, `created_at`, `updated_at` FROM %i WHERE id = UNHEX(%s)',
			$table,
			$hex
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- $sql comes from Sql::prepare() above.
		$row = $wpdb->get_row( $sql, ARRAY_A );

		return is_array( $row ) ? RateLimit::from_row( $row ) : null;
	}

	/**
	 * Resolve rate-limit rule UUIDs to rule names.
	 *
	 * @param string[] $hex_ids Rule ids as 32-character hex strings.
	 * @return array<string,string> Map lowerhex => name.
	 */
	public function names_by_ids( array $hex_ids ): array {
		global $wpdb;

		$ids = array_values(
			array_unique(
				array_filter(
					array_map(
						static function ( $id ): string {
							return strtolower( is_scalar( $id ) ? (string) $id : '' );
						},
						$hex_ids
					),
					static function ( string $id ): bool {
						return 1 === preg_match( '/^[0-9a-f]{32}$/', $id );
					}
				)
			)
		);

		if ( empty( $ids ) ) {
			return array();
		}

		$table        = RateLimit::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), 'UNHEX(%s)' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IN placeholders are generated from sanitized ids.
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(`id`)) AS `id`, `name` FROM %i WHERE `id` IN (' . $placeholders . ')',
			$table,
			...$ids
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$names = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$names[ (string) $row['id'] ] = (string) $row['name'];
		}

		return $names;
	}

	/**
	 * Insert a rate limit under a newly generated UUID, or under the id passed in `$data['id']`
	 * for a rule mirrored from the cloud. Null when the insert failed.
	 *
	 * @param array<string, mixed> $data
	 */
	public function create( array $data ): ?RateLimit {
		global $wpdb;

		$table = RateLimit::table();
		// A mirrored cloud rule keeps the panel's id, so the two copies stay one rule
		// ({@see \Durabl\Plugin\Service\WafLocalMirror}); anything else gets a new one.
		$hex                = self::row_id( $data );
		$content_types_json = wp_json_encode( $data['content_types'] ?? array() );
		$expression         = isset( $data['expression'] ) ? (string) $data['expression'] : null;
		$now                = current_time( 'mysql', true );

		$sql = Sql::prepare(
			'INSERT INTO %i (`id`, `name`, `scope_type`, `threshold`, `threshold_interval`, `threshold_action`, `action_duration`, `content_types`, `expression`, `enabled`, `created_at`, `updated_at`)
			 VALUES (UNHEX(%s), %s, %s, %d, %s, %s, %s, %s, %s, %d, %s, %s)',
			$table,
			$hex,
			$data['name'],
			$data['scope_type'],
			(int) $data['threshold'],
			$data['threshold_interval'],
			$data['threshold_action'],
			$data['action_duration'],
			$content_types_json,
			$expression,
			! empty( $data['enabled'] ) ? 1 : 0,
			$now,
			$now
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- write op; $sql comes from Sql::prepare() above.
		$result = $wpdb->query( $sql );

		if ( false !== $result ) {
			wp_cache_delete( 'active_rate_limit_rules', DURABL_PREFIX . 'waf' );
		}

		return false === $result ? null : $this->find( $hex );
	}

	/**
	 * Update the whitelisted columns of one rate limit and return it as stored.
	 *
	 * @param array<string, mixed> $fields Column => value; columns outside {@see RateLimit::column_formats()} are ignored.
	 */
	public function update( string $hex, array $fields ): ?RateLimit {
		global $wpdb;

		if ( empty( $fields ) ) {
			return $this->find( $hex );
		}

		$table   = RateLimit::table();
		$formats = RateLimit::column_formats();

		if ( isset( $fields['content_types'] ) && is_array( $fields['content_types'] ) ) {
			$fields['content_types'] = wp_json_encode( $fields['content_types'] );
		}

		$fields['updated_at'] = current_time( 'mysql', true );

		$set_parts = array();
		$params    = array( $table );
		foreach ( $fields as $col => $val ) {
			if ( ! isset( $formats[ $col ] ) ) {
				continue;
			}
			$fmt         = $formats[ $col ];
			$set_parts[] = '%i = ' . $fmt;
			$params[]    = $col;
			$params[]    = '%d' === $fmt ? (int) $val : $val;
		}
		$params[] = $hex;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- each column is bound with %i and limited to the keys of column_formats(); placeholders correspond to $params via variadic spread.
		$sql    = Sql::prepare(
			'UPDATE %i SET ' . implode( ', ', $set_parts ) . ' WHERE id = UNHEX(%s)',
			...$params
		);
		$result = $wpdb->query( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( false !== $result ) {
			wp_cache_delete( 'active_rate_limit_rules', DURABL_PREFIX . 'waf' );
		}

		return false === $result ? null : $this->find( $hex );
	}

	public function delete( string $hex ): bool {
		global $wpdb;

		$table = RateLimit::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- literal strings and placeholders.
		$sql = Sql::prepare(
			'DELETE FROM %i WHERE id = UNHEX(%s)',
			$table,
			$hex
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- write op; $sql comes from Sql::prepare() above.
		$result = $wpdb->query( $sql );

		if ( false !== $result ) {
			wp_cache_delete( 'active_rate_limit_rules', DURABL_PREFIX . 'waf' );
		}

		return false !== $result;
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
