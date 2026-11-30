<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\IgnoreRule;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- statements come from Sql::prepare(); the WHERE fragment is built from literals.

class IgnoreRulesRepository {

	private const COLUMNS = '`id`, `name`, `expression`, `enabled`, `created_at`, `updated_at`';

	/**
	 * One page of the rules in evaluation order, with the total they are a page of.
	 *
	 * @return array{data: IgnoreRule[], total: int}
	 */
	public function find_all( string $search, int $page, int $per_page ): array {
		global $wpdb;

		$where  = '';
		$params = array( IgnoreRule::table() );
		if ( '' !== $search ) {
			$where    = ' WHERE `name` LIKE %s OR `expression` LIKE %s';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
		}

		$total = (int) $wpdb->get_var( Sql::prepare( 'SELECT COUNT(*) FROM %i' . $where, ...$params ) );

		$params[] = $per_page;
		$params[] = max( 0, ( $page - 1 ) * $per_page );
		$rows     = $wpdb->get_results(
			Sql::prepare( 'SELECT ' . self::COLUMNS . ' FROM %i' . $where . ' ORDER BY `id` LIMIT %d OFFSET %d', ...$params ),
			ARRAY_A
		);

		return array(
			'data'  => array_map( array( IgnoreRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * The enabled rules in evaluation order. Null when the read failed.
	 *
	 * @return IgnoreRule[]|null
	 */
	public function enabled(): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE `enabled` = 1 ORDER BY `id`', IgnoreRule::table() ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map( array( IgnoreRule::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	public function count(): int {
		global $wpdb;

		return (int) $wpdb->get_var( Sql::prepare( 'SELECT COUNT(*) FROM %i', IgnoreRule::table() ) );
	}

	public function find( int $id ): ?IgnoreRule {
		global $wpdb;

		$row = $wpdb->get_row(
			Sql::prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE `id` = %d', IgnoreRule::table(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? IgnoreRule::from_row( $row ) : null;
	}

	/**
	 * Insert a rule; the table numbers it. Null when the insert failed.
	 */
	public function create( string $name, string $expression, bool $enabled ): ?IgnoreRule {
		global $wpdb;

		$now = current_time( 'mysql', true );

		$result = $wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`name`, `expression`, `enabled`, `created_at`, `updated_at`)
				 VALUES (%s, %s, %d, %s, %s)',
				IgnoreRule::table(),
				$name,
				$expression,
				$enabled ? 1 : 0,
				$now,
				$now
			)
		);

		return false === $result ? null : $this->find( (int) $wpdb->insert_id );
	}

	/**
	 * Update the whitelisted columns of one rule and return it as stored.
	 *
	 * @param array<string, mixed> $fields Column => value; columns outside {@see IgnoreRule::column_formats()} are ignored.
	 */
	public function update( int $id, array $fields ): ?IgnoreRule {
		global $wpdb;

		$formats              = IgnoreRule::column_formats();
		$fields['updated_at'] = current_time( 'mysql', true );

		$set    = array();
		$params = array( IgnoreRule::table() );
		foreach ( $fields as $col => $val ) {
			if ( ! isset( $formats[ $col ] ) ) {
				continue;
			}
			$set[]    = '%i = ' . $formats[ $col ];
			$params[] = $col;
			$params[] = '%d' === $formats[ $col ] ? (int) $val : $val;
		}
		$params[] = $id;

		$result = $wpdb->query( Sql::prepare( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE `id` = %d', ...$params ) );

		return false === $result ? null : $this->find( $id );
	}

	public function delete( int $id ): bool {
		global $wpdb;

		$result = $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` = %d', IgnoreRule::table(), $id ) );
		if ( false === $result ) {
			return false;
		}

		$wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `rule_id` = %d', Tables::name( Tables::IGNORE_RULE_HITS ), $id ) );

		return true;
	}

	/** Count one ignored request against the rule's hour. */
	public function add_hit( int $rule_id, string $hour ): void {
		global $wpdb;

		$wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`rule_id`, `hour`, `hits`) VALUES (%d, %s, 1)
				 ON DUPLICATE KEY UPDATE `hits` = `hits` + 1',
				Tables::name( Tables::IGNORE_RULE_HITS ),
				$rule_id,
				$hour
			)
		);
	}

	/**
	 * Hits per rule from `$since` on.
	 *
	 * @param int[] $ids
	 * @return array<int, int> Rule id => hits.
	 */
	public function hits_since( array $ids, string $since ): array {
		global $wpdb;

		if ( empty( $ids ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			Sql::prepare(
				'SELECT `rule_id`, SUM(`hits`) AS `hits` FROM %i
				 WHERE `rule_id` IN (' . $placeholders . ') AND `hour` >= %s GROUP BY `rule_id`',
				Tables::name( Tables::IGNORE_RULE_HITS ),
				...array_merge( $ids, array( $since ) )
			),
			ARRAY_A
		);

		$hits = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$hits[ (int) $row['rule_id'] ] = (int) $row['hits'];
		}

		return $hits;
	}

	/** Drop the counters older than `$before`. Null when the statement failed. */
	public function delete_hits_before( string $before ): ?int {
		global $wpdb;

		$result = $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `hour` < %s', Tables::name( Tables::IGNORE_RULE_HITS ), $before ) );

		return false === $result ? null : (int) $result;
	}
}

// phpcs:enable
