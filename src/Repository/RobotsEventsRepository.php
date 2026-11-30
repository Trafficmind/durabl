<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/** Bounded narrow observations; reports aggregate in SQL, never load a request log. */
class RobotsEventsRepository {
	public const MAX_ROWS     = 100000;
	public const MAX_AGE_DAYS = 8;

	public static function table(): string {
		return Tables::name( Tables::ROBOTS_EVENTS );
	}

	/**
	 * Independent of full-log writes: exactly one call per observed request.
	 *
	 * @param array<string, mixed> $entry The observed request: path, origin, crawler_code,
	 *                                    product, has_query, response_status.
	 */
	public function record( array $entry ): bool {
		global $wpdb;
		$root    = '/robots.txt' === ( $entry['path'] ?? '' );
		$crawler = (string) ( $entry['crawler_code'] ?? '' );
		if ( ! $root && '' === $crawler ) {
			return false;
		}
		$origin = (string) ( $entry['origin'] ?? '' );
		if ( '' === $origin ) {
			return false;
		}
		BlogScope::assert_owner( Tables::ROBOTS_EVENTS );
		$path     = (string) ( $entry['path'] ?? '' );
		$stored   = Redactor::redact_path( $path );
		$inserted = $wpdb->insert(
			self::table(),
			array(
				'blog_id'         => BlogScope::current(),
				'created_at'      => current_time( 'mysql', true ),
				'origin'          => $origin,
				'path'            => Utf8::cut( Utf8::clean( $stored ), 500 ),
				'crawler_code'    => substr( UserAgentParser::listed_code( $crawler ) ?? $crawler, 0, 64 ),
				'product'         => substr( (string) ( $entry['product'] ?? '' ), 0, 128 ),
				'is_robots'       => (int) $root,
				// A path the cleaning or the redaction changed is no longer the one the crawler asked for.
				'uncertain'       => (int) ( strlen( $path ) > 500 || Utf8::clean( $path ) !== $path || $stored !== $path || ! empty( $entry['has_query'] ) ),
				'response_status' => max( 0, min( 599, (int) ( $entry['response_status'] ?? 0 ) ) ),
				'decision'        => $root ? 'observed' : 'pending',
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' )
		);
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Durabl: failed to persist robots observation.' );
		}
		return true;
	}

	/**
	 * The oldest events still waiting for a robots decision, at most `$limit`.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function pending( int $limit ): array {
		return $this->rows( Sql::prepare( 'SELECT * FROM %i WHERE ' . BlogScope::where() . " AND `decision` = 'pending' ORDER BY `id` LIMIT %d", self::table(), max( 1, min( 1000, $limit ) ) ) );
	}

	/** Id of the fetched snapshot of `$origin` that was in force at `$at`, 0 when none was. */
	public function snapshot_in_force( string $origin, string $at ): int {
		$matching = $this->rows(
			Sql::prepare( 'SELECT `id` FROM %i WHERE ' . BlogScope::where() . " AND `origin` = %s AND `outcome` = 'fetched' AND `valid_from` <= %s AND `valid_until` > %s ORDER BY `id` DESC LIMIT 1", Tables::name( Tables::ROBOTS_SNAPSHOTS ), $origin, $at, $at )
		);
		return (int) ( $matching[0]['id'] ?? 0 );
	}

	/**
	 * Body and content type of one snapshot, null when it is gone.
	 *
	 * @return array{body:string,content_type:string}|null
	 */
	public function snapshot_body( int $id ): ?array {
		$bodies = $this->rows( Sql::prepare( 'SELECT `body`, `content_type` FROM %i WHERE ' . BlogScope::where() . ' AND `id` = %d LIMIT 1', Tables::name( Tables::ROBOTS_SNAPSHOTS ), $id ) );
		return isset( $bodies[0] ) ? array(
			'body'         => (string) $bodies[0]['body'],
			'content_type' => (string) $bodies[0]['content_type'],
		) : null;
	}

	/**
	 * Outcome, body and content type of the latest snapshot of `$origin` within the report scope.
	 *
	 * @return array{outcome:string,body:string,content_type:string}|null
	 */
	public function latest_snapshot( string $origin ): ?array {
		$bodies = $this->rows( Sql::prepare( 'SELECT `outcome`, `body`, `content_type` FROM %i WHERE ' . BlogScope::report_where() . ' AND `origin` = %s ORDER BY `id` DESC LIMIT 1', Tables::name( Tables::ROBOTS_SNAPSHOTS ), $origin ) );
		return isset( $bodies[0] ) ? array(
			'outcome'      => (string) $bodies[0]['outcome'],
			'body'         => (string) $bodies[0]['body'],
			'content_type' => (string) $bodies[0]['content_type'],
		) : null;
	}

	/** Settle a pending event once; a decision already stored is never overwritten. */
	public function store_decision( int $id, string $decision, string $directive ): void {
		$this->query( Sql::prepare( 'UPDATE %i SET `decision` = %s, `directive` = %s WHERE ' . BlogScope::where() . " AND `id` = %d AND `decision` = 'pending'", self::table(), $decision, $directive, $id ) );
	}

	/**
	 * No snapshot success can establish that PHP saw a static web-server response.
	 *
	 * @param string[]|null $codes Crawler codes to narrow to; null for every crawler.
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int, coverage: array<string, mixed>}
	 */
	public function availability( string $period, int $start, int $end, ?array $codes = null ): array {
		$where = $this->report_where( $period, $codes, BlogScope::report_where() ) . ' AND `is_robots` = 1';
		$total = $this->rows( Sql::prepare( 'SELECT COUNT(DISTINCT `origin`) AS `amount` FROM %i WHERE ' . $where, self::table() ) );
		$rows  = $this->rows(
			Sql::prepare(
				'SELECT `origin`, SUM(`response_status` >= 200 AND `response_status` < 400) AS `successful`, SUM(`response_status` < 200 OR `response_status` >= 400) AS `unsuccessful`, MAX(CONCAT(`created_at`, LPAD(`id`, 20, \'0\'), LPAD(`response_status`, 3, \'0\'))) AS `last_status` FROM %i WHERE ' . $where . ' GROUP BY `origin` ORDER BY `origin` LIMIT %d OFFSET %d',
				self::table(),
				min( 50, max( 0, $end - $start ) ),
				max( 0, $start )
			)
		);
		$data  = array();
		foreach ( $rows as $row ) {
			$series = $this->rows( Sql::prepare( 'SELECT ' . TimeSeriesHelper::period_sql( '`created_at`', $period ) . ' AS `period`, COUNT(*) AS `value` FROM %i WHERE ' . $where . ' AND `origin` = %s GROUP BY `period` ORDER BY `period`', self::table(), $row['origin'] ) );
			$data[] = array(
				'path'             => $row['origin'] . '/robots.txt',
				'successful'       => (int) $row['successful'],
				'unsuccessful'     => (int) $row['unsuccessful'],
				'status'           => 0 === (int) substr( $row['last_status'], -3 ) ? 'no_data' : (int) substr( $row['last_status'], -3 ),
				'requests_history' => array_map(
					static function ( array $point ): array {
						return array(
							'period' => $point['period'],
							'value'  => (int) $point['value'],
						); },
					$series
				),
			);
		}
		return array(
			'data'       => $data,
			'totalCount' => (int) ( $total[0]['amount'] ?? 0 ),
			'coverage'   => $this->coverage( $period, $codes ),
		);
	}

	/**
	 * Requests a crawler made against a path its robots.txt disallowed, grouped per directive.
	 *
	 * @param string[]|null $codes Crawler codes to narrow to; null for every crawler.
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int, coverage: array<string, mixed>}
	 */
	public function violations( string $period, int $start, int $end, ?array $codes = null ): array {
		$where = $this->report_where( $period, $codes, BlogScope::report_where() ) . " AND `is_robots` = 0 AND `decision` = 'disallowed'";
		$total = $this->rows( Sql::prepare( 'SELECT COUNT(*) AS `amount` FROM (SELECT 1 FROM %i WHERE ' . $where . ' GROUP BY `crawler_code`, `origin`, `path`, `directive`) AS `groups`', self::table() ) );
		$data  = $this->rows( Sql::prepare( 'SELECT `crawler_code`, `origin`, `path`, `directive`, COUNT(*) AS `amount` FROM %i WHERE ' . $where . ' GROUP BY `crawler_code`, `origin`, `path`, `directive` ORDER BY `amount` DESC, `crawler_code`, `origin`, `path`, `directive` LIMIT %d OFFSET %d', self::table(), min( 50, max( 0, $end - $start ) ), max( 0, $start ) ) );
		return array(
			'data'       => $data,
			'totalCount' => (int) ( $total[0]['amount'] ?? 0 ),
			'coverage'   => $this->coverage( $period, $codes ),
		);
	}

	/**
	 * How much of the window the local observations cover.
	 *
	 * @param string[]|null $codes Crawler codes to narrow to; null for every crawler.
	 * @return array<string, mixed>
	 */
	public function coverage( string $period, ?array $codes = null ): array {
		$rows = $this->rows( Sql::prepare( "SELECT COUNT(*) AS `observed`, MIN(`created_at`) AS `oldest`, SUM(`is_robots` = 0 AND `decision` IN ('allowed','disallowed')) AS `evaluated`, SUM(`decision` = 'unknown') AS `unknown_count`, SUM(`decision` = 'pending') AS `pending_count` FROM %i WHERE " . $this->report_where( $period, $codes, BlogScope::report_where() ), self::table() ) );
		$row  = $rows[0] ?? array();
		return array(
			'source'             => 'local',
			'state'              => empty( $row['observed'] ) ? 'unmeasured' : 'partial',
			'php_only'           => true,
			'retention_days'     => self::MAX_AGE_DAYS,
			'row_limit'          => self::MAX_ROWS,
			'observed_requests'  => (int) ( $row['observed'] ?? 0 ),
			'evaluated_requests' => (int) ( $row['evaluated'] ?? 0 ),
			'unknown_requests'   => (int) ( $row['unknown_count'] ?? 0 ),
			'pending_requests'   => (int) ( $row['pending_count'] ?? 0 ),
			'oldest_observation' => $row['oldest'] ?? null,
		);
	}

	/**
	 * Candidate owners only; the sweeper validates network membership before switching.
	 *
	 * @return array<int, string> Blog id => oldest `created_at` needing maintenance.
	 */
	public function maintenance_spans(): array {
		$scope = BlogScope::maintenance_where();
		$scope = '' === $scope ? '' : ' AND ' . $scope;
		// MIN follows the pending-owner index prefix; this does not count all retained rows.
		$pending = $this->rows( Sql::prepare( "SELECT `blog_id`, MIN(`created_at`) AS `oldest` FROM %i WHERE `decision` = 'pending' " . $scope . ' GROUP BY `decision`, `blog_id` LIMIT 128', self::table() ) );
		$expired = $this->rows( Sql::prepare( 'SELECT `blog_id`, `created_at` AS `oldest` FROM %i WHERE `created_at` < %s ' . $scope . ' ORDER BY `created_at`, `id` LIMIT 128', self::table(), gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ) ) );
		$spans   = array();
		foreach ( array_merge( $pending, $expired ) as $row ) {
			$owner           = (int) $row['blog_id'];
			$spans[ $owner ] = min( $spans[ $owner ] ?? $row['oldest'], $row['oldest'] );
		}
		return $spans;
	}

	public function purge(): void {
		$this->query( Sql::prepare( 'DELETE FROM %i WHERE ' . BlogScope::where() . ' AND `created_at` < %s ORDER BY `id` LIMIT 5000', self::table(), gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ) ) );
		$rows = $this->rows( Sql::prepare( 'SELECT `id` FROM %i WHERE ' . BlogScope::where() . ' ORDER BY `id` DESC LIMIT 1 OFFSET %d', self::table(), self::MAX_ROWS ) );
		if ( isset( $rows[0]['id'] ) ) {
			$this->query( Sql::prepare( 'DELETE FROM %i WHERE ' . BlogScope::where() . ' AND `id` <= %d ORDER BY `id` LIMIT 5000', self::table(), (int) $rows[0]['id'] ) );
		}
	}

	/**
	 * The WHERE predicate of a report over the window and, when given, the crawler codes.
	 *
	 * @param string[]|null $codes
	 * @phpstan-param literal-string $scope
	 * @phpstan-return literal-string
	 */
	private function report_where( string $period, ?array $codes, string $scope ): string {
		$where = $scope . ' AND `created_at` >= ' . TimeSeriesHelper::start_sql( $period ) . Sql::prepare( ' AND `created_at` <= %s', gmdate( 'Y-m-d H:i:s' ) );
		if ( null !== $codes ) {
			$where .= array() === $codes ? ' AND 1 = 0' : Sql::prepare( ' AND `crawler_code` IN (' . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . ')', $codes );
		}
		// @phpstan-ignore return.type (Sql::prepare() above binds the values: a gmdate() timestamp and the crawler codes, which AICrawlersService takes from the bundled crawler catalogue.)
		return $where;
	}

	/**
	 * Fetch result rows for a prepared statement.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @return array<int, array<string, mixed>>
	 * @throws \RuntimeException When the statement cannot be prepared or the read fails.
	 */
	private function rows( ?string $sql ): array {
		global $wpdb;
		if ( null === $sql ) {
			throw new \RuntimeException( 'Durabl: failed to read robots measurements.' );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Durabl: failed to read robots measurements.' );
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Run a prepared write.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @throws \RuntimeException When the statement cannot be prepared or the write fails.
	 */
	private function query( ?string $sql ): void {
		global $wpdb;
		if ( null === $sql || false === $wpdb->query( $sql ) ) {
			throw new \RuntimeException( 'Durabl: failed to update robots measurements.' );
		}
	}
}
