<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Access\SubsiteAccessPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * The network's subsite visibility policy: how much of the plugin a subsite
 * administrator is offered ({@see SubsiteAccessPolicy}).
 *
 * Network-scoped on both verbs, reads included — one network, one answer, and the
 * Settings page it is rendered on is registered in the network admin only. The
 * policy this controller writes never applies to it: a caller who may change it
 * holds network reach, which is the exemption itself.
 */
class SubsiteAccessController extends RestController {

	public function __construct() {
		parent::__construct();
		$this->rest_base = 'subsite-access';
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $network,
					'args'                => array(
						'access' => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => SubsiteAccessPolicy::values(),
						),
					),
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * Save the subsite visibility policy after checking it against the accepted values.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		// The `enum` above is declarative only — WordPress attaches no
		// `validate_callback` to hand-written `args` — so the accepted set is enforced
		// here rather than trusted. `sanitize_key()` is the boundary: the value ends up
		// in a network option every menu build reads.
		$access = sanitize_key( (string) $request->get_param( 'access' ) );

		if ( ! in_array( $access, SubsiteAccessPolicy::values(), true ) ) {
			return ApiError::validation(
				'invalid_subsite_access',
				__( 'Unknown site access policy.', 'durabl' )
			);
		}

		SubsiteAccessPolicy::save( $access );

		return new \WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * The one payload both verbs answer with: the stored policy, read back rather
	 * than echoed, so a refused or normalised write cannot look like it stuck.
	 *
	 * @return array<string, string>
	 */
	private function state(): array {
		return array( 'access' => SubsiteAccessPolicy::current() );
	}
}
