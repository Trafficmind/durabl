<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\AiBotDetectionService;
use Durabl\Plugin\Service\RemoteZoneService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for the AI Bot Detection screens. Every endpoint is a thin
 * pass-through to {@see AiBotDetectionService} which talks to the platform
 * via {@see \Durabl\Plugin\Client\BotDetectionConnection} — there is no
 * local persistence.
 *
 * Routes registered:
 *   GET /ai-bot-detection/analytics?period=…           → platform GET  zones/:zoneId/ai/bot-detection/analytics
 *   GET /ai-bot-detection/settings                     → platform GET  zones/:zoneId/ai/bot-detection/settings
 *   PUT /ai-bot-detection/settings                     → platform PUT  zones/:zoneId/ai/bot-detection/settings
 *   GET /ai-bot-detection/blacklist-categories         → platform GET  zones/:zoneId/ai/bot-detection/blacklist-categories?_start&_end
 *   PUT /ai-bot-detection/blacklist-categories/status  → platform POST zones/:zoneId/ai/bot-detection/blacklist-categories/status
 *   GET /ai-bot-detection/domain                       → platform GET  zones/:zoneId
 *   GET /ai-bot-detection/actions                      → platform GET  zones/:zoneId/ai/bot-detection/actions
 *   POST /ai-bot-detection/actions                     → platform POST zones/:zoneId/ai/bot-detection/actions
 *   PUT /ai-bot-detection/actions/{id}/unlock          → platform PUT  zones/:zoneId/ai/bot-detection/actions/{id}/unlock
 *
 * All endpoints share one contract via {@see MapsRemoteResult::response_or_error()}:
 * a null result is 409 (site not bound to the platform) or 502 (the panel could
 * not be reached or answered 5xx), and a `WP_Error` — the panel's own 4xx
 * refusal — is returned as is, with its status.
 */
class AiBotDetectionController extends RestController {

	use MapsRemoteResult;

	/** @var AiBotDetectionService */
	private $service;

	public function __construct( AiBotDetectionService $service, RemoteZoneService $remote ) {
		parent::__construct();
		$this->rest_base = 'ai-bot-detection';
		$this->service   = $service;
		$this->remote    = $remote;
	}

	public function register_routes(): void {
		// Bot policy is applied at the edge for the whole network, not per site —
		// and so are the analytics that describe it: every read here answers for
		// the bound zone, so a subsite would be shown its neighbours' traffic. The
		// page is registered in the network admin only, which leaves no reachable
		// screen behind these routes for a blog administrator either way.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::AI_BOT_DETECTION ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/analytics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_analytics' ),
					'permission_callback' => $network,
					'args'                => array(
						'period' => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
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
					'args'                => $this->update_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/blacklist-categories',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_blacklist_categories' ),
					'permission_callback' => $network,
					'args'                => $this->category_list_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/blacklist-categories/status',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_blacklist_categories_status' ),
					'permission_callback' => $network,
					'args'                => $this->status_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/domain',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_domain' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/actions',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_actions' ),
					'permission_callback' => $network,
					'args'                => $this->list_args(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_action' ),
					'permission_callback' => $network,
					'args'                => $this->create_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/actions/(?P<id>[^/]+)/unlock',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'unlock_action' ),
					'permission_callback' => $network,
					'args'                => array(
						'id' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Return the AI bot detection analytics for the requested period.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_analytics( \WP_REST_Request $request ) {
		$result = $this->service->analytics( (string) $request->get_param( 'period' ) );

		return $this->response_or_error( $result, 'analytics' );
	}

	/**
	 * Return the AI bot detection settings of the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_settings( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->get_settings(), 'settings:get' );
	}

	/**
	 * Update the AI bot detection mode, scoring rule and modules.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( \WP_REST_Request $request ) {
		$result = $this->service->update_settings(
			array(
				'mode'         => (string) $request->get_param( 'mode' ),
				'scoring_rule' => (array) $request->get_param( 'scoring_rule' ),
				'modules'      => (array) $request->get_param( 'modules' ),
			)
		);

		return $this->response_or_error( $result, 'settings:put' );
	}

	/**
	 * List the blacklist categories, paginated and filtered by type and name.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_blacklist_categories( \WP_REST_Request $request ) {
		$result = $this->service->list_blacklist_categories(
			(int) $request->get_param( '_start' ),
			(int) $request->get_param( '_end' ),
			$this->nullable_string( $request->get_param( 'type' ) ),
			$this->nullable_string( $request->get_param( 'name' ) )
		);

		return $this->response_or_error( $result, 'blacklist-categories:list' );
	}

	/**
	 * Enable or disable the given blacklist categories.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_blacklist_categories_status( \WP_REST_Request $request ) {
		$result = $this->service->set_blacklist_categories_status(
			(array) $request->get_param( 'category_ids' ),
			(bool) $request->get_param( 'enabled' )
		);

		return $this->response_or_error( $result, 'blacklist-categories:status' );
	}

	/**
	 * Return the name of the bound zone.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_domain( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->response_or_error( $this->service->get_domain(), 'zone:get' );
	}

	/**
	 * List the applied bot actions, paginated and filtered.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_actions( \WP_REST_Request $request ) {
		$result = $this->service->list_actions(
			(int) $request->get_param( '_start' ),
			(int) $request->get_param( '_end' ),
			array(
				'mode'        => $this->nullable_string( $request->get_param( 'mode' ) ),
				'domain'      => $this->nullable_string( $request->get_param( 'domain' ) ),
				'action_type' => $this->nullable_string( $request->get_param( 'action_type' ) ),
				'status'      => $this->nullable_string( $request->get_param( 'status' ) ),
				'ip'          => $this->nullable_string( $request->get_param( 'ip' ) ),
				'date_from'   => $this->nullable_string( $request->get_param( 'date_from' ) ),
				'date_to'     => $this->nullable_string( $request->get_param( 'date_to' ) ),
				// Left uncast: an absent bound must stay null so the service omits
				// it, while 0 is a meaningful lower bound in its own right.
				'score_from'  => $request->get_param( 'score_from' ),
				'score_to'    => $request->get_param( 'score_to' ),
				'sort'        => $this->nullable_string( $request->get_param( '_sort' ) ),
				'order'       => $this->nullable_string( $request->get_param( '_order' ) ),
			)
		);

		return $this->response_or_error( $result, 'actions:list' );
	}

	/**
	 * Apply an action to an IP address on a domain for the given duration.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_action( \WP_REST_Request $request ) {
		$result = $this->service->create_action(
			(string) $request->get_param( 'ip' ),
			(string) $request->get_param( 'domain' ),
			(string) $request->get_param( 'action' ),
			(int) $request->get_param( 'duration' )
		);

		return $this->response_or_error( $result, 'actions:create', 201 );
	}

	/**
	 * Release a previously applied bot action by its id.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function unlock_action( \WP_REST_Request $request ) {
		$result = $this->service->unlock_action( (string) $request->get_param( 'id' ) );

		return $this->response_or_error( $result, 'actions:unlock' );
	}

	/**
	 * Cast empty strings (REST default for missing params) to null so the
	 * service can omit the filter from the upstream query instead of
	 * forwarding a literal empty value (e.g. `?ip=&domain=` / `type=`) that
	 * breaks Go-side `omitempty` validators.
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
	 * REST argument schema for PUT /ai-bot-detection/settings.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'mode'         => array(
				'type'              => 'string',
				'required'          => true,
				'enum'              => array( 'disabled', 'default', 'custom' ),
				'sanitize_callback' => 'sanitize_key',
			),
			'scoring_rule' => array(
				'type'     => 'object',
				'required' => true,
			),
			'modules'      => array(
				'type'     => 'array',
				'required' => true,
			),
		);
	}

	/**
	 * REST argument schema for GET /ai-bot-detection/actions. Enums mirror the
	 * platform `RequestListBotDetectionActions` validators.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function list_args(): array {
		return array(
			'_start'      => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
			'_end'        => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 10,
			),
			'domain'      => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'action_type' => array(
				'type'              => 'string',
				'enum'              => array_merge( array( '' ), AiBotDetectionService::action_type_options() ),
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'status'      => array(
				'type'              => 'string',
				'enum'              => array_merge( array( '' ), AiBotDetectionService::status_options() ),
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'ip'          => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'date_from'   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'date_to'     => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			// No default for either bound: absent must stay absent, since a 0
			// upper bound reads as "at most 0" and hides every scored row.
			'score_from'  => array(
				'type'    => 'number',
				'minimum' => 0,
				'maximum' => 100,
			),
			'score_to'    => array(
				'type'    => 'number',
				'minimum' => 0,
				'maximum' => 100,
			),
			'_sort'       => array(
				'type'              => 'string',
				'enum'              => array_merge( array( '' ), AiBotDetectionService::sort_field_options() ),
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'_order'      => array(
				'type'              => 'string',
				'enum'              => array( 'asc', 'desc' ),
				'default'           => 'desc',
				'sanitize_callback' => 'sanitize_key',
			),
			'mode'        => array(
				'type'              => 'string',
				'enum'              => AiBotDetectionService::list_mode_options(),
				'default'           => 'actions',
				'sanitize_callback' => 'sanitize_key',
			),
		);
	}

	/**
	 * REST argument schema for GET /ai-bot-detection/blacklist-categories.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function category_list_args(): array {
		return array(
			'_start' => array(
				'type'    => 'integer',
				'minimum' => 0,
				'default' => 0,
			),
			'_end'   => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 10,
			),
			'type'   => array(
				'type'              => 'string',
				'enum'              => array( '', 'ip', 'asn' ),
				'default'           => '',
				'sanitize_callback' => 'sanitize_key',
			),
			'name'   => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * REST argument schema for POST /ai-bot-detection/actions. Mirrors the
	 * platform `RequestCreateBotDetectionManualAction` validators (all
	 * required; `action` ∈ {challenge,block}; `duration` > 0).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function create_args(): array {
		return array(
			'ip'       => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'domain'   => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'action'   => array(
				'type'              => 'string',
				'required'          => true,
				'enum'              => AiBotDetectionService::manual_action_options(),
				'sanitize_callback' => 'sanitize_key',
			),
			'duration' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);
	}

	/**
	 * REST argument schema for PUT /ai-bot-detection/blacklist-categories/status.
	 * Mirrors the platform `AIBotBlacklistCategoryStatusRequest`: a non-empty
	 * list of positive integer IDs plus a required boolean flag.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function status_args(): array {
		return array(
			'category_ids' => array(
				'type'     => 'array',
				'required' => true,
				'minItems' => 1,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'enabled'      => array(
				'type'     => 'boolean',
				'required' => true,
			),
		);
	}
}
