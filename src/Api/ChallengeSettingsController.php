<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\ChallengeSettingsService;

defined( 'ABSPATH' ) || exit;

class ChallengeSettingsController extends RestController {


	/**
	 * The captcha types the panel speaks, and the only values this route accepts.
	 * One source for the route's `enum` and the handler's own check — WordPress
	 * enforces neither for hand-written `args`, so the two must not drift.
	 */
	private const CAPTCHA_TYPES = array( '', 'challenge' );

	/** @var ChallengeSettingsService */
	private $service;

	public function __construct( ChallengeSettingsService $service ) {
		parent::__construct();
		$this->rest_base = 'challenge-settings';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// The WAF is the network's: one rule set, one firewall, one Under Attack switch for
		// every site behind it — so reads are network-scoped too, and a subsite gets no WAF
		// page at all (`Admin::pages()`).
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
						'enabled' => array(
							'type' => 'boolean',
						),
						'type'    => array(
							'type' => 'string',
							'enum' => self::CAPTCHA_TYPES,
						),
					),
				),
			)
		);
	}

	/**
	 * Return the challenge settings from the set that owns the configuration
	 * (the bound zone or the local tables, `remote_or_local()`).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		return rest_ensure_response( $this->service->get() );
	}

	/**
	 * Update the challenge switch and challenge type.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$enabled = $request->get_param( 'enabled' );
		$type    = $request->get_param( 'type' );

		if ( null === $type && null === $enabled ) {
			return ApiError::validation(
				'rest_missing_callback_param',
				__( 'Specify either `enabled` or `type`', 'durabl' ),
				array(
					'params' => array( 'enabled', 'type' ),
				)
			);
		}

		if ( null !== $type && ! in_array( $type, self::CAPTCHA_TYPES, true ) ) {
			return ApiError::validation(
				'rest_invalid_param',
				__( 'The selected firewall challenge type is not supported', 'durabl' ),
				array(
					'params' => array( 'type' => __( 'The selected firewall challenge type is not supported', 'durabl' ) ),
				)
			);
		}

		// Normalize: accept either { enabled: true } or { type: 'challenge' }.
		$captcha_type = null !== $type ? $type : ( (bool) $enabled ? 'challenge' : '' );

		$error = $this->service->update( $captcha_type );
		if ( null !== $error ) {
			return $error;
		}

		// The write landed; a failed confirming read must not report it as a
		// failed save, so answer with what was stored.
		$settings = $this->service->get();

		return rest_ensure_response(
			$settings instanceof \WP_Error ? array( 'enabled' => 'challenge' === $captcha_type ) : $settings
		);
	}
}
