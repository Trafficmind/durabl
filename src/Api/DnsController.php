<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\DnsService;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

class DnsController extends RestController {

	use MapsRemoteResult;

	private const RECORD_ID_PATTERN = '(?P<id>[^/]+)';

	/**
	 * Hard cap on the base64-encoded `file_base64` import payload. Sized to
	 * leave the decoded buffer (`IMPORT_DECODED_MAX_BYTES`) under ~6 MB after
	 * the 4:3 base64 expansion — bounds the worst-case peak memory while PHP
	 * holds both the encoded and decoded copies during `base64_decode`.
	 */
	private const IMPORT_BASE64_MAX_BYTES = 8 * 1024 * 1024;

	/** Hard cap on the decoded zone-file contents forwarded to the panel. */
	private const IMPORT_DECODED_MAX_BYTES = 6 * 1024 * 1024;

	/** @var DnsService */
	private $service;

	public function __construct( DnsService $service, RemoteZoneService $remote ) {
		parent::__construct();
		$this->rest_base = 'dns';
		$this->service   = $service;
		$this->remote    = $remote;
	}

	public function register_routes(): void {
		// The zone is the network's single bound domain; reads are scoped too, so
		// a blog admin can neither rewrite nor enumerate its DNS.
		$core_gate = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::EDGE ) );
		// The list alone is let through once the edge capability lapses: the zone keeps
		// answering for the domain, and its records — which the admin UI also exports
		// from this read — are what the operator needs before renewing or moving away.
		// Same reach; only the entitlement is relaxed, and only while a zone is bound.
		$read_gate = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature_or_bound_zone( FeaturesState::EDGE ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/records',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_records' ),
					'permission_callback' => $read_gate,
					'args'                => $this->list_args(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_record' ),
					'permission_callback' => $core_gate,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/records/bulk-delete',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'bulk_delete_records' ),
					'permission_callback' => $core_gate,
					'args'                => array(
						'ids' => array(
							'type'     => 'array',
							'required' => true,
							'minItems' => 1,
							'items'    => array( 'type' => array( 'string', 'integer' ) ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/records/import',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'import_records' ),
					'permission_callback' => $core_gate,
					'args'                => array(
						'file_base64'   => array(
							'type'     => 'string',
							'required' => true,
						),
						'file_name'     => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'proxy_enabled' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/records/' . self::RECORD_ID_PATTERN,
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_record' ),
					'permission_callback' => $core_gate,
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_record' ),
					'permission_callback' => $core_gate,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'patch_record' ),
					'permission_callback' => $core_gate,
				),
			)
		);

		$analytics_routes = array(
			'request'             => 'analytics_request',
			'query-name'          => 'analytics_query_name',
			'query-type'          => 'analytics_query_type',
			'query-source-ip'     => 'analytics_query_source_ip',
			'query-datacenter'    => 'analytics_query_datacenter',
			'query-response-code' => 'analytics_query_response_code',
			'query-statistic'     => 'analytics_query_statistic',
		);
		foreach ( $analytics_routes as $segment => $handler ) {
			register_rest_route(
				$this->namespace,
				'/' . $this->rest_base . '/analytics/' . $segment,
				array(
					array(
						'methods'             => \WP_REST_Server::READABLE,
						'callback'            => array( $this, $handler ),
						'permission_callback' => $core_gate,
						'args'                => 'request' === $segment ? $this->analytics_request_args() : $this->analytics_args(),
					),
				)
			);
		}
	}

	/**
	 * List one page of the zone's DNS records, filtered by search, type and proxy status.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_records( \WP_REST_Request $request ) {
		$proxy_status_raw = $request->get_param( 'proxy_status' );
		$proxy_status     = null;
		if ( is_string( $proxy_status_raw ) && '' !== $proxy_status_raw ) {
			$proxy_status = filter_var( $proxy_status_raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE );
		} elseif ( is_bool( $proxy_status_raw ) ) {
			$proxy_status = $proxy_status_raw;
		}

		$result = $this->service->list_records(
			(int) $request->get_param( '_start' ),
			(int) $request->get_param( '_end' ),
			$this->nullable_string( $request->get_param( 'search' ) ),
			$this->nullable_string( $request->get_param( 'type' ) ),
			$proxy_status
		);
		// A lapsed installation's read reports its own failure — a panel refusal as
		// kind `rejected` with the panel's status (ApiError::from_upstream(): a
		// zone-access refusal, never an upsell), an outage as 502 (see
		// DnsService::list_records()); everything else maps as before.
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->response_or_error( $result, 'records:list' );
	}

	/**
	 * Create a DNS record in the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_record( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->create_record( $this->record_payload( $request ) ),
			'records:create',
			201
		);
	}

	/**
	 * Replace a DNS record in the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_record( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->update_record(
				(string) $request->get_param( 'id' ),
				$this->record_payload( $request )
			),
			'records:update'
		);
	}

	/**
	 * Partially update a DNS record in the bound zone, such as its comment.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function patch_record( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->patch_record(
				(string) $request->get_param( 'id' ),
				$this->record_payload( $request )
			),
			'records:patch'
		);
	}

	/**
	 * Delete a DNS record from the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_record( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->delete_record( (string) $request->get_param( 'id' ) ),
			'records:delete'
		);
	}

	/**
	 * Delete several DNS records from the bound zone in one call.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk_delete_records( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->bulk_delete_records( (array) $request->get_param( 'ids' ) ),
			'records:bulk-delete'
		);
	}

	/**
	 * Import DNS records into the bound zone from an uploaded zone file.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_records( \WP_REST_Request $request ) {
		$file_base64 = (string) $request->get_param( 'file_base64' );
		if ( '' === $file_base64 ) {
			return ApiError::validation(
				'invalid_import_file',
				__( 'A file is required', 'durabl' )
			);
		}

		// Cap the encoded payload up-front: base64 expands the source 4:3, so an
		// 8 MB encoded cap pins decoded contents under ~6 MB and stops PHP from
		// holding both copies in memory while base64_decode runs. The decoded
		// size is re-validated below in case the encoded string was padded.
		if ( strlen( $file_base64 ) > self::IMPORT_BASE64_MAX_BYTES ) {
			return ApiError::too_large(
				'import_file_too_large',
				__( 'The import file is too large', 'durabl' )
			);
		}

		// Strict base64 decode rejects whitespace / non-alphabet chars — any
		// truncation or corruption of the wire payload becomes a 400 here
		// instead of an opaque parse failure on the upstream Go side. The
		// phpcs ignore is the standard pattern for legitimate binary
		// transport — we're decoding a user-supplied DNS zone file, not
		// loading code.
		$contents = base64_decode( $file_base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $contents || '' === $contents ) {
			return ApiError::validation(
				'invalid_import_file',
				__( 'File content is not valid base64 or is empty', 'durabl' )
			);
		}
		if ( strlen( $contents ) > self::IMPORT_DECODED_MAX_BYTES ) {
			return ApiError::too_large(
				'import_file_too_large',
				__( 'The import file is too large', 'durabl' )
			);
		}

		$filename      = (string) $request->get_param( 'file_name' );
		$proxy_enabled = (bool) $request->get_param( 'proxy_enabled' );

		return $this->response_or_error(
			$this->service->import_records( $contents, $filename, $proxy_enabled ),
			'records:import'
		);
	}

	/**
	 * Read the DNS analytics overview for the period, capped at the top-N limit.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_request( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_request(
				(string) $request->get_param( 'period' ),
				(int) $request->get_param( 'limit' )
			),
			'analytics:request'
		);
	}

	/**
	 * Read the per-query-name DNS query series for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_query_name( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_query_name(
				(string) $request->get_param( 'period' )
			),
			'analytics:query-name'
		);
	}

	/**
	 * Read the per-query-type DNS query series for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_query_type( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_query_type(
				(string) $request->get_param( 'period' )
			),
			'analytics:query-type'
		);
	}

	/**
	 * Read the per-source-IP DNS query series for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_query_source_ip( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_query_source_ip(
				(string) $request->get_param( 'period' )
			),
			'analytics:query-source-ip'
		);
	}

	/**
	 * Read the per-datacenter DNS query series for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_query_datacenter( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_query_datacenter(
				(string) $request->get_param( 'period' )
			),
			'analytics:query-datacenter'
		);
	}

	/**
	 * Read the per-response-code DNS query series for the period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_query_response_code( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_query_response_code(
				(string) $request->get_param( 'period' )
			),
			'analytics:query-response-code'
		);
	}

	/**
	 * Read the DNS query totals and unique source and datacenter counts.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function analytics_query_statistic( \WP_REST_Request $request ) {
		return $this->response_or_error(
			$this->service->analytics_query_statistic(
				(string) $request->get_param( 'period' )
			),
			'analytics:query-statistic'
		);
	}

	/**
	 * Collect the record write-payload from the request. DNS record shapes
	 * vary per `type` (A, CAA, MX, …), so we forward whatever the frontend
	 * sent and let the platform validate the per-type contract.
	 *
	 * @return array<string, mixed>
	 */
	private function record_payload( \WP_REST_Request $request ): array {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = $request->get_body_params();
		}
		return is_array( $params ) ? $params : array();
	}

	/**
	 * Cast empty strings (REST default for unset params) to null so the
	 * service can omit the filter from the upstream query instead of
	 * forwarding an empty value that the Go-side `omitempty` validators
	 * could choke on.
	 *
	 * @param mixed $value
	 */
	private function nullable_string( $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		$value = trim( (string) $value );
		return '' === $value ? null : $value;
	}

	/**
	 * Shared args for the per-tab analytics endpoints: `period` (enum).
	 *
	 * No timezone among them: the zone the panel buckets by is the site's, added to
	 * every outgoing call by {@see \Durabl\Plugin\Client\SiteTimeZone}, so a
	 * caller has nothing to state and cannot state it wrong.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function analytics_args(): array {
		return array(
			'period' => array(
				'type'              => 'string',
				'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
				'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * Args for GET /dns/analytics/request. Adds the `limit` top-N cap on
	 * top of the shared period arg.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function analytics_request_args(): array {
		return $this->analytics_args() + array(
			'limit' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 5,
			),
		);
	}

	/**
	 * REST argument schema for GET /dns/records. `search` and `type` are
	 * free-form sanitised strings (platform owns the per-type enum and
	 * the search algorithm). `proxy_status` is left untyped — the handler
	 * decodes the tri-state itself; declaring it `boolean` here would
	 * coerce the unset case to `false` and apply an unintended filter.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_args(): array {
		return array(
			'_start'       => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
			'_end'         => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 10,
			),
			'search'       => array(
				'type'    => 'string',
				'default' => '',
			),
			'type'         => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'proxy_status' => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}
}
