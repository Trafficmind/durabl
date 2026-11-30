<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\CustomRuleLog;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;

defined( 'ABSPATH' ) || exit;

/**
 * The custom rule hit counter: one row per rule per 30-minute bucket, read by the rules
 * list's Events (24h) column.
 */
class CustomRulesLogsRepository {

	private const BUCKET_SECONDS = 1800;

	/**
	 * Counts one match of a rule: inserts the rule's row for the current bucket, or
	 * increments its count (`uq_rule_bucket`).
	 */
	public function record_hit( string $rule_hex, ?int $now = null ): void {
		global $wpdb;

		$table  = CustomRuleLog::table();
		$bucket = self::bucket_at( $now ?? time() );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$sql = Sql::prepare(
			'INSERT INTO %i (`rule_id`, `bucket_started_at`, `count`, `created_at`, `updated_at`)
			 VALUES (UNHEX(%s), %s, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())
			 ON DUPLICATE KEY UPDATE `count` = `count` + 1, `updated_at` = UTC_TIMESTAMP()',
			$table,
			$rule_hex,
			$bucket
		);

		$suppress = $wpdb->suppress_errors();
		$wpdb->query( $sql );
		$wpdb->suppress_errors( $suppress );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deletes up to `$limit` of the oldest buckets that started before `$cutoff` (UTC).
	 * `null` when the statement failed.
	 */
	public function delete_older_than( string $cutoff, int $limit ): ?int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `bucket_started_at` < %s ORDER BY `bucket_started_at` LIMIT %d',
				CustomRuleLog::table(),
				$cutoff,
				max( 1, $limit )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Deletes up to `$limit` of the oldest rows beyond the newest `$keep`.
	 * `null` when a statement failed.
	 */
	public function delete_beyond_newest( int $keep, int $limit ): ?int {
		global $wpdb;

		$table = CustomRuleLog::table();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$last = $wpdb->get_var(
			Sql::prepare( 'SELECT `id` FROM %i ORDER BY `id` DESC LIMIT 1 OFFSET %d', $table, max( 0, $keep ) )
		);

		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		if ( null === $last ) {
			return 0;
		}

		$deleted = $wpdb->query(
			Sql::prepare( 'DELETE FROM %i WHERE `id` <= %d ORDER BY `id` LIMIT %d', $table, (int) $last, max( 1, $limit ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return false === $deleted ? null : (int) $deleted;
	}

	/**
	 * Aggregated hits per rule for the last N hours, bucketed into fixed-size
	 * intervals (default: 1 hour). Returns one entry per rule that had any hits.
	 *
	 * @return array<int, array{rule_id:string, stats:array<int,array{period:string,value:int}>}>
	 */
	public function stats_last_hours( int $hours = 24, int $bucket_seconds = 3600 ): array {
		global $wpdb;

		$hours          = max( 1, min( 168, $hours ) );
		$bucket_seconds = max( 60, $bucket_seconds );
		$table          = CustomRuleLog::table();
		$since          = time() - $hours * 3600;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql  = Sql::prepare(
			'SELECT LOWER(HEX(`rule_id`)) AS rule_id,
			        FLOOR(' . TimeSeriesHelper::epoch_sql( '`bucket_started_at`' ) . ' / %d) * %d AS period_epoch,
			        SUM(`count`) AS value
			 FROM %i
			 WHERE `bucket_started_at` >= %s
			 GROUP BY `rule_id`, `period_epoch`
			 ORDER BY `period_epoch` ASC',
			$bucket_seconds,
			$bucket_seconds,
			$table,
			gmdate( 'Y-m-d H:i:s', $since )
		);
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$by_rule = array();
		foreach ( $rows as $row ) {
			$rule_id = (string) $row['rule_id'];
			$period  = gmdate( 'Y-m-d\TH:i:s\Z', (int) $row['period_epoch'] );
			$value   = (int) $row['value'];

			if ( ! isset( $by_rule[ $rule_id ] ) ) {
				$by_rule[ $rule_id ] = array(
					'rule_id' => $rule_id,
					'stats'   => array(),
				);
			}
			$by_rule[ $rule_id ]['stats'][] = array(
				'period' => $period,
				'value'  => $value,
			);
		}

		return array_values( $by_rule );
	}

	/**
	 * UTC datetime string for the 30-minute bucket containing $epoch.
	 */
	public static function bucket_at( int $epoch ): string {
		$start = intdiv( $epoch, self::BUCKET_SECONDS ) * self::BUCKET_SECONDS;
		return gmdate( 'Y-m-d H:i:s', $start );
	}
}
