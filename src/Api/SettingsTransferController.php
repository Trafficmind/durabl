<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\QuickActions\SettingsTransfer;

defined( 'ABSPATH' ) || exit;

/**
 * Export and import of the plugin's settings (Tools → Import/Export). Network-scoped on
 * every route: the settings are the installation's, and an import writes them through
 * routes that demand the same reach.
 */
class SettingsTransferController extends RestController {

	/** @var SettingsTransfer */
	private $transfer;

	public function __construct( SettingsTransfer $transfer ) {
		parent::__construct();
		$this->rest_base = 'settings-transfer';
		$this->transfer  = $transfer;
	}

	public function register_routes(): void {
		$network  = $this->require_all( Scope::requires( Scope::NETWORK ) );
		$document = array(
			'type'     => 'object',
			'required' => true,
		);
		// The parts to export, or to read from a document; the rest of it is ignored.
		$parts = array(
			'type'     => 'array',
			'items'    => array(
				'type' => 'string',
				'enum' => SettingsTransfer::PARTS,
			),
			'minItems' => 1,
			'default'  => SettingsTransfer::PARTS,
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/export',
			array(
				// A POST because every export is journaled.
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => $network,
				// Allow rules never travel: an export carries no switch for them.
				'args'                => array(
					'parts' => $parts,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => $network,
				'args'                => array(
					'document' => $document,
					'parts'    => $parts,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/import',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import' ),
				'permission_callback' => $network,
				'args'                => array(
					'document' => $document,
					'parts'    => $parts,
					'confirm'  => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * Build the settings export document, optionally with the WAF rules and the allow rules.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function export( $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->transfer->export( (array) $request->get_param( 'parts' ) ),
			200
		);
	}

	/**
	 * What importing the document would change.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( $request ) {
		$preview = $this->transfer->preview( $request->get_param( 'document' ), (array) $request->get_param( 'parts' ) );

		return is_wp_error( $preview ) ? $preview : new \WP_REST_Response( $preview, 200 );
	}

	/**
	 * Apply the document. Nothing is written without an explicit `confirm: true`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import( $request ) {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return ApiError::validation( 'settings_import_unconfirmed', __( 'Confirm the import to run it', 'durabl' ) );
		}

		$result = $this->transfer->import( $request->get_param( 'document' ), (array) $request->get_param( 'parts' ) );

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}
}
