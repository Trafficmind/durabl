<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Notifications\NotificationUnsubscribe;

defined( 'ABSPATH' ) || exit;

/**
 * Public, code-confirmed removal of an additional notification recipient. The answers do not
 * depend on whether the address is listed: the model is {@see NotificationUnsubscribe}'s.
 */
class NotificationUnsubscribeController extends RestController {

	public const PUBLIC_NAMESPACE = 'durabl-unsubscribe/v1';

	/** @var NotificationUnsubscribe */
	private $unsubscribe;

	public function __construct( NotificationUnsubscribe $unsubscribe ) {
		parent::__construct();
		$this->namespace   = self::PUBLIC_NAMESPACE;
		$this->unsubscribe = $unsubscribe;
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/request',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'request_code' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'email' => $this->email_arg() ),
			)
		);
		register_rest_route(
			$this->namespace,
			'/verify',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'verify_code' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'email' => $this->email_arg(),
					'code'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => function ( $value ): bool {
							return 1 === preg_match( '/^\d{6}$/', (string) $value );
						},
					),
				),
			)
		);
	}

	/**
	 * Request an unsubscribe code. The service answers every valid address alike and never
	 * throws ({@see NotificationUnsubscribe}).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function request_code( \WP_REST_Request $request ) {
		$result = $this->unsubscribe->request(
			(string) $request->get_param( 'email' ),
			Request::instance()->get_ip()
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Verify an unsubscribe code. Every failure is the service's one `403 invalid_code`.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function verify_code( \WP_REST_Request $request ) {
		$result = $this->unsubscribe->verify(
			(string) $request->get_param( 'email' ),
			(string) $request->get_param( 'code' )
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * The email argument schema.
	 *
	 * @return array<string,mixed>
	 */
	private function email_arg(): array {
		return array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_email',
			'validate_callback' => function ( $value ): bool {
				return (bool) is_email( sanitize_email( (string) $value ) );
			},
		);
	}
}
