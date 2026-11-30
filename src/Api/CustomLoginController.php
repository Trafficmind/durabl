<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginSettings;
use Durabl\Plugin\Service\CustomLoginService;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings, the Custom login URL card.
 *
 * **`Scope::NETWORK` on both verbs, reads included** — one sign-in address rule for the
 * installation, on a tab only the network administrator is served, and the stored paths
 * are what keeps the sign-in page out of sight.
 */
class CustomLoginController extends RestController {

	/** @var CustomLoginService */
	private $service;

	public function __construct( CustomLoginService $service ) {
		$this->service = $service;
		parent::__construct();
		$this->rest_base = 'login-security/settings/custom-login';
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
					// Every field is optional and a body carrying none is refused: each path is
					// saved by its own button and the rest by the Settings draft.
					'args'                => array(
						'enabled'              => array(
							'type' => 'boolean',
						),
						'login_path'           => array(
							'type' => 'string',
						),
						'registration_path'    => array(
							'type' => 'string',
						),
						'old_address_behavior' => array(
							'type' => 'string',
							'enum' => CustomLoginSettings::OLD_ADDRESS_BEHAVIORS,
						),
						'redirect_url'         => array(
							'type' => 'string',
						),
					),
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->state(), 200 );
	}

	/**
	 * Store the fields the request carries.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$params = $request->get_params();
		$input  = array();

		foreach ( CustomLoginService::FIELDS as $field ) {
			if ( array_key_exists( $field, $params ) && null !== $params[ $field ] ) {
				$input[ $field ] = $params[ $field ];
			}
		}

		$result = $this->service->save( $input );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}
}
