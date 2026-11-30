<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaPolicy;
use Durabl\Plugin\LoginSecurity\Recaptcha\RecaptchaVerifier;
use Durabl\Plugin\Service\RecaptchaSettingsService;
use Durabl\Plugin\Service\RecaptchaStatsService;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings, the reCAPTCHA card: its settings and its score chart.
 *
 * **`Scope::NETWORK` on every route, reads included** — one login policy for the
 * installation, on a tab only the network administrator is served, and a chart counting
 * the whole network's sign-ins.
 */
class RecaptchaController extends RestController {

	/** @var RecaptchaSettingsService */
	private $settings;
	/** @var RecaptchaStatsService */
	private $stats;

	public function __construct(
		RecaptchaSettingsService $settings,
		RecaptchaStatsService $stats
	) {
		$this->settings = $settings;
		$this->stats    = $stats;
		parent::__construct();
		$this->rest_base = 'login-security';
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings/recaptcha',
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
					'args'                => self::settings_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/recaptcha/stats',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_stats' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'reset_stats' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->settings->get(), 200 );
	}

	/**
	 * Every field but `secret_key` and `key_check_token` is required and bounded by
	 * {@see self::settings_args()}; an out-of-range value is refused with
	 * `rest_invalid_param`, never clamped.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$secret = $request->get_param( 'secret_key' );
		$token  = $request->get_param( 'key_check_token' );

		$result = $this->settings->update(
			array(
				'enabled'         => (bool) $request->get_param( 'enabled' ),
				'site_key'        => (string) $request->get_param( 'site_key' ),
				'secret_key'      => is_string( $secret ) ? $secret : null,
				'key_check_token' => is_string( $token ) ? $token : null,
				'threshold'       => (float) $request->get_param( 'threshold' ),
				'test_mode'       => (bool) $request->get_param( 'test_mode' ),
			)
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Return the reCAPTCHA score histogram of this network.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_stats( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$histogram = $this->stats->histogram();
		if ( null === $histogram ) {
			return ApiError::internal( 'recaptcha_stats_unavailable' );
		}

		return new \WP_REST_Response( $histogram, 200 );
	}

	/**
	 * Reset the reCAPTCHA score counters of this network.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reset_stats( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! $this->stats->reset() ) {
			return ApiError::internal( 'recaptcha_stats_not_reset' );
		}

		return new \WP_REST_Response( array( 'reset' => true ), 200 );
	}

	/**
	 * A key is empty or 40 characters of Google's alphabet, surrounding whitespace aside.
	 *
	 * @param mixed $value
	 * @return bool|\WP_Error
	 */
	public static function validate_key( $value ) {
		if ( null === $value || ( is_string( $value ) && ( '' === trim( $value ) || RecaptchaPolicy::is_key( trim( $value ) ) ) ) ) {
			return true;
		}

		return ApiError::validation(
			'rest_invalid_param',
			__( 'A key is 40 characters: letters, digits, hyphens and underscores', 'durabl' )
		);
	}

	/**
	 * A key as stored: surrounding whitespace dropped.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function sanitize_key( $value ) {
		return is_string( $value ) ? trim( $value ) : $value;
	}

	/**
	 * The settings form, one entry per field.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function settings_args(): array {
		$flag = array(
			'type'     => 'boolean',
			'required' => true,
		);
		$key  = array(
			'validate_callback' => array( self::class, 'validate_key' ),
			'sanitize_callback' => array( self::class, 'sanitize_key' ),
		);

		return array(
			'enabled'         => $flag,
			'site_key'        => array_merge(
				$key,
				array(
					'type'     => 'string',
					'required' => true,
				)
			),
			'secret_key'      => array_merge( $key, array( 'type' => array( 'string', 'null' ) ) ),
			// Minted on the settings screen with the site key being saved; a changed pair needs it.
			'key_check_token' => array(
				'type'      => array( 'string', 'null' ),
				'maxLength' => RecaptchaVerifier::MAX_TOKEN_LENGTH,
				'pattern'   => RecaptchaVerifier::TOKEN_PATTERN,
			),
			'threshold'       => array(
				'type'     => 'number',
				'required' => true,
				'enum'     => RecaptchaPolicy::thresholds(),
			),
			'test_mode'       => $flag,
		);
	}
}
