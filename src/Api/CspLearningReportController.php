<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\Hardening\CspLearningReport;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Service\CspLearningService;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Public report route of CSP (Content Security Policy) learning mode
 * (`POST csp-learning/v1/report`): the collector script posts the sources a page loaded
 * ({@see CspLearningReport} has the packet).
 *
 * Public by necessity: the senders are the site's visitors. Hardened in place, like the
 * RUM beacon: the handler answers 204 with no body, whatever happened, so a sender learns
 * nothing (a body that is not valid JSON under a JSON `Content-Type` is answered 400 by
 * WordPress before the handler runs); it writes only while a session runs; a packet a
 * browser sent from another site is dropped ({@see self::cross_site()}), so a foreign
 * page cannot make its own visitors report sources here; a body over
 * {@see CspLearningReport::MAX_BYTES} is ignored (WordPress has already decoded it, so the
 * limit bounds what is parsed and written, not what is read) and only JSON is read; every
 * item is checked against closed lists and a strict host grammar; the session limits and
 * per-client budgets of new sources and pages bound what anyone can add
 * ({@see CspLearningService::record()}); and `RestThrottle` limits the route per client
 * before it is dispatched.
 */
class CspLearningReportController extends RestController {

	/** @var CspLearningService */
	private $learning;

	public function __construct( CspLearningService $learning ) {
		parent::__construct();
		$this->learning = $learning;
	}

	public function register_routes(): void {
		register_rest_route(
			CspLearning::REPORT_NAMESPACE,
			CspLearning::REPORT_ROUTE,
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'report' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Record one packet sent from this site while a session runs. Always 204.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function report( $request ): \WP_REST_Response {
		if ( self::cross_site( $request ) ) {
			return new \WP_REST_Response( null, 204 );
		}

		if ( strlen( $request->get_body() ) <= CspLearningReport::MAX_BYTES && $this->learning->is_running() ) {
			$report = CspLearningReport::parse( $request->get_json_params(), home_url( '/' ), is_multisite() );
			if ( null !== $report ) {
				$this->learning->record( $report, self::client() );
			}
		}

		return new \WP_REST_Response( null, 204 );
	}

	/**
	 * Whether a browser sent the packet from a page of another site: `Sec-Fetch-Site` is
	 * `cross-site`, or an `Origin` is present and is not this blog's origin. A request
	 * with neither header (an older browser, the start's self-check) is not refused.
	 *
	 * @param \WP_REST_Request $request
	 */
	private static function cross_site( $request ): bool {
		$fetch_site = $request->get_header( 'sec_fetch_site' );
		if ( null !== $fetch_site && 'cross-site' === strtolower( trim( $fetch_site ) ) ) {
			return true;
		}

		$origin = $request->get_header( 'origin' );

		return null !== $origin && ! CspLearningReport::is_home_origin( $origin, home_url( '/' ) );
	}

	/**
	 * The client as {@see RestThrottle} keys it: the address subject (an IPv6 address as
	 * its /64), the raw address when it does not parse, '' without one.
	 */
	private static function client(): string {
		$ip      = Request::instance()->get_ip();
		$subject = IpUtil::subject( $ip );

		return '' !== $subject ? $subject : $ip;
	}
}
