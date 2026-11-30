<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Notifications\DeliveryStatus;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\EventAvailability;
use Durabl\Plugin\Notifications\Events\EdgeNotificationSettings;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\NotificationSettingsService;
use Durabl\Plugin\Service\FirewallStatusService;
use Durabl\Plugin\Service\NotificationTestService;

defined( 'ABSPATH' ) || exit;

/**
 * Email-notification settings, shared by every notifying feature: the recipients and how the
 * account owner's copy goes (spec D1/D6), the hourly alert limit per event type (and what it held back in the last hour), and the event catalogue — a master switch per
 * group, a switch and parameters per event. `POST …/test` sends a test email through the
 * configured path.
 *
 * `GET` also reports `has_connected_account` (the owner's copy goes through the panel, the same
 * gate as {@see \Durabl\Plugin\Notifications\DeliveryResolver::plan()}: the stored installation
 * token), `owner_email` (the owner's address, `''` when unknown) and `last_delivery` per channel. `schema` carries what the UI cannot know: each event's group and parameter bounds, and
 * `roles` the site's roles (slug and translated name) a role-list parameter offers.
 *
 * Every field of the update is optional — only what the request names changes — so a settings
 * import and a single toggle use the same route.
 */
class NotificationSettingsController extends RestController {

	/** @var NotificationSettingsService */
	private $service;

	/** @var NotificationTestService */
	private $tester;

	/** @var FirewallStatusService */
	private $firewall;

	/** @var EdgeNotificationSettings */
	private $edge;

	/** @var AlertLimiter */
	private $limiter;

	/** @var EventAvailability */
	private $availability;

	public function __construct( NotificationSettingsService $service, NotificationTestService $tester, FirewallStatusService $firewall, EdgeNotificationSettings $edge, AlertLimiter $limiter, EventAvailability $availability ) {
		parent::__construct();
		$this->availability = $availability;
		$this->limiter      = $limiter;
		$this->firewall     = $firewall;
		$this->rest_base    = 'notification-settings';
		$this->service      = $service;
		$this->tester       = $tester;
		$this->edge         = $edge;
	}

	public function register_routes(): void {
		// One installation, one set of recipients and one delivery transport: the
		// connected-account flag this reports is the installation's, and the
		// notifying features behind it (the scan report, the firewall and login alerts)
		// describe the whole network. Reads carry the reach too — the recipients are an
		// address list, and the Tools page does not offer the tab on a subsite.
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
			'/' . $this->rest_base . '/test',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_test' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->payload(), 200 );
	}

	public function update_item( $request ): \WP_REST_Response {
		$params = $request->get_params();

		$delivery = array();
		foreach ( array( 'recipients', 'send_through_wordpress', 'allow_fallback', 'alert_limit' ) as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$delivery[ $key ] = $params[ $key ];
			}
		}
		if ( array() !== $delivery ) {
			$this->service->update( $delivery );
		}

		$changes = array(
			'groups' => array(),
			'events' => array(),
		);
		foreach ( (array) ( $params['groups'] ?? array() ) as $group ) {
			$changes['groups'][ (string) $group['id'] ] = array( 'enabled' => ! empty( $group['enabled'] ) );
		}
		foreach ( (array) ( $params['events'] ?? array() ) as $event ) {
			$change = array();
			if ( array_key_exists( 'enabled', $event ) ) {
				$change['enabled'] = ! empty( $event['enabled'] );
			}
			if ( isset( $event['params'] ) ) {
				$change['params'] = $event['params'];
			}
			$changes['events'][ (string) $event['id'] ] = $change;
		}
		if ( array() !== $changes['groups'] || array() !== $changes['events'] ) {
			EventSettings::update( $changes );
		}

		// The panel evaluates a proxied domain's blocks with these; the heartbeat repeats them.
		if ( array() !== $delivery || array() !== $changes['groups'] || array() !== $changes['events'] ) {
			$this->edge->push();
		}

		return new \WP_REST_Response( $this->payload(), 200 );
	}

	/**
	 * Send a test email and return the delivery outcome.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_test( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$result = $this->tester->send_test();
		// WP_Error (no recipients for a wp_mail() send) → 422; an array result is always 200, including
		// { ok: false } — a delivery failure on the configured transport is a valid request with a
		// negative diagnostic outcome, not a malformed one.
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Validate the recipient list as a bounded array of valid email addresses.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function validate_recipients( $value, $request, string $param ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_array( $value ) ) {
			return ApiError::validation(
				'rest_invalid_param',
				/* translators: %s: request parameter name */
				sprintf( __( 'Parameter %s must be an array of email addresses', 'durabl' ), $param )
			);
		}
		if ( count( $value ) > NotificationSettingsService::MAX_RECIPIENTS ) {
			return ApiError::validation(
				'rest_invalid_param',
				/* translators: 1: request parameter name, 2: the maximum number of recipients */
				sprintf( __( 'Parameter %1$s must contain at most %2$d email addresses', 'durabl' ), $param, NotificationSettingsService::MAX_RECIPIENTS )
			);
		}

		foreach ( $value as $candidate ) {
			$email = sanitize_email( (string) $candidate );
			if ( '' === $email || ! (bool) is_email( $email ) ) {
				return ApiError::validation(
					'rest_invalid_param',
					/* translators: 1: request parameter name, 2: the rejected value */
					sprintf( __( 'Invalid email address in %1$s: %2$s', 'durabl' ), $param, (string) $candidate )
				);
			}
		}

		return true;
	}

	/**
	 * Validate the alert limit: `{ enabled?: bool, per_hour?: int within the bounds }`.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function validate_alert_limit( $value, $request, string $param ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_array( $value ) ) {
			return $this->invalid( $param );
		}
		if ( array_key_exists( 'enabled', $value ) && ! is_bool( $value['enabled'] ) ) {
			return $this->invalid( $param );
		}
		if ( array_key_exists( 'per_hour', $value ) ) {
			$per_hour = $value['per_hour'];
			if ( ! is_int( $per_hour ) || $per_hour < NotificationSettingsService::ALERT_LIMIT_MIN || $per_hour > NotificationSettingsService::ALERT_LIMIT_MAX ) {
				return ApiError::validation(
					'rest_invalid_param',
					/* translators: 1: request parameter name, 2: lowest value, 3: highest value */
					sprintf( __( 'Parameter %1$s must keep per_hour between %2$d and %3$d.', 'durabl' ), $param, NotificationSettingsService::ALERT_LIMIT_MIN, NotificationSettingsService::ALERT_LIMIT_MAX )
				);
			}
		}

		return true;
	}

	/**
	 * Validate the group switches: a list of `{ id, enabled }` with ids from the catalogue.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function validate_groups( $value, $request, string $param ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_array( $value ) ) {
			return $this->invalid( $param );
		}
		foreach ( $value as $group ) {
			if ( ! is_array( $group )
				|| ! isset( $group['id'] ) || ! is_string( $group['id'] ) || ! EventCatalogue::is_group( $group['id'] )
				|| ! isset( $group['enabled'] ) || ! is_bool( $group['enabled'] ) ) {
				return $this->invalid( $param );
			}
		}

		return true;
	}

	/**
	 * Validate the event settings: a list of `{ id, enabled?, params? }` with ids and
	 * parameters from the catalogue. Anything the catalogue does not declare is refused, not
	 * dropped — a client sending it is working from another version.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function validate_events( $value, $request, string $param ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( ! is_array( $value ) ) {
			return $this->invalid( $param );
		}
		foreach ( $value as $event ) {
			if ( ! is_array( $event ) || ! isset( $event['id'] ) || ! is_string( $event['id'] ) || ! EventCatalogue::exists( $event['id'] ) ) {
				return $this->invalid( $param );
			}
			if ( array_key_exists( 'enabled', $event ) && ! is_bool( $event['enabled'] ) ) {
				return $this->invalid( $param );
			}
			if ( array_key_exists( 'params', $event ) ) {
				if ( ! is_array( $event['params'] ) ) {
					return $this->invalid( $param );
				}
				foreach ( $event['params'] as $name => $param_value ) {
					if ( ! EventCatalogue::is_valid_param( $event['id'], (string) $name, $param_value ) ) {
						return $this->invalid( $param );
					}
				}
			}
		}

		return true;
	}

	/**
	 * The error answering an invalid parameter.
	 *
	 * @return \WP_Error
	 */
	private function invalid( string $param ) {
		return ApiError::validation(
			'rest_invalid_param',
			/* translators: %s: request parameter name */
			sprintf( __( 'Parameter %s is invalid.', 'durabl' ), $param )
		);
	}

	/**
	 * The stored settings, the event catalogue's state and whether an account is connected.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$state  = EventSettings::get();
		$groups = array();
		foreach ( EventCatalogue::GROUPS as $group ) {
			$groups[] = array(
				'id'      => $group,
				'enabled' => $state['groups'][ $group ]['enabled'],
			);
		}
		$events = array();
		$schema = array();
		foreach ( EventCatalogue::ids() as $id ) {
			// An event the installation's state does not offer is not on the page (spec "Settings page").
			$availability = $this->availability->of( $id );
			if ( EventAvailability::HIDDEN === $availability ) {
				continue;
			}
			$consent       = EventCatalogue::consent( $id );
			$events[]      = array(
				'id'                => $id,
				// `locked`: shown inactive, with what it needs (`requires`, the consent), and not sent.
				'available'         => EventAvailability::AVAILABLE === $availability,
				'requires'          => EventAvailability::LOCKED === $availability && null !== $consent ? $consent : null,
				'group'             => EventCatalogue::group_of( $id ),
				'enabled'           => $state['events'][ $id ]['enabled'],
				'params'            => $state['events'][ $id ]['params'],
				// Sourced from the local firewall pipeline: at the edge the panel originates it.
				'evaluated_at_edge' => EventCatalogue::evaluated_at_edge( $id ),
				// The alert limit never holds it back / over the limit it goes into the hourly summary.
				'critical'          => EventCatalogue::is_critical( $id ),
				'batched'           => EventCatalogue::is_batched( $id ),
			);
			$schema[ $id ] = EventCatalogue::param_schema( $id );
		}

		$connected = AccessGate::connected();

		return array_merge(
			$this->service->get(),
			array(
				'groups'                => $groups,
				'events'                => $events,
				'schema'                => $schema,
				'roles'                 => EventCatalogue::role_options(),
				'last_delivery'         => DeliveryStatus::get(),
				// What the limit held back in the last hour: dropped, and put into the hourly summary.
				'alert_limit_status'    => $this->limiter->held_back(),
				// Where the firewall runs: `local`, `edge` or `mixed` (a network with blogs on both sides).
				'protection'            => $this->firewall->protection()['protection'],
				'has_connected_account' => $connected,
				// The non-removable "Trafficmind account" chip; not counted in the recipient cap.
				'owner_email'           => $connected ? InstallationState::account_email() : '',
			)
		);
	}

	/**
	 * Arguments of the settings update route, one entry per field. All optional.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_args(): array {
		return array(
			'recipients'             => array(
				'type'              => 'array',
				'required'          => false,
				'maxItems'          => NotificationSettingsService::MAX_RECIPIENTS,
				'items'             => array( 'type' => 'string' ),
				'validate_callback' => array( $this, 'validate_recipients' ),
			),
			'send_through_wordpress' => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'allow_fallback'         => array(
				'type'              => 'boolean',
				'required'          => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'alert_limit'            => array(
				'type'              => 'object',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_alert_limit' ),
			),
			'groups'                 => array(
				'type'              => 'array',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_groups' ),
			),
			'events'                 => array(
				'type'              => 'array',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_events' ),
			),
		);
	}
}
