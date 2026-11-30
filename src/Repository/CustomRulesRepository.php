<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\CustomRule;
use Durabl\Plugin\Model\CustomRuleLog;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

class CustomRulesRepository {

	/**
	 * One page of the rules, newest first, with the total they are a page of.
	 *
	 * @param array<string, mixed> $filters Optional search and action.
	 * @return array{data: CustomRule[], total: int}
	 */
	public function find_all( array $filters, int $page, int $per_page ): array {
		global $wpdb;

		$table  = CustomRule::table();
		$offset = max( 0, ( $page - 1 ) * $per_page );

		$where  = array();
		$params = array( $table );

		if ( ! empty( $filters['search'] ) ) {
			$where[]  = '`name` LIKE %s';
			$params[] = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
		}
		if ( ! empty( $filters['action'] ) ) {
			$where[]  = '`action` = %s';
			$params[] = $filters['action'];
		}

		$where_sql = empty( $where ) ? '' : ' WHERE ' . implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $where_sql is built from literal strings; placeholders correspond to $params via variadic spread.
		$count_sql = Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where_sql, ...$params );
		$total     = (int) $wpdb->get_var( $count_sql );

		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items_sql    = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `action`, `enabled`, `expression`, `created_at`, `updated_at` FROM %i' . $where_sql . ' ORDER BY `created_at` DESC LIMIT %d OFFSET %d',
			...$items_params
		);
		$rows         = $wpdb->get_results( $items_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'data'  => array_map( array( CustomRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Every rule in creation order, unpaginated and unfiltered. Used by the
	 * move into the zone and the local copy's sync — the pagination on {@see find_all()}
	 * would otherwise have the caller loop pages just to read the whole table.
	 *
	 * @return CustomRule[]
	 */
	public function all(): array {
		global $wpdb;

		$table = CustomRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `action`, `enabled`, `expression`, `created_at`, `updated_at`
			 FROM %i ORDER BY `created_at` ASC',
			$table
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( array( CustomRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Total rules on the table (mirrors {@see self::all()}). Used by the one-shot
	 * export as a cheap pre-flight count against its per-run item cap.
	 */
	public function count(): int {
		global $wpdb;

		$table = CustomRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare( 'SELECT COUNT(*) FROM %i', $table );
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $count;
	}

	/**
	 * Counts enabled custom rules that actually protect the site: those whose
	 * action is anything other than `allow` (a whitelist/bypass that blocks
	 * nothing). Used by WafStatusCheck to decide whether this layer offers any
	 * active protection.
	 */
	public function count_active_protective(): int {
		global $wpdb;

		$table    = CustomRule::table();
		$suppress = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table name via %i.
		$sql   = Sql::prepare(
			"SELECT COUNT(*) FROM %i WHERE `enabled` = 1 AND `action` <> 'allow'",
			$table
		);
		$count = (int) $wpdb->get_var( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->suppress_errors( $suppress );

		return $count;
	}

	public function find( string $hex ): ?CustomRule {
		global $wpdb;

		$table = CustomRule::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- literal strings and placeholders.
		$sql = Sql::prepare(
			'SELECT LOWER(HEX(id)) AS id, `name`, `action`, `enabled`, `expression`, `created_at`, `updated_at`
			 FROM %i WHERE id = UNHEX(%s)',
			$table,
			$hex
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- $sql comes from Sql::prepare() above.
		$row = $wpdb->get_row( $sql, ARRAY_A );

		return is_array( $row ) ? CustomRule::from_row( $row ) : null;
	}

	/**
	 * Resolve custom-rule UUIDs to rule names.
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

		$table        = CustomRule::table();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), 'UNHEX(%s)' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IN placeholders are generated from sanitized ids.
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(`id`)) AS `id`, `name` FROM %i
			 WHERE `id` IN (' . $placeholders . ')',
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
	 * Insert a rule under a newly generated UUID, or under the id passed in `$data['id']`
	 * for a rule mirrored from the cloud. Null when the insert failed.
	 *
	 * @param array<string, mixed> $data
	 */
	public function create( array $data ): ?CustomRule {
		global $wpdb;

		$table = CustomRule::table();
		// A mirrored cloud rule keeps the panel's id, so the two copies stay one rule
		// ({@see \Durabl\Plugin\Service\WafLocalMirror}); anything else gets a new one.
		$hex = self::row_id( $data );
		$now = current_time( 'mysql', true );

		$sql = Sql::prepare(
			'INSERT INTO %i (`id`, `name`, `action`, `enabled`, `expression`, `created_at`, `updated_at`)
			 VALUES (UNHEX(%s), %s, %s, %d, %s, %s, %s)',
			$table,
			$hex,
			$data['name'],
			$data['action'],
			! empty( $data['enabled'] ) ? 1 : 0,
			$data['expression'],
			$now,
			$now
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- write op; $sql comes from Sql::prepare() above.
		$result = $wpdb->query( $sql );

		if ( false !== $result ) {
			wp_cache_delete( 'custom_rules', DURABL_PREFIX . 'waf' );
		}

		return false === $result ? null : $this->find( $hex );
	}

	/**
	 * Update the whitelisted columns of one rule and return it as stored.
	 *
	 * @param array<string, mixed> $fields Column => value; columns outside {@see CustomRule::column_formats()} are ignored.
	 */
	public function update( string $hex, array $fields ): ?CustomRule {
		global $wpdb;

		if ( empty( $fields ) ) {
			return $this->find( $hex );
		}

		$table   = CustomRule::table();
		$formats = CustomRule::column_formats();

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
			wp_cache_delete( 'custom_rules', DURABL_PREFIX . 'waf' );
		}

		return false === $result ? null : $this->find( $hex );
	}

	public function delete( string $hex ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- literal strings and placeholders.
		$sql = Sql::prepare(
			'DELETE r, l FROM %i AS r LEFT JOIN %i AS l ON l.`rule_id` = r.`id` WHERE r.`id` = UNHEX(%s)',
			CustomRule::table(),
			CustomRuleLog::table(),
			$hex
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- write op; $sql comes from Sql::prepare() above.
		$result = $wpdb->query( $sql );

		if ( false !== $result ) {
			wp_cache_delete( 'custom_rules', DURABL_PREFIX . 'waf' );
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
