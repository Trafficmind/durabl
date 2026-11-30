<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\NetworkSiteProbeService;
use Durabl\Plugin\Service\NetworkSitesService;

defined( 'ABSPATH' ) || exit;

/**
 * The network's sites and their binding to the edge.
 *
 * **Network-scoped throughout, reads included.** Every row here names a blog the
 * caller does not own, and every write moves a record in the one zone the whole
 * network runs behind; a subsite administrator has `manage_options` and would
 * otherwise be able to bind — or unbind — a sibling's host.
 */
class NetworkSitesController extends RestController {

	/** @var NetworkSitesService */
	private $service;

	/** @var NetworkSiteProbeService */
	private $probe;

	public function __construct( NetworkSitesService $service, NetworkSiteProbeService $probe ) {
		parent::__construct();
		$this->rest_base = 'network-sites';
		$this->service   = $service;
		$this->probe     = $probe;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $network,
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => 25,
							'minimum' => 1,
							'maximum' => 100,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/bind',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bind' ),
					'permission_callback' => $network,
					'args'                => $this->blog_ids_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/unbind',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'unbind' ),
					'permission_callback' => $network,
					'args'                => $this->blog_ids_args(),
				),
			)
		);

		// One row's "Check" button on the subdomain table, and the only write-shaped
		// route here that writes nothing: it asks
		// {@see \Durabl\Plugin\Service\NetworkSiteProbeService} for one host's
		// state and the panel stores it on its own registry row, which is what the
		// list projects back as `probe_state`/`probe_checked_at`. Reachable only by a
		// network administrator, and the panel refuses a host its zone does not
		// cover.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/check',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'check' ),
					'permission_callback' => $network,
					'args'                => array(
						'blog_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => $network,
					'args'                => array(
						'auto_bind' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);
	}

	public function get_items( $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->service->list( (int) $request->get_param( 'page' ), (int) $request->get_param( 'per_page' ) ),
			200
		);
	}

	/**
	 * Put the named blogs' hosts behind the edge.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bind( $request ) {
		$result = $this->service->bind( (array) $request->get_param( 'blog_ids' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Take the named blogs' hosts back off the edge; the records stay.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unbind( $request ) {
		$result = $this->service->unbind( (array) $request->get_param( 'blog_ids' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Probe one blog's host through the panel: does a request for it arrive here, and
	 * did it come through the edge. A host that answered nothing is a `200` carrying
	 * `probe_state: unreachable` — the DNS status the list shows says how the zone is
	 * configured, this says what actually happens.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function check( $request ) {
		$result = $this->probe->check( (int) $request->get_param( 'blog_id' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Read the network sites settings.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_settings( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->settings(), 200 );
	}

	/**
	 * Save whether a new blog is bound to the edge and answer the settings as stored.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function update_settings( $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->service->update_settings( (bool) $request->get_param( 'auto_bind' ) ),
			200
		);
	}

	/**
	 * Sites are addressed by `blog_id`, never by host: the host is resolved from
	 * this network's own `wp_blogs`, so no request shape can name a host outside
	 * it. The cap matches the service's, which matches the panel's.
	 *
	 * @return array<string, mixed>
	 */
	private function blog_ids_args(): array {
		return array(
			'blog_ids' => array(
				'type'     => 'array',
				'required' => true,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'minItems' => 1,
				'maxItems' => NetworkSitesService::BIND_BATCH_LIMIT,
			),
		);
	}
}
