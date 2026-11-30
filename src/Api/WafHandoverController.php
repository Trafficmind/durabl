<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\WafHandoverService;

defined( 'ABSPATH' ) || exit;

/**
 * `POST /waf/export` — run the move of the local WAF configuration into the bound
 * zone now, and answer with its state (`{ state, at, failed }`). The move is
 * requested and run on its own ({@see WafHandoverService}); the WAF page sends this
 * when it sees a pending move, and as "Try again" after a partial one; a zone bound
 * before the move existed gets its first one here too ({@see WafHandoverService::adopt_binding()}).
 * A complete move is answered as it stands, never repeated ({@see WafHandoverService::retry()}).
 * A run is time-limited, so the answer can be `pending` with the move continuing on its
 * own. Its progress is read from `GET /waf/enforcement`.
 *
 * `POST /waf/export/finish` ends a `partial` move without the items it could not move
 * — the operator's "use the zone's rules" — so the local copy takes over: an item not
 * saved in the zone is discarded from this server, and one whose deletion the zone
 * refused is restored ({@see WafHandoverService::finish_without_failed()}).
 * It is refused (409) unless every failure is a single row (`finishable` on the state).
 *
 * `POST /waf/export/settings` (`{ use: zone | local }`) answers the zone settings the
 * local copy keeps back because they are weaker than this server's — take the zone's,
 * or push this server's ({@see WafHandoverService::resolve_settings()}).
 */
class WafHandoverController extends RestController {

	/** @var WafHandoverService */
	private $service;

	public function __construct( WafHandoverService $service ) {
		parent::__construct();
		$this->rest_base = 'waf/export';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// The WAF is the network's: one rule set, one firewall, one Under Attack switch for
		// every site behind it, and a subsite gets no WAF page at all (`Admin::pages()`).
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'resolve_settings' ),
					'permission_callback' => $network,
					'args'                => array(
						'use' => array(
							'type'     => 'string',
							'enum'     => array( 'zone', 'local' ),
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/finish',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'finish' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	/**
	 * Finish a partial move without the items it could not move, and use the zone's rules.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function finish() {
		$result = $this->service->finish_without_failed();

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Resolve the difference between the zone's settings and this server's.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resolve_settings( \WP_REST_Request $request ) {
		$result = $this->service->resolve_settings( (string) $request->get_param( 'use' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Move the local WAF configuration into the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run() {
		$result = $this->service->retry();

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}
}
