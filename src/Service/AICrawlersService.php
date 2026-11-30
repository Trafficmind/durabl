<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\AiCrawlerConnection;
use Durabl\Plugin\Client\DomainConnection;
use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\CrawlAnalyticsRepository;
use Durabl\Plugin\Repository\RobotsEventsRepository;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;
use Durabl\Plugin\Tools\Analytics\TimeSeriesHelper;
use Durabl\Plugin\Tools\Analytics\TrendCalculator;
use Durabl\Plugin\Tools\UserAgent\CrawlerSignatures;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Tools\StableSort;

defined( 'ABSPATH' ) || exit;

/**
 * Joins the static AI/LLM crawler catalogue with traffic counts aggregated per
 * `crawler_code`. Catalogue rows whose `code` doesn't appear in the window get
 * `success_requests = 0`.
 *
 * Local counts come from {@see CrawlAnalyticsRepository}, which serves every one
 * of them from the pre-aggregated `traffic_crawlers` table. This service issues no
 * SQL of its own.
 *
 * Remote calls use the shared {@see RemoteZoneService} gate and error envelope.
 * Unbound and unproxied sites use local aggregates for Overview and Metrics;
 * a failed remote report stays an error instead of changing its source.
 *
 * Those statistics use {@see CrawlReportSource}, which accounts for network coverage:
 * a host the edge does not serve was crawled through the origin, where the local pipeline counted it and the panel saw
 * nothing. Crawler *settings* — robots, markdown, the catalogue — stay on the binding
 * alone: they are the zone's configuration, not an observation of traffic.
 *
 * Locally the catalogue is {@see UserAgentParser::listed_crawlers()}: grouped crawlers
 * are reported as one "Other Crawlers" row. The panel folds the same way when bound.
 */
class AICrawlersService {
	/**
	 * Where zone configuration executes, independent of the report source; mirrored
	 * by the frontend's `pages/crawl-control/edgeConfiguration.js`.
	 */
	public const EDGE_REQUIRES_CONNECTION = 'requires_connection';
	public const EDGE_PENDING_PROXY       = 'pending_proxy';
	public const EDGE_PARTIAL_PROXY       = 'partial_proxy';
	public const EDGE_UNKNOWN_COVERAGE    = 'unknown_coverage';
	public const EDGE_ACTIVE              = 'active';

	/** @var CrawlAnalyticsRepository */
	private $crawl_analytics;
	/** @var AiCrawlerConnection */
	private $platform;
	/** @var DomainConnection */
	private $domain;
	/** @var RemoteZoneService */
	private $remote;
	/** @var BlockedCrawlersService */
	private $blocked;

	/** @var CrawlReportSource */
	private $reports;
	/** @var RobotsEventsRepository */
	private $robots;

	use ResolvesRemoteOrLocal;

	public function __construct(
		CrawlAnalyticsRepository $crawl_analytics,
		AiCrawlerConnection $platform,
		DomainConnection $domain,
		RemoteZoneService $remote,
		BlockedCrawlersService $blocked,
		CrawlReportSource $reports,
		RobotsEventsRepository $robots
	) {
		$this->crawl_analytics = $crawl_analytics;
		$this->platform        = $platform;
		$this->domain          = $domain;
		$this->remote          = $remote;
		$this->blocked         = $blocked;
		$this->reports         = $reports;
		$this->robots          = $robots;
	}

	/**
	 * Describe current report routing without contacting the panel.
	 *
	 * @return array<string,mixed>
	 */
	public function report_source(): array {
		return $this->reports->describe();
	}

	/**
	 * Keep bound catalogue ownership independent of the selected measurement source.
	 *
	 * @return array<int,array<string,mixed>>|\WP_Error|null
	 */
	public function list_report( string $period, string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		$source = $this->reports->resolve( $report_source );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		if ( CrawlReportSource::SOURCE_EDGE === $source ) {
			return $this->list_remote( $period );
		}
		return null === $this->remote->zone_id()
			? $this->list_with_metrics( $period )
			: $this->list_remote_with_local_metrics( $period );
	}

	/**
	 * Read the selected side without falling back after an upstream failure.
	 *
	 * @template TRemote
	 * @template TLocal
	 * @param callable(string):TRemote $remote
	 * @param callable():TLocal        $local
	 * @return TRemote|TLocal|\WP_Error
	 */
	private function crawl_report( string $report_source, string $context, callable $remote, callable $local ) {
		$source = $this->reports->resolve( $report_source );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$zone = CrawlReportSource::SOURCE_EDGE === $source ? $this->remote->zone_id() : null;
		if ( CrawlReportSource::SOURCE_EDGE === $source && null === $zone ) {
			return ApiError::precondition(
				'crawl_report_source_changed',
				__( 'The available Crawl Control report sources have changed. Refresh the report.', 'durabl' )
			);
		}
		return $this->zone_or_local( $zone, $context, $remote, $local );
	}

	/**
	 * Full unfiltered catalogue, no metrics. Used by the FilterBar dropdowns
	 * so the available options don't shrink as the table is narrowed.
	 *
	 * @return array<int, array{code: string, name: string, company: string, category: string}>
	 */
	public function options(): array {
		return UserAgentParser::listed_crawlers();
	}

	/**
	 * Local-mode catalogue + metrics. Always returns the full catalogue;
	 * codes with no matching `request_logs` rows get `success_requests = 0`
	 * and an empty `requests_history`. The history powers the per-crawler
	 * sparkline locally — the same field the remote payload carries — so the
	 * AI Crawlers table renders identically on Free installs.
	 *
	 * @return array<int, array{code: string, name: string, company: string, category: string, status: string, success_requests: int, blocked_requests: int, bytes_sent: int, requests_history: array<int, array{period: string, value: int}>}>
	 */
	public function list_with_metrics( string $period ): array {
		$rows = UserAgentParser::listed_crawlers();
		if ( empty( $rows ) ) {
			return array();
		}

		$codes   = UserAgentParser::stored_codes( array_column( $rows, 'code' ) );
		$counts  = self::fold_totals( $this->crawl_analytics->success_by_code( $period, $codes ) );
		$refused = self::fold_totals( $this->crawl_analytics->blocked_by_code( $period, $codes ) );
		$bytes   = self::fold_totals( $this->crawl_analytics->bytes_by_code( $period, $codes ) );
		$history = self::fold_series( $this->crawl_analytics->history_by_code( $period, $codes ) );
		$blocked = $this->blocked->blocked_codes();

		return array_map(
			static function ( array $row ) use ( $blocked, $counts, $refused, $bytes, $history, $period ): array {
				return $row + array(
					'status'           => in_array( $row['code'], $blocked, true ) ? 'blocked' : 'allowed',
					'success_requests' => $counts[ $row['code'] ] ?? 0,
					'blocked_requests' => $refused[ $row['code'] ] ?? 0,
					'bytes_sent'       => $bytes[ $row['code'] ] ?? 0,
					'requests_history' => isset( $history[ $row['code'] ] )
						? TimeSeriesHelper::fill_value_gaps( $history[ $row['code'] ], $period )
						: array(),
				);
			},
			$rows
		);
	}

	/**
	 * Remote-mode fetch. Returns null when remote mode is unavailable (gate
	 * closed) or the panel could not be reached, and the panel's own 4xx refusal
	 * as a `WP_Error`. The controller asks it only while bound, and answers its
	 * null as 502; {@see self::list_with_metrics()} is the unbound read.
	 *
	 * Rows are shaped to the wire contract (matches the panel-side
	 * `ResponseAICrawler` struct).
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error|null
	 */
	public function list_remote( string $period ) {
		$zone = '';
		$rows = $this->remote->fetch(
			'ai-crawlers',
			function ( string $zone_id ) use ( $period, &$zone ) {
				$zone = $zone_id;
				return $this->platform->get_ai_crawlers( $zone_id, $period );
			}
		);
		if ( ! is_array( $rows ) ) {
			return $rows;
		}

		$rows = array_map( array( $this, 'sanitize_list_remote' ), $rows );
		// The list is the network's firewall input, so a blog's own screen reads the
		// panel without writing it; and until the WAF move has pushed the local list,
		// the zone answers with its defaults, which would lift every local block.
		if ( ! PanelScope::acts_for_site() && WafHandoverService::zone_owns_crawler_section( 'blocked_crawlers' ) ) {
			try {
				$this->blocked->mirror( array_column( $rows, 'status', 'code' ), $zone );
			} catch ( \Throwable $e ) {
				Logger::log_warning( 'AICrawlers: could not mirror the panel crawler statuses.' );
			}
		}

		return $rows;
	}

	/**
	 * The panel's list with this site's own traffic in it: for a bound host the
	 * edge does not serve ({@see RemoteZoneService::reports_from_edge()} false),
	 * the panel's counts describe traffic that never reached it. The panel still
	 * owns the rows — ids, statuses, labels — and the local aggregates supply
	 * `success_requests`, `blocked_requests`, `bytes_sent` and `requests_history`
	 * by code, the same numbers {@see self::list_with_metrics()} reports unbound.
	 * A row the local catalogue does not list reads as no traffic. If the local
	 * read fails, the report remains an error rather than showing edge counts.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error|null
	 */
	public function list_remote_with_local_metrics( string $period ) {
		$rows = $this->list_remote( $period );
		if ( ! is_array( $rows ) ) {
			return $rows;
		}

		try {
			$local = array_column( $this->list_with_metrics( $period ), null, 'code' );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'AICrawlers: local crawler metrics failed.',
				array( 'exception' => get_class( $e ) )
			);

			return ApiError::internal(
				'ai_crawlers_failed',
				__( 'Could not load AI crawlers', 'durabl' )
			);
		}

		$metrics = array( 'success_requests', 'blocked_requests', 'bytes_sent', 'requests_history' );
		$none    = array(
			'success_requests' => 0,
			'blocked_requests' => 0,
			'bytes_sent'       => 0,
			'requests_history' => array(),
		);

		return array_map(
			static function ( array $row ) use ( $local, $metrics, $none ): array {
				$own = isset( $local[ $row['code'] ] ) ? $local[ $row['code'] ] : $none;
				foreach ( $metrics as $field ) {
					$row[ $field ] = $own[ $field ];
				}

				return $row;
			},
			$rows
		);
	}

	/**
	 * After a status write upstream, re-read the panel's list so the local
	 * mirror follows it ({@see BlockedCrawlersService::mirror()}): a batch is
	 * addressed by ids, which only that list maps to codes. The shortest period
	 * keeps the read cheap. A failed read is logged and left for the next list
	 * read to catch up; the write itself has already succeeded.
	 *
	 * While the WAF move has not pushed the local list yet, the list read does not
	 * mirror ({@see self::list_remote()}), so the crawlers just written are applied
	 * locally on their own ({@see BlockedCrawlersService::apply_confirmed()}): the
	 * move then pushes a list that already holds this change instead of reverting it.
	 *
	 * @param mixed $result The upstream write's answer, passed through.
	 * @param int[] $ids    The crawler ids the write addressed.
	 * @return mixed
	 */
	private function mirror_after_write( $result, array $ids, string $status ) {
		if ( ! is_array( $result ) ) {
			return $result;
		}

		$rows = $this->list_remote( AnalyticsPeriod::PERIOD_30M );
		if ( ! is_array( $rows ) ) {
			Logger::log_warning( 'AICrawlers: crawler status mirror skipped; the panel list could not be read.' );
			return $result;
		}

		$zone = $this->remote->zone_id();
		if ( null !== $zone && ! WafHandoverService::zone_owns_crawler_section( 'blocked_crawlers' ) ) {
			$written = array();
			foreach ( $rows as $row ) {
				if ( in_array( $row['id'], $ids, true ) ) {
					$written[ $row['code'] ] = $status;
				}
			}
			try {
				$this->blocked->apply_confirmed( $written, $zone );
			} catch ( \Throwable $e ) {
				Logger::log_warning( 'AICrawlers: could not apply the written crawler statuses locally.' );
			}
		}

		return $result;
	}

	/**
	 * Map one panel-side `ResponseAICrawler` row to the wire contract.
	 * Drops anything not in the documented fields so panel-side schema
	 * additions can't reach the client without an explicit code change.
	 *
	 * `code` is carried for one reason: it is how the table recognises
	 * {@see UserAgentParser::UNKNOWN_CRAWLER_CODE}, which it must present
	 * differently from a named crawler. Writes stay addressed by `id` here —
	 * a bound site persists status upstream, and the code is a label, not a key.
	 *
	 * @param mixed $row
	 * @return array<string, mixed>
	 */
	private function sanitize_list_remote( $row ): array {
		$row = is_array( $row ) ? $row : array();

		return array(
			'id'               => isset( $row['id'] ) ? (int) $row['id'] : 0,
			'code'             => (string) ( $row['code'] ?? '' ),
			'name'             => (string) ( $row['name'] ?? '' ),
			'company'          => (string) ( $row['company'] ?? '' ),
			'category'         => (string) ( $row['category'] ?? '' ),
			'description'      => isset( $row['description'] ) ? (string) $row['description'] : null,
			'status'           => (string) ( $row['status'] ?? '' ),
			'success_requests' => (int) ( $row['success_requests'] ?? 0 ),
			'blocked_requests' => (int) ( $row['blocked_requests'] ?? 0 ),
			'bytes_sent'       => (int) ( $row['bytes_sent'] ?? 0 ),
			'requests_history' => is_array( $row['requests_history'] ?? null )
				? array_values( $row['requests_history'] )
				: array(),
		);
	}

	/**
	 * Read local settings unbound; a bound zone owns configuration and mirrors on success.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function crawl_settings() {
		// Unbound, or bound while the WAF move has not pushed the local response yet:
		// the local policy is the one in force and the one the move will send, while
		// the zone still answers with its default.
		if ( null === $this->remote->zone_id() || ! WafHandoverService::zone_owns_crawler_section( 'crawler_response' ) ) {
			return CrawlerBlockResponse::get();
		}
		$zone   = '';
		$result = $this->remote->fetch(
			'settings:get',
			function ( string $zone_id ) use ( &$zone ) {
				$zone = $zone_id;
				return $this->platform->get_ai_settings( $zone_id );
			}
		);
		if ( ! is_array( $result ) ) {
			return $result;
		}
		$policy = CrawlerBlockResponse::validate_panel( $result );
		if ( $policy instanceof \WP_Error ) {
			Logger::log_warning( 'AICrawlers: panel returned invalid crawler response settings.' );
			return null;
		}
		CrawlerBlockResponse::mirror( $policy, $zone );

		return $policy;
	}

	/**
	 * Validate both paths; confirmed panel writes mirror the normalized submission.
	 * The panel's PUT answer is a success message, not a settings resource.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function update_crawl_settings( int $response_code, string $response_message ) {
		$policy = CrawlerBlockResponse::validate(
			array(
				'response_code'    => $response_code,
				'response_message' => $response_message,
			)
		);
		if ( $policy instanceof \WP_Error ) {
			return $policy;
		}
		if ( null === $this->remote->zone_id() ) {
			return CrawlerBlockResponse::save( $policy );
		}
		$zone   = '';
		$result = $this->remote->fetch(
			'settings:put',
			function ( string $zone_id ) use ( $policy, &$zone ) {
				$zone = $zone_id;
				return $this->platform->update_ai_settings( $zone_id, $policy['response_code'], $policy['response_message'] );
			}
		);
		// A confirmed write is the operator's, so it is mirrored even while the move is
		// pending: the zone and this server then hold the same policy, and the move has
		// nothing left to push.
		if ( is_array( $result ) ) {
			CrawlerBlockResponse::mirror( $policy, $zone );
		}

		return $result;
	}

	/** Refresh both network policy mirrors within the existing heartbeat send lease. */
	public function refresh_local_policy(): void {
		if ( null === $this->remote->zone_id() ) {
			return;
		}
		// Cron has no admin label and already acts for the installation.
		// Never widen a site-labelled request into a network policy read.
		if ( PanelScope::acts_for_site() ) {
			return;
		}
		$this->list_remote( AnalyticsPeriod::PERIOD_30M );
		$this->crawl_settings();
		// The plugin serves robots.txt until the host is proxied, so its copy of the
		// switch must not wait for an administrator to open Crawl Control.
		$this->robots_policy();
	}

	/**
	 * Domain info used by the Overview page: the domain name (for display) and, for a
	 * Network Admin call, the zone's current `markdown_enabled` flag (drives the
	 * AI-friendly markdown toggle). An unavailable zone returns a connection prerequisite;
	 * a failed panel read returns null or the panel's own 4xx refusal as a `WP_Error`.
	 *
	 * A confirmed policy is boolean; missing or malformed values remain null. The
	 * `edge_configuration` metadata describes execution separately from the policy value.
	 *
	 * **A blog's own screen is answered locally, with no panel call at all.** The name is
	 * the only part of this a subsite renders — the crawler-referral row's "visitors from
	 * {domain}" — and the honest answer there is the blog's own host, not the zone every
	 * blog shares. `markdown_enabled` is left out rather than guessed: it is the zone's
	 * policy, its one control is the network admin's ({@see \Durabl\Plugin\Api\AICrawlersController}
	 * demands network reach on `/markdown`) and the component holding that switch does not
	 * mount on a subsite screen.
	 *
	 * The branch reads {@see PanelScope::acts_for_site()} — the label the request came in
	 * with — and not the caller's capability, because the label is what the screen is, and
	 * the screen is what this answers for. A super administrator browsing a subsite's Crawl
	 * Control gets the reduced screen and the `site` label with it, so asking the capability
	 * here would hand that screen the zone's own name and markdown policy, which is exactly
	 * what the reduced screen does not show. **Single-site keeps the zone read**: the
	 * predicate is false there (one site, one admin, one zone — no narrowed view to take),
	 * and its Overview does mount the markdown switch.
	 *
	 * @return array{name: string, markdown_enabled?: bool|null, edge_configuration?: array{state:string}}|\WP_Error|null
	 */
	public function crawl_domain() {
		if ( PanelScope::acts_for_site() ) {
			return array( 'name' => (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		}
		$execution = $this->edge_configuration();
		if ( self::EDGE_REQUIRES_CONNECTION === $execution['state'] ) {
			return array(
				'name'               => '',
				'markdown_enabled'   => null,
				'edge_configuration' => $execution,
			);
		}

		$zone = $this->remote->fetch(
			'zones',
			function ( string $zone_id ) {
				return $this->domain->get_zone( $zone_id );
			}
		);
		if ( ! is_array( $zone ) ) {
			return $zone;
		}

		return array(
			'name'               => (string) ( $zone['name'] ?? '' ),
			'markdown_enabled'   => is_bool( $zone['markdown_enabled'] ?? null ) ? $zone['markdown_enabled'] : null,
			'edge_configuration' => $execution,
		);
	}

	/**
	 * Describe where zone configuration can execute, independently of report selection.
	 * Network coverage must not collapse to the main blog's assignment status.
	 *
	 * @return array{state:string}
	 */
	private function edge_configuration(): array {
		if ( null === $this->remote->zone_id() ) {
			return array( 'state' => self::EDGE_REQUIRES_CONNECTION );
		}
		if ( PanelScope::reads_network() ) {
			$coverage = EdgeCoverage::summary();
			if ( null === $coverage || $coverage['total'] < 1 ) {
				return array( 'state' => self::EDGE_UNKNOWN_COVERAGE );
			}
			if ( $coverage['edge'] === $coverage['total'] ) {
				return array( 'state' => self::EDGE_ACTIVE );
			}
			return array( 'state' => $coverage['edge'] > 0 ? self::EDGE_PARTIAL_PROXY : self::EDGE_PENDING_PROXY );
		}
		return array( 'state' => null !== $this->remote->analytics_zone_id() ? self::EDGE_ACTIVE : self::EDGE_PENDING_PROXY );
	}

	/**
	 * Managed robots.txt state: the local switch while unbound, the zone's otherwise
	 * (mirrored locally, since the plugin serves robots.txt until the host is proxied).
	 * `physical_file` says a robots.txt file in the site root keeps the plugin out, and
	 * `virtual_served` false that WordPress serves no robots.txt here for it to extend.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function robots_status() {
		$execution = $this->edge_configuration();
		if ( self::EDGE_REQUIRES_CONNECTION === $execution['state'] ) {
			return array(
				'is_robots_used'     => ManagedRobotsTxt::enabled(),
				'physical_file'      => ManagedRobotsTxt::physical_file(),
				'virtual_served'     => ManagedRobotsTxt::virtual_served(),
				'edge_configuration' => $execution,
			);
		}
		$result = $this->robots_policy();
		if ( ! is_array( $result ) ) {
			return $result;
		}
		$result['physical_file']      = ManagedRobotsTxt::physical_file();
		$result['virtual_served']     = ManagedRobotsTxt::virtual_served();
		$result['edge_configuration'] = $execution;
		return $result;
	}

	/**
	 * The bound zone's robots.txt policy, its switch mirrored locally once the zone owns
	 * it. Until the WAF move pushed the local switch the zone holds its default, while the
	 * local value is what this server serves and the move will send, so that is the answer.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private function robots_policy() {
		if ( ! WafHandoverService::zone_owns_crawler_section( 'managed_robots' ) ) {
			return array( 'is_robots_used' => ManagedRobotsTxt::enabled() );
		}
		$zone   = '';
		$result = $this->remote->fetch(
			'robots:status',
			function ( string $zone_id ) use ( &$zone ) {
				$zone = $zone_id;
				return $this->platform->get_ai_robots_status( $zone_id );
			}
		);
		if ( ! is_array( $result ) ) {
			return $result;
		}
		$result['is_robots_used'] = is_bool( $result['is_robots_used'] ?? null ) ? $result['is_robots_used'] : null;
		if ( null !== $result['is_robots_used'] && '' !== $zone ) {
			ManagedRobotsTxt::mirror( $result['is_robots_used'], $zone );
		}
		return $result;
	}

	/**
	 * Toggle the AI-friendly markdown flag upstream. Returns null when the
	 * site is not registered or the panel could not be reached, and the
	 * panel's 4xx refusal as a `WP_Error`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function switch_markdown() {
		return $this->remote->fetch(
			'markdown',
			function ( string $zone_id ) {
				return $this->platform->switch_ai_markdown( $zone_id );
			}
		);
	}

	/**
	 * Set the allow/block status for a single crawler in the bound zone.
	 * Returns null when the site is not registered with the platform or the
	 * panel could not be reached, and the panel's 4xx refusal as a `WP_Error`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function update_crawler_status( int $crawler_id, string $status ) {
		return $this->mirror_after_write(
			$this->remote->fetch(
				'crawlers:status',
				function ( string $zone_id ) use ( $crawler_id, $status ) {
					return $this->platform->update_ai_crawler_status( $zone_id, $crawler_id, $status );
				}
			),
			array( $crawler_id ),
			$status
		);
	}

	/**
	 * Unbound counterpart to {@see self::update_crawler_status()}:
	 * persist a crawler's block status locally, keyed by catalogue `code`.
	 * The blocked list is enforced per-request by
	 * {@see \Durabl\Plugin\Waf\AiCrawler\AiCrawlerFirewall}.
	 *
	 * @param string $code   Catalogue crawler code (e.g. `gptbot`).
	 * @param string $status `blocked` to block, anything else to allow.
	 * @return string[]|\WP_Error The updated blocked-code list, a validation
	 *                            error for an unknown crawler code, or a store
	 *                            error when the write did not commit.
	 */
	public function set_local_crawler_status( string $code, string $status ) {
		return $this->blocked->set_status( $code, 'blocked' === $status );
	}

	/**
	 * Batch counterpart to {@see self::update_crawler_status()}: set the
	 * allow/block status for multiple crawlers in the bound zone with a
	 * single upstream call. Returns null when the site is not registered
	 * with the platform or the panel could not be reached, and the panel's
	 * 4xx refusal as a `WP_Error`.
	 *
	 * @param int[] $crawler_ids
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function update_crawlers_status_batch( array $crawler_ids, string $status ) {
		return $this->mirror_after_write(
			$this->remote->fetch(
				'crawlers:status:batch',
				function ( string $zone_id ) use ( $crawler_ids, $status ) {
					return $this->platform->update_ai_crawlers_status_batch( $zone_id, $crawler_ids, $status );
				}
			),
			array_map( 'intval', $crawler_ids ),
			$status
		);
	}

	/**
	 * Unbound counterpart to
	 * {@see self::update_crawlers_status_batch()}: persist the same status
	 * for multiple catalogue codes locally in a single write.
	 *
	 * @param string[] $codes
	 * @return string[]|\WP_Error The updated blocked-code list, a validation
	 *                            error for an unknown crawler code, or a store
	 *                            error when the write did not commit.
	 */
	public function set_local_crawlers_status_batch( array $codes, string $status ) {
		return $this->blocked->set_status_batch( $codes, 'blocked' === $status );
	}

	/**
	 * The locally-blocked crawler codes (unbound sites).
	 *
	 * @return string[]
	 */
	public function local_blocked_codes(): array {
		return $this->blocked->blocked_codes();
	}

	/**
	 * Switch Managed robots.txt: locally while unbound, upstream otherwise with a
	 * confirmed write mirrored locally.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function switch_robots( bool $status ) {
		if ( null === $this->remote->zone_id() ) {
			if ( ! ManagedRobotsTxt::save( $status ) ) {
				return ApiError::internal( 'managed_robots_store_failed', __( 'Could not save the robots.txt setting', 'durabl' ) );
			}
			return array( 'is_robots_used' => $status );
		}
		$zone   = '';
		$result = $this->remote->fetch(
			'robots:put',
			function ( string $zone_id ) use ( $status, &$zone ) {
				$zone = $zone_id;
				return $this->platform->switch_ai_robots( $zone_id, $status );
			}
		);
		// A confirmed write is the operator's, so it is mirrored even while the move is
		// pending: the zone and this server then agree, and the move has nothing to push.
		if ( is_array( $result ) && '' !== $zone ) {
			ManagedRobotsTxt::mirror( $status, $zone );
		}
		return $result;
	}

	/**
	 * Paginated most-crawled paths, remote when the edge holds the traffic, local otherwise.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error
	 */
	public function most_crawled_paths( string $period, int $start, int $end, int $status = 0, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'most-crawled-paths',
			function ( string $zone_id ) use ( $period, $start, $end, $status, $crawler_name, $company, $category ): array {
				return $this->sanitize_paths_remote( $this->platform->get_ai_most_crawled_paths( $zone_id, $period, $start, $end, $status, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $start, $end, $status, $crawler_name, $company, $category ): array {
				return $this->most_crawled_paths_local( $period, $start, $end, $status, $crawler_name, $company, $category );
			}
		);
	}

	/**
	 * Paginated path patterns, remote when the edge holds the traffic, local otherwise.
	 *
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error
	 */
	public function most_crawled_path_patterns( string $period, int $start, int $end, int $status = 0, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'most-crawled-path-patterns',
			function ( string $zone_id ) use ( $period, $start, $end, $status, $crawler_name, $company, $category ): array {
				return $this->sanitize_paths_remote( $this->platform->get_ai_most_crawled_path_patterns( $zone_id, $period, $start, $end, $status, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $start, $end, $status, $crawler_name, $company, $category ): array {
				return $this->most_crawled_path_patterns_local( $period, $start, $end, $status, $crawler_name, $company, $category );
			}
		);
	}

	/**
	 * Paginated availability table (rows + totalCount) for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function robots_availability( string $period, int $start, int $end, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'robots:availability',
			function ( string $zone_id ) use ( $period, $start, $end, $crawler_name, $company, $category ) {
				return $this->platform->get_ai_robots_availability( $zone_id, $period, $start, $end, $crawler_name, $company, $category );
			},
			function () use ( $period, $start, $end, $crawler_name, $company, $category ): array {
				$codes = '' === $crawler_name && '' === $company && '' === $category ? null : $this->robots_codes( $crawler_name, $company, $category );
				return $this->with_collection_state( $this->with_content_signals( $this->robots->availability( $period, $start, $end, $codes ) ) );
			}
		);
	}

	/**
	 * Mark each local row by its latest robots.txt snapshot: `declared`, `not_set` (also when
	 * robots.txt is absent), or `unknown` when there is no snapshot or the last fetch failed.
	 *
	 * @param array{data: array<int, array<string, mixed>>, totalCount: int, coverage: array<string, mixed>} $report
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int, coverage: array<string, mixed>}
	 */
	private function with_content_signals( array $report ): array {
		foreach ( $report['data'] as $index => $row ) {
			$origin   = (string) substr( (string) $row['path'], 0, -strlen( '/robots.txt' ) );
			$snapshot = $this->robots->latest_snapshot( $origin );
			$declared = null;
			if ( null !== $snapshot && 'fetched' === $snapshot['outcome'] ) {
				$declared = ( new RobotsPolicy( $snapshot['body'], $snapshot['content_type'] ) )->content_signal();
			} elseif ( null !== $snapshot && 'absent' === $snapshot['outcome'] ) {
				$declared = false;
			}

			$report['data'][ $index ]['content_signal'] = null === $declared ? 'unknown' : ( $declared ? 'declared' : 'not_set' );
		}
		return $report;
	}

	/**
	 * A local robots report states whether new observations are still collected,
	 * so an empty table never reads as "no crawler visited" while collection is off.
	 *
	 * @param array<string,mixed> $result
	 * @return array<string,mixed>
	 */
	private function with_collection_state( array $result ): array {
		$result['coverage']['collection_enabled'] = LiveTrafficSettingsService::crawl_collection_enabled();
		return $result;
	}

	/**
	 * Paginated violations table for the bound zone.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function robots_violations( string $period, int $start, int $end, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'robots:violations',
			function ( string $zone_id ) use ( $period, $start, $end, $crawler_name, $company, $category ) {
				return $this->platform->get_ai_robots_violations( $zone_id, $period, $start, $end, $crawler_name, $company, $category );
			},
			function () use ( $period, $start, $end, $crawler_name, $company, $category ): array {
				$codes     = '' === $crawler_name && '' === $company && '' === $category ? null : $this->robots_codes( $crawler_name, $company, $category );
				$result    = $this->with_collection_state( $this->robots->violations( $period, $start, $end, $codes ) );
				$catalogue = array_column( UserAgentParser::listed_crawlers(), null, 'code' );
				foreach ( $result['data'] as &$row ) {
					$listed         = UserAgentParser::listed_code( $row['crawler_code'] );
					$row['id']      = hash( 'sha256', $row['origin'] . '|' . $row['crawler_code'] . '|' . $row['path'] . '|' . $row['directive'] );
					$row['name']    = $catalogue[ $listed ]['name'] ?? $row['crawler_code'];
					$row['company'] = $catalogue[ $listed ]['company'] ?? '';
					$row['path']    = $row['origin'] . $row['path'];
					$row['amount']  = (int) $row['amount'];
					unset( $row['origin'], $row['crawler_code'] );
				}
				unset( $row );
				return $result;
			}
		);
	}

	/**
	 * Total request stats, remote when the edge holds the traffic, local otherwise.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function total_requests( string $period, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'total-requests',
			function ( string $zone_id ) use ( $period, $crawler_name, $company, $category ): array {
				return $this->sanitize_total_requests_remote( $this->platform->get_ai_total_requests( $zone_id, $period, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $crawler_name, $company, $category ): array {
				return $this->total_requests_local( $period, $crawler_name, $company, $category );
			}
		);
	}

	/**
	 * Crawler summary, remote when the edge holds the traffic, local otherwise; optional filters.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function crawlers_summary( string $period, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'crawlers-summary',
			function ( string $zone_id ) use ( $period, $crawler_name, $company, $category ): array {
				return $this->sanitize_crawlers_summary_remote( $this->platform->get_ai_crawlers_summary( $zone_id, $period, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $crawler_name, $company, $category ): array {
				return $this->crawlers_summary_local( $period, $crawler_name, $company, $category );
			}
		);
	}

	/**
	 * AI referral traffic breakdown (sources / destinations).
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function referral_traffic( string $period, int $limit, string $metric_type, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'ai-referral-traffic',
			function ( string $zone_id ) use ( $period, $limit, $metric_type, $crawler_name, $company, $category ): array {
				return $this->sanitize_referral_remote( $this->platform->get_ai_referral_traffic( $zone_id, $period, $limit, $metric_type, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $limit, $metric_type, $crawler_name, $company, $category ): array {
				$companies = array_column( $this->filtered_catalogue( $crawler_name, $company, $category ), 'company', 'code' );
				return $this->crawl_analytics->referral_traffic( $period, $companies, $limit, $metric_type );
			}
		);
	}

	/**
	 * Allowed traffic over time, faceted by source + metric type.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function allowed_traffic_over_time( string $period, int $limit, string $source, string $metric_type, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'allowed-traffic-over-time',
			function ( string $zone_id ) use ( $period, $limit, $source, $metric_type, $crawler_name, $company, $category ): array {
				return $this->sanitize_metric_series_remote( $this->platform->get_ai_allowed_traffic_over_time( $zone_id, $period, $limit, $source, $metric_type, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $limit, $source, $metric_type, $crawler_name, $company, $category ): array {
				return $this->allowed_traffic_over_time_local( $period, $limit, $source, $metric_type, $crawler_name, $company, $category );
			}
		);
	}

	/**
	 * Traffic breakdown by HTTP status code.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function status_codes_traffic( string $period, int $limit, string $crawler_name = '', string $company = '', string $category = '', string $report_source = CrawlReportSource::SOURCE_AUTO ) {
		return $this->crawl_report(
			$report_source,
			'status-codes-traffic',
			function ( string $zone_id ) use ( $period, $limit, $crawler_name, $company, $category ): array {
				return $this->sanitize_metric_series_remote( $this->platform->get_ai_status_codes_traffic( $zone_id, $period, $limit, $crawler_name, $company, $category ) );
			},
			function () use ( $period, $limit, $crawler_name, $company, $category ): array {
				return $this->status_codes_traffic_local( $period, $limit, $crawler_name, $company, $category );
			}
		);
	}

	/**
	 * Build local total-request statistics.
	 *
	 * @return array<string,mixed>
	 */
	private function total_requests_local( string $period, string $crawler_name, string $company, string $category ): array {
		// The referral sums add request counts, integers far below PHP_INT_MAX: the casts change no value.
		$codes              = $this->resolve_codes( $crawler_name, $company, $category );
		$totals             = $this->crawl_analytics->request_totals( $period, $codes );
		$series             = $this->crawl_analytics->requests_series( $period, $codes );
		$referral_codes     = array_column( $this->filtered_catalogue( $crawler_name, $company, $category ), 'code' );
		$referrals          = $this->crawl_analytics->referral_totals_by_code( $period, $referral_codes );
		$total_referrals    = (int) array_sum( array_column( $referrals, 'total' ) );
		$previous_referrals = (int) array_sum( array_column( $referrals, 'previous' ) );

		return array(
			'total_requests'       => array(
				'total_requests'   => $totals['total'],
				'success_requests' => $totals['success'],
				'blocked_requests' => $totals['blocked'],
			),
			'trend_total'          => TrendCalculator::calc( $totals['total'], $totals['prev_total'] ),
			'trend_success'        => TrendCalculator::calc( $totals['success'], $totals['prev_success'] ),
			'trend_blocked'        => TrendCalculator::calc( $totals['blocked'], $totals['prev_blocked'] ),
			'total_referrals'      => $total_referrals,
			'trend_referrals'      => TrendCalculator::calc( $total_referrals, $previous_referrals ),
			'request_time_series'  => TimeSeriesHelper::fill_gaps(
				$series,
				$period,
				static function ( string $iso ): array {
					return array(
						'period'           => $iso,
						'total_request'    => 0,
						'success_requests' => 0,
						'blocked_requests' => 0,
					);
				}
			),
			'referral_time_series' => TimeSeriesHelper::fill_value_gaps( $this->crawl_analytics->referral_series( $period, $referral_codes ), $period ),
		);
	}

	/**
	 * Build local crawler company summary statistics.
	 *
	 * @return array<string,mixed>
	 */
	private function crawlers_summary_local( string $period, string $crawler_name, string $company, string $category ): array {
		$catalogue = $this->filtered_catalogue( $crawler_name, $company, $category );
		$codes     = UserAgentParser::stored_codes( array_column( $catalogue, 'code' ) );
		$rows      = self::fold_company_rows( $this->crawl_analytics->company_rows( $period, $codes ) );
		$companies = array();
		$referrals = array_column( $this->crawl_analytics->referral_totals_by_code( $period, array_column( $catalogue, 'code' ) ), null, 'code' );

		foreach ( $catalogue as $crawler ) {
			// Other Crawlers is a bucket of many operators, kept out for the same reason.
			if ( CrawlerSignatures::OTHER_CRAWLERS_CODE === $crawler['code'] ) {
				continue;
			}

			// The reserved row is a bucket, not an operator. This section answers
			// which companies crawl the site, and that one has no company by
			// definition — while being the largest bucket on most sites, so left in
			// it takes the first card and pushes a real vendor out of the eight,
			// and the two sentences above the cards read "Unknown referred 0
			// visitors". Its traffic stays visible in the crawler table, and in the
			// `top_status_code` below, which is still computed over every code.
			if ( UserAgentParser::UNKNOWN_CRAWLER_CODE === $crawler['code'] ) {
				continue;
			}

			$company_name = $crawler['company'];
			if ( ! isset( $companies[ $company_name ] ) ) {
				$companies[ $company_name ] = array(
					'company'          => $company_name,
					'crawlers'         => array(),
					'success_requests' => 0,
					'prev_success'     => 0,
					'total_referrals'  => 0,
					'prev_referrals'   => 0,
				);
			}

			$stats                                    = $rows[ $crawler['code'] ] ?? array(
				'total_requests' => 0,
				'success'        => 0,
				'prev_success'   => 0,
			);
			$companies[ $company_name ]['crawlers'][] = array(
				'name'           => $crawler['name'],
				'total_requests' => (int) $stats['total_requests'],
			);
			$companies[ $company_name ]['success_requests'] += (int) $stats['success'];
			$companies[ $company_name ]['prev_success']     += (int) $stats['prev_success'];
			$companies[ $company_name ]['total_referrals']  += (int) ( $referrals[ $crawler['code'] ]['total'] ?? 0 );
			$companies[ $company_name ]['prev_referrals']   += (int) ( $referrals[ $crawler['code'] ]['previous'] ?? 0 );
		}

		foreach ( $companies as &$company_row ) {
			StableSort::usort(
				$company_row['crawlers'],
				static function ( array $a, array $b ): int {
					return $b['total_requests'] <=> $a['total_requests'];
				}
			);
			$company_row['trend_success']   = TrendCalculator::calc( $company_row['success_requests'], $company_row['prev_success'] );
			$company_row['trend_referrals'] = TrendCalculator::calc( $company_row['total_referrals'], $company_row['prev_referrals'] );
			unset( $company_row['prev_success'], $company_row['prev_referrals'] );
		}
		unset( $company_row );

		$companies = array_values( $companies );
		usort(
			$companies,
			static function ( array $a, array $b ): int {
				$requests_order = $b['success_requests'] <=> $a['success_requests'];
				if ( 0 !== $requests_order ) {
					return $requests_order;
				}
				$referral_order = $b['total_referrals'] <=> $a['total_referrals'];
				return 0 !== $referral_order ? $referral_order : strcmp( $a['company'], $b['company'] );
			}
		);

		return array(
			'top_status_code' => $this->crawl_analytics->top_status( $period, $codes ),
			'company_stats'   => array_slice( $companies, 0, 8 ),
		);
	}

	/**
	 * Build local response-status time series.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function status_codes_traffic_local( string $period, int $limit, string $crawler_name, string $company, string $category ): array {
		$rows = $this->crawl_analytics->status_series( $period, $this->resolve_codes( $crawler_name, $company, $category ), $limit );
		return $this->fill_metric_series( $rows, $period );
	}

	/**
	 * Build local allowed-traffic time series.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function allowed_traffic_over_time_local( string $period, int $limit, string $source, string $metric_type, string $crawler_name, string $company, string $category ): array {
		$catalogue = $this->filtered_catalogue( $crawler_name, $company, $category );
		if ( 'operator' === $source ) {
			// The two buckets are not operators, as in crawlers_summary_local().
			$catalogue = array_values(
				array_filter(
					$catalogue,
					static function ( array $row ): bool {
						return ! self::is_bucket( $row['code'] );
					}
				)
			);
		}
		$codes     = UserAgentParser::stored_codes( array_column( $catalogue, 'code' ) );
		$virtual   = in_array( $source, array( 'crawler', 'category', 'operator' ), true );
		$db_source = $virtual ? 'crawler_code' : $source;
		$db_limit  = $virtual ? count( $codes ) : $limit;
		$rows      = $this->crawl_analytics->traffic_over_time( $period, $codes, $db_source, $metric_type, $db_limit );

		if ( $virtual ) {
			$attribute = array(
				'crawler'  => 'name',
				'category' => 'category',
				'operator' => 'company',
			)[ $source ];
			$listed    = array_column( $catalogue, $attribute, 'code' );
			$labels    = array();
			foreach ( $codes as $code ) {
				$labels[ $code ] = $listed[ UserAgentParser::listed_code( $code ) ?? '' ] ?? $code;
			}
			$rows = $this->regroup_metric_series( $rows, $labels, $limit );
		}

		return $this->fill_metric_series( $rows, $period );
	}

	/**
	 * Build the local crawled-path table.
	 *
	 * @return array{data:array<int,array<string,mixed>>,totalCount:int}
	 */
	private function most_crawled_paths_local( string $period, int $start, int $end, int $status, string $crawler_name, string $company, string $category ): array {
		return $this->crawl_analytics->paths( $period, $this->resolve_codes( $crawler_name, $company, $category ), $status, $start, $end );
	}

	/**
	 * Build the local normalized path-pattern table.
	 *
	 * @return array{data:array<int,array<string,mixed>>,totalCount:int}
	 */
	private function most_crawled_path_patterns_local( string $period, int $start, int $end, int $status, string $crawler_name, string $company, string $category ): array {
		$rows     = $this->crawl_analytics->path_rows( $period, $this->resolve_codes( $crawler_name, $company, $category ), $status );
		$patterns = array();
		foreach ( $rows as $row ) {
			$pattern = self::normalize_path( $row['path'] );
			if ( ! isset( $patterns[ $pattern ] ) ) {
				$patterns[ $pattern ]         = $row;
				$patterns[ $pattern ]['path'] = $pattern;
				continue;
			}
			$patterns[ $pattern ]['bytes_sent']       += $row['bytes_sent'];
			$patterns[ $pattern ]['success_requests'] += $row['success_requests'];
		}

		$patterns = array_values( $patterns );
		usort(
			$patterns,
			static function ( array $a, array $b ): int {
				$requests_order = $b['success_requests'] <=> $a['success_requests'];
				return 0 !== $requests_order ? $requests_order : strcmp( $a['path'], $b['path'] );
			}
		);

		return array(
			'data'       => array_slice( $patterns, max( 0, $start ), max( 0, $end - $start ) ),
			'totalCount' => count( $patterns ),
		);
	}

	/**
	 * Resolve catalogue filters to persisted crawler codes (groups expanded to members).
	 *
	 * @return string[]
	 */
	private function resolve_codes( string $crawler_name, string $company, string $category ): array {
		return UserAgentParser::stored_codes( array_column( $this->filtered_catalogue( $crawler_name, $company, $category ), 'code' ) );
	}

	/**
	 * Robots events store the listed code (a group, not its members), so their filter
	 * stays on listed codes; {@see self::resolve_codes()} would expand Other Crawlers
	 * into members no robots row carries and report a false zero.
	 *
	 * @return string[]
	 */
	private function robots_codes( string $crawler_name, string $company, string $category ): array {
		return array_column( $this->filtered_catalogue( $crawler_name, $company, $category ), 'code' );
	}

	/** Whether a listed code is a bucket row (Unknown Bots, Other Crawlers) rather than a crawler. */
	private static function is_bucket( string $code ): bool {
		return UserAgentParser::UNKNOWN_CRAWLER_CODE === $code || CrawlerSignatures::OTHER_CRAWLERS_CODE === $code;
	}

	/**
	 * Sum per-code totals into their listed row's code.
	 *
	 * @param array<string,int> $by_code
	 * @return array<string,int>
	 */
	private static function fold_totals( array $by_code ): array {
		$out = array();
		foreach ( $by_code as $code => $value ) {
			$listed = UserAgentParser::listed_code( (string) $code );
			if ( null !== $listed ) {
				$out[ $listed ] = ( $out[ $listed ] ?? 0 ) + $value;
			}
		}

		return $out;
	}

	/**
	 * Sum per-code company rows into their listed row's code.
	 *
	 * @param array<int,array{code:string,total_requests:int,success:int,prev_success:int}> $rows
	 * @return array<string,array{code:string,total_requests:int,success:int,prev_success:int}>
	 */
	private static function fold_company_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$listed = UserAgentParser::listed_code( $row['code'] );
			if ( null === $listed ) {
				continue;
			}
			$out[ $listed ]                    = $out[ $listed ] ?? array(
				'code'           => $listed,
				'total_requests' => 0,
				'success'        => 0,
				'prev_success'   => 0,
			);
			$out[ $listed ]['total_requests'] += $row['total_requests'];
			$out[ $listed ]['success']        += $row['success'];
			$out[ $listed ]['prev_success']   += $row['prev_success'];
		}

		return $out;
	}

	/**
	 * Sum per-code series point by point into their listed row's code.
	 *
	 * @param array<string,array<int,array{period:string,value:int}>> $by_code
	 * @return array<string,array<int,array{period:string,value:int}>>
	 */
	private static function fold_series( array $by_code ): array {
		$sums = array();
		foreach ( $by_code as $code => $series ) {
			$listed = UserAgentParser::listed_code( (string) $code );
			if ( null === $listed ) {
				continue;
			}
			foreach ( $series as $point ) {
				$sums[ $listed ][ $point['period'] ] = ( $sums[ $listed ][ $point['period'] ] ?? 0 ) + $point['value'];
			}
		}

		$out = array();
		foreach ( $sums as $listed => $points ) {
			foreach ( $points as $period_key => $value ) {
				$out[ $listed ][] = array(
					'period' => (string) $period_key,
					'value'  => $value,
				);
			}
		}

		return $out;
	}

	/**
	 * Filter the listed crawler catalogue by frontend filter values.
	 *
	 * @return array<int,array{code:string,name:string,company:string,category:string}>
	 */
	private function filtered_catalogue( string $crawler_name, string $company, string $category ): array {
		return array_values(
			array_filter(
				UserAgentParser::listed_crawlers(),
				static function ( array $row ) use ( $crawler_name, $company, $category ): bool {
					return ( '' === $crawler_name || $row['name'] === $crawler_name )
						&& ( '' === $company || $row['company'] === $company )
						&& ( '' === $category || $row['category'] === $category );
				}
			)
		);
	}

	/**
	 * Gap-fill every metric series.
	 *
	 * @param array<int,array<string,mixed>> $rows Metric rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function fill_metric_series( array $rows, string $period ): array {
		foreach ( $rows as &$row ) {
			$row['stats'] = TimeSeriesHelper::fill_value_gaps( $row['stats'], $period );
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Relabel and merge crawler-code series into catalogue dimensions.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<string,string>           $labels
	 * @return array<int,array<string,mixed>>
	 */
	private function regroup_metric_series( array $rows, array $labels, int $limit ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$label                      = $labels[ $row['label'] ] ?? $row['label'];
			$groups[ $label ]           = $groups[ $label ] ?? array(
				'label' => $label,
				'total' => 0,
				'stats' => array(),
			);
			$groups[ $label ]['total'] += $row['total'];
			foreach ( $row['stats'] as $point ) {
				$groups[ $label ]['stats'][ $point['period'] ] = ( $groups[ $label ]['stats'][ $point['period'] ] ?? 0 ) + $point['value'];
			}
		}

		foreach ( $groups as &$group ) {
			$group['stats'] = array_map(
				static function ( string $period_key, int $value ): array {
					return array(
						'period' => $period_key,
						'value'  => $value,
					);
				},
				array_keys( $group['stats'] ),
				array_values( $group['stats'] )
			);
		}
		unset( $group );

		$groups = array_values( $groups );
		usort(
			$groups,
			static function ( array $a, array $b ): int {
				$total_order = $b['total'] <=> $a['total'];
				return 0 !== $total_order ? $total_order : strcmp( $a['label'], $b['label'] );
			}
		);
		return array_slice( $groups, 0, max( 1, $limit ) );
	}

	private static function normalize_path( string $path ): string {
		$segments = explode( '/', $path );
		foreach ( $segments as &$segment ) {
			if ( 1 === preg_match( '/^\d+$/', $segment ) || 1 === preg_match( '/^[0-9a-f]{16,}$/i', str_replace( '-', '', $segment ) ) ) {
				$segment = '*';
			}
		}
		unset( $segment );
		return implode( '/', $segments );
	}

	/**
	 * Project remote total-request data to the frontend contract.
	 *
	 * @param array<string,mixed> $payload Remote payload.
	 * @return array<string,mixed>
	 */
	private function sanitize_total_requests_remote( array $payload ): array {
		$totals = is_array( $payload['total_requests'] ?? null ) ? $payload['total_requests'] : array();
		return array(
			'total_requests'       => array(
				'total_requests'   => (int) ( $totals['total_requests'] ?? 0 ),
				'success_requests' => (int) ( $totals['success_requests'] ?? 0 ),
				'blocked_requests' => (int) ( $totals['blocked_requests'] ?? 0 ),
			),
			'trend_total'          => self::sanitize_trend( $payload['trend_total'] ?? null ),
			'trend_success'        => self::sanitize_trend( $payload['trend_success'] ?? null ),
			'trend_blocked'        => self::sanitize_trend( $payload['trend_blocked'] ?? null ),
			'total_referrals'      => (int) ( $payload['total_referrals'] ?? 0 ),
			'trend_referrals'      => self::sanitize_trend( $payload['trend_referrals'] ?? null ),
			'request_time_series'  => array_map(
				static function ( $row ): array {
					return array(
						'period'           => (string) ( is_array( $row ) ? ( $row['period'] ?? '' ) : '' ),
						'total_request'    => (int) ( is_array( $row ) ? ( $row['total_request'] ?? 0 ) : 0 ),
						'success_requests' => (int) ( is_array( $row ) ? ( $row['success_requests'] ?? 0 ) : 0 ),
						'blocked_requests' => (int) ( is_array( $row ) ? ( $row['blocked_requests'] ?? 0 ) : 0 ),
					);
				},
				is_array( $payload['request_time_series'] ?? null ) ? array_values( $payload['request_time_series'] ) : array()
			),
			'referral_time_series' => self::sanitize_value_series( $payload['referral_time_series'] ?? null ),
		);
	}

	/**
	 * Project remote summary data to the frontend contract.
	 *
	 * @param array<string,mixed> $payload Remote payload.
	 * @return array<string,mixed>
	 */
	private function sanitize_crawlers_summary_remote( array $payload ): array {
		$top = is_array( $payload['top_status_code'] ?? null ) ? $payload['top_status_code'] : null;
		return array(
			'top_status_code' => null === $top ? null : array(
				'code'     => (int) ( $top['code'] ?? 0 ),
				'requests' => (int) ( $top['requests'] ?? 0 ),
			),
			'company_stats'   => array_map(
				static function ( $row ): array {
					$row      = is_array( $row ) ? $row : array();
					$crawlers = is_array( $row['crawlers'] ?? null ) ? $row['crawlers'] : array();
					return array(
						'company'          => (string) ( $row['company'] ?? '' ),
						'crawlers'         => array_map(
							static function ( $crawler ): array {
								return array(
									'name'           => (string) ( is_array( $crawler ) ? ( $crawler['name'] ?? '' ) : '' ),
									'total_requests' => (int) ( is_array( $crawler ) ? ( $crawler['total_requests'] ?? 0 ) : 0 ),
								);
							},
							array_values( $crawlers )
						),
						'success_requests' => (int) ( $row['success_requests'] ?? 0 ),
						'trend_success'    => self::sanitize_trend( $row['trend_success'] ?? null ),
						'total_referrals'  => (int) ( $row['total_referrals'] ?? 0 ),
						'trend_referrals'  => self::sanitize_trend( $row['trend_referrals'] ?? null ),
					);
				},
				is_array( $payload['company_stats'] ?? null ) ? array_values( $payload['company_stats'] ) : array()
			),
		);
	}

	/**
	 * Project remote metric-series data to the frontend contract.
	 *
	 * @param array<mixed> $payload Remote payload.
	 * @return array<int,array<string,mixed>>
	 */
	private function sanitize_metric_series_remote( array $payload ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();
				return array(
					'label' => (string) ( $row['label'] ?? '' ),
					'total' => (int) ( $row['total'] ?? 0 ),
					'stats' => self::sanitize_value_series( $row['stats'] ?? null ),
				);
			},
			array_values( $payload )
		);
	}

	/**
	 * Project remote referral data to the frontend contract.
	 *
	 * @param array<mixed> $payload Remote payload.
	 * @return array<int,array<string,mixed>>
	 */
	private function sanitize_referral_remote( array $payload ): array {
		return array_map(
			static function ( $row ): array {
				$row = is_array( $row ) ? $row : array();
				return array(
					'label'  => (string) ( $row['label'] ?? '' ),
					'total'  => (int) ( $row['total'] ?? 0 ),
					'series' => array_map(
						static function ( $series ): array {
							return array(
								'label' => (string) ( is_array( $series ) ? ( $series['label'] ?? '' ) : '' ),
								'total' => (int) ( is_array( $series ) ? ( $series['total'] ?? 0 ) : 0 ),
								'stats' => self::sanitize_value_series( is_array( $series ) ? ( $series['stats'] ?? null ) : null ),
							);
						},
						is_array( $row['series'] ?? null ) ? array_values( $row['series'] ) : array()
					),
				);
			},
			array_values( $payload )
		);
	}

	/**
	 * Project remote path rows to the frontend contract.
	 *
	 * @param array<string,mixed> $payload Remote payload.
	 * @return array{data:array<int,array<string,mixed>>,totalCount:int}
	 */
	private function sanitize_paths_remote( array $payload ): array {
		$rows = is_array( $payload['data'] ?? null ) ? $payload['data'] : array();
		return array(
			'data'       => array_map(
				static function ( $row ): array {
					$row = is_array( $row ) ? $row : array();
					return array(
						'path'             => (string) ( $row['path'] ?? '' ),
						'host'             => (string) ( $row['host'] ?? '' ),
						'content_type'     => (string) ( $row['content_type'] ?? '' ),
						'bytes_sent'       => (int) ( $row['bytes_sent'] ?? 0 ),
						'referral_traffic' => (int) ( $row['referral_traffic'] ?? 0 ),
						'success_requests' => (int) ( $row['success_requests'] ?? 0 ),
					);
				},
				array_values( $rows )
			),
			'totalCount' => (int) ( $payload['totalCount'] ?? 0 ),
		);
	}

	/**
	 * Project a remote trend to the lowercase frontend contract.
	 *
	 * @param mixed $trend
	 * @return array{direction:string,percent:float}
	 */
	private static function sanitize_trend( $trend ): array {
		$trend     = is_array( $trend ) ? $trend : array();
		$direction = strtolower( (string) ( $trend['direction'] ?? 'same' ) );
		return array(
			'direction' => in_array( $direction, array( 'up', 'down', 'same' ), true ) ? $direction : 'same',
			'percent'   => (float) ( $trend['percent'] ?? 0 ),
		);
	}

	/**
	 * Project a remote value series to the frontend contract.
	 *
	 * @param mixed $series
	 * @return array<int,array{period:string,value:int}>
	 */
	private static function sanitize_value_series( $series ): array {
		return array_map(
			static function ( $row ): array {
				return array(
					'period' => (string) ( is_array( $row ) ? ( $row['period'] ?? '' ) : '' ),
					'value'  => (int) ( is_array( $row ) ? ( $row['value'] ?? 0 ) : 0 ),
				);
			},
			is_array( $series ) ? array_values( $series ) : array()
		);
	}
}
