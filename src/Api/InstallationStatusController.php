<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\DomainState;
use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Service\ConsentService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Service\TrafficAnalyticsService;
use Durabl\Plugin\Service\TrafficmindService;

defined( 'ABSPATH' ) || exit;

class InstallationStatusController extends RestController {

	public function __construct() {
		parent::__construct();
		$this->rest_base = 'installation/status';
	}

	public function register_routes(): void {
		$site = $this->require_all();

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $site,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		// Pure local reads: the last computed domain-assignment status — see
		// DomainSettingsService::refresh_assignment_status() for what recomputes it
		// (heartbeat and DNS-record mutations only; this endpoint never does the
		// upstream recompute itself) — plus the zone's binding lifecycle, which is
		// what tells a lapsed installation from a fresh or an unlinked one.
		$status = array_merge( TrafficmindService::status(), DomainState::installation_fields() );
		return new \WP_REST_Response( $status + self::source_flags(), 200 );
	}

	/**
	 * Which side measures this caller's figures, for the screens to say so.
	 *
	 * `analytics_source` is the report gate itself
	 * ({@see RemoteZoneService::reports_from_edge()}), resolved under the caller's
	 * own `X-TM-Scope` label — so each blog of a network reads its own answer, and
	 * a Network Admin screen the zone's. `edge_logging` is the other half of the
	 * same switch: once the host is proxied the request log and the RUM beacon
	 * stand down (`WafKernel::register()`, `MetricLogService::collection_active()`),
	 * so Live Traffic stops filling. It is this blog's answer, so a network-wide
	 * read never carries it: Live Traffic there spans every blog
	 * ({@see \Durabl\Plugin\Repository\Query\BlogScope::report_where()}),
	 * and the blogs the edge does not serve keep filling it.
	 *
	 * `country_detection` is the `geo_ip` consent
	 * ({@see \Durabl\Plugin\Tools\Ip\GeoIpResolver::country_for()}): without
	 * it the local pipeline resolves no visitor country, so local country rules
	 * never match and local country reports stay empty. One answer for the
	 * installation, carried here so a subsite screen can read it without `/consent`,
	 * which is network-scoped.
	 *
	 * `totals_partial` says the local figures of all traffic (requests, visitors) are
	 * incomplete: the log skips ordinary requests under `security_only`. The edge counts
	 * everything, so it is never set for a report read from there.
	 *
	 * @param  bool|null $reads_network Whether the caller reads the whole network;
	 *                                  null reads it off the request
	 *                                  ({@see PanelScope::reads_network()}). A page
	 *                                  render carries no label, so it states it.
	 * @return array{analytics_source:string,edge_logging:bool,country_detection:bool,totals_partial:bool}
	 */
	public static function source_flags( ?bool $reads_network = null ): array {
		$reads_network = $reads_network ?? PanelScope::reads_network();

		return array(
			'analytics_source'  => RemoteZoneService::reports_from_edge()
				? TrafficAnalyticsService::DATA_SOURCE_REMOTE
				: TrafficAnalyticsService::DATA_SOURCE_LOCAL,
			'edge_logging'      => ! $reads_network && AccessGate::domain_proxied(),
			'country_detection' => ConsentService::granted( ConsentService::AGREEMENT_GEO_IP ),
			'totals_partial'    => ! RemoteZoneService::reports_from_edge() && ! LiveTrafficSettingsService::logs_all_traffic(),
		);
	}
}
