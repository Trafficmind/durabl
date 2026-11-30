<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\IgnoreRulesService;
use Durabl\Plugin\Service\LiveTrafficLogService;
use Durabl\Plugin\Service\LiveTrafficSettingsService;

defined( 'ABSPATH' ) || exit;

class LiveTrafficSettingsController extends RestController {

	/** @var LiveTrafficSettingsService */
	private $service;

	/** @var LiveTrafficLogService */
	private $log;

	/** @var IgnoreRulesService */
	private $rules;

	public function __construct( LiveTrafficSettingsService $service, LiveTrafficLogService $log, IgnoreRulesService $rules ) {
		parent::__construct();
		$this->rest_base = 'live-traffic-settings';
		$this->service   = $service;
		$this->log       = $log;
		$this->rules     = $rules;
	}

	public function register_routes(): void {
		// Network-scoped throughout, reads included. Every field on this screen describes
		// the shared request log and minimal measurements — what goes into them, retention,
		// and the static-file prefix the server routes — so there is nothing here for a
		// single blog to own. The Live Traffic listing (`RequestLogsController`) is
		// network-scoped as well.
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

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/usage',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_usage' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/entries',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'clear_entries' ),
				'permission_callback' => $network,
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/ignore-rules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_rules' ),
					'permission_callback' => $network,
					'args'                => array(
						'search'   => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => IgnoreRulesService::MAX_RULES,
							'default' => 10,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_rule' ),
					'permission_callback' => $network,
					'args'                => self::rule_args( true ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/ignore-rules/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_rule' ),
					'permission_callback' => $network,
					'args'                => self::rule_args( false ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_rule' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->service->get(), 200 );
	}

	/**
	 * Entries the log holds against its row limit.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_usage( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$usage = $this->log->usage();
		return is_wp_error( $usage ) ? $usage : new \WP_REST_Response( $usage, 200 );
	}

	/**
	 * Delete every log entry.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function clear_entries( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$result = $this->log->clear();
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * One page of the ignore rules.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_rules( $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->rules->list(
				(string) $request->get_param( 'search' ),
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' )
			),
			200
		);
	}

	/**
	 * Create an ignore rule.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_rule( $request ) {
		$rule = $this->rules->create(
			(string) $request->get_param( 'name' ),
			(string) $request->get_param( 'expression' ),
			(bool) $request->get_param( 'enabled' )
		);
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 201 );
	}

	/**
	 * Change an ignore rule.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_rule( $request ) {
		$fields = array();
		foreach ( array( 'name', 'expression', 'enabled' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$fields[ $key ] = $request->get_param( $key );
			}
		}

		$rule = $this->rules->update( (int) $request->get_param( 'id' ), $fields );
		return is_wp_error( $rule ) ? $rule : new \WP_REST_Response( $rule, 200 );
	}

	/**
	 * Delete an ignore rule.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_rule( $request ) {
		$deleted = $this->rules->delete( (int) $request->get_param( 'id' ) );
		return is_wp_error( $deleted ) ? $deleted : new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * Saves the screen. The response is an envelope rather than the bare settings, because
	 * switching the static-file feature on only works if a prefixed URL reaches PHP here —
	 * the service probes and rolls the switch back when it does not
	 * ({@see LiveTrafficSettingsService::update()}).
	 *
	 * A refused switch is **not** an error status: the answer is `static_proxy_check.ok`
	 * next to the settings that did stick, and null when nothing needed proving. A
	 * refusal by the local access policy also carries `access_refused` and the refusing
	 * file's path relative to the document root as `access_config`
	 * ({@see \Durabl\Plugin\Tools\StaticProxyProbe::calibrate()}).
	 */
	public function update_item( $request ): \WP_REST_Response {
		$sent  = $request->get_params();
		$check = $this->service->update(
			array(
				'crawl_collection_enabled'   => array_key_exists( 'crawl_collection_enabled', $sent )
					? (bool) $request->get_param( 'crawl_collection_enabled' )
					: null,
				'logging_mode'               => (string) $request->get_param( 'logging_mode' ),
				'max_rows'                   => (int) $request->get_param( 'max_rows' ),
				'max_age_days'               => (int) $request->get_param( 'max_age_days' ),
				'static_proxy_enabled'       => array_key_exists( 'static_proxy_enabled', $sent )
					? (bool) $request->get_param( 'static_proxy_enabled' )
					: null,
				'static_proxy_admin_enabled' => array_key_exists( 'static_proxy_admin_enabled', $sent )
					? (bool) $request->get_param( 'static_proxy_admin_enabled' )
					: null,
				'anonymize_ip'               => array_key_exists( 'anonymize_ip', $sent )
					? (bool) $request->get_param( 'anonymize_ip' )
					: null,
				'exclude_personal_data'      => array_key_exists( 'exclude_personal_data', $sent )
					? (bool) $request->get_param( 'exclude_personal_data' )
					: null,
				'log_admin_requests'         => array_key_exists( 'log_admin_requests', $sent )
					? (bool) $request->get_param( 'log_admin_requests' )
					: null,
				'ignore_local_cron'          => array_key_exists( 'ignore_local_cron', $sent )
					? (bool) $request->get_param( 'ignore_local_cron' )
					: null,
				'ignore_publishers'          => array_key_exists( 'ignore_publishers', $sent )
					? (bool) $request->get_param( 'ignore_publishers' )
					: null,
			)
		);

		return new \WP_REST_Response(
			array(
				// Read back after the check, which may have undone a switch it just wrote.
				'settings'           => $this->service->get(),
				'static_proxy_check' => $check,
			),
			200
		);
	}

	/*
	 * The validators below check the one constraint the screen explains in its own
	 * words, then leave the rest of the schema (the type above all) to the schema
	 * validator. A refusal reaches the client inside core's `rest_invalid_param`,
	 * under `data.params`, which is what the screen's toast shows. The codes are the
	 * ones core's schema validator gives the same refusal.
	 */

	/**
	 * The `name` of an ignore rule: at most {@see IgnoreRulesService::MAX_NAME_LENGTH} characters.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public static function validate_name( $value, $request, string $param ) {
		if ( is_string( $value ) && mb_strlen( $value, 'UTF-8' ) > IgnoreRulesService::MAX_NAME_LENGTH ) {
			return ApiError::validation(
				'rest_too_long',
				/* translators: %s: the maximum number of characters */
				sprintf( __( 'The name must not exceed %s characters', 'durabl' ), number_format_i18n( IgnoreRulesService::MAX_NAME_LENGTH ) )
			);
		}

		return RestSchemaFallback::validate_request_arg( $value, $request, $param );
	}

	/**
	 * The `expression` of an ignore rule: at most {@see IgnoreRulesService::MAX_EXPRESSION_LENGTH} characters.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public static function validate_expression( $value, $request, string $param ) {
		if ( is_string( $value ) && mb_strlen( $value, 'UTF-8' ) > IgnoreRulesService::MAX_EXPRESSION_LENGTH ) {
			return ApiError::validation(
				'rest_too_long',
				/* translators: %s: the maximum number of characters */
				sprintf( __( 'The expression must not exceed %s characters', 'durabl' ), number_format_i18n( IgnoreRulesService::MAX_EXPRESSION_LENGTH ) )
			);
		}

		return RestSchemaFallback::validate_request_arg( $value, $request, $param );
	}

	/**
	 * The `logging_mode`: one of the two modes.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public static function validate_logging_mode( $value, $request, string $param ) {
		$modes = array( LiveTrafficSettingsService::MODE_SECURITY_ONLY, LiveTrafficSettingsService::MODE_ALL_TRAFFIC );

		if ( is_string( $value ) && ! in_array( $value, $modes, true ) ) {
			return ApiError::validation(
				'rest_not_in_enum',
				/* translators: 1: request parameter name, 2: the first valid value, 3: the second valid value */
				sprintf( __( 'Select a valid %1$s: %2$s or %3$s', 'durabl' ), $param, $modes[0], $modes[1] )
			);
		}

		return RestSchemaFallback::validate_request_arg( $value, $request, $param );
	}

	/**
	 * The `max_rows`: between {@see LiveTrafficSettingsService::MAX_ROWS_MIN} and
	 * {@see LiveTrafficSettingsService::MAX_ROWS_MAX}.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public static function validate_max_rows( $value, $request, string $param ) {
		if ( self::integer_outside( $value, LiveTrafficSettingsService::MAX_ROWS_MIN, LiveTrafficSettingsService::MAX_ROWS_MAX ) ) {
			return ApiError::validation(
				'rest_out_of_bounds',
				/* translators: 1: request parameter name, 2: the minimum value, 3: the maximum value */
				sprintf( __( '%1$s must be between %2$s and %3$s', 'durabl' ), $param, number_format_i18n( LiveTrafficSettingsService::MAX_ROWS_MIN ), number_format_i18n( LiveTrafficSettingsService::MAX_ROWS_MAX ) )
			);
		}

		return RestSchemaFallback::validate_request_arg( $value, $request, $param );
	}

	/**
	 * The `max_age_days`: between {@see LiveTrafficSettingsService::MAX_AGE_DAYS_MIN} and
	 * {@see LiveTrafficSettingsService::MAX_AGE_DAYS_MAX}.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public static function validate_max_age_days( $value, $request, string $param ) {
		if ( self::integer_outside( $value, LiveTrafficSettingsService::MAX_AGE_DAYS_MIN, LiveTrafficSettingsService::MAX_AGE_DAYS_MAX ) ) {
			return ApiError::validation(
				'rest_out_of_bounds',
				/* translators: 1: request parameter name, 2: the minimum value, 3: the maximum value */
				sprintf( __( '%1$s must be between %2$s and %3$s', 'durabl' ), $param, number_format_i18n( LiveTrafficSettingsService::MAX_AGE_DAYS_MIN ), number_format_i18n( LiveTrafficSettingsService::MAX_AGE_DAYS_MAX ) )
			);
		}

		return RestSchemaFallback::validate_request_arg( $value, $request, $param );
	}

	/**
	 * Whether `$value` is an integer, as the schema reads one (core's `rest_is_integer()`:
	 * a number or a numeric string with no fraction), outside `$min`…`$max`. Anything that
	 * is not an integer is left to the schema validator, which refuses its type.
	 *
	 * @param mixed $value
	 */
	private static function integer_outside( $value, int $min, int $max ): bool {
		if ( ! is_numeric( $value ) || round( (float) $value ) !== (float) $value ) {
			return false;
		}

		return (float) $value < $min || (float) $value > $max;
	}

	/**
	 * Arguments of the create route, or of the update route when `$create` is false.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function rule_args( bool $create ): array {
		$args = array(
			'name'       => array(
				'type'              => 'string',
				'maxLength'         => IgnoreRulesService::MAX_NAME_LENGTH,
				'required'          => $create,
				// Named, or the sanitizer below would skip the schema and the column cut the name.
				'validate_callback' => array( self::class, 'validate_name' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'expression' => array(
				'type'              => 'string',
				'maxLength'         => IgnoreRulesService::MAX_EXPRESSION_LENGTH,
				'required'          => $create,
				'validate_callback' => array( self::class, 'validate_expression' ),
			),
			'enabled'    => array(
				'type' => 'boolean',
			),
		);
		if ( $create ) {
			$args['enabled']['default'] = true;
		}

		return $args;
	}

	/**
	 * Arguments of the settings update route, one entry per field.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'crawl_collection_enabled'   => array(
				'type' => 'boolean',
			),
			'logging_mode'               => array(
				'type'              => 'string',
				'required'          => true,
				'enum'              => array(
					LiveTrafficSettingsService::MODE_SECURITY_ONLY,
					LiveTrafficSettingsService::MODE_ALL_TRAFFIC,
				),
				'validate_callback' => array( self::class, 'validate_logging_mode' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'max_rows'                   => array(
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => LiveTrafficSettingsService::MAX_ROWS_MIN,
				'maximum'           => LiveTrafficSettingsService::MAX_ROWS_MAX,
				// Its own sanitize_callback means core checks the bounds only when asked to.
				'validate_callback' => array( self::class, 'validate_max_rows' ),
				'sanitize_callback' => static function ( $v ) {
					return (int) $v;
				},
			),
			'max_age_days'               => array(
				'type'              => 'integer',
				'required'          => true,
				'minimum'           => LiveTrafficSettingsService::MAX_AGE_DAYS_MIN,
				'maximum'           => LiveTrafficSettingsService::MAX_AGE_DAYS_MAX,
				// Its own sanitize_callback means core checks the bounds only when asked to.
				'validate_callback' => array( self::class, 'validate_max_age_days' ),
				'sanitize_callback' => static function ( $v ) {
					return (int) $v;
				},
			),
			// The switches below are optional and deliberately without a `default`: an
			// omitted field means "leave it alone", not "turn it off" (see the service),
			// which matters for `log_admin_requests` and `ignore_local_cron`, since they ship **on**.
			// Turning the static-file feature on is validated against the server first.
			'static_proxy_enabled'       => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'static_proxy_admin_enabled' => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'anonymize_ip'               => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'exclude_personal_data'      => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'log_admin_requests'         => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'ignore_local_cron'          => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'ignore_publishers'          => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
		);
	}
}
