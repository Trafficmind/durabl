<?php

namespace Durabl\Plugin\Notifications\Events\Firewall;

use Durabl\Plugin\Notifications\Report\SecurityReportRows;
use Durabl\Plugin\Repository\RequestLogsRepository;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\FirewallEventPresenter;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;
use Durabl\Plugin\Tools\Utf8;

defined( 'ABSPATH' ) || exit;

/**
 * What the request log can say about the blocked requests of a time window, for the
 * `firewall.attack_threshold` email: which layers blocked how many, which addresses were
 * blocked most (with their country), from how many addresses and countries, and which paths
 * were targeted most (never with their query: spec D8).
 *
 * Best effort and bounded. Four grouped reads over the window (`created_at` leads the log's
 * keys), each at most {@see self::LIMIT} rows, and an empty list where nothing is recorded — the
 * log may be off, in a mode that keeps no blocked rows, or the rows of the request that crossed
 * the threshold are not written yet (the recorder commits after `shutdown`). It never is the
 * count: the threshold's own counter is. The rows have the counter's installation scope, and the
 * AI crawler layer is left out like it is from the count.
 */
class BlockSummary {

	public const LIMIT = 5;

	/** Request URIs read before they are folded into paths (a query makes one path several URIs). */
	private const URI_ROWS = 20;

	/** Every country code there is, so the named ones can be counted. */
	private const COUNTRY_ROWS = 300;

	/** The event contract's bound on a path. */
	private const MAX_PATH_BYTES = 200;

	/** Layers read before the cut to {@see self::LIMIT}: one row per block type at most. */
	private const LAYER_ROWS = 20;

	/** @var RequestLogsRepository */
	private $logs;

	/** @var FirewallEventPresenter|null */
	private $presenter;

	public function __construct( RequestLogsRepository $logs, ?FirewallEventPresenter $presenter = null ) {
		$this->logs      = $logs;
		$this->presenter = $presenter;
	}

	/**
	 * The layers, addresses and paths behind the blocked requests since a moment. The two counts
	 * are left out when the log cannot answer them.
	 *
	 * @param int $since Unix time the window starts at.
	 * @return array<string,mixed> `top_layers`, `top_ips` (`{ip, country?, count}`), `top_urls`
	 *                             (`{path, count}`) and, when read, `source_ips` and `countries`.
	 */
	public function for_window( int $since ): array {
		$until  = time();
		$layers = array();
		$ips    = array();
		$paths  = array();
		$counts = array();
		$recent = array();

		try {
			$by_layer = $this->grouped( $since, $until, RequestLogsRepository::GROUP_SYSTEM_TYPE, self::LAYER_ROWS );
			foreach ( $by_layer['data'] as $row ) {
				if ( '' !== $row['group_value'] ) {
					$layers[] = array(
						'layer' => $row['group_value'],
						'count' => (int) $row['requests'],
					);
				}
			}

			$by_ip = $this->grouped( $since, $until, RequestLogsRepository::GROUP_IP, self::LIMIT );
			foreach ( $by_ip['data'] as $row ) {
				if ( '' !== $row['group_value'] ) {
					$ips[] = array_filter(
						array(
							'ip'      => $row['group_value'],
							'country' => strtoupper( GeoIpResolver::country_for( $row['group_value'] ) ),
							'count'   => (int) $row['requests'],
						),
						static function ( $value ): bool {
							return '' !== $value;
						}
					);
				}
			}
			$counts['source_ips'] = (int) $by_ip['total'];

			// An unknown country is a group of its own: count the named ones (fewer than 300 exist).
			$by_country          = $this->grouped( $since, $until, RequestLogsRepository::GROUP_COUNTRY, self::COUNTRY_ROWS );
			$counts['countries'] = count( array_diff( array_column( $by_country['data'], 'group_value' ), array( '' ) ) );

			$by_uri = $this->grouped( $since, $until, RequestLogsRepository::GROUP_URI, self::URI_ROWS );
			foreach ( $by_uri['data'] as $row ) {
				$path = (string) wp_parse_url( $row['group_value'], PHP_URL_PATH );
				if ( '' !== $path ) {
					$paths[ $path ] = ( $paths[ $path ] ?? 0 ) + (int) $row['requests'];
				}
			}
		} catch ( \Throwable $throwable ) {
			// A summary is an extra: the email goes out without it.
			return array(
				'top_layers' => array(),
				'top_ips'    => array(),
				'top_urls'   => array(),
			);
		}

		if ( null !== $this->presenter ) {
			try {
				$rows = $this->logs->find_blocked(
					$since,
					$until,
					self::LIMIT,
					RequestLogType::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER
				);
				if ( null === $rows ) {
					throw new \RuntimeException( 'The recent blocked requests could not be read.' );
				}
				$events = $this->presenter->present_events( $rows );
				foreach ( $rows as $index => $row ) {
					$recent[] = SecurityReportRows::blocked_request( $row, $events[ $index ] ?? array() );
				}
			} catch ( \Throwable $throwable ) {
				// The recent blocks are an extra of the summary: it goes out without them.
				$recent = array();
			}
		}
		arsort( $paths );

		$urls = array();
		foreach ( array_slice( $paths, 0, self::LIMIT, true ) as $path => $count ) {
			$urls[] = array(
				'path'  => Utf8::cut( (string) $path, self::MAX_PATH_BYTES ),
				'count' => $count,
			);
		}

		return array(
			'top_layers'     => array_slice( $layers, 0, self::LIMIT ),
			'top_ips'        => $ips,
			'top_urls'       => $urls,
			'recent_blocked' => $recent,
		) + $counts;
	}

	/**
	 * Read one blocked-request group at installation scope.
	 *
	 * @return array{data:array<int,array{group_by:string,group_value:string,requests:int}>,total:int}
	 */
	private function grouped( int $since, int $until, string $group_by, int $limit ): array {
		$rows = $this->logs->find_blocked_grouped(
			$since,
			$until,
			$group_by,
			$limit,
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER
		);
		if ( null === $rows ) {
			throw new \RuntimeException( 'The blocked request groups could not be read.' );
		}

		return $rows;
	}
}
