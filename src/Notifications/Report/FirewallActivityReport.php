<?php

namespace Durabl\Plugin\Notifications\Report;

use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Repository\AccessRulesRepository;
use Durabl\Plugin\Repository\LoginAttemptsRepository;
use Durabl\Plugin\Repository\Query\TrafficAggregateQueries;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\FirewallEventPresenter;
use Durabl\Plugin\Service\LoginAttemptsService;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Service\SecurityAnalyticsService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;
use Durabl\Plugin\Tools\Analytics\AnalyticsTier;
use Durabl\Plugin\Tools\Analytics\TrafficDimensions;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * The firewall activity report of the `report.firewall` event: what the firewall and the
 * sign-in protection blocked in the period. {@see self::summary()} builds the figures in the
 * event's own contract ({@see \Durabl\Plugin\Notifications\Events\EventCatalogue::data_contract()}:
 * typed fields, spec D2, so the panel's copy can say the same), {@see self::facts()} reads an
 * event's data and {@see self::template()} words it.
 *
 * Where each figure comes from (spec D9: the source of the Web Firewall page the email leads to):
 *  - **Blocked requests** — locally the hourly traffic aggregates for a daily report and
 *    the daily aggregates for a weekly/monthly one, over every blog of the network and the
 *    exact current and previous calendar ranges. **Blocked IPs** are the distinct addresses
 *    auto-banned in each range, including bans that later expired or were deleted. Local
 *    blocked requests and both sources' blocked IPs carry ordered current-period series:
 *    hourly points for a day and UTC-daily points for each actual day of a week/month.
 *    **Behind the edge** ({@see RemoteZoneService::reports_from_edge()}) the comparisons
 *    and blocked-request and blocked-IP series come from the panel's analytics over those same exact ranges.
 *  - **The tables of blocked requests** — locally the request log, which holds only as many
 *    rows as its size limit keeps, so a note says when it does not reach back over the whole
 *    period. At the edge the panel supplies the same exact current range. Both rule tables
 *    are counted from the latest sampled blocks.
 *  - **Failed sign-ins** — this network's sign-in history, bounded to 30 days and 100,000
 *    rows per network; always local, over the same exact current and previous calendar ranges,
 *    with the same hourly/daily current-period series as the other cards. Older monthly buckets
 *    can therefore be absent from storage; their points are zero-filled from the retained rows.
 *
 * No pending updates (spec D8), and no request text: a blocked request is its rule, its
 * address and its path. A name typed at a failed sign-in is no text either: it can be a password
 * or an email address put in the wrong field, so only the names of accounts are listed, and the
 * attempts under any other name are one number. Nothing is sent for a period with nothing blocked and no failed
 * sign-in; a source that cannot be read throws, so the period is tried again.
 */
class FirewallActivityReport {

	/** Rows per table. */
	private const TOP = 5;

	/**
	 * Addresses read for the top blocked addresses: more than are shown, since addresses that
	 * read the same once "Anonymize IP" shortens them become one row.
	 */
	private const IP_CANDIDATES = 20;

	/** Names read from the sign-in history to find the accounts among them. */
	private const NAMES_SCANNED = 50;

	/** Blocked requests read for the rule table and the recent requests. */
	private const SAMPLE = 2000;

	/** The panel's page of sampled blocked requests (its route's maximum). */
	private const EDGE_SAMPLE = 100;

	/** @var RequestLogsRepository */
	private $logs;

	/** @var AccessRulesRepository */
	private $access_rules;

	/** @var LoginAttemptsRepository */
	private $attempts;

	/** @var FirewallEventPresenter */
	private $presenter;

	/** @var SecurityAnalyticsService */
	private $security;

	public function __construct( RequestLogsRepository $logs, AccessRulesRepository $access_rules, LoginAttemptsRepository $attempts, FirewallEventPresenter $presenter, SecurityAnalyticsService $security ) {
		$this->logs         = $logs;
		$this->access_rules = $access_rules;
		$this->attempts     = $attempts;
		$this->presenter    = $presenter;
		$this->security     = $security;
	}

	/**
	 * The facts of the document: the event's data, which is the contract itself.
	 *
	 * @param array<string,mixed> $data
	 * @return array<string,mixed>
	 */
	public static function facts( array $data ): array {
		return $data;
	}

	/**
	 * The figures of the current period `[$since, $until)` and previous calendar period
	 * `[$previous_since, $previous_until)` in the event contract, or null when there
	 * is nothing to report. A figure whose source no longer holds both periods at `$now`
	 * carries no `previous` ({@see ReportRetention}).
	 *
	 * @param int      $since          Start of the period (Unix time, inclusive).
	 * @param int      $until          End of the period (Unix time, exclusive).
	 * @param int      $previous_since Start of the previous calendar period.
	 * @param int      $previous_until End of the previous calendar period.
	 * @param int|null $now            The time of the read; null is the current time.
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When a required report source cannot be read.
	 */
	public function summary( int $since, int $until, int $previous_since, int $previous_until, ?int $now = null ): ?array {
		$now = null === $now ? time() : $now;
		if ( $this->from_edge() ) {
			return $this->edge_summary( self::panel_period( $until - $since ), $since, $until, $previous_since, $previous_until, $now );
		}

		$resolution              = ReportSeries::resolution( $since, $until );
		$blocked                 = (int) array_sum(
			TrafficAggregateQueries::dimension_label_sums_between(
				TrafficDimensions::DIM_SYSTEM_TYPE,
				RequestLogType::SYSTEM_TYPES_BLOCK,
				$resolution,
				$since,
				$until,
				'requests',
				true
			)
		);
		$blocked_requests_series = ReportSeries::blocked_requests( $since, $until );
		$blocked_ips             = $this->access_rules->count_auto_blocked_ips_between( ReportFacts::mysql( $since ), ReportFacts::mysql( $until ) );
		$blocked_ips_series      = $this->local_blocked_ips_series( $since, $until );
		$failed                  = $this->attempts->count_failed_between( ReportFacts::mysql( $since ), ReportFacts::mysql( $until ) );
		$failed_sign_ins_series  = ReportSeries::fill(
			$this->attempts->failed_counts_between( ReportSeries::grouping( $since, $until ), ReportFacts::mysql( $since ), ReportFacts::mysql( $until ) ),
			$since,
			$until
		);
		if ( null === $blocked_requests_series || null === $blocked_ips || null === $blocked_ips_series || null === $failed || null === $failed_sign_ins_series ) {
			// "Could not read" is not "nothing happened": the sender retries the period.
			throw new \RuntimeException( 'The firewall report figures could not be read.' );
		}

		if ( 0 === $blocked && 0 === $failed ) {
			return null;
		}

		$prev_blocked = ReportRetention::compares( $since, $previous_since, AnalyticsTier::retention_seconds( AnalyticsTier::KIND_DIMENSIONS, $resolution ), $now )
			? (int) array_sum(
				TrafficAggregateQueries::dimension_label_sums_between(
					TrafficDimensions::DIM_SYSTEM_TYPE,
					RequestLogType::SYSTEM_TYPES_BLOCK,
					$resolution,
					$previous_since,
					$previous_until,
					'requests',
					true
				)
			)
			: null;
		// Auto-bans are counted from `access_rules` by creation time, kept without a time limit.
		$prev_ips    = $this->access_rules->count_auto_blocked_ips_between( ReportFacts::mysql( $previous_since ), ReportFacts::mysql( $previous_until ) );
		$prev_failed = $this->previous_failed( $since, $previous_since, $previous_until, $now );

		$top_countries = TrafficAggregateQueries::blocked_countries_between( $resolution, $since, $until, self::TOP, true );
		$top_ips       = TrafficAggregateQueries::blocked_ips_between( $resolution, $since, $until, self::IP_CANDIDATES, true );
		if ( null === $top_countries || null === $top_ips ) {
			throw new \RuntimeException( 'The firewall report figures could not be read.' );
		}

		$oldest = (string) $this->logs->oldest_report_row();
		$oldest = '' === $oldest ? 0 : ReportFormat::utc_timestamp( $oldest );

		$sample = (array) $this->logs->find_blocked( $since, $until, self::SAMPLE );
		$events = array() === $sample ? array() : $this->presenter->present_events( $sample );

		$recent = array();
		foreach ( array_slice( $sample, 0, self::TOP, true ) as $index => $row ) {
			$recent[] = SecurityReportRows::blocked_request( $row, $events[ $index ] ?? array() );
		}

		$names   = $this->failed_names( $since, $until, $failed );
		$figures = array(
			'blocked_requests'        => ReportFacts::wire_comparison( $blocked, $prev_blocked ),
			'blocked_requests_series' => $blocked_requests_series,
			'blocked_ips'             => ReportFacts::wire_comparison( $blocked_ips, $prev_ips ),
			'blocked_ips_series'      => $blocked_ips_series,
			'failed_sign_ins'         => ReportFacts::wire_comparison( $failed, $prev_failed ),
			'failed_sign_ins_series'  => $failed_sign_ins_series,
			'top_ips'                 => self::top_ips(
				array_map(
					static function ( array $row ): array {
						return array(
							'ip'      => $row['ip'],
							'country' => $row['country'],
							'network' => ReportFormat::network( $row['ip'] ),
							'blocks'  => $row['blocks'],
						);
					},
					$top_ips
				)
			),
			'top_countries'           => array_map(
				static function ( array $row ): array {
					return array_filter(
						array(
							'country' => strtoupper( $row['country'] ),
							'ips'     => $row['ips'],
							'blocks'  => $row['blocks'],
						),
						array( self::class, 'present' )
					);
				},
				$top_countries
			),
			'top_rules'               => self::top_rules( $events ),
			'failed_by_username'      => $names['accounts'],
			'other_failed_attempts'   => $names['other'],
			'recent_blocked'          => $recent,
		);
		if ( $oldest > $since ) {
			$figures['log_starts_at'] = ReportFacts::mysql( $oldest );
		}
		if ( count( $sample ) >= self::SAMPLE ) {
			$figures['rules_sample'] = self::SAMPLE;
		}

		return $figures;
	}

	/**
	 * Failed sign-ins of the previous period, or null when the report period or the previous period
	 * starts before the sign-in history the site keeps ({@see LoginAttemptsService::MAX_AGE_DAYS},
	 * {@see ReportRetention}): a purged range reads too low.
	 */
	private function previous_failed( int $since, int $previous_since, int $previous_until, int $now ): ?int {
		if ( ! ReportRetention::compares( $since, $previous_since, LoginAttemptsService::MAX_AGE_DAYS * DAY_IN_SECONDS, $now ) ) {
			return null;
		}

		return $this->attempts->count_failed_between( ReportFacts::mysql( $previous_since ), ReportFacts::mysql( $previous_until ) );
	}

	/**
	 * Distinct auto-banned addresses in each hourly bucket of a day or daily bucket
	 * of a week/month, zero-filled in ascending order. `null` means unreadable.
	 *
	 * @return array<int,int>|null
	 */
	private function local_blocked_ips_series( int $since, int $until ): ?array {
		return ReportSeries::fill(
			$this->access_rules->auto_blocked_ip_counts_between(
				ReportSeries::grouping( $since, $until ),
				ReportFacts::mysql( $since ),
				ReportFacts::mysql( $until )
			),
			$since,
			$until
		);
	}

	/**
	 * Whether the figures come from the panel: the gate the Web Firewall page's reads take.
	 */
	protected function from_edge(): bool {
		return RemoteZoneService::reports_from_edge();
	}

	/**
	 * The panel compatibility period for a report range. Exact date ranges, not this
	 * rolling-period name, determine every figure requested from the panel.
	 */
	private static function panel_period( int $seconds ): string {
		if ( $seconds <= DAY_IN_SECONDS ) {
			return AnalyticsPeriod::PERIOD_24H;
		}

		return $seconds <= WEEK_IN_SECONDS ? AnalyticsPeriod::PERIOD_7D : AnalyticsPeriod::PERIOD_30D;
	}

	/**
	 * The figures of the exact current and previous calendar ranges, from the panel
	 * and the local sign-in history, in the event contract.
	 *
	 * @return array<string,mixed>|null
	 * @throws \RuntimeException When the panel or the sign-in history cannot be read.
	 */
	private function edge_summary( string $period, int $since, int $until, int $previous_since, int $previous_until, int $now ): ?array {
		$totals                  = $this->security->firewall_report_totals( $period, $since, $until );
		$blocked                 = is_array( $totals ) ? ( $totals['blocked'] ?? null ) : null;
		$blocked_requests_series = is_array( $totals ) ? ( $totals['blocked_requests_series'] ?? null ) : null;
		$blocked_ips             = is_array( $totals ) ? ( $totals['blocked_ips'] ?? null ) : null;
		$blocked_ips_series      = is_array( $totals ) ? ( $totals['blocked_ips_series'] ?? null ) : null;
		$failed                  = $this->attempts->count_failed_between( ReportFacts::mysql( $since ), ReportFacts::mysql( $until ) );
		$failed_sign_ins_series  = ReportSeries::fill(
			$this->attempts->failed_counts_between( ReportSeries::grouping( $since, $until ), ReportFacts::mysql( $since ), ReportFacts::mysql( $until ) ),
			$since,
			$until
		);
		if ( ! is_array( $blocked ) || null === $blocked['total'] || ! is_array( $blocked_ips ) || null === $blocked_ips['total'] || null === $failed || null === $failed_sign_ins_series ) {
			throw new \RuntimeException( 'The firewall report figures could not be read.' );
		}
		$series_size = ReportSeries::size( $since, $until );
		if ( ! is_array( $blocked_requests_series ) || count( $blocked_requests_series ) !== $series_size || ! is_array( $blocked_ips_series ) || count( $blocked_ips_series ) !== $series_size ) {
			throw new \RuntimeException( 'The firewall report figures could not be read.' );
		}
		if ( 0 === (int) $blocked['total'] && 0 === $failed ) {
			return null;
		}

		$sources = $this->security->firewall_report_sources( $period, $since, $until );
		$sampled = $this->security->events(
			array(
				'action' => 'block',
				'since'  => ReportFacts::mysql( $since ),
				'until'  => ReportFacts::mysql( $until ),
			),
			1,
			self::EDGE_SAMPLE
		);
		if ( ! is_array( $sources ) || is_wp_error( $sampled ) ) {
			throw new \RuntimeException( 'The firewall report figures could not be read.' );
		}

		$events = array_values( (array) ( $sampled['data'] ?? array() ) );
		$recent = array();
		foreach ( array_slice( $events, 0, self::TOP ) as $event ) {
			$at      = strtotime( (string) ( $event['time'] ?? '' ) );
			$request = SecurityReportRows::blocked_request( array( 'created_at' => ReportFacts::mysql( false === $at ? 0 : $at ) ), $event );
			if ( isset( $request['ip'] ) ) {
				// The panel answers full addresses; the local log already holds them shortened.
				$request['ip'] = LoginEventFacts::ip( $request['ip'] );
				if ( '' === $request['ip'] ) {
					unset( $request['ip'] );
				}
			}
			$recent[] = $request;
		}

		$prev_failed = $this->previous_failed( $since, $previous_since, $previous_until, $now );
		$names       = $this->failed_names( $since, $until, $failed );
		$figures     = array(
			'blocked_requests'        => ReportFacts::wire_comparison( (int) $blocked['total'], $blocked['prev_total'] ),
			'blocked_requests_series' => $blocked_requests_series,
			'blocked_ips'             => ReportFacts::wire_comparison( (int) $blocked_ips['total'], $blocked_ips['prev_total'] ),
			'blocked_ips_series'      => $blocked_ips_series,
			'failed_sign_ins'         => ReportFacts::wire_comparison( $failed, $prev_failed ),
			'failed_sign_ins_series'  => $failed_sign_ins_series,
			'top_ips'                 => self::top_ips( self::edge_ips( $sources ) ),
			'top_countries'           => self::edge_rows(
				$sources,
				'country',
				static function ( string $country, int $blocks, array $source ): array {
					$row = array(
						'country' => strtoupper( $country ),
						'blocks'  => $blocks,
					);
					if ( isset( $source['unique_ips'] ) ) {
						$row['ips'] = (int) $source['unique_ips'];
					}

					return $row;
				}
			),
			'top_rules'               => self::top_rules( $events ),
			'failed_by_username'      => $names['accounts'],
			'other_failed_attempts'   => $names['other'],
			'recent_blocked'          => $recent,
		);
		if ( (int) ( $sampled['total'] ?? 0 ) > count( $events ) ) {
			$figures['rules_sample'] = count( $events );
		}

		return $figures;
	}

	/**
	 * The top rows of one dimension of the panel's breakdown, through `$row`.
	 *
	 * @param array<int,array{key:string,value:string,total:int,unique_ips?:int}> $sources
	 * @param callable(string,int,array<string,mixed>):array<string,mixed>         $row
	 * @return array<int,array<string,mixed>>
	 */
	private static function edge_rows( array $sources, string $key, callable $row ): array {
		$rows = array();
		foreach ( $sources as $source ) {
			if ( ( $source['key'] ?? '' ) === $key && '' !== (string) ( $source['value'] ?? '' ) && count( $rows ) < self::TOP ) {
				$rows[] = array_filter( $row( (string) $source['value'], (int) $source['total'], $source ), array( self::class, 'present' ) );
			}
		}

		return $rows;
	}

	/**
	 * The panel's top blocked addresses, each with its country and network looked up on the
	 * full address before {@see self::top_ips()} shortens it.
	 *
	 * @param array<int,array{key:string,value:string,total:int,unique_ips?:int}> $sources
	 * @return array<int,array{ip:string,country:string,network:string,blocks:int}>
	 */
	private static function edge_ips( array $sources ): array {
		$rows = array();
		foreach ( $sources as $source ) {
			$ip = (string) ( $source['value'] ?? '' );
			if ( 'ip' === ( $source['key'] ?? '' ) && '' !== $ip && count( $rows ) < self::IP_CANDIDATES ) {
				$rows[] = array(
					'ip'      => $ip,
					'country' => GeoIpResolver::country_for( $ip ),
					'network' => ReportFormat::network( $ip ),
					'blocks'  => (int) $source['total'],
				);
			}
		}

		return $rows;
	}

	/**
	 * The "Top blocked IP addresses" rows in the event contract: an address as the email may
	 * print it ({@see LoginEventFacts::ip()}: shortened while "Anonymize IP" is on), the rows
	 * of addresses that read the same once shortened added up under the first one's country
	 * and network, most blocks first, at most {@see self::TOP}. Empty values are left out.
	 *
	 * @param array<int,array{ip:string,country:string,network:string,blocks:int}> $rows Most blocks first.
	 * @return array<int,array<string,mixed>>
	 */
	private static function top_ips( array $rows ): array {
		$merged = array();
		foreach ( $rows as $row ) {
			$ip = LoginEventFacts::ip( $row['ip'] );
			if ( '' === $ip ) {
				continue;
			}
			if ( isset( $merged[ $ip ] ) ) {
				$merged[ $ip ]['blocks'] += $row['blocks'];
				continue;
			}
			$merged[ $ip ] = array(
				'ip'      => $ip,
				'country' => strtoupper( $row['country'] ),
				'network' => Utf8::cut( $row['network'], 200 ),
				'blocks'  => $row['blocks'],
			);
		}
		$order  = array_flip( array_keys( $merged ) );
		$merged = array_values( $merged );
		usort(
			$merged,
			static function ( array $a, array $b ) use ( $order ): int {
				$by_blocks = $b['blocks'] <=> $a['blocks'];

				return 0 !== $by_blocks ? $by_blocks : $order[ $a['ip'] ] <=> $order[ $b['ip'] ];
			}
		);

		return array_map(
			static function ( array $row ): array {
				return array_filter( $row, array( self::class, 'present' ) );
			},
			array_slice( $merged, 0, self::TOP )
		);
	}

	/**
	 * The map and sparkline series the report declares for {@see ReportGraphics}.
	 *
	 * @param array<string,mixed> $facts
	 * @return array{map:bool,series:array<string,array<int,int>>}
	 */
	public static function graphics( array $facts ): array {
		$cards  = array(
			'blocked_requests' => 'sparkline_blocked_requests',
			'blocked_ips'      => 'sparkline_blocked_ips',
			'failed_sign_ins'  => 'sparkline_failed_sign_ins',
		);
		$series = array();
		foreach ( $cards as $figure => $slot ) {
			if ( isset( $facts[ $figure ] ) ) {
				$series[ $slot ] = ReportSeries::integers( $facts[ $figure . '_series' ] ?? null );
			}
		}

		return array(
			'map'    => array() !== ReportFacts::rows( $facts, 'top_countries' ),
			'series' => $series,
		);
	}

	/**
	 * Whether a value belongs in a contract row: an empty string is left out (an optional field).
	 *
	 * @param mixed $value
	 */
	public static function present( $value ): bool {
		return '' !== $value;
	}

	/**
	 * The data of the `firewall-summary` email template. The images are declared
	 * separately by {@see self::graphics()}.
	 *
	 * @param array<string,mixed> $facts
	 * @return array<string,mixed>
	 */
	public static function template( array $facts ): array {
		$frequency = (string) ( $facts['frequency'] ?? '' );
		$host      = ReportLinks::host();
		$period    = ReportFormat::period(
			$frequency,
			ReportFacts::timestamp( $facts['period_start'] ?? null ),
			ReportFacts::timestamp( $facts['period_end'] ?? null )
		);

		$countries = ReportFacts::rows( $facts, 'top_countries' );
		$with_ips  = array() !== array_filter( array_column( $countries, 'ips' ), 'is_int' );

		$sign_ins = array_map(
			static function ( array $row ): array {
				return array(
					'username'     => (string) ( $row['username'] ?? '' ),
					'attempts'     => (int) ( $row['attempts'] ?? 0 ),
					'user_exists'  => ! empty( $row['user_exists'] ),
					'last_attempt' => ReportFormat::short_datetime( ReportFacts::timestamp( $row['last_attempt'] ?? null ) ),
				);
			},
			ReportFacts::rows( $facts, 'failed_by_username' )
		);
		$other    = (int) ( $facts['other_failed_attempts'] ?? 0 );
		if ( $other > 0 ) {
			$sign_ins[] = array(
				'username'     => __( 'Other names', 'durabl' ),
				'attempts'     => $other,
				'user_exists'  => false,
				'last_attempt' => '—',
			);
		}

		$notes      = array();
		$log_starts = ReportFacts::timestamp( $facts['log_starts_at'] ?? null );
		if ( $log_starts > 0 ) {
			$notes[] = sprintf(
				/* translators: %s: date and time in UTC. */
				__( 'The request log starts at %s, so Top firewall rules and Recently blocked requests cover only part of the period.', 'durabl' ),
				ReportFormat::datetime( $log_starts )
			);
		}
		if ( isset( $facts['rules_sample'] ) ) {
			$notes[] = sprintf(
				/* translators: %s: number of requests. */
				__( 'The top firewall rules are counted from the latest %s blocked requests.', 'durabl' ),
				ReportFormat::number( (int) $facts['rules_sample'] )
			);
		}

		$kpis = array(
			'blocked_requests' => ReportFacts::template_figure( $facts['blocked_requests'] ?? null ),
			'failed_sign_ins'  => ReportFacts::template_figure( $facts['failed_sign_ins'] ?? null ),
		);
		if ( isset( $facts['blocked_ips'] ) ) {
			$kpis['blocked_ips'] = ReportFacts::template_figure( $facts['blocked_ips'] );
		}

		return array(
			'subject'             => sprintf( self::subject( $frequency ), $host, $period ),
			/* translators: %s: the day, week or month the report covers. */
			'heading'             => sprintf( __( 'Firewall activity for %s', 'durabl' ), $period ),
			'intro'               => sprintf( self::summary_text( $frequency ), $host ),
			'footer_reason'       => ReportLinks::footer(),
			'kpis'                => $kpis,
			'top_ips'             => array_map(
				static function ( array $row ): array {
					$code = strtoupper( (string) ( $row['country'] ?? '' ) );

					return array(
						'ip'           => (string) ( $row['ip'] ?? '' ),
						'country_code' => $code,
						'country'      => ReportFormat::country( $code ),
						'network'      => (string) ( $row['network'] ?? '' ),
						'blocks'       => (int) ( $row['blocks'] ?? 0 ),
					);
				},
				ReportFacts::rows( $facts, 'top_ips' )
			),
			'with_ips'            => $with_ips,
			'top_countries'       => array_map(
				static function ( array $row ): array {
					$code    = strtoupper( (string) ( $row['country'] ?? '' ) );
					$country = ReportFormat::country( $code );

					return array(
						'country_code' => '' === $country ? 'other' : $code,
						'country'      => '' === $country ? __( 'Unknown', 'durabl' ) : $country,
						'ips'          => (int) ( $row['ips'] ?? 0 ),
						'blocks'       => (int) ( $row['blocks'] ?? 0 ),
					);
				},
				$countries
			),
			'top_rules'           => array_map(
				static function ( array $row ): array {
					return array(
						'rule'   => SecurityReportRows::rule_label( $row ),
						'blocks' => (int) ( $row['blocks'] ?? 0 ),
					);
				},
				ReportFacts::rows( $facts, 'top_rules' )
			),
			'failed_sign_ins'     => $sign_ins,
			'recent_requests'     => array_map(
				static function ( array $row ): array {
					return array(
						'time'  => ReportFormat::short_datetime( ReportFacts::timestamp( $row['at'] ?? null ) ),
						'lines' => explode( "\n", SecurityReportRows::request_cell( $row ) ),
					);
				},
				ReportFacts::rows( $facts, 'recent_blocked' )
			),
			'notes'               => $notes,
			'firewall_url'        => ReportLinks::page( ReportLinks::WAF ),
			'settings_url'        => ReportLinks::notifications(),
			'top_ips_url'         => ReportLinks::page( ReportLinks::WAF, 'events' ),
			'top_countries_url'   => ReportLinks::page( ReportLinks::ANALYTICS, 'security' ),
			'top_rules_url'       => ReportLinks::page( ReportLinks::WAF, 'events' ),
			'failed_sign_ins_url' => ReportLinks::page( ReportLinks::LOGIN_SECURITY, 'activity' ),
			'recent_requests_url' => ReportLinks::page( ReportLinks::TOOLS, 'live-traffic' ),
			'manage_url'          => ReportLinks::notifications(),
		);
	}

	/**
	 * Blocks per rule, counted over the presented sample of blocked requests.
	 *
	 * @param array<int,array<string,mixed>> $events Presented event rows.
	 * @return array<int,array<string,mixed>> `{ reason, detail?, blocks }`.
	 */
	private static function top_rules( array $events ): array {
		$counts = array();
		$rules  = array();
		foreach ( $events as $event ) {
			$rule           = SecurityReportRows::rule( $event );
			$key            = $rule['reason'] . "\0" . $rule['detail'];
			$rules[ $key ]  = $rule;
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}
		uksort(
			$counts,
			static function ( $a, $b ) use ( $counts ): int {
				$order = $counts[ $b ] <=> $counts[ $a ];

				return 0 !== $order ? $order : strcmp( (string) $a, (string) $b );
			}
		);

		$rows = array();
		foreach ( array_slice( $counts, 0, self::TOP, true ) as $key => $count ) {
			$rows[] = array_filter( $rules[ $key ] + array( 'blocks' => $count ), array( self::class, 'present' ) );
		}

		return $rows;
	}

	/**
	 * The accounts failed sign-ins were tried for in the window, most attempts first, and the
	 * attempts under every other name as one number.
	 *
	 * Only a name that belongs to an account is listed (as its login, or as its email at
	 * sign-in; named as {@see LoginEventFacts::login()} names it). Two names of one account are
	 * one row. Anything else typed at the form is counted, never passed on. The number is the
	 * window's failed sign-ins less the listed rows, so it also holds the accounts beyond the
	 * names read ({@see self::NAMES_SCANNED}) and beyond the top rows.
	 *
	 * @param int $failed The window's failed sign-ins.
	 * @return array{accounts:array<int,array{username:string,attempts:int,user_exists:bool,last_attempt:string}>,other:int}
	 */
	private function failed_names( int $since, int $now, int $failed ): array {
		$accounts = array();
		foreach ( (array) $this->attempts->failed_by_username( ReportFacts::mysql( $since ), ReportFacts::mysql( $now ), self::NAMES_SCANNED ) as $row ) {
			$account = self::account_of( (string) $row['username'] );
			if ( null === $account ) {
				continue;
			}

			$id   = (int) $account->ID;
			$last = ReportFormat::utc_timestamp( (string) $row['last_attempt'] );
			if ( ! isset( $accounts[ $id ] ) ) {
				$accounts[ $id ] = array(
					'username' => Utf8::cut( LoginEventFacts::login( $account ), 200 ),
					'attempts' => 0,
					'last'     => 0,
				);
			}
			$accounts[ $id ]['attempts'] += (int) $row['attempts'];
			$accounts[ $id ]['last']      = max( $accounts[ $id ]['last'], $last );
		}

		uasort(
			$accounts,
			static function ( array $a, array $b ): int {
				return array( $b['attempts'], $b['last'] ) <=> array( $a['attempts'], $a['last'] );
			}
		);

		$rows   = array();
		$listed = 0;
		foreach ( array_slice( array_values( $accounts ), 0, self::TOP ) as $account ) {
			$listed += $account['attempts'];
			$rows[]  = array(
				'username'     => $account['username'],
				'attempts'     => $account['attempts'],
				'user_exists'  => true,
				'last_attempt' => ReportFacts::mysql( $account['last'] ),
			);
		}

		return array(
			'accounts' => $rows,
			'other'    => max( 0, $failed - $listed ),
		);
	}

	/**
	 * The account a name tried at sign-in names; a name with "@" may be an email address,
	 * which the sign-in form accepts too.
	 */
	private static function account_of( string $username ): ?\WP_User {
		if ( '' === $username ) {
			return null;
		}
		$account = get_user_by( 'login', $username );
		if ( ! $account instanceof \WP_User && false !== strpos( $username, '@' ) ) {
			$account = get_user_by( 'email', $username );
		}

		return $account instanceof \WP_User ? $account : null;
	}

	/** The subject for the period the summary covers. */
	private static function subject( string $frequency ): string {
		switch ( $frequency ) {
			case 'weekly':
				/* translators: 1: the site's host, 2: the reported week. */
				return __( '[%1$s] Weekly firewall activity report — %2$s', 'durabl' );
			case 'monthly':
				/* translators: 1: the site's host, 2: the reported month. */
				return __( '[%1$s] Monthly firewall activity report — %2$s', 'durabl' );
			default:
				/* translators: 1: the site's host, 2: the reported day. */
				return __( '[%1$s] Daily firewall activity report — %2$s', 'durabl' );
		}
	}

	/** The intro sentence for the period the summary covers. */
	private static function summary_text( string $frequency ): string {
		switch ( $frequency ) {
			case 'weekly':
				/* translators: %s: the site's host. */
				return __( 'A summary of what Durabl\'s firewall and sign-in protection blocked on %s last week (UTC), compared with the week before.', 'durabl' );
			case 'monthly':
				/* translators: %s: the site's host. */
				return __( 'A summary of what Durabl\'s firewall and sign-in protection blocked on %s last month (UTC), compared with the month before.', 'durabl' );
			default:
				/* translators: %s: the site's host. */
				return __( 'A summary of what Durabl\'s firewall and sign-in protection blocked on %s yesterday (UTC), compared with the day before.', 'durabl' );
		}
	}
}
