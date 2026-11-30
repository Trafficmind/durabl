<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\ActionLogsService;

defined( 'ABSPATH' ) || exit;

/**
 * The audit log. Network-scoped, reads included: the log covers every blog of the
 * network and its page is the network admin's.
 */
class ActionLogController extends RestController {

	/** @var ActionLogsService */
	private $service;

	public function __construct( ActionLogsService $service ) {
		parent::__construct();
		$this->rest_base = 'tools/audit-log';
		$this->service   = $service;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/events',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_events' ),
				'permission_callback' => $network,
				'args'                => self::filter_args()
					+ array(
						// The next_cursor of the page before; none for the newest page.
						'cursor'   => array(
							'type'      => 'string',
							'maxLength' => 600,
							'default'   => '',
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 25,
						),
					),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_export' ),
				'permission_callback' => $network,
				'args'                => self::filter_args(),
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
						'mode'           => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => array(
								ActionLogsService::MODE_DISABLED,
								ActionLogsService::MODE_SIGNIFICANT,
								ActionLogsService::MODE_ALL,
							),
						),
						'retention_days' => array(
							'type' => 'integer',
							'enum' => ActionLogsService::RETENTION_PERIODS,
						),
					),
				),
			)
		);
	}

	/**
	 * One page of recorded events, newest first, and the cursor of the next one.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_events( $request ) {
		$result = $this->service->events(
			self::filters( $request ),
			(string) $request->get_param( 'cursor' ),
			(int) $request->get_param( 'per_page' )
		);

		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( null === $result ) {
			return ApiError::internal( 'action_log_read_failed' );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Every record matching the filters, as the CSV the tab saves.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_export( $request ) {
		$result = $this->service->export( self::filters( $request ) );

		if ( $result instanceof \WP_Error ) {
			return $result;
		}
		if ( null === $result ) {
			return ApiError::internal( 'action_log_export_failed' );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Read the audit log settings.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_settings( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->settings(), 200 );
	}

	/**
	 * Save the audit log mode and retention period and answer the settings as stored.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function update_settings( $request ): \WP_REST_Response {
		$settings = array( 'mode' => (string) $request->get_param( 'mode' ) );
		if ( null !== $request->get_param( 'retention_days' ) ) {
			$settings['retention_days'] = (int) $request->get_param( 'retention_days' );
		}
		$this->service->update_settings( $settings );

		return new \WP_REST_Response( $this->service->settings(), 200 );
	}

	/**
	 * The filters the list and the export share.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function filter_args(): array {
		return array(
			'from'     => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'to'       => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'category' => array(
				'type'    => 'string',
				'enum'    => array_merge( array( 'all' ), ActionLogsService::CATEGORIES ),
				'default' => 'all',
			),
			'search'   => array(
				'type'              => 'string',
				'default'           => '',
				// The panel matches 200 characters at most: a longer search would fail on a window read there.
				'maxLength'         => 200,
				// Named, or the sanitizer below would skip the schema and the bound with it.
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * The request's filters as the service takes them.
	 *
	 * @return array{from: string, to: string, category: string, search: string}
	 */
	private static function filters( \WP_REST_Request $request ): array {
		$category = (string) $request->get_param( 'category' );

		return array(
			'from'     => self::utc( $request->get_param( 'from' ) ),
			'to'       => self::utc( $request->get_param( 'to' ) ),
			'category' => 'all' !== $category ? $category : '',
			'search'   => trim( (string) $request->get_param( 'search' ) ),
		);
	}

	/**
	 * An ISO 8601 time as the UTC `Y-m-d H:i:s` the table stores, or `''` when absent.
	 *
	 * @param mixed $value
	 */
	private static function utc( $value ): string {
		$time = is_string( $value ) && '' !== $value ? rest_parse_date( $value ) : false;

		return false !== $time ? gmdate( 'Y-m-d H:i:s', $time ) : '';
	}
}
