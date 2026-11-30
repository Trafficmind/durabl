<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\TrafficAnalyticsConnection;
use Durabl\Plugin\Repository\TrafficAnalyticsRepository;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;

defined( 'ABSPATH' ) || exit;

class TrafficAnalyticsService {

	/** @var TrafficAnalyticsRepository */
	private $repository;
	/** @var TrafficAnalyticsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;

	use ResolvesRemoteOrLocal;

	/**
	 * Full metric enum accepted by the traffic endpoints. All metrics are backed by
	 * request_logs columns; page_views / visits / api_requests are classified from the
	 * response's sent_mime_type plus, for page views and visits, request_type and
	 * response_status — the panel's own predicates.
	 */
	public const TRAFFIC_METRICS = array(
		'requests',
		'data_transfer',
		'page_views',
		'visits',
		'api_requests',
	);

	/**
	 * The WAF risk buckets the Bandwidth series splits bytes into, in band order — the attack
	 * analytics' (`SecurityAnalyticsRepository::attack_analytics()`), and the keys the panel's
	 * `responses-size` answers them under.
	 */
	public const RISK_BUCKETS = array(
		'clean',
		'likely_clean',
		'suspicious',
		'likely_attack',
		'confirmed_attack',
	);

	public const DATA_SOURCE_REMOTE = 'remote';
	public const DATA_SOURCE_LOCAL  = 'local';

	/**
	 * Full over-time source enum accepted by the traffic endpoints. Sources the
	 * request-logs table cannot derive are accepted but resolve to empty breakdowns.
	 */
	public const OVER_TIME_SOURCES = array(
		'all',
		'referer_host',
		'host',
		'country',
		'path',
		'edge_status_code',
		'data_center',
		'source_browser',
		'source_os',
		'source_device_type',
		'source_asn',
		'source_ip',
		'http_version',
		'cache_status',
		'x_requested_with',
	);

	public function __construct(
		TrafficAnalyticsRepository $repository,
		TrafficAnalyticsConnection $platform,
		RemoteZoneService $remote
	) {
		$this->repository = $repository;
		$this->platform   = $platform;
		$this->remote     = $remote;
	}

	/**
	 * SSL-encrypted traffic distribution by TLS version over the window.
	 *
	 * Aggregated from request_logs (the `ssl_protocol` column) and served to the
	 * SSL/TLS overview UI via the `GET /ssl/tls-stats` REST endpoint: a list of
	 * `{name, value, total_requests}` where `value` is the share of TLS traffic
	 * as a percentage (0–100). Returns an empty array when no TLS-secured
	 * requests were logged.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<int,array{name:string,value:float,total_requests:int}>
	 */
	public function tls_stats( string $period = '24h' ): array {
		$rows  = $this->repository->tls_protocol_distribution( $period );
		$total = array_sum( array_column( $rows, 'total' ) );

		if ( $total <= 0 ) {
			return array();
		}

		return array_map(
			static function ( array $row ) use ( $total ): array {
				return array(
					'name'           => $row['ssl_protocol'],
					'value'          => round( $row['total'] / $total * 100, 1 ),
					'total_requests' => $row['total'],
				);
			},
			$rows
		);
	}

	/**
	 * Request volume grouped by country for the given period. Remote when the panel holds
	 * this caller's traffic, local request-log aggregation otherwise.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h'.
	 * @param int    $limit  0 = no limit (local only — the panel has no row cap).
	 * @return array<int,array{label:string,value:int}>|\WP_Error
	 */
	public function volume_by_country( string $period, int $limit = 0, string $metric = 'requests' ) {
		return $this->analytics_remote_or_local(
			'traffic:volume-by-country',
			function ( string $zone ) use ( $period, $metric ) {
				return $this->volume_by_country_remote( $zone, $period, $metric );
			},
			function () use ( $period, $limit, $metric ) {
				return $this->volume_by_country_local( $period, $limit, $metric );
			}
		);
	}

	/**
	 * Local per-country volume from request_logs.
	 *
	 * @return array<int,array{label:string,value:int}>
	 */
	private function volume_by_country_local( string $period, int $limit, string $metric ): array {
		return $this->repository->volume_by_country( $period, max( 0, $limit ), $this->normalize_metric( $metric ) );
	}

	/**
	 * Total request count per time interval for the given period window,
	 * zero-filled. Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h'.
	 * @return array<int,array{period:string,value:int}>|\WP_Error
	 */
	public function requests_over_time( string $period ) {
		return $this->analytics_remote_or_local(
			'traffic:request',
			function ( string $zone ) use ( $period ) {
				return $this->requests_over_time_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->requests_over_time_local( $period );
			}
		);
	}

	/**
	 * Local request-count series from request_logs, zero-filled.
	 *
	 * @return array<int,array{period:string,value:int}>
	 */
	private function requests_over_time_local( string $period ): array {
		$rows = $this->repository->requests_over_time( $period );
		return TimeSeriesHelper::fill_value_gaps( $rows, $period );
	}

	/**
	 * Response bytes per time interval, zero-filled, with each interval's bytes split by WAF
	 * risk bucket (the attack analytics' five). `value` is the interval's whole figure, the
	 * sum of the buckets, which is what Visitor Analytics' Bandwidth reads. Remote when the
	 * panel holds this caller's traffic, local otherwise.
	 *
	 * @return array<int,array{period:string,value:int,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>|\WP_Error
	 */
	public function response_size_over_time( string $period ) {
		return $this->analytics_remote_or_local(
			'traffic:responses-size',
			function ( string $zone ) use ( $period ) {
				return $this->response_size_over_time_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->response_size_over_time_local( $period );
			}
		);
	}

	/**
	 * Local series from the totals tier, zero-filled.
	 *
	 * @return array<int,array{period:string,value:int,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>
	 */
	private function response_size_over_time_local( string $period ): array {
		$rows = array_map(
			array( $this, 'with_bandwidth_value' ),
			$this->repository->bytes_by_risk_over_time( $period )
		);

		return TimeSeriesHelper::fill_gaps(
			$rows,
			$period,
			function ( string $iso ): array {
				return $this->with_bandwidth_value( array( 'period' => $iso ) );
			}
		);
	}

	/**
	 * The panel answers `{values: [{period, cached, uncached, clean, likely_clean, suspicious,
	 * likely_attack, confirmed_attack}], …}` in bytes; each point's value is cached + uncached.
	 *
	 * @return array<int,array{period:string,value:int,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>
	 */
	private function response_size_over_time_remote( string $zone, string $period ): array {
		$resource = $this->platform->get_response_size_statistics( $zone, $period );
		$values   = is_array( $resource['values'] ?? null ) ? $resource['values'] : array();

		return array_map(
			function ( $row ): array {
				$row = is_array( $row ) ? $row : array();

				return array_merge(
					$this->with_bandwidth_value( $row ),
					array( 'value' => (int) ( $row['cached'] ?? 0 ) + (int) ( $row['uncached'] ?? 0 ) )
				);
			},
			$values
		);
	}

	/**
	 * One point of the Bandwidth series from a row carrying `period` and any of the five risk
	 * buckets (missing ones are 0); `value` is their sum.
	 *
	 * @param array<string,mixed> $row
	 * @return array{period:string,value:int,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}
	 */
	private function with_bandwidth_value( array $row ): array {
		$point = array(
			'period' => (string) ( $row['period'] ?? '' ),
			'value'  => 0,
		);
		foreach ( self::RISK_BUCKETS as $bucket ) {
			$point[ $bucket ] = (int) ( $row[ $bucket ] ?? 0 );
			$point['value']  += $point[ $bucket ];
		}

		return $point;
	}

	/**
	 * Distinct IP count per time interval for the given period window,
	 * zero-filled. Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h'.
	 * @return array<int,array{period:string,value:int}>|\WP_Error
	 */
	public function unique_users_over_time( string $period ) {
		return $this->analytics_remote_or_local(
			'traffic:unique-user',
			function ( string $zone ) use ( $period ) {
				return $this->unique_users_over_time_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->unique_users_over_time_local( $period );
			}
		);
	}

	/**
	 * Local distinct-IP series from request_logs, zero-filled.
	 *
	 * @return array<int,array{period:string,value:int}>
	 */
	private function unique_users_over_time_local( string $period ): array {
		$rows = $this->repository->unique_users_over_time( $period );
		return TimeSeriesHelper::fill_value_gaps( $rows, $period );
	}

	/**
	 * Distinct visitors over the whole window and over the one before it — the
	 * Users headline. Each window is counted on its own, since per-interval counts
	 * do not add up. The panel answers with an approximate count; locally
	 * `prev_total` is null where no retained tier holds the previous window, and both
	 * are null while the log omits ordinary requests (`security_only`).
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array{total:?int,prev_total:?int}|\WP_Error
	 */
	public function unique_users_total( string $period ) {
		return $this->analytics_remote_or_local(
			'traffic:unique-users-total',
			function ( string $zone ) use ( $period ) {
				$resource = $this->platform->get_traffic_unique_users_total( $zone, $period );

				return array(
					'total'      => max( 0, (int) ( $resource['total'] ?? 0 ) ),
					'prev_total' => max( 0, (int) ( $resource['prev_total'] ?? 0 ) ),
				);
			},
			function () use ( $period ) {
				if ( ! LiveTrafficSettingsService::logs_all_traffic() ) {
					// Visitors who made no logged request are missing: unknown, not a count.
					return array(
						'total'      => null,
						'prev_total' => null,
					);
				}

				return $this->repository->unique_users_window( $period );
			}
		);
	}

	/**
	 * Distinct visitors over the exact current and previous calendar ranges. `prev_total` is null
	 * when the panel answers none (its logs no longer hold the previous range).
	 *
	 * @return array{total:int,prev_total:int|null}|\WP_Error|null
	 */
	public function traffic_report_unique_users_total( string $period, int $from, int $until ) {
		return $this->analytics_remote_or_local(
			'traffic:report-unique-users-total',
			function ( string $zone ) use ( $period, $from, $until ) {
				$resource = $this->platform->get_traffic_unique_users_total_for_period(
					$zone,
					$period,
					gmdate( 'Y-m-d\TH:i:s\Z', $from ),
					gmdate( 'Y-m-d\TH:i:s\Z', $until )
				);

				return array(
					'total'      => max( 0, (int) ( $resource['total'] ?? 0 ) ),
					'prev_total' => self::exact_previous( $resource ),
				);
			},
			static function () {
				return null;
			}
		);
	}

	// ── Real-time HTTP (Advanced Traffic) ───────────────────────────────────────────

	/** Real-time HTTP window: distinct visitors counted over the last 5 minutes (the "online now" headline). */
	private const ONLINE_WINDOW_SECONDS = 300;

	/** Online timeline bucket width: one point per minute. */
	private const ONLINE_BUCKET_SECONDS = 60;

	/**
	 * Online timeline length, and the only knob for it: the sparkline both consumers
	 * draw is this many bars wide, so the local read is windowed to exactly that many
	 * minute-aligned points (-(N-1) minutes … current minute inclusive), the remote
	 * chart is trimmed to its newest N, and `points_count` reports it. Widening this
	 * widens the query window with it — nothing else needs touching.
	 */
	private const ONLINE_POINTS = 8;

	/**
	 * Top-N rows per source returned by the breakdown bar charts. The selector
	 * slices this set client-side, so this must be >= the largest option offered
	 * by the frontend `ItemsPerPageSelect` (currently 15); the remote panel
	 * returns the same fixed cap.
	 */
	private const BREAKDOWN_TOP_N = 15;

	/**
	 * Over-time payload for the Advanced Traffic page.
	 *
	 * The total_data field carries a zero-filled series per supported metric (the menu
	 * shows them all); each item exposes value/cached/uncached so the "All" tab can
	 * render the cached-vs-uncached split (request_logs has no cache state, so cached
	 * is 0 and uncached mirrors value). The sources field carries the top-N labels for
	 * the requested source only ('all' is rendered client-side from total_data, so it
	 * returns no breakdown here).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h'.
	 * @param string $metric One of TRAFFIC_METRICS.
	 * @param string $source One of OVER_TIME_SOURCES.
	 * @return array{data_source:string,total_data:array<string,mixed>,sources:array<string,mixed>}|\WP_Error
	 */
	public function traffic_over_time( string $period, string $metric, string $source = 'all' ) {
		return $this->analytics_remote_or_local(
			'traffic:over-time',
			function ( string $zone ) use ( $period, $metric, $source ) {
				return array( 'data_source' => self::DATA_SOURCE_REMOTE )
					+ $this->traffic_over_time_remote( $zone, $period, $metric, $source );
			},
			function () use ( $period, $metric, $source ) {
				return array( 'data_source' => self::DATA_SOURCE_LOCAL )
					+ $this->traffic_over_time_local( $period, $metric, $source );
			}
		);
	}

	/**
	 * Traffic totals and series over exact calendar ranges for the scheduled report.
	 *
	 * @return array<string,mixed>|\WP_Error|null
	 */
	public function traffic_report_over_time( string $period, string $metric, string $source, int $from, int $until ) {
		return $this->analytics_remote_or_local(
			'traffic:report-over-time',
			function ( string $zone ) use ( $period, $metric, $source, $from, $until ) {
				return array( 'data_source' => self::DATA_SOURCE_REMOTE )
					+ $this->traffic_over_time_remote( $zone, $period, $metric, $source, $from, $until );
			},
			static function () {
				return null;
			}
		);
	}

	/**
	 * Local traffic-over-time implementation (see {@see self::traffic_over_time()}).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h'.
	 * @param string $metric One of TRAFFIC_METRICS.
	 * @param string $source One of OVER_TIME_SOURCES.
	 * @return array{total_data:array<string,mixed>,sources:array<string,mixed>}
	 */
	private function traffic_over_time_local( string $period, string $metric, string $source ): array {
		if ( ! in_array( $metric, TrafficAnalyticsRepository::supported_metrics(), true ) ) {
			$metric = 'requests';
		}

		$rows = $this->repository->metric_over_time( $period );
		$prev = $this->repository->metric_totals_previous( $period );

		$total_data = array();
		foreach ( self::TRAFFIC_METRICS as $metric_key ) {
			$series = TimeSeriesHelper::fill_gaps(
				array_map(
					static function ( array $r ) use ( $metric_key ): array {
						return array(
							'period'   => $r['period'],
							'label'    => $metric_key,
							'value'    => (int) $r[ $metric_key ],
							'cached'   => 0,
							'uncached' => (int) $r[ $metric_key ],
						);
					},
					$rows
				),
				$period,
				static function ( string $iso ) use ( $metric_key ): array {
					return array(
						'period'   => $iso,
						'label'    => $metric_key,
						'value'    => 0,
						'cached'   => 0,
						'uncached' => 0,
					);
				}
			);

			$total_data[ $metric_key ] = array(
				'total' => array(
					'data'       => $series,
					'total'      => array_sum( array_column( $series, 'value' ) ),
					'prev_total' => (int) ( $prev[ $metric_key ] ?? 0 ),
				),
			);
		}

		// 'all' is drawn from total_data; only a concrete, supported source needs a breakdown.
		$sources = array();
		if ( 'all' !== $source && in_array( $source, TrafficAnalyticsRepository::supported_sources(), true ) ) {
			$grouped = array();
			foreach ( $this->repository->source_over_time( $source, $period, $metric ) as $row ) {
				$grouped[ $row['label'] ][] = array(
					'period' => $row['period'],
					'label'  => $row['label'],
					'value'  => $row['value'],
				);
			}

			$labels = array();
			foreach ( $grouped as $label => $series ) {
				$filled           = TimeSeriesHelper::fill_gaps(
					$series,
					$period,
					static function ( string $iso ) use ( $label ): array {
						return array(
							'period' => $iso,
							'label'  => (string) $label,
							'value'  => 0,
						);
					}
				);
				$labels[ $label ] = array(
					'data'  => $filled,
					'total' => array_sum( array_column( $filled, 'value' ) ),
				);
			}

			$sources[ $source ] = $labels;
		}

		return array(
			'total_data' => $total_data,
			'sources'    => $sources,
		);
	}

	/**
	 * Top-N breakdown per supported source for the breakdown bar charts.
	 * Response shape: { <source>: [{label, total}], … }. Remote when the panel holds this
	 * caller's traffic, local otherwise.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h'.
	 * @param string $metric One of TRAFFIC_METRICS.
	 * @return array<string,array<int,array{label:string,total:int}>>|\WP_Error
	 */
	public function source_totals( string $period, string $metric ) {
		return $this->analytics_remote_or_local(
			'traffic:volume-by-source',
			function ( string $zone ) use ( $period, $metric ) {
				return $this->source_totals_remote( $zone, $period, $metric );
			},
			function () use ( $period, $metric ) {
				return $this->source_totals_local( $period, $metric );
			}
		);
	}

	/**
	 * Source totals over the exact current range of the scheduled report.
	 *
	 * @return array<string,array<int,array{label:string,total:int}>>|\WP_Error|null
	 */
	public function traffic_report_source_totals( string $period, string $metric, int $from, int $until ) {
		return $this->analytics_remote_or_local(
			'traffic:report-volume-by-source',
			function ( string $zone ) use ( $period, $metric, $from, $until ) {
				return $this->source_totals_remote( $zone, $period, $metric, $from, $until );
			},
			static function () {
				return null;
			}
		);
	}

	/**
	 * Local top-N-per-source breakdown from request_logs.
	 *
	 * @return array<string,array<int,array{label:string,total:int}>>
	 */
	private function source_totals_local( string $period, string $metric ): array {
		$metric = $this->normalize_metric( $metric );

		$result = array();
		foreach ( TrafficAnalyticsRepository::supported_sources() as $source ) {
			if ( 'all' === $source ) {
				continue;
			}
			$result[ $source ] = $this->repository->source_totals( $source, $period, $metric, self::BREAKDOWN_TOP_N );
		}

		$result['source_asn'] = $this->with_asn_organizations( $result['source_asn'] ?? array(), $period );

		return $result;
	}

	/**
	 * Label the ASN rows with their owning organization. The aggregates keep only the
	 * AS number, so the name is read back from the raw log in one query, bounded to
	 * the same report window — the panel's rows carry both, and the breakdown renders
	 * `AS64496 · Example Networks, Inc.`.
	 *
	 * @param array<int,array{label:string,total:int}> $rows
	 * @return array<int,array{label:string,total:int,organization:string}>
	 */
	private function with_asn_organizations( array $rows, string $period ): array {
		if ( empty( $rows ) ) {
			return array();
		}

		$organizations = $this->repository->asn_organizations( array_column( $rows, 'label' ), $period );

		return array_map(
			static function ( array $row ) use ( $organizations ): array {
				return $row + array( 'organization' => $organizations[ $row['label'] ] ?? '' );
			},
			$rows
		);
	}

	/**
	 * Real-time snapshot for the online widget, mirroring the panel's own mix of the
	 * two metrics: `total` is distinct IPs over the last 5 minutes (its `GetUniqueUsers`),
	 * `chart` is **requests per minute** (its `GetRequestsStatistic`), `list` the top
	 * active paths. The headline counts visitors, the sparkline counts requests — keep
	 * both modes reading the same pair, or one site reports two different curves.
	 *
	 * @return array{total:int,list:array<int,array{label:string,total:int}>,chart:array<string,int>,points_count:int}|\WP_Error
	 */
	public function online() {
		return $this->analytics_remote_or_local(
			'traffic:online',
			function ( string $zone ) {
				return $this->online_remote( $zone );
			},
			function () {
				return $this->online_local();
			}
		);
	}

	/**
	 * Local online snapshot implementation (see {@see self::online()}).
	 *
	 * @return array{total:int,list:array<int,array{label:string,total:int}>,chart:array<string,int>,points_count:int}
	 */
	private function online_local(): array {
		$timeline = $this->repository->online_request_timeline(
			self::ONLINE_POINTS * self::ONLINE_BUCKET_SECONDS,
			self::ONLINE_BUCKET_SECONDS
		);

		$chart = array();
		foreach ( $timeline as $row ) {
			$chart[ $row['period'] ] = $row['value'];
		}

		return array(
			'total'        => $this->repository->online_unique_ips( self::ONLINE_WINDOW_SECONDS ),
			'list'         => $this->repository->online_top_paths( self::ONLINE_WINDOW_SECONDS ),
			'chart'        => $chart,
			'points_count' => self::ONLINE_POINTS,
		);
	}

	// ── Remote mode (platform proxy) ──────────────────────────────────────────
	//
	// The public methods above delegate source selection to
	// analytics_remote_or_local(): the gate is evaluated once, and when the panel
	// holds this caller's traffic — a host the edge serves, or a Network Admin call
	// about the whole zone — the `*_remote` transform runs inside the shared error
	// envelope, whose failure is returned as a WP_Error. A host the edge does not serve
	// reads `*_local`, which is where its traffic is being recorded. The `*_remote` methods receive the bound zone id and just shape
	// the panel payload to the local wire contract — no gating, no try/catch.

	/**
	 * Remote `traffic_over_time` transform. Rebuilds `{total_data, sources}` from the
	 * panel's `ResponseHttpTrafficStatistics`, coercing each series point to the local
	 * wire shape. `total_data` is keyed by every metric; `sources` mirrors the panel.
	 * Exact report calls also carry hourly, daily visitor, response-time and crawler rows, and keep
	 * a `prev_total` the panel does not answer as null rather than zero.
	 *
	 * @return array{total_data:array<string,mixed>,sources:array<string,mixed>,hourly?:array<int,int>,daily_visitors?:array<int,mixed>,hourly_visitors?:array<int,mixed>,response_time_series?:array<int,array{period:string,value:int,count:int}>,response_time?:array{total:int,prev_total:int|null},crawler_counts?:array<int,mixed>,page_load_times?:array<int,array{path:string,views:int,load_ms:int}>}
	 */
	private function traffic_over_time_remote( string $zone, string $period, string $metric, string $source, ?int $from = null, ?int $until = null ): array {
		$metric  = $this->normalize_metric( $metric );
		$exact   = null !== $from && null !== $until;
		$payload = ! $exact
			? $this->platform->get_traffic_over_time( $zone, $period, $metric, $source )
			: $this->platform->get_traffic_over_time_for_period(
				$zone,
				$period,
				$metric,
				$source,
				gmdate( 'Y-m-d\TH:i:s\Z', $from ),
				gmdate( 'Y-m-d\TH:i:s\Z', $until )
			);

		$total_data_raw = isset( $payload['total_data'] ) && is_array( $payload['total_data'] ) ? $payload['total_data'] : array();
		$sources_raw    = isset( $payload['sources'] ) && is_array( $payload['sources'] ) ? $payload['sources'] : array();

		$total_data = array();
		foreach ( self::TRAFFIC_METRICS as $metric_key ) {
			$bucket = $total_data_raw[ $metric_key ]['total'] ?? array();
			$bucket = is_array( $bucket ) ? $bucket : array();
			$data   = isset( $bucket['data'] ) && is_array( $bucket['data'] ) ? $bucket['data'] : array();

			$total_data[ $metric_key ] = array(
				'total' => array(
					'data'       => array_map( array( $this, 'sanitize_cache_point' ), $data ),
					'total'      => (int) ( $bucket['total'] ?? 0 ),
					'prev_total' => $exact ? self::exact_previous( $bucket ) : (int) ( $bucket['prev_total'] ?? 0 ),
				),
			);
		}

		$sources = array();
		foreach ( $sources_raw as $src => $labels ) {
			if ( ! is_array( $labels ) ) {
				continue;
			}

			$by_label = array();
			foreach ( $labels as $label => $entry ) {
				$entry = is_array( $entry ) ? $entry : array();
				$data  = isset( $entry['data'] ) && is_array( $entry['data'] ) ? $entry['data'] : array();

				$by_label[ (string) $label ] = array(
					'data'  => array_map( array( $this, 'sanitize_label_point' ), $data ),
					'total' => (int) ( $entry['total'] ?? 0 ),
				);
			}

			$sources[ (string) $src ] = $by_label;
		}

		$result = array(
			'total_data' => $total_data,
			'sources'    => $sources,
		);
		if ( is_array( $payload['hourly'] ?? null ) ) {
			$result['hourly'] = array_map( 'intval', array_values( $payload['hourly'] ) );
		}
		if ( is_array( $payload['daily_visitors'] ?? null ) ) {
			$result['daily_visitors'] = array_map( array( $this, 'sanitize_period_value' ), $payload['daily_visitors'] );
		}
		if ( is_array( $payload['hourly_visitors'] ?? null ) ) {
			$result['hourly_visitors'] = array_map( array( $this, 'sanitize_period_value' ), $payload['hourly_visitors'] );
		}
		if ( is_array( $payload['response_time_series'] ?? null ) ) {
			$result['response_time_series'] = array_map(
				static function ( $point ): array {
					$point = is_array( $point ) ? $point : array();
					return array(
						'period' => (string) ( $point['period'] ?? '' ),
						'value'  => max( 0, (int) ( $point['value'] ?? 0 ) ),
						'count'  => max( 0, (int) ( $point['count'] ?? 0 ) ),
					);
				},
				$payload['response_time_series']
			);
		}
		if ( is_array( $payload['response_time'] ?? null ) ) {
			$result['response_time'] = array(
				'total'      => max( 0, (int) ( $payload['response_time']['total'] ?? 0 ) ),
				'prev_total' => $exact ? self::exact_previous( $payload['response_time'] ) : max( 0, (int) ( $payload['response_time']['prev_total'] ?? 0 ) ),
			);
		}
		if ( is_array( $payload['crawler_counts'] ?? null ) ) {
			$result['crawler_counts'] = array_map( array( $this, 'sanitize_label_total' ), $payload['crawler_counts'] );
		}
		if ( is_array( $payload['page_load_times'] ?? null ) ) {
			$result['page_load_times'] = array_map(
				static function ( $row ): array {
					$row = is_array( $row ) ? $row : array();
					return array(
						'path'    => (string) ( $row['path'] ?? '' ),
						'views'   => (int) ( $row['views'] ?? 0 ),
						'load_ms' => (int) ( $row['load_ms'] ?? 0 ),
					);
				},
				$payload['page_load_times']
			);
		}

		return $result;
	}

	/**
	 * Remote `online` transform: `{total, list:[{label,total}], chart:{<period>:int}, points_count}`.
	 *
	 * The panel serves a 30-minute per-minute chart and its window is not ours to change,
	 * so the newest {@see self::ONLINE_POINTS} buckets are kept here — otherwise
	 * `points_count` would describe a payload three times its size and the two modes would
	 * ship different-length series for the same widget.
	 *
	 * @return array{total:int,list:array<int,array{label:string,total:int}>,chart:array<string,int>,points_count:int}
	 */
	private function online_remote( string $zone ): array {
		$payload   = $this->platform->get_traffic_online( $zone );
		$list_raw  = isset( $payload['list'] ) && is_array( $payload['list'] ) ? $payload['list'] : array();
		$chart_raw = isset( $payload['chart'] ) && is_array( $payload['chart'] ) ? $payload['chart'] : array();

		// Sort by bucket key: the ISO-8601 UTC labels the panel emits sort chronologically
		// as strings, so the tail is the newest N minutes.
		$buckets = array_map( 'strval', array_keys( $chart_raw ) );
		sort( $buckets );

		$chart = array();
		foreach ( array_slice( $buckets, -self::ONLINE_POINTS ) as $bucket ) {
			$chart[ $bucket ] = (int) $chart_raw[ $bucket ];
		}

		return array(
			'total'        => (int) ( $payload['total'] ?? 0 ),
			'list'         => array_map( array( $this, 'sanitize_label_total' ), $list_raw ),
			'chart'        => $chart,
			'points_count' => self::ONLINE_POINTS,
		);
	}

	/**
	 * Project a remote total-series point to the local `{period, label, value, cached, uncached}` shape.
	 *
	 * @param mixed $row
	 * @return array{period:string, label:string, value:int, cached:int, uncached:int}
	 */
	private function sanitize_cache_point( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'period'   => (string) ( $row['period'] ?? '' ),
			'label'    => (string) ( $row['label'] ?? '' ),
			'value'    => (int) ( $row['value'] ?? 0 ),
			'cached'   => (int) ( $row['cached'] ?? 0 ),
			'uncached' => (int) ( $row['uncached'] ?? 0 ),
		);
	}

	/**
	 * Project a remote source-series point to the local `{period, label, value}` shape.
	 *
	 * @param mixed $row
	 * @return array{period:string, label:string, value:int}
	 */
	private function sanitize_label_point( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'period' => (string) ( $row['period'] ?? '' ),
			'label'  => (string) ( $row['label'] ?? '' ),
			'value'  => (int) ( $row['value'] ?? 0 ),
		);
	}

	/**
	 * Remote `volume_by_country` transform: `[{label, value}]`.
	 *
	 * @return array<int, array{label: string, value: int}>
	 */
	private function volume_by_country_remote( string $zone, string $period, string $metric ): array {
		return array_map(
			array( $this, 'sanitize_label_value' ),
			$this->platform->get_traffic_volume_by_country( $zone, $period, $this->normalize_metric( $metric ) )
		);
	}

	/**
	 * Remote `requests_over_time` transform: `[{period, value}]`.
	 *
	 * @return array<int, array{period: string, value: int}>
	 */
	private function requests_over_time_remote( string $zone, string $period ): array {
		return array_map(
			array( $this, 'sanitize_period_value' ),
			$this->platform->get_traffic_request( $zone, $period )
		);
	}

	/**
	 * Remote `unique_users_over_time` transform: `[{period, value}]`.
	 *
	 * @return array<int, array{period: string, value: int}>
	 */
	private function unique_users_over_time_remote( string $zone, string $period ): array {
		return array_map(
			array( $this, 'sanitize_period_value' ),
			$this->platform->get_traffic_unique_user( $zone, $period )
		);
	}

	/**
	 * Remote `source_totals` transform: `{ <source>: [{label, total}], … }`.
	 *
	 * @return array<string, array<int, array{label: string, total: int}>>
	 */
	private function source_totals_remote( string $zone, string $period, string $metric, ?int $from = null, ?int $until = null ): array {
		$metric = $this->normalize_metric( $metric );
		$map    = null === $from || null === $until
			? $this->platform->get_traffic_volume_by_source( $zone, $period, $metric )
			: $this->platform->get_traffic_volume_by_source_for_period(
				$zone,
				$period,
				$metric,
				gmdate( 'Y-m-d\TH:i:s\Z', $from ),
				gmdate( 'Y-m-d\TH:i:s\Z', $until )
			);

		$result = array();
		foreach ( $map as $source => $rows ) {
			$result[ (string) $source ] = array_map(
				array( $this, 'sanitize_label_total' ),
				is_array( $rows ) ? $rows : array()
			);
		}

		return $result;
	}

	/**
	 * Coerce an unsupported metric to `requests`, matching the local methods.
	 */
	private function normalize_metric( string $metric ): string {
		return in_array( $metric, TrafficAnalyticsRepository::supported_metrics(), true ) ? $metric : 'requests';
	}

	/**
	 * Project a remote time-series row to the local `{period, value}` shape.
	 *
	 * @param mixed $row
	 * @return array{period: string, value: int}
	 */
	private function sanitize_period_value( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'period' => (string) ( $row['period'] ?? '' ),
			'value'  => (int) ( $row['value'] ?? 0 ),
		);
	}

	/**
	 * Project a remote bar-chart row to the local `{label, value}` shape.
	 *
	 * @param mixed $row
	 * @return array{label: string, value: int}
	 */
	private function sanitize_label_value( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'label' => (string) ( $row['label'] ?? '' ),
			'value' => (int) ( $row['value'] ?? 0 ),
		);
	}

	/**
	 * Project a remote top-record row to the local `{label, total}` shape, keeping
	 * the owning organization when the panel sends one (ASN rows only, where the
	 * label is the bare ASN number).
	 *
	 * @param mixed $row
	 * @return array{label: string, total: int, organization?: string}
	 */
	private function sanitize_label_total( $row ): array {
		$row = is_array( $row ) ? $row : array();

		$sanitized = array(
			'label' => (string) ( $row['label'] ?? '' ),
			'total' => (int) ( $row['total'] ?? 0 ),
		);

		if ( isset( $row['organization'] ) ) {
			$sanitized['organization'] = (string) $row['organization'];
		}

		return $sanitized;
	}

	/**
	 * The previous total of an exact-range report figure: a non-negative integer, or null when
	 * the panel answers none, so the report shows no comparison instead of one against zero.
	 *
	 * @param mixed $row
	 */
	private static function exact_previous( $row ): ?int {
		$previous = is_array( $row ) ? ( $row['prev_total'] ?? null ) : null;

		return is_numeric( $previous ) ? max( 0, (int) $previous ) : null;
	}
}
