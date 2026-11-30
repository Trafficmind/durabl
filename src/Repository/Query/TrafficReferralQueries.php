<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Repository\TrafficAggregatesRepository;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\CrawlerDimensions;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/** Visitor referrals use their own aggregates, never crawler UA counts or raw log scans. */
final class TrafficReferralQueries {

	/**
	 * Exact current/previous totals by the single attributed primary vendor code.
	 *
	 * @param string[] $codes
	 * @return array<int, array<string, mixed>> Each row: code, total, previous.
	 */
	public static function totals_by_code( string $period, array $codes ): array {
		if ( empty( $codes ) ) {
			return array();
		}
		$start = TimeSeriesHelper::start_sql( $period );
		$sql   = Sql::prepare(
			'SELECT `crawler_code` AS `code`, '
			. 'SUM(CASE WHEN `bucket_started_at` >= ' . $start . ' THEN `requests` ELSE 0 END) AS `total`, '
			. 'SUM(CASE WHEN `bucket_started_at` < ' . $start . ' THEN `requests` ELSE 0 END) AS `previous`'
			. self::from_where( $codes ) . ' AND `bucket_started_at` >= ' . TimeSeriesHelper::previous_start_sql( $period )
			. ' GROUP BY `crawler_code`',
			...self::args( $period, CrawlerDimensions::DIM_ALL, $codes )
		);
		return self::results( $sql );
	}

	/**
	 * One current-window referral series over the same __all__ population as totals.
	 *
	 * @param string[] $codes
	 * @return array<int, array{period: string, value: int}>
	 */
	public static function series( string $period, array $codes ): array {
		if ( empty( $codes ) ) {
			return array();
		}
		return self::value_series(
			Sql::prepare(
				'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`, SUM(`requests`) AS `value`'
				. self::from_where( $codes ) . ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period )
				. ' GROUP BY `period` ORDER BY `period` ASC',
				...self::args( $period, CrawlerDimensions::DIM_ALL, $codes )
			),
			$period
		);
	}

	/**
	 * At most five vendors and five named labels per vendor, on the shared reporting grid.
	 *
	 * @param array<string, string> $companies Crawler code => company name.
	 * @return array<int, array{label: string, total: int, series: array<int, array{label: string, total: int, stats: array<int, array{period: string, value: int}>}>}>
	 */
	public static function traffic( string $period, array $companies, int $limit, string $metric_type ): array {
		if ( empty( $companies ) || ! in_array( $metric_type, array( 'sources', 'destinations' ), true ) ) {
			return array();
		}
		$groups = array();
		foreach ( self::totals_by_code( $period, array_keys( $companies ) ) as $row ) {
			$company = $companies[ $row['code'] ] ?? '';
			if ( '' !== $company && (int) $row['total'] > 0 ) {
				$groups[ $company ]            = $groups[ $company ] ?? array(
					'label' => $company,
					'total' => 0,
					'codes' => array(),
				);
				$groups[ $company ]['total']  += (int) $row['total'];
				$groups[ $company ]['codes'][] = $row['code'];
			}
		}
		usort(
			$groups,
			static function ( array $a, array $b ): int {
				$order = $b['total'] <=> $a['total'];
				return 0 !== $order ? $order : strcmp( $a['label'], $b['label'] );
			}
		);
		$dimension = 'sources' === $metric_type ? CrawlerDimensions::DIM_HOST : CrawlerDimensions::DIM_PATH;
		$output    = array();
		foreach ( array_slice( $groups, 0, 5 ) as $group ) {
			$codes  = $group['codes'];
			$args   = self::args( $period, $dimension, $codes );
			$where  = self::from_where( $codes ) . ' AND `bucket_started_at` >= ' . TimeSeriesHelper::start_sql( $period );
			$labels = self::results(
				Sql::prepare(
					'SELECT `label`, SUM(`requests`) AS `total`' . $where . ' AND `label` <> %s'
					. ' GROUP BY `label` ORDER BY SUM(`requests`) DESC, `label` ASC LIMIT %d',
					...array_merge( $args, array( CrawlerDimensions::LABEL_OTHER, max( 1, min( 5, $limit ) ) ) )
				)
			);
			$series = array();
			foreach ( $labels as $label ) {
				$stats    = self::value_series(
					Sql::prepare(
						'SELECT ' . TimeSeriesHelper::period_sql( 'bucket_started_at', $period ) . ' AS `period`, SUM(`requests`) AS `value`'
						. $where . ' AND `label_hash` = UNHEX(%s) AND `label` = %s GROUP BY `period` ORDER BY `period` ASC',
						...array_merge( $args, array( bin2hex( CrawlerDimensions::label_hash( $label['label'] ) ), $label['label'] ) )
					),
					$period
				);
				$series[] = array(
					'label' => $label['label'],
					'total' => (int) $label['total'],
					'stats' => TimeSeriesHelper::fill_value_gaps( $stats, $period ),
				);
			}
			$output[] = array(
				'label'  => $group['label'],
				'total'  => $group['total'],
				'series' => $series,
			);
		}
		return $output;
	}

	/**
	 * The FROM and WHERE clauses over the referral aggregates for a set of vendor codes.
	 *
	 * @param string[] $codes
	 *
	 * @phpstan-return literal-string
	 */
	private static function from_where( array $codes ): string {
		return ' FROM %i WHERE ' . BlogScope::report_where() . ' AND `resolution` = %s AND `dimension` = %s'
			. ' AND `crawler_code` IN (' . implode( ', ', array_fill( 0, count( $codes ), '%s' ) ) . ')';
	}

	/**
	 * The values bound by {@see self::from_where()}, in placeholder order.
	 *
	 * @param string[] $codes
	 * @return string[]
	 */
	private static function args( string $period, string $dimension, array $codes ): array {
		return array_merge( array( TrafficAggregatesRepository::table_for_kind( AnalyticsTier::KIND_REFERRALS ), AnalyticsTier::resolution_for( AnalyticsTier::KIND_REFERRALS, $period ), $dimension ), $codes );
	}

	/**
	 * Run a `{period, value}` read and cast its rows to the series shape.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @return array<int, array{period: string, value: int}>
	 */
	private static function value_series( ?string $sql, string $period ): array {
		return array_map(
			static function ( array $row ) use ( $period ): array {
				return array(
					'period' => TimeSeriesHelper::format_period( (string) $row['period'], $period ),
					'value'  => (int) $row['value'],
				);
			},
			self::results( $sql )
		);
	}

	/**
	 * Fetch result rows for a prepared statement.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException When the statement cannot be prepared or the read fails.
	 */
	private static function results( ?string $sql ): array {
		global $wpdb;
		if ( null === $sql ) {
			throw new \RuntimeException( 'Durabl: failed to read referral measurements.' );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Durabl: failed to read referral measurements.' );
		}
		return is_array( $rows ) ? $rows : array();
	}
}
