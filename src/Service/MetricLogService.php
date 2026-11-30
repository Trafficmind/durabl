<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\WebAnalyticsConnection;
use Durabl\Plugin\Logging\Redactor;
use Durabl\Plugin\Repository\MetricLogRepository;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Tools\Analytics\WebVitalsThresholds;
use Durabl\Plugin\Tools\Analytics\WindowComparison;

defined( 'ABSPATH' ) || exit;

/**
 * Business logic for the RUM / Performance analytics page.
 *
 * Ingests beacon payloads forwarded by {@see RumBeaconController} and shapes
 * aggregated responses for the performance dashboard.
 *
 * Two event types are handled:
 *   eventType=1  — Navigation Timing V2 (load-event row)
 *   eventType=3  — Core Web Vitals V2   (vitals update on the same row)
 *
 * Both events share a requestId and are merged into a single row in
 * durabl_metric_logs via INSERT IGNORE + UPDATE in the repository layer.
 */
class MetricLogService {

	/** @var MetricLogRepository */
	private $repository;
	/** @var WebAnalyticsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;

	use ResolvesRemoteOrLocal;

	/**
	 * Top-level WebStatisticResponse group key → its per-row label key (shared by
	 * the page-load statistic-summary remote transform).
	 */
	private const TOTALS_GROUPS = array(
		'referers'          => 'referer',
		'hosts'             => 'host',
		'operating_systems' => 'os',
		'paths'             => 'path',
		'browsers'          => 'browser',
		'device_types'      => 'device_type',
	);

	public function __construct(
		MetricLogRepository $repository,
		WebAnalyticsConnection $platform,
		RemoteZoneService $remote
	) {
		$this->repository = $repository;
		$this->platform   = $platform;
		$this->remote     = $remote;
	}

	// ── Toggle ────────────────────────────────────────────────────────────────

	/**
	 * Whether local RUM collection is currently active — the "Data Collection"
	 * toggle is on AND the site is not served at the edge. Once the domain is
	 * proxied ({@see AccessGate::domain_proxied()}) web-vitals come from the
	 * panel, so the local beacon is redundant: both ingestion ({@see
	 * self::handle_beacon()}) and injection ({@see \Durabl\Plugin\Plugin::enqueue_rum_beacon()})
	 * gate on this single predicate. The stored toggle itself is untouched —
	 * {@see WebAnalyticsService::metric_status()} still reports the raw
	 * preference so it resumes when the site is no longer proxied.
	 *
	 * The consent is the **network's** ({@see NetworkOptions}, and see the option's own
	 * docblock): one answer for the installation, set on a page only the network
	 * administrator gets. The second half of the predicate stays per host —
	 * {@see AccessGate::domain_proxied()} reads this blog's assignment status — so one
	 * shared consent still switches each blog's beacon off exactly where the edge took
	 * that blog's traffic over.
	 *
	 * Once a zone is bound the option is a **mirror** of the consent the panel holds
	 * ({@see WebAnalyticsService::metric_status()} refreshes it on every successful read or
	 * write). This predicate deliberately keeps reading the mirror rather than the panel:
	 * it runs on every front-end request of every blog, and the case it exists for — a
	 * bound host the edge does not serve yet — is exactly the one where the plugin's beacon
	 * is the only collector and an upstream round trip per page load is out of the question.
	 * The mirror is kept current without an admin visit by the hourly heartbeat
	 * ({@see \Durabl\Plugin\Plugin::handle_heartbeat()}), which is what stops a consent
	 * withdrawn in the panel from leaving this predicate answering `true` indefinitely.
	 *
	 * Static so both call sites — the frontend enqueue path
	 * ({@see \Durabl\Plugin\Plugin::enqueue_rum_beacon()}) and beacon
	 * ingestion ({@see self::handle_beacon()}) — share the one predicate without
	 * constructing the service on the per-page-load hot path.
	 */
	public static function collection_active(): bool {
		return (bool) NetworkOptions::get( WebAnalyticsService::OPTION_METRIC_STATUS, false )
			&& ! AccessGate::domain_proxied();
	}

	// ── Ingestion ─────────────────────────────────────────────────────────────

	/**
	 * Route an incoming beacon payload to the correct handler.
	 *
	 * @param array<string, mixed> $payload    Decoded JSON body from the beacon request.
	 * @param string               $ip         Client IP address.
	 * @param string               $user_agent Raw User-Agent header value.
	 */
	public function handle_beacon( array $payload, string $ip, string $user_agent ): void {
		if ( ! self::collection_active() ) {
			return;
		}

		$request_id = $payload['requestId'] ?? '';
		if ( ! is_string( $request_id ) || 1 !== preg_match( '/^[0-9a-f]{32}$/i', $request_id ) ) {
			return;
		}
		$request_id = strtolower( $request_id );

		$event_type = (int) ( $payload['eventType'] ?? 0 );

		if ( 1 === $event_type ) {
			$this->handle_load_event( $request_id, $payload, $ip, $user_agent );
			return;
		}

		if ( 3 === $event_type ) {
			$this->handle_vitals_event( $request_id, $payload );
			return;
		}

		// Unknown event type — silently ignore.
	}

	// ── Private ingestion handlers ────────────────────────────────────────────

	/**
	 * Process a Navigation Timing V2 (eventType=1) payload.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function handle_load_event( string $request_id, array $payload, string $ip, string $user_agent ): void {
		$t2 = is_array( $payload['timingsV2'] ?? null ) ? $payload['timingsV2'] : array();

		$page_load_time  = self::calc_page_load_time( $t2 );
		$request_time    = self::calc_request_time( $t2 );
		$response_time   = self::calc_response_time( $t2 );
		$processing_time = self::calc_processing_time( $t2 );

		$full_url     = $this->sanitize_url( (string) ( $payload['location'] ?? '' ) );
		$host         = (string) substr( (string) ( wp_parse_url( $full_url, PHP_URL_HOST ) ?? '' ), 0, 255 );
		$parsed_path  = wp_parse_url( $full_url, PHP_URL_PATH );
		$parsed_query = wp_parse_url( $full_url, PHP_URL_QUERY );
		$uri          = (string) substr(
			is_string( $parsed_path )
				? $parsed_path . ( is_string( $parsed_query ) && '' !== $parsed_query ? '?' . $parsed_query : '' )
				: $full_url,
			0,
			2048
		);

		$referer = $this->sanitize_url( (string) ( $payload['referrer'] ?? '' ) );

		$ua      = UserAgentParser::parse( $user_agent );
		$country = $this->resolve_country( $ip );

		$this->repository->save_load_event(
			$request_id,
			$uri,
			$host,
			$referer,
			$country,
			$ua->browser,
			$ua->os,
			$ua->device_type,
			$page_load_time,
			$request_time,
			$response_time,
			$processing_time
		);
	}

	/**
	 * Process a Core Web Vitals V2 (eventType=3) payload.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function handle_vitals_event( string $request_id, array $payload ): void {
		$lcp_raw = $payload['lcp'] ?? null;
		$lcp     = $this->extract_metric_value( $lcp_raw );

		$lcp_element = null;
		if ( is_array( $lcp_raw ) ) {
			$el          = sanitize_text_field( (string) ( $lcp_raw['element'] ?? '' ) );
			$lcp_element = '' !== $el ? $el : null;
		}

		$inp_raw = $payload['inp'] ?? null;
		$inp     = $this->extract_metric_value( $inp_raw );
		// INP is derived from interactions observed with durationThreshold=40, so
		// any value <= 0 is impossible from a real browser — reject it.
		if ( null !== $inp && $inp <= 0.0 ) {
			$inp = null;
		}

		$inp_element = null;
		if ( is_array( $inp_raw ) ) {
			$el          = sanitize_text_field( (string) ( $inp_raw['element'] ?? '' ) );
			$inp_element = '' !== $el ? $el : null;
		}

		$cls = $this->extract_metric_value( $payload['cls'] ?? null, 10.0 );

		$this->repository->save_vitals_event(
			$request_id,
			$lcp,
			$lcp_element,
			$inp,
			$inp_element,
			$cls
		);
	}

	// ── Timing helpers ───────────────────────────────────────────────────────────

	/**
	 * Page load time: start to the end of the load event.
	 *
	 * @param array<mixed> $t2
	 */
	private static function calc_page_load_time( array $t2 ): ?float {
		if ( ! isset( $t2['loadEventEnd'], $t2['startTime'] ) ) {
			return null;
		}
		$v = (float) $t2['loadEventEnd'] - (float) $t2['startTime'];
		return $v > 0 ? $v : null;
	}

	/**
	 * Request time: request start to the first response byte.
	 *
	 * @param array<mixed> $t2
	 */
	private static function calc_request_time( array $t2 ): ?float {
		if ( ! isset( $t2['responseStart'], $t2['requestStart'] ) ) {
			return null;
		}
		$v = (float) $t2['responseStart'] - (float) $t2['requestStart'];
		return $v > 0 ? $v : null;
	}

	/**
	 * Response time: first to last response byte.
	 *
	 * @param array<mixed> $t2
	 */
	private static function calc_response_time( array $t2 ): ?float {
		if ( ! isset( $t2['responseEnd'], $t2['responseStart'] ) ) {
			return null;
		}
		$v = (float) $t2['responseEnd'] - (float) $t2['responseStart'];
		return $v > 0 ? $v : null;
	}

	/**
	 * Processing time: response end to the end of the load event.
	 *
	 * @param array<mixed> $t2
	 */
	private static function calc_processing_time( array $t2 ): ?float {
		if ( ! isset( $t2['loadEventEnd'], $t2['responseEnd'] ) ) {
			return null;
		}
		$v = (float) $t2['loadEventEnd'] - (float) $t2['responseEnd'];
		return $v > 0 ? $v : null;
	}

	// ── Utility helpers ───────────────────────────────────────────────────────

	/**
	 * Resolve the 2-char lowercase country code for an IP address. Delegates to
	 * GeoIpResolver so the geo-IP customer-agreement consent is honoured here too
	 * — without consent, or when the database is unavailable / the lookup fails,
	 * this returns an empty string.
	 */
	private function resolve_country( string $ip ): string {
		return strtolower( GeoIpResolver::country_for( $ip ) );
	}

	/**
	 * Extract a non-negative finite float from a vitals metric object.
	 *
	 * @param mixed $metric    Raw payload value (expected: array with 'value' key).
	 * @param float $max_value Upper bound for plausible values. Pass 10.0 for CLS
	 *                         (dimensionless), 3_600_000 (default) for ms timing.
	 */
	private function extract_metric_value( $metric, float $max_value = 3600000 ): ?float {
		if ( ! is_array( $metric ) ) {
			return null;
		}
		$v = $metric['value'] ?? null;
		if ( ! is_numeric( $v ) ) {
			return null;
		}
		$f = (float) $v;
		if ( ! is_finite( $f ) || $f < 0 || $f > $max_value ) {
			return null;
		}
		return $f;
	}

	/**
	 * Sanitize and truncate a URL from the beacon payload.
	 */
	private function sanitize_url( string $url ): string {
		// Redacted before the cut, so a cut never lands inside an unredacted value.
		$sanitized = Redactor::redact_uri( esc_url_raw( $url ), Redactor::CREDENTIALS );
		return (string) substr( $sanitized, 0, 2048 );
	}

	// ── Aggregation (called by WebAnalyticsController) ────────────────────────

	/**
	 * Time-series summary of the four load timing metrics, gap-filled. Remote when the
	 * panel holds this caller's traffic, local otherwise.
	 *
	 * For a compared period ({@see WindowComparison}) each series also carries `prev_items`:
	 * the same series over the window right before the period's, on its own bucket grid and
	 * filled by the same rule as `items`, so a figure taken from both (the headline is the
	 * mean of the buckets) means the same on each side. An uncompared period has none.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @return array<int,array{time_type:string,items:array<int,array{period:string,count:float|null}>,prev_items?:array<int,array{period:string,count:float|null}>}>|\WP_Error
	 */
	public function load_summary( string $period ) {
		return $this->analytics_remote_or_local(
			'web:page-load-summary',
			function ( string $zone ) use ( $period ) {
				return $this->load_summary_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->load_summary_local( $period );
			}
		);
	}

	/**
	 * Local page-load timing summary from metric_logs, gap-filled.
	 *
	 * @return array<int,array{time_type:string,items:array<int,array{period:string,count:float|null}>,prev_items?:array<int,array{period:string,count:float|null}>}>
	 */
	private function load_summary_local( string $period ): array {
		$rows = $this->repository->load_summary( $period );

		$compared = WindowComparison::is_compared( $period );
		$previous = $compared ? $this->repository->load_summary( $period, true ) : array();

		$series_map = array(
			'Page load'  => 'page_load_time',
			'Request'    => 'request_time',
			'Response'   => 'response_time',
			'Processing' => 'processing_time',
		);

		$result = array();
		foreach ( $series_map as $name => $col ) {
			$group = array(
				'time_type' => $name,
				'items'     => self::fill_load_series( $rows, $col, $period, false ),
			);

			if ( $compared ) {
				$group['prev_items'] = self::fill_load_series( $previous, $col, $period, true );
			}

			$result[] = $group;
		}

		return $result;
	}

	/**
	 * One timing's series from the summary rows, gap-filled with nulls on the window's grid.
	 *
	 * @param array<int,array<string,mixed>> $rows     Rows of {@see MetricLogRepository::load_summary()}.
	 * @param string                         $column   The timing's column.
	 * @param string                         $period   One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param bool                           $previous Fill the grid of the window before the period's.
	 * @return array<int,array{period:string,count:float|null}>
	 */
	private static function fill_load_series( array $rows, string $column, string $period, bool $previous ): array {
		$series = array();
		foreach ( $rows as $row ) {
			$series[] = array(
				'period' => $row['period'],
				'count'  => isset( $row[ $column ] ) ? (float) $row[ $column ] : null,
			);
		}

		return TimeSeriesHelper::fill_gaps(
			$series,
			$period,
			static function ( string $iso ): array {
				return array(
					'period' => $iso,
					'count'  => null,
				);
			},
			$previous
		);
	}

	/**
	 * Top-N countries ranked by average page-load time. Remote when the panel holds this
	 * caller's traffic, local otherwise.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit  Number of top countries to return.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function country_with_avg_load( string $period, int $limit ) {
		return $this->analytics_remote_or_local(
			'web:page-load-country-summary',
			function ( string $zone ) use ( $period, $limit ) {
				return $this->country_with_avg_load_remote( $zone, $period, $limit );
			},
			function () use ( $period, $limit ) {
				return $this->repository->country_with_avg_load( $period, $limit );
			}
		);
	}

	/**
	 * Top-N dimension values ranked by average page-load time. Remote when the panel holds
	 * this caller's traffic, local otherwise.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit  Number of top entries to return.
	 * @return array<string,array<int,array<string,int|float|string>>>|\WP_Error
	 */
	public function stats_with_avg_load( string $period, int $limit ) {
		return $this->analytics_remote_or_local(
			'web:page-load-statistic-summary',
			function ( string $zone ) use ( $period, $limit ) {
				return $this->stats_with_avg_load_remote( $zone, $period, $limit );
			},
			function () use ( $period, $limit ) {
				return $this->repository->stats_with_avg_load( $period, $limit );
			}
		);
	}

	/**
	 * Aggregate Core Web Vitals counts bucketed into good / needs-improvement /
	 * poor. Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @return array<string,array{good:int,needsImprovement:int,poor:int}>|\WP_Error
	 */
	public function vitals_aggregate( string $period ) {
		return $this->analytics_remote_or_local(
			'web:core-web-vitals-all',
			function ( string $zone ) use ( $period ) {
				return $this->vitals_aggregate_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->vitals_aggregate_local( $period );
			}
		);
	}

	/**
	 * Local Core Web Vitals good/needs-improvement/poor counts from metric_logs.
	 *
	 * @return array<string,array{good:int,needsImprovement:int,poor:int}>
	 */
	private function vitals_aggregate_local( string $period ): array {
		$row = $this->repository->vitals_aggregate( $period );

		return array(
			'LCP' => array(
				WebVitalsThresholds::CAT_GOOD              => (int) ( $row['lcp_good'] ?? 0 ),
				WebVitalsThresholds::CAT_NEEDS_IMPROVEMENT => (int) ( $row['lcp_ni'] ?? 0 ),
				WebVitalsThresholds::CAT_POOR              => (int) ( $row['lcp_poor'] ?? 0 ),
			),
			'INP' => array(
				WebVitalsThresholds::CAT_GOOD              => (int) ( $row['inp_good'] ?? 0 ),
				WebVitalsThresholds::CAT_NEEDS_IMPROVEMENT => (int) ( $row['inp_ni'] ?? 0 ),
				WebVitalsThresholds::CAT_POOR              => (int) ( $row['inp_poor'] ?? 0 ),
			),
			'CLS' => array(
				WebVitalsThresholds::CAT_GOOD              => (int) ( $row['cls_good'] ?? 0 ),
				WebVitalsThresholds::CAT_NEEDS_IMPROVEMENT => (int) ( $row['cls_ni'] ?? 0 ),
				WebVitalsThresholds::CAT_POOR              => (int) ( $row['cls_poor'] ?? 0 ),
			),
		);
	}

	/**
	 * Top-N values for a single timing metric broken down by a dimension.
	 * The `total` key (used internally for ranking) is stripped before returning.
	 *
	 * @param string $metric    Column name: 'lcp' | 'inp' | 'cls'.
	 * @param string $dimension Grouping dimension: 'browser' | 'operating_system' | 'device_type' | etc.
	 * @param string $period    One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit     Number of top entries to return.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function metric_values_by_dim( string $metric, string $dimension, string $period, int $limit ) {
		return $this->analytics_remote_or_local(
			'web:core-web-vitals-' . $metric,
			function ( string $zone ) use ( $metric, $dimension, $period, $limit ) {
				return $this->metric_values_by_dim_remote( $zone, $metric, $dimension, $period, $limit );
			},
			function () use ( $metric, $dimension, $period, $limit ) {
				return $this->metric_values_by_dim_local( $metric, $dimension, $period, $limit );
			}
		);
	}

	/**
	 * Local Core Web Vitals breakdown from metric_logs, with the internal
	 * ranking `total` stripped.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function metric_values_by_dim_local( string $metric, string $dimension, string $period, int $limit ): array {
		$rows = $this->repository->metric_values_by_dim( $metric, $dimension, $period, $limit );

		return array_map(
			static function ( array $row ): array {
				unset( $row['total'] );
				return $row;
			},
			$rows
		);
	}

	/**
	 * LCP percentile time series (P50 / P75 / P90 / P95), gap-filled. Remote when the panel
	 * holds this caller's traffic, local otherwise.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @return array<int,array{percentile_type:string,items:array<int,array{period:string,count:float|null}>}>|\WP_Error
	 */
	public function lcp_percentiles( string $period ) {
		return $this->analytics_remote_or_local(
			'web:core-web-vitals-percentiles',
			function ( string $zone ) use ( $period ) {
				return $this->lcp_percentiles_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->lcp_percentiles_local( $period );
			}
		);
	}

	/**
	 * Local LCP percentile time series computed from metric_logs, gap-filled.
	 *
	 * @return array<int,array{percentile_type:string,items:array<int,array{period:string,count:float|null}>}>
	 */
	private function lcp_percentiles_local( string $period ): array {
		$raw = $this->repository->lcp_percentiles_raw( $period );

		// Group pre-sorted LCP values by period bucket, then compute percentiles.
		$groups = array();
		foreach ( $raw as $row ) {
			$groups[ $row['period'] ][] = $row['lcp'];
		}

		$by_period = array();
		foreach ( $groups as $period_key => $values ) {
			$by_period[] = array(
				'period' => $period_key,
				'p50'    => self::percentile( $values, 50.0 ),
				'p75'    => self::percentile( $values, 75.0 ),
				'p90'    => self::percentile( $values, 90.0 ),
				'p95'    => self::percentile( $values, 95.0 ),
			);
		}

		$percentile_map = array(
			'P50' => 'p50',
			'P75' => 'p75',
			'P90' => 'p90',
			'P95' => 'p95',
		);

		$result = array();
		foreach ( $percentile_map as $label => $col ) {
			$series = array();
			foreach ( $by_period as $row ) {
				$series[] = array(
					'period' => $row['period'],
					'count'  => $row[ $col ],
				);
			}

			$filled = TimeSeriesHelper::fill_gaps(
				$series,
				$period,
				static function ( string $iso ): array {
					return array(
						'period' => $iso,
						'count'  => null,
					);
				}
			);

			$result[] = array(
				'percentile_type' => $label,
				'items'           => $filled,
			);
		}

		return $result;
	}

	/**
	 * Nearest-rank percentile over a pre-sorted ascending array.
	 *
	 * @param float[] $sorted_values Pre-sorted ascending float values.
	 * @param float   $p             Percentile to compute (0–100).
	 */
	private static function percentile( array $sorted_values, float $p ): float {
		$n = count( $sorted_values );
		if ( 0 === $n ) {
			return 0.0;
		}
		$idx = max( 0, (int) ceil( $p / 100.0 * $n ) - 1 );
		return (float) $sorted_values[ $idx ];
	}

	/**
	 * Top-N LCP element selectors by average LCP value. Remote when the panel holds this
	 * caller's traffic, local otherwise.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit  Number of top elements to return.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function lcp_by_elements( string $period, int $limit ) {
		return $this->analytics_remote_or_local(
			'web:core-web-vitals-lcp-element',
			function ( string $zone ) use ( $period, $limit ) {
				return $this->lcp_by_elements_remote( $zone, $period, $limit );
			},
			function () use ( $period, $limit ) {
				return $this->repository->lcp_by_elements( $period, $limit );
			}
		);
	}

	// ── Remote mode (platform proxy) ──────────────────────────────────────────
	//
	// The RUM read methods above delegate source selection to
	// analytics_remote_or_local(): the gate is evaluated once and, when the panel
	// holds this caller's traffic, the `*_remote` transform shapes the panel payload
	// to the local wire contract inside the shared error envelope, whose failure is
	// returned as a WP_Error. That gate is the read-side mirror of
	// collection_active(): the beacon fills metric_logs exactly while the host is not
	// proxied, and these reads use those rows over the same window.
	// Beacon ingestion (handle_beacon and its handlers) stays local-only — it is
	// the writer feeding the local path, not a read path.

	/**
	 * Remote `load_summary` transform: `[{ time_type, items:[{period,count}], prev_items }]`.
	 * `prev_items` is dropped where the period is not compared, whatever the panel sent; a
	 * bucket without samples is `null` in both, as on the local read.
	 *
	 * @return array<int,array{time_type:string,items:array<int,array{period:string,count:float|null}>,prev_items?:array<int,array{period:string,count:float|null}>}>
	 */
	private function load_summary_remote( string $zone, string $period ): array {
		$compared = WindowComparison::is_compared( $period );

		return array_map(
			function ( $group ) use ( $compared ): array {
				$series          = $this->sanitize_time_series( $group );
				$series['items'] = self::unsampled_as_null( $series['items'] );
				if ( $compared && is_array( $group ) && isset( $group['prev_items'] ) && is_array( $group['prev_items'] ) ) {
					$series['prev_items'] = self::unsampled_as_null( self::sanitize_series_items( array( 'items' => $group['prev_items'] ) ) );
				}
				return $series;
			},
			$this->platform->get_web_page_load_summary( $zone, $period )
		);
	}

	/**
	 * The panel gap-fills a timing bucket without samples with `0`, where the local read
	 * leaves `null`; a mean timing is never 0 ms, so `0` is read as no sample. Without
	 * this the headline mean and its change counted every empty bucket as an instant load.
	 *
	 * @param array<int,array{period:string,count:float}> $items
	 * @return array<int,array{period:string,count:float|null}>
	 */
	private static function unsampled_as_null( array $items ): array {
		return array_map(
			static function ( array $item ): array {
				$item['count'] = $item['count'] > 0 ? $item['count'] : null;
				return $item;
			},
			$items
		);
	}

	/**
	 * Remote `country_with_avg_load` transform: `[{ country, count, load_time }]`.
	 *
	 * @return array<int,array<string,int|float|string>>
	 */
	private function country_with_avg_load_remote( string $zone, string $period, int $limit ): array {
		return array_map(
			static function ( $row ): array {
				return self::sanitize_count_load( is_array( $row ) ? $row : array(), 'country' );
			},
			$this->platform->get_web_page_load_country_summary( $zone, $period, $limit )
		);
	}

	/**
	 * Remote `stats_with_avg_load` transform: WebStatisticResponse with each
	 * group's rows shaped to `{ <key>, count, load_time }`.
	 *
	 * @return array<string,array<int,array<string,int|float|string>>>
	 */
	private function stats_with_avg_load_remote( string $zone, string $period, int $limit ): array {
		$resource = $this->platform->get_web_page_load_statistic_summary( $zone, $period, $limit );

		$result = array();
		foreach ( self::TOTALS_GROUPS as $group => $key ) {
			$rows             = isset( $resource[ $group ] ) && is_array( $resource[ $group ] ) ? $resource[ $group ] : array();
			$result[ $group ] = array_map(
				static function ( $row ) use ( $key ): array {
					return self::sanitize_count_load( is_array( $row ) ? $row : array(), $key );
				},
				$rows
			);
		}

		return $result;
	}

	/**
	 * Remote `vitals_aggregate` transform: `{ LCP, INP, CLS }` each
	 * `{ good, needsImprovement, poor }`.
	 *
	 * @return array<string,array{good:int,needsImprovement:int,poor:int}>
	 */
	private function vitals_aggregate_remote( string $zone, string $period ): array {
		$resource = $this->platform->get_web_core_vitals_all( $zone, $period );

		$result = array();
		foreach ( array( 'LCP', 'INP', 'CLS' ) as $metric ) {
			$bucket            = isset( $resource[ $metric ] ) && is_array( $resource[ $metric ] ) ? $resource[ $metric ] : array();
			$result[ $metric ] = array(
				WebVitalsThresholds::CAT_GOOD              => (int) ( $bucket['good'] ?? 0 ),
				WebVitalsThresholds::CAT_NEEDS_IMPROVEMENT => (int) ( $bucket['needsImprovement'] ?? 0 ),
				WebVitalsThresholds::CAT_POOR              => (int) ( $bucket['poor'] ?? 0 ),
			);
		}

		return $result;
	}

	/**
	 * Remote `metric_values_by_dim` transform: `[{ key, good, needsImprovement, poor }]`.
	 *
	 * @return array<int,array{key:string,good:int,needsImprovement:int,poor:int}>
	 */
	private function metric_values_by_dim_remote( string $zone, string $metric, string $dimension, string $period, int $limit ): array {
		return array_map(
			array( $this, 'sanitize_metric_values' ),
			$this->platform->get_web_core_vitals( $zone, $metric, $dimension, $period, $limit )
		);
	}

	/**
	 * Remote `lcp_percentiles` transform: `[{ percentile_type, items:[{period,count}] }]`.
	 *
	 * @return array<int,array{percentile_type:string,items:array<int,array{period:string,count:float}>}>
	 */
	private function lcp_percentiles_remote( string $zone, string $period ): array {
		return array_map(
			array( $this, 'sanitize_percentile_series' ),
			$this->platform->get_web_core_vitals_percentiles( $zone, $period )
		);
	}

	/**
	 * Remote `lcp_by_elements` transform: `[{ element, avg_lcp, counts }]`.
	 *
	 * @return array<int,array{element:string,avg_lcp:float,counts:int}>
	 */
	private function lcp_by_elements_remote( string $zone, string $period, int $limit ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'element' => (string) ( $row['element'] ?? '' ),
					'avg_lcp' => (float) ( $row['avg_lcp'] ?? 0 ),
					'counts'  => (int) ( $row['counts'] ?? 0 ),
				);
			},
			$this->platform->get_web_core_vitals_lcp_element( $zone, $period, $limit )
		);
	}

	/**
	 * Project a remote `{ time_type, items }` group to the local shape.
	 *
	 * @param mixed $group
	 * @return array{time_type:string,items:array<int,array{period:string,count:float}>}
	 */
	private function sanitize_time_series( $group ): array {
		$group = is_array( $group ) ? $group : array();

		return array(
			'time_type' => (string) ( $group['time_type'] ?? '' ),
			'items'     => self::sanitize_series_items( $group ),
		);
	}

	/**
	 * Project a remote `{ percentile_type, items }` group to the local shape.
	 *
	 * @param mixed $group
	 * @return array{percentile_type:string,items:array<int,array{period:string,count:float}>}
	 */
	private function sanitize_percentile_series( $group ): array {
		$group = is_array( $group ) ? $group : array();

		return array(
			'percentile_type' => (string) ( $group['percentile_type'] ?? '' ),
			'items'           => self::sanitize_series_items( $group ),
		);
	}

	/**
	 * A remote group's `items`, each coerced to `{ period, count }`.
	 *
	 * @param array<mixed> $group
	 * @return array<int,array{period:string,count:float}>
	 */
	private static function sanitize_series_items( array $group ): array {
		$items = isset( $group['items'] ) && is_array( $group['items'] ) ? $group['items'] : array();

		return array_map(
			static function ( $item ): array {
				$item = is_array( $item ) ? $item : array();

				return array(
					'period' => (string) ( $item['period'] ?? '' ),
					'count'  => (float) ( $item['count'] ?? 0 ),
				);
			},
			$items
		);
	}

	/**
	 * Project a remote `MetricValuesResponse` row to the local
	 * `{ key, good, needsImprovement, poor }` shape.
	 *
	 * @param mixed $row
	 * @return array{key:string,good:int,needsImprovement:int,poor:int}
	 */
	private function sanitize_metric_values( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'key'              => (string) ( $row['key'] ?? '' ),
			'good'             => (int) ( $row['good'] ?? 0 ),
			'needsImprovement' => (int) ( $row['needsImprovement'] ?? 0 ),
			'poor'             => (int) ( $row['poor'] ?? 0 ),
		);
	}

	/**
	 * Project a remote count/load_time row to the local `{<label_key>, count, load_time}` shape.
	 *
	 * @param array<string,mixed> $row
	 * @return array<string,int|float|string>
	 */
	private static function sanitize_count_load( array $row, string $label_key ): array {
		return array(
			$label_key  => (string) ( $row[ $label_key ] ?? '' ),
			'count'     => (int) ( $row['count'] ?? 0 ),
			'load_time' => (float) ( $row['load_time'] ?? 0 ),
		);
	}
}
