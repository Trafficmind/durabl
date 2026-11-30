<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\OWASPSettingsService;

defined( 'ABSPATH' ) || exit;

class OWASPSettingsController extends RestController {


	/** @var OWASPSettingsService */
	private $service;

	public function __construct( OWASPSettingsService $service ) {
		parent::__construct();
		$this->rest_base = 'owasp-settings';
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
					'args'                => $this->update_args(),
				),
			)
		);
	}

	/**
	 * Return the OWASP engine settings from the set that owns the configuration
	 * (the bound zone or the local tables, `remote_or_local()`).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		return rest_ensure_response( $this->service->get() );
	}

	/**
	 * Update the OWASP engine mode, paranoia level and anomaly threshold.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$data  = array(
			'mode'              => (string) $request->get_param( 'mode' ),
			'paranoia_level'    => (int) $request->get_param( 'paranoia_level' ),
			'anomaly_threshold' => (int) $request->get_param( 'anomaly_threshold' ),
		);
		$error = $this->service->update( $data );

		if ( null !== $error ) {
			return $error;
		}

		// The write landed; a failed confirming read must not report it as a
		// failed save, so answer with what was stored.
		$settings = $this->service->get();

		return rest_ensure_response( $settings instanceof \WP_Error ? $data : $settings );
	}

	/** The anomaly thresholds the WAF Rules screen offers. */
	private const ANOMALY_THRESHOLD_PRESETS = array( 5, 25, 40, 60 );

	/**
	 * The presets, plus the threshold stored now: one outside them arrives only from the
	 * zone's copy (the panel accepts any positive threshold), and the screen shows it as
	 * "Custom (N)" and sends it back unchanged with every other setting — refusing it would
	 * leave the mode and the paranoia level impossible to change without dropping it.
	 *
	 * @return list<int>
	 */
	private static function anomaly_threshold_choices(): array {
		$stored = OWASPSettingsService::anomaly_threshold();

		return in_array( $stored, self::ANOMALY_THRESHOLD_PRESETS, true ) || $stored < 1
			? self::ANOMALY_THRESHOLD_PRESETS
			: array_merge( self::ANOMALY_THRESHOLD_PRESETS, array( $stored ) );
	}

	/**
	 * Each argument has its own `sanitize_callback`, so core validates none of them against
	 * its schema unless asked to: the `validate_callback` is what holds the `enum` and the
	 * bounds, for a direct write and for a settings import alike.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'mode'              => array(
				'type'              => 'string',
				'required'          => true,
				'enum'              => array(
					OWASPSettingsService::OWASP_MODE_OFF,
					OWASPSettingsService::OWASP_MODE_LOG,
					OWASPSettingsService::OWASP_MODE_BLOCK,
				),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'paranoia_level'    => array(
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => 1,
				'maximum'           => 4,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => static function ( $v ) {
					return (int) $v;
				},
			),
			'anomaly_threshold' => array(
				'type'              => 'integer',
				'required'          => true,
				'enum'              => self::anomaly_threshold_choices(),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => static function ( $v ) {
					return (int) $v;
				},
			),
		);
	}
}
