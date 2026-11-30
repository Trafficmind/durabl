<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Repository\OWASPLogsRepository;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;

defined( 'ABSPATH' ) || exit;

class OWASPLogsService {

	public const VALID_GROUP_BY = array( 'action', 'ip', 'path', 'method', 'rule', 'group' );
	public const VALID_ACTIONS  = array( 'log', 'block' );

	/** @var OWASPLogsRepository */
	private $repository;

	public function __construct( OWASPLogsRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * One page of OWASP log entries, with the filters validated first.
	 *
	 * @param array<string, mixed> $filters
	 * @return array<string, mixed>
	 */
	public function get_entries( array $filters, int $page, int $per_page ): array {
		$clean = array();

		if ( ! empty( $filters['date_from'] ) ) {
			$val = sanitize_text_field( $filters['date_from'] );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $val ) ) {
				$clean['date_from'] = $val;
			}
		}

		if ( ! empty( $filters['date_to'] ) ) {
			$val = sanitize_text_field( $filters['date_to'] );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $val ) ) {
				$clean['date_to'] = $val;
			}
		}

		if ( ! empty( $filters['ip'] ) ) {
			$clean['ip'] = sanitize_text_field( $filters['ip'] );
		}

		if ( ! empty( $filters['rule_id'] ) && is_numeric( $filters['rule_id'] ) ) {
			$clean['rule_id'] = (int) $filters['rule_id'];
		}

		if ( ! empty( $filters['action'] ) && in_array( $filters['action'], self::VALID_ACTIONS, true ) ) {
			$clean['action'] = $filters['action'];
		}

		return $this->repository->get_entries(
			$clean,
			max( 1, $page ),
			min( 100, max( 1, $per_page ) )
		);
	}

	/**
	 * OWASP log counts per series, zero-filled across the period.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_summary( string $group_by, string $period ): array {
		$rows = $this->repository->get_summary( $group_by, $period );
		if ( empty( $rows ) ) {
			return array();
		}

		$by_series = array();
		foreach ( $rows as $row ) {
			$by_series[ $row['series'] ][] = $row;
		}

		$result = array();
		foreach ( $by_series as $series => $group ) {
			$zero   = static function ( string $iso ) use ( $series ): array {
				return array(
					'period' => $iso,
					'series' => $series,
					'count'  => 0,
				);
			};
			$result = array_merge( $result, TimeSeriesHelper::fill_gaps( $group, $period, $zero ) );
		}
		return $result;
	}
}
