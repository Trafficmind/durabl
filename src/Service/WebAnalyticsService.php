<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\WebAnalyticsConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\WebAnalyticsRepository;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\WindowComparison;

defined( 'ABSPATH' ) || exit;

/**
 * Business logic for the Visitor / Web analytics page.
 *
 * Shapes the response contracts for the web analytics DTOs,
 * but without domain IDs because the plugin is single-site. Time-series reports
 * are zero-filled via {@see TimeSeriesHelper}; per-dimension reports are
 * returned as ranked lists.
 *
 * Only the reports backed by server request logs are implemented here. RUM
 * reports (page load, core web vitals, percentiles, LCP elements) are NOT
 * served — they have no data source in the plugin yet (see the ticket /
 * controller for the blocked endpoints).
 */
class WebAnalyticsService {

	/** @var WebAnalyticsRepository */
	private $repository;
	/** @var WebAnalyticsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;

	use ResolvesRemoteOrLocal;

	/**
	 * Persists the "Data Collection" consent, **network-scoped** ({@see NetworkOptions}).
	 *
	 * One installation, one answer to whether page-load timing / Core Web Vitals are
	 * measured in visitors' browsers (the `traffic_*` aggregates are kept either way):
	 * its two controls are the checkbox on Settings → General → Privacy and data, a page
	 * only the network administrator gets, and the toggle in Visitor Analytics' Visitor
	 * Sessions header, which sits on a page a blog administrator does have and is
	 * therefore mounted under
	 * `canManageNetwork()` alone — so both belong to the network administrator. The flag
	 * itself is read on the request path of **every** blog
	 * ({@see MetricLogService::collection_active()}, which gates both the beacon's
	 * injection and its ingestion). Per blog it was a consent one screen could set and
	 * the other blogs' beacons each answered for themselves, with no screen able to
	 * correct them — the shape `src/Access/CLAUDE.md` rules out. Listed in
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()} so a
	 * converted single site carries its answer up and the request-path read is covered by
	 * the bulk prime.
	 *
	 * **Once a zone is bound this row is a mirror, not the source of record** — the panel
	 * holds the consent for the zone ({@see self::metric_status()}) and every successful
	 * read or write refreshes this copy. The mirror is not an optimisation:
	 * {@see MetricLogService::collection_active()} is evaluated on every front-end request
	 * of every blog and cannot call the panel, and while a bound host is not yet proxied the
	 * plugin's own beacon is the only collector, so the flag it reads has to follow what was
	 * set upstream. A consent changed in the panel directly converges on the next read from
	 * any of its screens.
	 *
	 * Deliberately **not** autoloaded, exactly as before the move to network scope: the
	 * write passes `autoload = false` and `NetworkOptions::update()` honours it on
	 * single-site (`sitemeta` has no such column, so multisite ignores it).
	 *
	 * **It is a consent, and it is listed as one** ({@see ConsentService::AGREEMENT_METRIC_STATUS}):
	 * the flag stays in this option — the request path reads it per request and the panel
	 * mirrors into it — while `ConsentService` holds the record of every change and fires the
	 * same transition hook the other four do ({@see self::store_metric_status()}). What it does
	 * **not** get is a write through `PUT /consent/{agreement}`, which is why it is absent from
	 * {@see ConsentService::WRITABLE_AGREEMENTS}.
	 */
	public const OPTION_METRIC_STATUS = DURABL_PREFIX . 'metric_status';

	public function __construct(
		WebAnalyticsRepository $repository,
		WebAnalyticsConnection $platform,
		RemoteZoneService $remote
	) {
		$this->repository = $repository;
		$this->platform   = $platform;
		$this->remote     = $remote;
	}

	/**
	 * Current data-collection consent — the panel's answer once a zone is bound, the local
	 * option otherwise.
	 *
	 * **A configuration read, not a report**, so it takes `remote_or_local()` and its
	 * `zone_id()` gate rather than the narrow analytics one every other method in this class
	 * uses: the consent is one setting with two enforcers, and which of them is doing the
	 * enforcing has no bearing on who *owns* the setting. The panel owns it from the moment
	 * a zone is bound (it is what decides whether the edge collects), and the plugin's own
	 * beacon reads the mirror below. Reading it on the analytics gate would answer from the
	 * local option for a bound host the edge does not serve yet — the operator would set the
	 * consent in the panel and see the plugin disagree with it.
	 * `AnalyticsSourceScopeTest` declares this file's one allowance for that reason.
	 *
	 * Every successful upstream read refreshes the mirror
	 * ({@see self::store_metric_status()}), which is what lets
	 * {@see MetricLogService::collection_active()} stay a plain option read on every
	 * front-end request instead of a panel call per page load. `update_option()` returns
	 * early on an unchanged value, so a read that agrees with the mirror writes nothing.
	 *
	 * Called unattended once an hour by {@see \Durabl\Plugin\Plugin::handle_heartbeat()}
	 * for that side effect alone — the two screens that read it are not ones a running site is
	 * guaranteed to visit, so without the tick a consent withdrawn in the panel left every
	 * blog collecting and one granted there never started collection.
	 *
	 * @return array{status:bool}|\WP_Error
	 */
	public function metric_status() {
		return $this->remote_or_local(
			'web:metric-status',
			function ( string $zone ): array {
				return $this->metric_status_remote( $zone );
			},
			function (): array {
				return $this->metric_status_local();
			}
		);
	}

	/**
	 * Update the data-collection consent: upstream when a zone is bound, local otherwise.
	 *
	 * Remote-only when bound, like every other `remote_write_or_local()` write — with the
	 * one addition that the persisted answer is mirrored locally, because the plugin's own
	 * beacon gate cannot reach the panel per page load
	 * ({@see MetricLogService::collection_active()}). The mirror is written from what the
	 * panel stored, never from what was asked, so a value the panel normalises does not
	 * leave the two disagreeing — the one exception being a write the panel acknowledged
	 * whose confirming read then failed, which
	 * {@see \Durabl\Plugin\Client\WebAnalyticsConnection::update_metric_status()}
	 * reports as the acknowledged value rather than as a failed save.
	 *
	 * Returns a `WP_Error` when the upstream write fails, so the caller does not report a
	 * save that did not happen — the toggle rolls back on it.
	 *
	 * @return array{status:bool}|\WP_Error
	 */
	public function update_metric_status( bool $status ) {
		return $this->remote_write_or_local(
			'web:metric-status:update',
			function ( string $zone ) use ( $status ): array {
				$consent = $this->platform->update_metric_status( $zone, $status );
				$this->store_metric_status( $consent['status'], ConsentService::SOURCE_USER );

				return $consent;
			},
			function () use ( $status ): array {
				$this->store_metric_status( $status, ConsentService::SOURCE_USER );

				return array( 'status' => $status );
			}
		);
	}

	/**
	 * The consent as the panel holds it, mirrored locally on the way through.
	 *
	 * @return array{status:bool}
	 */
	private function metric_status_remote( string $zone ): array {
		$consent = $this->platform->get_metric_status( $zone );
		// The panel's own answer: a read, unattended when the heartbeat drives it, so the
		// record it may write names the panel rather than whoever is signed in.
		$this->store_metric_status( $consent['status'], ConsentService::SOURCE_PANEL );

		return $consent;
	}

	/**
	 * The consent as this installation holds it — the source of record while unbound, and
	 * the mirror the request path reads once bound.
	 *
	 * @return array{status:bool}
	 */
	private function metric_status_local(): array {
		return array(
			'status' => (bool) NetworkOptions::get( self::OPTION_METRIC_STATUS, false ),
		);
	}

	/**
	 * Store the consent network-wide, with the autoload flag it has always had, and
	 * record the change in the consent trail.
	 *
	 * The flag stays here — it is read on every front-end request of every blog and is
	 * a mirror of the panel's answer once a zone is bound — while
	 * {@see ConsentService} holds the record of *when* it changed, on whose behalf and
	 * from where, exactly as it does for the other four consents. The previous value is
	 * read before the write because this method is the only place that still can, and
	 * the record is written after it so a listener on the transition hook reads the new
	 * answer. An unchanged value writes nothing: the hourly heartbeat mirrors this row
	 * whether or not the panel changed it, and a record rewritten every hour is not a
	 * trail.
	 *
	 * **The trail follows the flag, not the intent.** The write is re-read rather than
	 * trusted, because a record of a change that never landed is worse than no record:
	 * the flag every gate reads would say one thing and the audit another, and on the
	 * local branch — an unbound installation, where nothing mirrors an hour later — that
	 * disagreement is permanent. Re-reading rather than testing `update()`'s return value
	 * is deliberate: `update_option()` answers `false` both for a failed write and for an
	 * unchanged value, and the read costs nothing (the write refreshed the cache, or left
	 * it holding the old value when it failed).
	 */
	private function store_metric_status( bool $status, string $source ): void {
		$was_granted = ConsentService::granted( ConsentService::AGREEMENT_METRIC_STATUS );

		NetworkOptions::update( self::OPTION_METRIC_STATUS, $status ? 1 : 0, false );

		if ( ConsentService::granted( ConsentService::AGREEMENT_METRIC_STATUS ) !== $status ) {
			// The only trace there is: the mirror corrects itself on the next tick, so by
			// the time anyone asks why the audit disagreed with the flag, nothing is left
			// to look at.
			Logger::log_error(
				'Data-collection consent did not persist; the trail was left unwritten.',
				array(
					'status' => $status,
					'source' => $source,
				)
			);

			return;
		}

		ConsentService::record( ConsentService::AGREEMENT_METRIC_STATUS, $status, $source, $was_granted );
	}

	/**
	 * Total page statistic (visits or page views) as a zero-filled time series, with
	 * `prev_total`: the same figure summed over the window right before the period's,
	 * null where the period is not compared ({@see WindowComparison}). Remote when the
	 * panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period   One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param bool   $is_visit True → visits (distinct IPs); false → page views.
	 * @return array{items:array<int,array{period:string,count:int}>,prev_total:int|null}|\WP_Error
	 */
	public function total_page_statistic( string $period, bool $is_visit ) {
		return $this->analytics_remote_or_local(
			'web:total-visits-views',
			function ( string $zone ) use ( $period, $is_visit ) {
				return $this->total_page_statistic_remote( $zone, $period, $is_visit );
			},
			function () use ( $period, $is_visit ) {
				return $this->total_page_statistic_local( $period, $is_visit );
			}
		);
	}

	/**
	 * Local total-page series from the aggregates, zero-filled.
	 *
	 * @return array{items:array<int,array{period:string,count:int}>,prev_total:int|null}
	 */
	private function total_page_statistic_local( string $period, bool $is_visit ): array {
		$rows  = $this->repository->total_page_statistic( $period, $is_visit );
		$items = TimeSeriesHelper::fill_gaps(
			$rows,
			$period,
			static function ( string $iso ): array {
				return array(
					'period' => $iso,
					'count'  => 0,
				);
			}
		);

		return array(
			'items'      => $items,
			'prev_total' => $this->repository->total_page_previous( $period, $is_visit ),
		);
	}

	/**
	 * Top-N time-series breakdown by a single dimension. Each top value becomes
	 * a group `{<dimension>: value, items:[{period,count}]}` with a zero-filled
	 * series.
	 *
	 * @param string $dimension One of: 'country', 'path', 'referer', 'host',
	 *                          'browser', 'operating_system', 'device_type'.
	 * @param string $period    One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit     Number of top values.
	 * @param bool   $is_visit  True → visits (distinct IPs); false → page views.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function dimension_statistic( string $dimension, string $period, int $limit, bool $is_visit ) {
		return $this->analytics_remote_or_local(
			'web:statistic-' . $dimension,
			function ( string $zone ) use ( $dimension, $period, $limit, $is_visit ) {
				return $this->dimension_statistic_remote( $zone, $dimension, $period, $limit, $is_visit );
			},
			function () use ( $dimension, $period, $limit, $is_visit ) {
				return $this->dimension_statistic_local( $dimension, $period, $limit, $is_visit );
			}
		);
	}

	/**
	 * Local top-N-per-dimension time series from request_logs, zero-filled.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function dimension_statistic_local( string $dimension, string $period, int $limit, bool $is_visit ): array {
		$rows = $this->repository->dimension_statistic( $dimension, $period, $limit, $is_visit );

		$grouped = array();
		foreach ( $rows as $row ) {
			$grouped[ $row['value'] ][] = array(
				'period' => $row['period'],
				'count'  => $row['count'],
			);
		}

		$result = array();
		foreach ( $grouped as $value => $series ) {
			$result[] = array(
				$dimension => (string) $value,
				'items'    => TimeSeriesHelper::fill_gaps(
					$series,
					$period,
					static function ( string $iso ): array {
						return array(
							'period' => $iso,
							'count'  => 0,
						);
					}
				),
			);
		}

		return $result;
	}

	/**
	 * Per-country totals for the map widget. Remote when the panel holds this caller's
	 * traffic, local otherwise.
	 *
	 * @param string $period   One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit    0 = no limit (local only — the panel has no row cap).
	 * @param bool   $is_visit True → visits (distinct IPs); false → page views.
	 * @return array<int,array{country:string,count:int,load_time:float}>|\WP_Error
	 */
	public function map_country( string $period, int $limit, bool $is_visit ) {
		return $this->analytics_remote_or_local(
			'web:map-country',
			function ( string $zone ) use ( $period, $limit, $is_visit ) {
				return $this->map_country_remote( $zone, $period, $limit, $is_visit );
			},
			function () use ( $period, $limit, $is_visit ) {
				return $this->repository->map_country( $period, max( 0, $limit ), $is_visit );
			}
		);
	}

	/**
	 * Distinct country + IP counts for the period window. Remote when the panel holds this
	 * caller's traffic, local otherwise.
	 *
	 * @param string $period One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @return array{unique_countries:int,unique_ips:int}|\WP_Error
	 */
	public function unique_countries_and_ips( string $period ) {
		return $this->analytics_remote_or_local(
			'web:total-country-ips',
			function ( string $zone ) use ( $period ) {
				return $this->unique_countries_and_ips_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->repository->unique_countries_and_ips( $period );
			}
		);
	}

	/**
	 * Combined per-dimension top-N listing (WebStatisticResponse contract).
	 * Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period   One of AnalyticsPeriod::ANALYTICS_PERIODS.
	 * @param int    $limit    Number of top values per dimension.
	 * @param bool   $is_visit True → visits (distinct IPs); false → page views.
	 * @return array<string,array<int,array<string,int|float|string>>>|\WP_Error
	 */
	public function dimension_totals( string $period, int $limit, bool $is_visit ) {
		return $this->analytics_remote_or_local(
			'web:list-request',
			function ( string $zone ) use ( $period, $limit, $is_visit ) {
				return $this->dimension_totals_remote( $zone, $period, $limit, $is_visit );
			},
			function () use ( $period, $limit, $is_visit ) {
				return $this->repository->dimension_totals( $period, max( 1, $limit ), $is_visit );
			}
		);
	}

	// ── Remote mode (platform proxy) ──────────────────────────────────────────
	//
	// The server-log-backed reports above delegate source selection to
	// analytics_remote_or_local(): the gate is evaluated once and, when the panel
	// holds this caller's traffic (a proxied host, or a Network Admin call about the
	// whole zone), the `*_remote` transform shapes the panel payload to the local
	// wire contract inside the shared error envelope, whose failure is returned as
	// a WP_Error. metric_status / update_metric_status stay local-only: the toggle
	// gates the plugin's own RUM beacon; remote collection is a separate concern
	// handled server-side and is not proxied here yet.

	/**
	 * Top-level WebStatisticResponse group key → its per-row label key.
	 */
	private const TOTALS_GROUPS = array(
		'referers'          => 'referer',
		'hosts'             => 'host',
		'operating_systems' => 'os',
		'paths'             => 'path',
		'browsers'          => 'browser',
		'device_types'      => 'device_type',
	);

	/**
	 * Remote `total_page_statistic` transform: `{ items: [{ period, count }], prev_total }`.
	 * `prev_total` is forced to null where the period is not compared, whatever the panel sent.
	 *
	 * @return array{items:array<int,array{period:string,count:int}>,prev_total:int|null}
	 */
	private function total_page_statistic_remote( string $zone, string $period, bool $is_visit ): array {
		$resource = $this->platform->get_web_total_page_statistic( $zone, $period, $is_visit );
		$items    = isset( $resource['items'] ) && is_array( $resource['items'] ) ? $resource['items'] : array();

		$previous = $resource['prev_total'] ?? null;

		return array(
			'items'      => array_map( array( $this, 'sanitize_period_count' ), $items ),
			'prev_total' => WindowComparison::is_compared( $period ) && is_numeric( $previous ) ? max( 0, (int) $previous ) : null,
		);
	}

	/**
	 * Remote `dimension_statistic` transform: `[{ <dimension>, items:[{period,count}] }]`.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function dimension_statistic_remote( string $zone, string $dimension, string $period, int $limit, bool $is_visit ): array {
		$suffix = 'statistic-' . str_replace( '_', '-', $dimension );
		$groups = $this->platform->get_web_dimension( $zone, $suffix, $period, $limit, $is_visit );

		$result = array();
		foreach ( $groups as $group ) {
			$group    = is_array( $group ) ? $group : array();
			$items    = isset( $group['items'] ) && is_array( $group['items'] ) ? $group['items'] : array();
			$result[] = array(
				$dimension => (string) ( $group[ $dimension ] ?? '' ),
				'items'    => array_map( array( $this, 'sanitize_period_count' ), $items ),
			);
		}

		return $result;
	}

	/**
	 * Remote `map_country` transform: `[{ country, count, load_time }]`.
	 *
	 * @return array<int,array{country:string,count:int,load_time:float}>
	 */
	private function map_country_remote( string $zone, string $period, int $limit, bool $is_visit ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'country'   => (string) ( $row['country'] ?? '' ),
					'count'     => (int) ( $row['count'] ?? 0 ),
					'load_time' => (float) ( $row['load_time'] ?? 0 ),
				);
			},
			$this->platform->get_web_map_country( $zone, $period, $limit, $is_visit )
		);
	}

	/**
	 * Remote `unique_countries_and_ips` transform: `{ unique_countries, unique_ips }`.
	 *
	 * @return array{unique_countries:int,unique_ips:int}
	 */
	private function unique_countries_and_ips_remote( string $zone, string $period ): array {
		$resource = $this->platform->get_web_unique_countries_and_ips( $zone, $period );

		return array(
			'unique_countries' => (int) ( $resource['unique_countries'] ?? 0 ),
			'unique_ips'       => (int) ( $resource['unique_ips'] ?? 0 ),
		);
	}

	/**
	 * Remote `dimension_totals` transform: WebStatisticResponse with each group's
	 * rows shaped to `{ <key>, count, load_time }`.
	 *
	 * @return array<string,array<int,array<string,int|float|string>>>
	 */
	private function dimension_totals_remote( string $zone, string $period, int $limit, bool $is_visit ): array {
		$resource = $this->platform->get_web_dimension_totals( $zone, $period, $limit, $is_visit );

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
	 * Project a remote time-series row to the local `{period, count}` shape.
	 *
	 * @param mixed $row
	 * @return array{period:string,count:int}
	 */
	private function sanitize_period_count( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'period' => (string) ( $row['period'] ?? '' ),
			'count'  => (int) ( $row['count'] ?? 0 ),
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
