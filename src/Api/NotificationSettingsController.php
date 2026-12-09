<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\DeliveryResolver;
use Durabl\Plugin\Notifications\DeliveryStatus;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\EventAvailability;
use Durabl\Plugin\Notifications\Events\EdgeNotificationSettings;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\NotificationRecipientVerification;
use Durabl\Plugin\Notifications\NotificationSettingsService;
use Durabl\Plugin\Service\FirewallStatusService;
use Durabl\Plugin\Service\NotificationTestService;

defined( 'ABSPATH' ) || exit;

/**
 * Email-notification settings, shared by every notifying feature: the recipients (spec D1/D6), the
 * hourly alert limit per event type (and what it held back in the last hour), and the event catalogue —
 * a master switch per group, a switch and parameters per event. `POST …/test` sends a test email
 * through the path a real notification takes.
 *
 * `GET` reports `recipients` as the whole saved list and `unverified_recipients` as the saved
 * addresses that receive nothing until verified ({@see DeliveryResolver::unreached_recipients()}:
 * never the site's own address, which receives email in every state), and `site_recipient`, the
 * site's own address while it is saved and not verified by the platform (`''` otherwise). It also reports
 * `has_connected_account` (the stored installation token), `owner_delivery` (the panel mails the account
 * owner) and `service_delivery` (every verified address goes through the panel) — both from
 * {@see DeliveryResolver::service_state()}, so a possible copy of the site reports neither —
 * `owner_email` (the owner's address, `''` when unknown or not mailed) and `last_delivery` per channel. `schema`
 * carries what the UI cannot know: each event's group and parameter bounds, and `roles` the site's
 * roles (slug and translated name) a role-list parameter offers.
 *
 * Every field of the update is optional — only what the request names changes — so a settings
 * import and a single toggle use the same route. Removing the site's own address before it was
 * ever sent to the platform stays local: the panel does not know it.
 *
 * A code request or a code check for an address that is not saved is refused before the panel
 * call while the saved list is full: the address could not be added. `POST …/recipients/cancel`
 * withdraws an address that was never saved after its code dialog was closed.
 */
class NotificationSettingsController extends RestController {

	use MapsApiException;

	/**
	 * The panel's `error.type` for a 400 on the recipient code request: the site's
	 * restricted key already holds the most addresses the panel keeps, counting
	 * those waiting for a code.
	 */
	private const PANEL_RECIPIENT_LIMIT_TYPE = 'recipient_limit_reached';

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

	/** @var NotificationRecipientVerification */
	private $verification;

	/** @var DeliveryResolver */
	private $delivery;

	public function __construct( NotificationSettingsService $service, NotificationTestService $tester, FirewallStatusService $firewall, EdgeNotificationSettings $edge, AlertLimiter $limiter, EventAvailability $availability, NotificationRecipientVerification $verification, DeliveryResolver $delivery ) {
		parent::__construct();
		$this->availability = $availability;
		$this->limiter      = $limiter;
		$this->firewall     = $firewall;
		$this->rest_base    = 'notification-settings';
		$this->service      = $service;
		$this->tester       = $tester;
		$this->edge         = $edge;
		$this->verification = $verification;
		$this->delivery     = $delivery;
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

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/recipients',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'request_recipient' ),
					'permission_callback' => $network,
					'args'                => array(
						'email' => $this->email_arg(),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/recipients/cancel',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'cancel_recipient' ),
					'permission_callback' => $network,
					'args'                => array(
						'email' => $this->email_arg(),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/recipients/verify',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'verify_recipient' ),
					'permission_callback' => $network,
					'args'                => array(
						'email' => $this->email_arg(),
						'code'  => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'validate_callback' => array( $this, 'validate_code' ),
						),
					),
				),
			)
		);
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->payload(), 200 );
	}

	public function update_item( $request ) {
		$params          = $request->get_params();
		$deletion_failed = null;

		if ( array_key_exists( 'recipients', $params ) ) {
			$current  = $this->service->saved_recipients();
			$proposed = (array) $params['recipients'];
			// A saved address may stay while it waits for verification; only a new one must be verified.
			$unverified = $this->verification->removed( $this->verification->unverified_new( $proposed ), $current );
			if ( array() !== $unverified ) {
				return ApiError::precondition(
					'notification_recipient_unverified',
					__( 'Verify each new email address before saving it', 'durabl' ),
					array( 'params' => array( 'recipients' => __( 'Verify each new email address before saving it', 'durabl' ) ) )
				);
			}
			foreach ( $this->verification->removed( $current, $proposed ) as $email ) {
				if ( NotificationSettingsService::is_unshared_site_recipient( $email ) ) {
					continue;
				}
				try {
					$deleted = $this->verification->delete( $email );
				} catch ( ApiException $exception ) {
					$deleted = $this->api_error( $exception, 'notification_recipient_delete_failed', 'Notification recipient deletion' );
				}
				if ( is_wp_error( $deleted ) && null === $deletion_failed ) {
					$deletion_failed = $deleted;
				}
			}
		}

		$delivery = array();
		foreach ( array( 'recipients', 'alert_limit' ) as $key ) {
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

		if ( $deletion_failed instanceof \WP_Error ) {
			return ApiError::partial(
				'notification_recipient_delete_incomplete',
				sprintf(
					/* translators: %s: why the first recipient could not be deleted on the platform. */
					__( 'The recipients were removed, but platform cleanup did not complete. %s', 'durabl' ),
					$deletion_failed->get_error_message()
				),
				$deletion_failed
			);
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
	 * Request or resend a recipient verification code.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function request_recipient( \WP_REST_Request $request ) {
		$email = (string) $request->get_param( 'email' );
		if ( $this->recipient_limit_reached( $email ) ) {
			return $this->recipient_limit_error();
		}

		try {
			// The administrator's own address, as the unsubscribe form sends the visitor's:
			// the code email shows it instead of the server's.
			$result = $this->verification->request( $email, Request::instance()->get_ip() );
		} catch ( ApiException $exception ) {
			if ( 429 === $exception->status && 'code_cooldown' === $exception->type ) {
				// A code for this address went out moments ago, or the panel is
				// sending one now. The form opens the code dialog for it.
				return ApiError::rate_limited(
					'notification_recipient_cooldown',
					__( 'Wait a minute before requesting another code', 'durabl' ),
					null !== $exception->retry_after ? array( 'retry_after' => $exception->retry_after ) : array()
				);
			}
			if ( 400 === $exception->status && self::PANEL_RECIPIENT_LIMIT_TYPE === $exception->type ) {
				return $this->panel_recipient_limit_error();
			}
			$data = 429 === $exception->status ? array( 'retry_after' => $exception->retry_after ) : array();

			return $this->api_error( $exception, 'notification_recipient_request_failed', 'Notification recipient request', $data );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$persisted = $this->persist_verified_recipient( $result, $email );
		if ( is_wp_error( $persisted ) ) {
			return $persisted;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Withdraw an address whose code was requested but which was never saved: the administrator
	 * closed the code dialog. Its record is deleted on the panel, so it no longer counts toward
	 * the panel's recipient limit while its code lives, and its local verification is forgotten
	 * ({@see NotificationRecipientVerification::delete()}: a 404 is already deleted, a possible
	 * copy deletes nothing upstream). A saved address is refused with 409
	 * `notification_recipient_saved`: it leaves the list through a settings update, which keeps
	 * the list and the panel in step. The form calls it best effort and ignores the answer.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_recipient( \WP_REST_Request $request ) {
		$email = (string) $request->get_param( 'email' );
		if ( self::lists( $this->service->saved_recipients(), $email ) ) {
			return ApiError::precondition(
				'notification_recipient_saved',
				__( 'This address is on the saved list. Remove it from the list and save the settings', 'durabl' )
			);
		}

		try {
			$result = $this->verification->delete( $email );
		} catch ( ApiException $exception ) {
			return $this->api_error( $exception, 'notification_recipient_cancel_failed', 'Notification recipient cancellation' );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * Verify a recipient with the code it received.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function verify_recipient( \WP_REST_Request $request ) {
		$email = (string) $request->get_param( 'email' );
		if ( $this->recipient_limit_reached( $email ) ) {
			return $this->recipient_limit_error();
		}

		try {
			$result = $this->verification->verify( $email, (string) $request->get_param( 'code' ) );
		} catch ( ApiException $exception ) {
			if ( 403 === $exception->status ) {
				return ApiError::validation(
					'invalid_code',
					__( 'The verification code is invalid or has expired', 'durabl' )
				);
			}

			return $this->api_error( $exception, 'notification_recipient_verify_failed', 'Notification recipient verification' );
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$persisted = $this->persist_verified_recipient( $result, $email );
		if ( is_wp_error( $persisted ) ) {
			return $persisted;
		}
		if ( $persisted ) {
			return new \WP_REST_Response( $this->payload(), 200 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Add an address the panel confirms to the saved list, leaving every other
	 * saved recipient in place, the unverified ones included. An address already
	 * saved keeps its saved spelling: the list stays as it is.
	 *
	 * The list can fill up between the check before the panel call and this write
	 * (another save). The address then does not land: it is deleted on the panel
	 * again, best effort, and the answer is the limit error.
	 *
	 * @param array<string,mixed> $result
	 * @return bool|\WP_Error
	 */
	private function persist_verified_recipient( array $result, string $email ) {
		if ( empty( $result['verified'] ) ) {
			return false;
		}

		if ( self::lists( $this->service->saved_recipients(), $email ) ) {
			return true;
		}

		$this->service->update(
			array(
				'recipients' => array_merge( $this->service->saved_recipients(), array( $email ) ),
			)
		);

		if ( ! self::lists( $this->service->saved_recipients(), $email ) ) {
			try {
				// A returned error is ignored too: the answer is the limit either way.
				$this->verification->delete( $email );
			} catch ( ApiException $exception ) {
				Logger::log_error(
					'Notification recipient cleanup after a full list failed.',
					array(
						'exception' => get_class( $exception ),
						'status'    => $exception->status,
						'message'   => $exception->getMessage(),
					)
				);
			}

			return $this->recipient_limit_error();
		}

		$this->edge->push();

		return true;
	}

	/**
	 * Whether the saved list is full and does not hold `$email`: the address
	 * could not be added. A saved address (the "Verify" action on its chip) passes.
	 */
	private function recipient_limit_reached( string $email ): bool {
		$saved = $this->service->saved_recipients();

		return count( $saved ) >= NotificationSettingsService::MAX_RECIPIENTS && ! self::lists( $saved, $email );
	}

	/**
	 * The refusal of an address the full saved list cannot take.
	 *
	 * @return \WP_Error
	 */
	private function recipient_limit_error() {
		return ApiError::validation(
			'notification_recipient_limit',
			__( 'The recipient list is full. Remove an address and save the changes before you add another one', 'durabl' ),
			array( 'params' => array( 'recipients' => __( 'The recipient list is full. Remove an address and save the changes before you add another one', 'durabl' ) ) )
		);
	}

	/**
	 * The refusal of a code request the panel's recipient limit stopped. The
	 * panel counts the site's verified addresses and the addresses with a live
	 * code (15 minutes), so it can be full while the saved list is not. Same code
	 * and `params` shape as {@see self::recipient_limit_error()}, so the form shows
	 * it on the recipients field.
	 *
	 * @return \WP_Error
	 */
	private function panel_recipient_limit_error() {
		return ApiError::validation(
			'notification_recipient_limit',
			sprintf(
				/* translators: %d: the maximum number of notification recipients. */
				__( 'The verification service already holds %d addresses for this site, including addresses waiting for a code. Try again in 15 minutes or remove an address and save the changes', 'durabl' ),
				NotificationSettingsService::MAX_RECIPIENTS
			),
			array(
				'params' => array(
					'recipients' => sprintf(
						/* translators: %d: the maximum number of notification recipients. */
						__( 'The verification service already holds %d addresses for this site, including addresses waiting for a code. Try again in 15 minutes or remove an address and save the changes', 'durabl' ),
						NotificationSettingsService::MAX_RECIPIENTS
					),
				),
			)
		);
	}

	/**
	 * Whether `$addresses` holds `$email`, compared without letter case.
	 *
	 * @param string[] $addresses
	 */
	private static function lists( array $addresses, string $email ): bool {
		$key = strtolower( $email );
		foreach ( $addresses as $saved ) {
			if ( strtolower( $saved ) === $key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate one recipient address.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function validate_email( $value, $request, string $param ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$email = sanitize_email( (string) $value );
		if ( '' === $email || ! (bool) is_email( $email ) ) {
			return ApiError::validation(
				'rest_invalid_param',
				__( 'Enter a valid email address', 'durabl' )
			);
		}

		return true;
	}

	/**
	 * Validate a six-digit verification code.
	 *
	 * @param mixed            $value
	 * @param \WP_REST_Request $request
	 * @return bool|\WP_Error
	 */
	public function validate_code( $value, $request, string $param ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( 1 !== preg_match( '/^\d{6}$/', (string) $value ) ) {
			return ApiError::validation(
				'invalid_code',
				__( 'The verification code is invalid or has expired', 'durabl' )
			);
		}

		return true;
	}

	/**
	 * The recipient email argument shared by both verification routes.
	 *
	 * @return array<string,mixed>
	 */
	private function email_arg(): array {
		return array(
			'type'              => 'string',
			'required'          => true,
			'sanitize_callback' => 'sanitize_email',
			'validate_callback' => array( $this, 'validate_email' ),
		);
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
		$delivery  = DeliveryResolver::service_state();

		return array_merge(
			$this->service->get(),
			array(
				'unverified_recipients' => $this->delivery->unreached_recipients(),
				// Receives email again once the linked domain is gone, the account disconnected included.
				'site_recipient'        => $this->service->site_recipient(),
				// Every verified address goes through the panel.
				'service_delivery'      => $delivery['remote'],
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
				// The panel mails the account owner: not on a possible copy, which mails the verified addresses alone.
				'owner_delivery'        => $delivery['service'],
				// The non-removable "Trafficmind account" chip; not counted in the recipient cap.
				'owner_email'           => $delivery['service'] ? InstallationState::account_email() : '',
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
			'recipients'  => array(
				'type'              => 'array',
				'required'          => false,
				'maxItems'          => NotificationSettingsService::MAX_RECIPIENTS,
				'items'             => array( 'type' => 'string' ),
				'validate_callback' => array( $this, 'validate_recipients' ),
			),
			'alert_limit' => array(
				'type'              => 'object',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_alert_limit' ),
			),
			'groups'      => array(
				'type'              => 'array',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_groups' ),
			),
			'events'      => array(
				'type'              => 'array',
				'required'          => false,
				'validate_callback' => array( $this, 'validate_events' ),
			),
		);
	}
}
