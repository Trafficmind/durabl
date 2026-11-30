<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\SecurityAnalyticsConnection;
use Durabl\Plugin\Repository\CustomRulesRepository;
use Durabl\Plugin\Repository\RateLimitsRepository;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\Repository\SecurityAnalyticsRepository;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\WindowComparison;

defined( 'ABSPATH' ) || exit;

class SecurityAnalyticsService {

	use ResolvesRemoteOrLocal;

	/** The events totals buckets, in answer order. */
	private const TOTALS_BUCKETS = array( 'blocked', 'challenged', 'allowed', 'requests' );

	/** A figure the local log cannot know. */
	private const UNKNOWN_TOTAL = array(
		'total'      => null,
		'prev_total' => null,
	);

	/**
	 * Full source enum accepted by the security/traffic endpoint.
	 * 'all' and 'system_type' are handled as special cases in traffic().
	 * All other values are the SecurityAnalyticsRepository::SOURCE_COLS keys.
	 *
	 * @return array<int,string>
	 */
	public static function valid_sources(): array {
		return array_merge( array( 'all', 'system_type' ), SecurityAnalyticsRepository::supported_sources() );
	}

	/**
	 * Source enum accepted by the security/events summary endpoint.
	 *
	 * @return array<int,string>
	 */
	public static function valid_event_summary_sources(): array {
		return SecurityAnalyticsRepository::supported_event_summary_sources();
	}

	/** @var SecurityAnalyticsRepository */
	private $repository;
	/** @var RequestLogsRepository */
	private $request_logs;
	/** @var CustomRulesRepository */
	private $custom_rules;
	/** @var RateLimitsRepository */
	private $rate_limits;
	/** @var SecurityAnalyticsConnection */
	private $platform;
	/** @var RemoteZoneService */
	private $remote;
	/** @var FirewallEventPresenter */
	private $presenter;

	public function __construct(
		SecurityAnalyticsRepository $repository,
		RequestLogsRepository $request_logs,
		CustomRulesRepository $custom_rules,
		RateLimitsRepository $rate_limits,
		SecurityAnalyticsConnection $platform,
		RemoteZoneService $remote,
		FirewallEventPresenter $presenter
	) {
		$this->repository   = $repository;
		$this->request_logs = $request_logs;
		$this->custom_rules = $custom_rules;
		$this->rate_limits  = $rate_limits;
		$this->platform     = $platform;
		$this->remote       = $remote;
		$this->presenter    = $presenter;
	}

	/**
	 * Security traffic overview or top-N source breakdown, zero-filled.
	 *
	 * 'all'         → [{period, total_block, total_pass}, …]
	 * 'system_type' → [{period, source_action, total, source}, …] per WAF system type
	 * <col>         → [{period, source_action, total, source}, …] per dimension top-N
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param string $source 'all', 'system_type', or one of the SOURCE_COLS keys.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function traffic( string $period, string $source ) {
		// Every source the plugin accepts ('all', 'system_type', and the SOURCE_COLS
		// columns) maps 1:1 to a panel source, so all of them proxy remote when bound.
		return $this->analytics_remote_or_local(
			'security:traffic',
			function ( string $zone ) use ( $period, $source ) {
				return $this->traffic_remote( $zone, $period, $source );
			},
			function () use ( $period, $source ) {
				return $this->traffic_local( $period, $source );
			}
		);
	}

	/**
	 * Local security-traffic implementation (see {@see self::traffic()} for shapes).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param string $source 'all', 'system_type', or one of the SOURCE_COLS keys.
	 * @return array<int, array<string, mixed>>
	 */
	private function traffic_local( string $period, string $source ): array {
		if ( 'all' === $source ) {
			$rows = $this->repository->traffic_overview( $period );
			return TimeSeriesHelper::fill_gaps(
				$rows,
				$period,
				static function ( string $iso ): array {
					return array(
						'period'      => $iso,
						'total_block' => 0,
						'total_pass'  => 0,
					);
				}
			);
		}

		$rows      = 'system_type' === $source
			? $this->repository->traffic_by_system_type( $period )
			: $this->repository->traffic_by_source( $source, $period );
		$by_action = array();
		foreach ( $rows as $row ) {
			$by_action[ $row['source_action'] ][] = $row;
		}

		$result = array();
		foreach ( $by_action as $action => $group ) {
			$zero   = static function ( string $iso ) use ( $action, $source ): array {
				return array(
					'period'        => $iso,
					'source_action' => $action,
					'total'         => 0,
					'source'        => $source,
				);
			};
			$result = array_merge( $result, TimeSeriesHelper::fill_gaps( $group, $period, $zero ) );
		}
		return $result;
	}

	/**
	 * Threats (blocked + challenged) grouped by WAF source type and time bucket, zero-filled.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<string,array{total:int,data:array<int,array{period:string,label:string,value:int}>}>|\WP_Error
	 */
	public function threats_by_type( string $period ) {
		return $this->analytics_remote_or_local(
			'security:threats-types',
			function ( string $zone ) use ( $period ) {
				return $this->threats_by_type_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->threats_by_type_local( $period );
			}
		);
	}

	/**
	 * Local threats-by-type implementation (see {@see self::threats_by_type()}).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<string,array{total:int,data:array<int,array{period:string,label:string,value:int}>}>
	 */
	private function threats_by_type_local( string $period ): array {
		$grouped = $this->repository->threats_by_type( $period );
		foreach ( $grouped as $label => &$entry ) {
			$entry['data'] = TimeSeriesHelper::fill_gaps(
				$entry['data'],
				$period,
				static function ( string $iso ) use ( $label ): array {
					return array(
						'period' => $iso,
						'label'  => $label,
						'value'  => 0,
					);
				}
			);
		}
		unset( $entry );
		return $grouped;
	}

	/**
	 * Threats (blocked + challenged) grouped by country for the given period.
	 * Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param int    $limit  Max rows to return. 0 (or omitted) means unlimited.
	 * @return array<int,array{label:string,percentage:float,value:int,total_users:int,total_requests:int}>|\WP_Error
	 */
	public function threats_by_country( string $period, int $limit = 0 ) {
		return $this->analytics_remote_or_local(
			'security:threats-by-country',
			function ( string $zone ) use ( $period, $limit ) {
				return $this->threats_by_country_remote( $zone, $period, $limit );
			},
			function () use ( $period, $limit ) {
				return $this->repository->threats_by_country( $period, $limit );
			}
		);
	}

	/**
	 * Threats (blocked + challenged) grouped by browser for the given period.
	 * Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param int    $limit  Max rows to return. 0 (or omitted) means unlimited.
	 * @return array<int,array{label:string,percentage:float,value:int}>|\WP_Error
	 */
	public function threats_by_browser( string $period, int $limit = 0 ) {
		return $this->analytics_remote_or_local(
			'security:threats-by-browser',
			function ( string $zone ) use ( $period, $limit ) {
				return $this->threats_by_browser_remote( $zone, $period, $limit );
			},
			function () use ( $period, $limit ) {
				return $this->repository->threats_by_browser( $period, $limit );
			}
		);
	}

	/**
	 * Top threat statistics for the given period (count, country, type, browser).
	 * Remote when the panel holds this caller's traffic, local otherwise.
	 *
	 * Each bucket's `data` series is gap-filled to the full period grid on the local
	 * path (see {@see self::top_threats_local()}); on the remote path the platform
	 * owns gap-filling and its series is returned as provided, so `data` may be sparse
	 * or empty. The frontend renders an empty series as a flat sparkline.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<string,array{label:string,total:int,last_month_total:int,prev_total:int|null,data:array<int,array{period:string,value:int}>}>|\WP_Error
	 */
	public function top_threats( string $period ) {
		return $this->analytics_remote_or_local(
			'security:threats-top',
			function ( string $zone ) use ( $period ) {
				return $this->top_threats_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->top_threats_local( $period );
			}
		);
	}

	/**
	 * Local top-threats implementation (see {@see self::top_threats()}): zero-fills
	 * each bucket's `data` series to the full period window. The `requests` bucket is
	 * left out while the log does not hold every request.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<string,array{label:string,total:int,last_month_total:int,prev_total:int|null,data:array<int,array{period:string,value:int}>}>
	 */
	private function top_threats_local( string $period ): array {
		$buckets = $this->repository->top_threats( $period );
		if ( ! LiveTrafficSettingsService::logs_all_traffic() ) {
			// Ordinary requests are not logged, so `requests` would understate traffic and
			// every share of it would read near 100%. An absent bucket is "unknown".
			unset( $buckets['requests'] );
		}
		foreach ( $buckets as &$bucket ) {
			$bucket['data'] = TimeSeriesHelper::fill_value_gaps( $bucket['data'] ?? array(), $period );
		}
		unset( $bucket );
		return $buckets;
	}

	/**
	 * OWASP anomaly-score distribution per interval, zero-filled.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<int,array{period:string,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>|\WP_Error
	 */
	public function attack_analytics( string $period ) {
		return $this->analytics_remote_or_local(
			'security:attack-analytics',
			function ( string $zone ) use ( $period ) {
				return $this->attack_analytics_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->attack_analytics_local( $period );
			}
		);
	}

	/**
	 * Local attack-analytics implementation (see {@see self::attack_analytics()}).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<int,array{period:string,clean:int,likely_clean:int,suspicious:int,likely_attack:int,confirmed_attack:int}>
	 */
	private function attack_analytics_local( string $period ): array {
		$rows = $this->repository->attack_analytics( $period );
		return TimeSeriesHelper::fill_gaps(
			$rows,
			$period,
			static function ( string $iso ): array {
				return array(
					'period'           => $iso,
					'clean'            => 0,
					'likely_clean'     => 0,
					'suspicious'       => 0,
					'likely_attack'    => 0,
					'confirmed_attack' => 0,
				);
			}
		);
	}

	/**
	 * Requests by the action applied to them: blocked, challenged, allowed and all
	 * requests, each `{total, prev_total}`.
	 *
	 * `prev_total` is set only for the periods the Events tab compares; both
	 * sources answer null for every other one, whatever the panel sent. Locally,
	 * while ordinary requests are not logged, `allowed` and `requests` are unknown
	 * (null) rather than understated.
	 *
	 * @param string $period One of the ANALYTICS_PERIODS values.
	 * @return array<string,array{total:int|null,prev_total:int|null}>|\WP_Error
	 */
	public function events_totals( string $period ) {
		$compared = WindowComparison::is_compared( $period );

		return $this->analytics_remote_or_local(
			'security:events-totals',
			function ( string $zone ) use ( $period, $compared ) {
				return self::sanitize_totals( $this->platform->get_security_events_totals( $zone, $period ), $compared );
			},
			function () use ( $period, $compared ) {
				$totals = $this->repository->events_totals( $period, $compared );
				if ( ! LiveTrafficSettingsService::logs_all_traffic() ) {
					// Ordinary requests are not logged, so neither figure is known.
					$totals['allowed']  = self::UNKNOWN_TOTAL;
					$totals['requests'] = self::UNKNOWN_TOTAL;
				}
				return $totals;
			}
		);
	}

	/**
	 * Exact current and previous calendar ranges for the scheduled firewall report.
	 * Unlike the Events page read, this also preserves the panel's `blocked_ips` total
	 * and validates the current-period blocked-request and blocked-IP integer lists.
	 *
	 * @return array<string,mixed>|\WP_Error|null
	 */
	public function firewall_report_totals( string $period, int $since, int $until ) {
		return $this->analytics_remote_or_local(
			'security:firewall-report-totals',
			function ( string $zone ) use ( $period, $since, $until ) {
				return self::sanitize_firewall_report_totals(
					$this->platform->get_security_events_totals_for_period(
						$zone,
						$period,
						gmdate( 'Y-m-d\TH:i:s\Z', $since ),
						gmdate( 'Y-m-d\TH:i:s\Z', $until )
					)
				);
			},
			static function () {
				return null;
			}
		);
	}

	/**
	 * Project the panel's totals to the local shape: the four known buckets only,
	 * non-negative integers. A missing bucket or a non-numeric total is unknown
	 * (null, no comparison), never a zero: a zero would claim nothing was blocked.
	 *
	 * @param mixed $payload
	 * @return array<string,array{total:int|null,prev_total:int|null}>
	 */
	private static function sanitize_totals( $payload, bool $compared ): array {
		$payload = is_array( $payload ) ? $payload : array();

		$totals = array();
		foreach ( self::TOTALS_BUCKETS as $bucket ) {
			$row      = is_array( $payload[ $bucket ] ?? null ) ? $payload[ $bucket ] : array();
			$total    = $row['total'] ?? null;
			$previous = $row['prev_total'] ?? null;

			if ( ! is_numeric( $total ) ) {
				$totals[ $bucket ] = self::UNKNOWN_TOTAL;
				continue;
			}

			$totals[ $bucket ] = array(
				'total'      => max( 0, (int) $total ),
				'prev_total' => $compared && is_numeric( $previous ) ? max( 0, (int) $previous ) : null,
			);
		}

		return $totals;
	}

	/**
	 * Add the distinct auto-blocked addresses and the current-period series to an
	 * exact-range report's totals. An absent or malformed series stays `null`; the
	 * caller treats that as an unreadable source rather than an empty graph.
	 *
	 * @param mixed $payload
	 * @return array<string,mixed>
	 */
	private static function sanitize_firewall_report_totals( $payload ): array {
		$totals   = self::sanitize_totals( $payload, true );
		$row      = is_array( $payload ) && is_array( $payload['blocked_ips'] ?? null ) ? $payload['blocked_ips'] : array();
		$total    = $row['total'] ?? null;
		$previous = $row['prev_total'] ?? null;

		$totals['blocked_ips'] = is_numeric( $total )
			? array(
				'total'      => max( 0, (int) $total ),
				'prev_total' => is_numeric( $previous ) ? max( 0, (int) $previous ) : null,
			)
			: self::UNKNOWN_TOTAL;

		$totals['blocked_requests_series'] = self::sanitize_non_negative_integer_series( is_array( $payload ) ? ( $payload['blocked_requests_series'] ?? null ) : null );
		$totals['blocked_ips_series']      = self::sanitize_non_negative_integer_series( is_array( $payload ) ? ( $payload['blocked_ips_series'] ?? null ) : null );

		return $totals;
	}

	/**
	 * A list of non-negative integers, or null when the value is not one.
	 *
	 * @param mixed $series
	 * @return array<int,int>|null
	 */
	private static function sanitize_non_negative_integer_series( $series ): ?array {
		if ( ! is_array( $series ) || array_values( $series ) !== $series ) {
			return null;
		}

		$result = array();
		foreach ( $series as $value ) {
			if ( ! is_numeric( $value ) ) {
				return null;
			}
			$integer = (int) $value;
			if ( $integer < 0 || (float) $integer !== (float) $value ) {
				return null;
			}
			$result[] = $integer;
		}

		return $result;
	}

	/**
	 * Block and challenge counts per time interval, zero-filled.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<int,array{period:string,block:int,challenge:int}>|\WP_Error
	 */
	public function events_by_action( string $period ) {
		return $this->analytics_remote_or_local(
			'security:events-by-action',
			function ( string $zone ) use ( $period ) {
				return $this->events_by_action_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->events_by_action_local( $period );
			}
		);
	}

	/**
	 * Local events-by-action implementation (see {@see self::events_by_action()}).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<int,array{period:string,block:int,challenge:int}>
	 */
	private function events_by_action_local( string $period ): array {
		$rows = $this->repository->events_by_action( $period );
		return TimeSeriesHelper::fill_gaps(
			$rows,
			$period,
			static function ( string $iso ): array {
				return array(
					'period'    => $iso,
					'block'     => 0,
					'challenge' => 0,
				);
			}
		);
	}

	/**
	 * Flat totals by normalized WAF verdict.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @return array<int,array{field:string,total:int}>|\WP_Error
	 */
	public function events_by_service( string $period ) {
		return $this->analytics_remote_or_local(
			'security:events-by-service',
			function ( string $zone ) use ( $period ) {
				return $this->events_by_service_remote( $zone, $period );
			},
			function () use ( $period ) {
				return $this->repository->events_by_service( $period );
			}
		);
	}

	/**
	 * Top-5 events summary by selected dimension, zero-filled per source_action.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param string $source One of valid_event_summary_sources().
	 * @return array<int,array{period:string,source_action:string,total:int,source:string}>|\WP_Error
	 */
	public function events_summary( string $period, string $source ) {
		return $this->analytics_remote_or_local(
			'security:events-summary',
			function ( string $zone ) use ( $period, $source ) {
				return $this->zero_fill_summary( $this->events_summary_remote( $zone, $period, $source ), $period, $source );
			},
			function () use ( $source, $period ) {
				return $this->zero_fill_summary( $this->repository->events_summary( $source, $period ), $period, $source );
			}
		);
	}

	/**
	 * Group summary rows by source_action and zero-fill each series across the
	 * period's interval grid. Shared by the local and remote summary paths so
	 * both render on the same time axis as the by-action / attack series.
	 *
	 * @param array<int,array{period:string,source_action:string,total:int,source:string}> $rows
	 * @return array<int,array{period:string,source_action:string,total:int,source:string}>
	 */
	private function zero_fill_summary( array $rows, string $period, string $source ): array {
		$by_action = array();
		foreach ( $rows as $row ) {
			$by_action[ $row['source_action'] ][] = $row;
		}

		$result = array();
		foreach ( $by_action as $action => $group ) {
			$zero   = static function ( string $iso ) use ( $action, $source ): array {
				return array(
					'period'        => $iso,
					'source_action' => (string) $action,
					'total'         => 0,
					'source'        => $source,
				);
			};
			$result = array_merge( $result, TimeSeriesHelper::fill_gaps( $group, $period, $zero ) );
		}

		return $result;
	}

	/**
	 * Multi-dimension top-N source breakdown for WAF events.
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param int    $top    Number of top values to include per dimension. Defaults to 15
	 *                       so the frontend "5 / 10 / 15 items" selector (client-side slice)
	 *                       always has enough rows to satisfy its largest option.
	 * @return array<int,array{key:string,value:string,total:int}>|\WP_Error
	 */
	public function events_by_source( string $period, int $top = 15 ) {
		return $this->analytics_remote_or_local(
			'security:events-by-source',
			function ( string $zone ) use ( $period ) {
				return $this->events_by_source_remote( $zone, $period );
			},
			function () use ( $period, $top ) {
				return $this->events_by_source_local( $period, $top );
			}
		);
	}

	/**
	 * Source breakdown over the scheduled firewall report's exact calendar range.
	 * Unlike the Events page read, this preserves a country row's optional unique IP count.
	 *
	 * @return array<int,array{key:string,value:string,total:int,unique_ips?:int}>|\WP_Error|null
	 */
	public function firewall_report_sources( string $period, int $since, int $until ) {
		return $this->analytics_remote_or_local(
			'security:firewall-report-sources',
			function ( string $zone ) use ( $period, $since, $until ) {
				return array_map(
					array( self::class, 'sanitize_firewall_report_source' ),
					$this->platform->get_security_events_by_source_for_period(
						$zone,
						$period,
						gmdate( 'Y-m-d\TH:i:s\Z', $since ),
						gmdate( 'Y-m-d\TH:i:s\Z', $until )
					)
				);
			},
			static function () {
				return null;
			}
		);
	}

	/**
	 * Local multi-dimension top-N source breakdown (see {@see self::events_by_source()}).
	 *
	 * @param string $period One of '30m', '6h', '12h', '24h', '7d'.
	 * @param int    $top    Number of top values to include per dimension.
	 * @return array<int,array{key:string,value:string,total:int}>
	 */
	private function events_by_source_local( string $period, int $top = 15 ): array {
		$result = array();

		foreach ( SecurityAnalyticsRepository::supported_event_source_keys() as $key ) {
			if ( 'custom_rules' === $key || 'rate_limits' === $key ) {
				continue;
			}

			$rows = 'rule_action' === $key
				? $this->repository->events_source_rule_action( $period, $top )
				: $this->repository->events_source_dimension( $key, $period, $top );

			foreach ( $rows as $row ) {
				$result[] = array(
					'key'   => $key,
					'value' => (string) $row['label'],
					'total' => (int) $row['total'],
				);
			}
		}

		$result = array_merge(
			$result,
			$this->rule_source_rows( 'custom_rules', FirewallEventPresenter::CUSTOM_RULE_TYPES, $period, $top ),
			$this->rule_source_rows( 'rate_limits', FirewallEventPresenter::RATE_LIMIT_TYPES, $period, $top )
		);

		return $result;
	}

	/**
	 * Paginated sampled WAF event logs.
	 *
	 * @param array<string,mixed> $filters Filter values from the controller.
	 * @return array{data:array<int,array<string,mixed>>,total:int,pages:int,page:int,per_page:int}|\WP_Error
	 */
	public function events( array $filters, int $page, int $per_page ) {
		return $this->analytics_remote_or_local(
			'security:events-sampled',
			function ( string $zone ) use ( $filters, $page, $per_page ) {
				return $this->events_remote( $zone, $filters, $page, $per_page );
			},
			function () use ( $filters, $page, $per_page ) {
				return $this->events_local( $filters, $page, $per_page );
			}
		);
	}

	/**
	 * Local sampled WAF event logs from `request_logs` (see {@see self::events()}).
	 *
	 * @param array<string,mixed> $filters
	 * @return array{data:array<int,array<string,mixed>>,total:int,pages:int,page:int,per_page:int}
	 */
	private function events_local( array $filters, int $page, int $per_page ): array {
		$filters['security_only'] = true;

		$result = $this->request_logs->find_all( $filters, $page, $per_page );
		$data   = $this->presenter->present_events( $result['data'] );

		return array(
			'data'     => $data,
			'total'    => $result['total'],
			'pages'    => (int) ceil( $result['total'] / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Build one rule-backed source breakdown and resolve ids to display labels.
	 *
	 * @param string[] $system_types
	 * @return array<int,array{key:string,value:string,total:int}>
	 */
	private function rule_source_rows( string $key, array $system_types, string $period, int $top ): array {
		$rows  = $this->repository->events_source_by_rule( $system_types, $period, $top );
		$ids   = array_column( $rows, 'rule_id' );
		$names = 'custom_rules' === $key
			? $this->custom_rules->names_by_ids( $ids )
			: $this->rate_limits->names_by_ids( $ids );

		return array_map(
			function ( array $row ) use ( $key, $names ): array {
				$id = strtolower( (string) $row['rule_id'] );
				return array(
					'key'   => $key,
					'value' => $names[ $id ] ?? FirewallEventPresenter::deleted_rule_label( $id ),
					'total' => (int) $row['total'],
				);
			},
			$rows
		);
	}

	// ── Remote mode (platform proxy) ──────────────────────────────────────────
	//
	// Every read method proxies the platform when it holds this caller's traffic —
	// a proxied host, or a Network Admin call about the whole zone (via
	// analytics_remote_or_local()) — shaping the panel payload to the local wire
	// contract; a failure is returned as a WP_Error. On a host the edge does not
	// serve the local WAF is the one filtering requests, so the local rows are the
	// only record of what it did. traffic() proxies for every source: 'all'
	// hits the panel's overview, and 'system_type' / the SOURCE_COLS columns all map
	// to panel sources that return the same {period, source_action, total, source}
	// summary rows.

	/**
	 * Remote `threats_by_type` transform: `{ <label>: {total, data:[{period,label,value}]} }`.
	 *
	 * @return array<string, array{total:int, data:array<int, array{period:string, label:string, value:int}>}>
	 */
	private function threats_by_type_remote( string $zone, string $period ): array {
		$map    = $this->platform->get_security_threats_types( $zone, $period );
		$result = array();

		foreach ( $map as $label => $entry ) {
			$entry = is_array( $entry ) ? $entry : array();
			$data  = isset( $entry['data'] ) && is_array( $entry['data'] ) ? $entry['data'] : array();

			$result[ (string) $label ] = array(
				'total' => (int) ( $entry['total'] ?? 0 ),
				'data'  => array_map(
					static function ( $row ): array {
						$row = is_array( $row ) ? $row : array();

						return array(
							'period' => (string) ( $row['period'] ?? '' ),
							'label'  => (string) ( $row['label'] ?? '' ),
							'value'  => (int) ( $row['value'] ?? 0 ),
						);
					},
					$data
				),
			);
		}

		return $result;
	}

	/**
	 * Remote `traffic` transform. `source=all` → `[{period, total_block, total_pass}]`;
	 * any other source → `[{period, source_action, total, source}]`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function traffic_remote( string $zone, string $period, string $source ): array {
		$rows = $this->platform->get_security_traffic( $zone, $period, $source );

		if ( 'all' === $source ) {
			return array_map(
				static function ( $row ): array {
					$row = is_array( $row ) ? $row : array();

					return array(
						'period'      => (string) ( $row['period'] ?? '' ),
						'total_block' => (int) ( $row['total_block'] ?? 0 ),
						'total_pass'  => (int) ( $row['total_pass'] ?? 0 ),
					);
				},
				$rows
			);
		}

		return array_map(
			static function ( $row ) use ( $source ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'period'        => (string) ( $row['period'] ?? '' ),
					'source_action' => (string) ( $row['source_action'] ?? '' ),
					'total'         => (int) ( $row['total'] ?? 0 ),
					'source'        => $source,
				);
			},
			$rows
		);
	}

	/**
	 * Remote `attack_analytics` transform:
	 * `[{period, clean, likely_clean, suspicious, likely_attack, confirmed_attack}]`.
	 *
	 * @return array<int, array{period:string, clean:int, likely_clean:int, suspicious:int, likely_attack:int, confirmed_attack:int}>
	 */
	private function attack_analytics_remote( string $zone, string $period ): array {
		return array_map(
			array( $this, 'sanitize_attack' ),
			$this->platform->get_security_attack_analytics( $zone, $period )
		);
	}

	/**
	 * Remote `events_by_action` transform: `[{period, block, challenge}]`.
	 *
	 * @return array<int, array{period:string, block:int, challenge:int}>
	 */
	private function events_by_action_remote( string $zone, string $period ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'period'    => (string) ( $row['period'] ?? '' ),
					'block'     => (int) ( $row['block'] ?? 0 ),
					'challenge' => (int) ( $row['challenge'] ?? 0 ),
				);
			},
			$this->platform->get_security_events_by_action( $zone, $period )
		);
	}

	/**
	 * Remote `events_by_service` transform: `[{field, total}]`.
	 *
	 * @return array<int, array{field:string, total:int}>
	 */
	private function events_by_service_remote( string $zone, string $period ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'field' => (string) ( $row['field'] ?? '' ),
					'total' => (int) ( $row['total'] ?? 0 ),
				);
			},
			$this->platform->get_security_events_by_service( $zone, $period )
		);
	}

	/**
	 * Remote `events_by_source` transform: `[{key, value, total}]`. The panel
	 * already returns the per-dimension top-N rows, so no slicing is applied —
	 * the frontend slices to its 5 / 10 / 15 selector client-side.
	 *
	 * @return array<int, array{key:string, value:string, total:int}>
	 */
	private function events_by_source_remote( string $zone, string $period ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'key'   => (string) ( $row['key'] ?? '' ),
					'value' => (string) ( $row['value'] ?? '' ),
					'total' => (int) ( $row['total'] ?? 0 ),
				);
			},
			$this->platform->get_security_events_by_source( $zone, $period )
		);
	}

	/**
	 * Project one exact-range source row, retaining the optional distinct IP count.
	 *
	 * @param mixed $row
	 * @return array{key:string,value:string,total:int,unique_ips?:int}
	 */
	private static function sanitize_firewall_report_source( $row ): array {
		$row    = is_array( $row ) ? $row : array();
		$result = array(
			'key'   => (string) ( $row['key'] ?? '' ),
			'value' => (string) ( $row['value'] ?? '' ),
			'total' => max( 0, (int) ( $row['total'] ?? 0 ) ),
		);
		if ( is_numeric( $row['unique_ips'] ?? null ) ) {
			$result['unique_ips'] = max( 0, (int) $row['unique_ips'] );
		}

		return $result;
	}

	/**
	 * Remote `events_summary` row projection: `[{period, source_action, total, source}]`.
	 * Zero-filling is applied by {@see self::zero_fill_summary()} on top.
	 *
	 * @return array<int, array{period:string, source_action:string, total:int, source:string}>
	 */
	private function events_summary_remote( string $zone, string $period, string $source ): array {
		return array_map(
			static function ( $row ) use ( $source ): array {
				$row = is_array( $row ) ? $row : array();

				return array(
					'period'        => (string) ( $row['period'] ?? '' ),
					'source_action' => (string) ( $row['source_action'] ?? '' ),
					'total'         => (int) ( $row['total'] ?? 0 ),
					'source'        => $source,
				);
			},
			$this->platform->get_security_events_summary( $zone, $period, $source )
		);
	}

	/**
	 * Remote sampled WAF event logs. Maps the controller's local filter keys to
	 * the panel query params (`system_type`→`service`, `since`→`dateFrom`,
	 * `until`→`dateTo`) and projects each panel row to the same shape the local
	 * presenter emits, so both modes render identically.
	 *
	 * @param array<string,mixed> $filters
	 * @return array{data:array<int,array<string,mixed>>,total:int,pages:int,page:int,per_page:int}
	 */
	private function events_remote( string $zone, array $filters, int $page, int $per_page ): array {
		$result = $this->platform->get_security_events_sampled(
			$zone,
			array(
				'ip'            => (string) ( $filters['ip'] ?? '' ),
				'country'       => (string) ( $filters['country'] ?? '' ),
				'service'       => (string) ( $filters['system_type'] ?? '' ),
				'action'        => (string) ( $filters['action'] ?? '' ),
				'owasp_rule_id' => $filters['owasp_rule_id'] ?? '',
				// The panel parses dateFrom/dateTo as RFC3339; the WP filters
				// arrive as UTC 'Y-m-d H:i:s', so convert before sending or the
				// remote call 400s.
				'dateFrom'      => FirewallEventPresenter::utc_iso_datetime( (string) ( $filters['since'] ?? '' ) ),
				'dateTo'        => FirewallEventPresenter::utc_iso_datetime( (string) ( $filters['until'] ?? '' ) ),
			),
			$page,
			$per_page
		);

		$total = (int) ( $result['totalCount'] ?? 0 );

		return array(
			'data'     => array_map( array( self::class, 'sanitize_event_row' ), $result['data'] ?? array() ),
			'total'    => $total,
			'pages'    => (int) ceil( $total / max( 1, $per_page ) ),
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Project one remote sampled-log row to the exact field set the local
	 * presenter emits ({@see FirewallEventPresenter::present_events()}), dropping the panel's
	 * extra columns the WAF Events UI does not consume.
	 *
	 * @param mixed $row
	 * @return array<string,mixed>
	 */
	private static function sanitize_event_row( $row ): array {
		$row = is_array( $row ) ? $row : array();

		$ids = is_array( $row['coraza_matched_rule_ids'] ?? null )
			? array_values(
				array_map(
					static function ( $id ): int {
						return (int) $id;
					},
					$row['coraza_matched_rule_ids']
				)
			)
			: array();

		return array(
			'request_id'              => (string) ( $row['request_id'] ?? '' ),
			'time'                    => (string) ( $row['time'] ?? '' ),
			'system_type'             => (string) ( $row['system_type'] ?? '' ),
			'remote_addr'             => (string) ( $row['remote_addr'] ?? '' ),
			'country'                 => (string) ( $row['country'] ?? '' ),
			'request_method'          => (string) ( $row['request_method'] ?? '' ),
			'server_protocol'         => (string) ( $row['server_protocol'] ?? '' ),
			'host'                    => (string) ( $row['host'] ?? '' ),
			'uri'                     => (string) ( $row['uri'] ?? '' ),
			'query_string'            => (string) ( $row['query_string'] ?? '' ),
			'user_agent'              => (string) ( $row['user_agent'] ?? '' ),
			'referer'                 => (string) ( $row['referer'] ?? '' ),
			'rule_name'               => (string) ( $row['rule_name'] ?? '' ),
			'matched_rules'           => (string) ( $row['matched_rules'] ?? '' ),
			'coraza_matched_rule_ids' => $ids,
			'coraza_details'          => (string) ( $row['coraza_details'] ?? '' ),
		);
	}

	/**
	 * Project a remote attack-analytics row to the local shape.
	 *
	 * @param mixed $row
	 * @return array{period:string, clean:int, likely_clean:int, suspicious:int, likely_attack:int, confirmed_attack:int}
	 */
	private function sanitize_attack( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'period'           => (string) ( $row['period'] ?? '' ),
			'clean'            => (int) ( $row['clean'] ?? 0 ),
			'likely_clean'     => (int) ( $row['likely_clean'] ?? 0 ),
			'suspicious'       => (int) ( $row['suspicious'] ?? 0 ),
			'likely_attack'    => (int) ( $row['likely_attack'] ?? 0 ),
			'confirmed_attack' => (int) ( $row['confirmed_attack'] ?? 0 ),
		);
	}

	/**
	 * Remote `threats_by_country` transform: `[{label, percentage, value, total_users, total_requests}]`.
	 *
	 * @return array<int, array{label: string, percentage: float, value: int, total_users: int, total_requests: int}>
	 */
	private function threats_by_country_remote( string $zone, string $period, int $limit = 0 ): array {
		return array_map(
			array( $this, 'sanitize_country' ),
			$this->platform->get_security_threats_by_country( $zone, $period, $limit )
		);
	}

	/**
	 * Remote `threats_by_browser` transform: `[{label, percentage, value}]`.
	 *
	 * @return array<int, array{label: string, percentage: float, value: int}>
	 */
	private function threats_by_browser_remote( string $zone, string $period, int $limit = 0 ): array {
		return array_map(
			array( $this, 'sanitize_browser' ),
			$this->platform->get_security_threats_by_browser( $zone, $period, $limit )
		);
	}

	/**
	 * Remote `top_threats` transform: `{ <bucket>: {label, total, last_month_total, prev_total, data} }`
	 * keyed by count / country / type / browser. `prev_total` is forced to null where the
	 * period is not compared, whatever the panel sent.
	 *
	 * @return array<string, array{label: string, total: int, last_month_total: int, prev_total: int|null, data: array<int, array{period: string, value: int}>}>
	 */
	private function top_threats_remote( string $zone, string $period ): array {
		$map = $this->platform->get_security_threats_top( $zone, $period );

		$compared = WindowComparison::is_compared( $period );
		$result   = array();
		foreach ( $map as $bucket => $row ) {
			$result[ (string) $bucket ] = $this->sanitize_top( $row, $compared );
		}

		return $result;
	}

	/**
	 * Project a remote threats-by-country row to the local shape.
	 *
	 * @param mixed $row
	 * @return array{label: string, percentage: float, value: int, total_users: int, total_requests: int}
	 */
	private function sanitize_country( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'label'          => (string) ( $row['label'] ?? '' ),
			'percentage'     => (float) ( $row['percentage'] ?? 0 ),
			'value'          => (int) ( $row['value'] ?? 0 ),
			'total_users'    => (int) ( $row['total_users'] ?? 0 ),
			'total_requests' => (int) ( $row['total_requests'] ?? 0 ),
		);
	}

	/**
	 * Project a remote threats-by-browser row to the local shape.
	 *
	 * @param mixed $row
	 * @return array{label: string, percentage: float, value: int}
	 */
	private function sanitize_browser( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'label'      => (string) ( $row['label'] ?? '' ),
			'percentage' => (float) ( $row['percentage'] ?? 0 ),
			'value'      => (int) ( $row['value'] ?? 0 ),
		);
	}

	/**
	 * Project a remote top-threats bucket to the local shape.
	 *
	 * @param mixed $row
	 * @param bool  $compared Whether the period carries the previous window.
	 * @return array{label: string, total: int, last_month_total: int, prev_total: int|null, data: array<int, array{period: string, value: int}>}
	 */
	private function sanitize_top( $row, bool $compared ): array {
		$row      = is_array( $row ) ? $row : array();
		$data     = isset( $row['data'] ) && is_array( $row['data'] ) ? $row['data'] : array();
		$previous = $row['prev_total'] ?? null;

		return array(
			'label'            => (string) ( $row['label'] ?? '' ),
			'total'            => (int) ( $row['total'] ?? 0 ),
			'last_month_total' => (int) ( $row['last_month_total'] ?? 0 ),
			'prev_total'       => $compared && is_numeric( $previous ) ? max( 0, (int) $previous ) : null,
			'data'             => array_map(
				static function ( $entry ): array {
					return array(
						'period' => (string) ( is_array( $entry ) ? ( $entry['period'] ?? '' ) : '' ),
						'value'  => (int) ( is_array( $entry ) ? ( $entry['value'] ?? 0 ) : 0 ),
					);
				},
				$data
			),
		);
	}
}
