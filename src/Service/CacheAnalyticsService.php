<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\CacheConnection;
use Durabl\Plugin\Repository\TrafficAnalyticsRepository;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;

defined( 'ABSPATH' ) || exit;

class CacheAnalyticsService {

	/** @var CacheConnection */
	private $platform;
	/** @var TrafficAnalyticsRepository */
	private $repository;
	/** @var RemoteZoneService */
	private $remote;

	use ResolvesRemoteOrLocal;

	public function __construct(
		CacheConnection $platform,
		TrafficAnalyticsRepository $repository,
		RemoteZoneService $remote
	) {
		$this->platform   = $platform;
		$this->repository = $repository;
		$this->remote     = $remote;
	}

	/**
	 * Cached/uncached bandwidth for the period, shaped for the Overview's
	 * Bandwidth Saved card and split series. Proxies the platform
	 * when it holds this caller's traffic (real cached/uncached CDN split — a host
	 * the edge does not serve has no cache to report); otherwise reads
	 * local `request_logs` response bytes, reported entirely as uncached (a CDN
	 * cache split has no local equivalent).
	 *
	 * @return array{values: array<int, array{period: string, cached: int, uncached: int}>, total_cached: int, total_uncached: int}|\WP_Error
	 */
	public function response_size_statistics( string $period ) {
		return $this->analytics_remote_or_local(
			'cache-responses-size',
			function ( string $zone_id ) use ( $period ) {
				return $this->response_size_statistics_remote( $zone_id, $period );
			},
			function () use ( $period ) {
				return $this->response_size_statistics_local( $period );
			}
		);
	}

	/**
	 * Remote transform: reshape the platform payload to the local wire contract.
	 *
	 * @return array{values: array<int, array{period: string, cached: int, uncached: int}>, total_cached: int, total_uncached: int}
	 */
	private function response_size_statistics_remote( string $zone_id, string $period ): array {
		$resource = $this->platform->get_response_size_statistics( $zone_id, $period );
		$values   = is_array( $resource['values'] ?? null ) ? $resource['values'] : array();

		return array(
			'values'         => array_map( array( $this, 'sanitize_value' ), $values ),
			'total_cached'   => (int) ( $resource['total_cached'] ?? 0 ),
			'total_uncached' => (int) ( $resource['total_uncached'] ?? 0 ),
		);
	}

	/**
	 * Local read: per-interval response bytes from `request_logs`, zero-filled
	 * and reported as uncached (no local cache split). `total_cached` is always 0.
	 *
	 * @return array{values: array<int, array{period: string, cached: int, uncached: int}>, total_cached: int, total_uncached: int}
	 */
	private function response_size_statistics_local( string $period ): array {
		$values = TimeSeriesHelper::fill_gaps(
			array_map(
				static function ( array $row ): array {
					return array(
						'period'   => $row['period'],
						'cached'   => 0,
						'uncached' => (int) $row['value'],
					);
				},
				$this->repository->bytes_out_over_time( $period )
			),
			$period,
			static function ( string $iso ): array {
				return array(
					'period'   => $iso,
					'cached'   => 0,
					'uncached' => 0,
				);
			}
		);

		return array(
			'values'         => $values,
			'total_cached'   => 0,
			'total_uncached' => (int) array_sum( array_column( $values, 'uncached' ) ),
		);
	}

	/**
	 * Project a remote caching-stat row to the local `{period, cached, uncached}`
	 * shape, dropping any upstream field outside the contract. Non-array rows
	 * collapse to zeros (defensive — upstream sends a typed struct).
	 *
	 * @param mixed $row
	 * @return array{period: string, cached: int, uncached: int}
	 */
	private function sanitize_value( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'period'   => (string) ( $row['period'] ?? '' ),
			'cached'   => (int) ( $row['cached'] ?? 0 ),
			'uncached' => (int) ( $row['uncached'] ?? 0 ),
		);
	}
}
