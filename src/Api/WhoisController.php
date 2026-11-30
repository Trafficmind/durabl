<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\WhoisService;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Whois Lookup (`GET /tools/whois?query=`): the public registry record of
 * an IP address or a domain, from the panel or, when it cannot answer, looked up
 * here over RDAP. Network-scoped: a subsite has no Tools page, and every lookup
 * spends the installation's budget with the panel.
 */
class WhoisController extends RestController {

	/** @var WhoisService */
	private $service;

	public function __construct( WhoisService $service ) {
		parent::__construct();
		$this->rest_base = 'tools/whois';
		$this->service   = $service;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'lookup' ),
					'permission_callback' => $this->require_all( Scope::requires( Scope::NETWORK ) ),
					'args'                => array(
						'query' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Look the query up.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function lookup( \WP_REST_Request $request ) {
		$record = $this->service->lookup( (string) $request->get_param( 'query' ) );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		return new \WP_REST_Response( $record, 200 );
	}
}
