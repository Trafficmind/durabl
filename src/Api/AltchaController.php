<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\Challenge\AltchaService;
use Durabl\Plugin\Waf\Challenge\ChallengeService;

defined( 'ABSPATH' ) || exit;

class AltchaController extends RestController {

	public function __construct() {
		parent::__construct();
		$this->namespace = 'altcha/v1';
		$this->rest_base = '';
	}

	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/challenge',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_challenge' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			$this->namespace,
			'/verify',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'verify' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'payload' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	public function get_challenge(): \WP_REST_Response {
		$altcha    = new AltchaService( ChallengeService::get_altcha_key() );
		$challenge = $altcha->create_challenge();

		return new \WP_REST_Response( $challenge, 200 );
	}

	public function verify( \WP_REST_Request $request ): \WP_REST_Response {
		$payload = (string) $request->get_param( 'payload' );

		$altcha = new AltchaService( ChallengeService::get_altcha_key() );
		if ( ! $altcha->verify_solution( $payload ) ) {
			return new \WP_REST_Response( array( 'ok' => false ), 400 );
		}

		$waf_request = Request::instance();
		$token       = ChallengeService::generate_token(
			$waf_request->get_host(),
			$waf_request->get_user_agent(),
			$waf_request->get_ip()
		);

		return new \WP_REST_Response(
			array(
				'ok'    => true,
				'token' => $token,
				'ttl'   => ChallengeService::COOKIE_TTL,
			),
			200
		);
	}
}
