<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\LoginSecurity\GeneralPolicy;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\Service\LoginSecurityPolicyService;
use Durabl\Plugin\Service\LoginSecurityReminderService;
use Durabl\Plugin\Service\PublicSuffixListUpdater;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings: how the **installation** protects its login form — which
 * sign-in methods it offers at all, to whom, and on which of the shop's pages.
 *
 * **`Scope::NETWORK`, reads included, and kept apart from `PasskeysController` for
 * exactly that reason.** Everything there is the requesting account's own and is
 * therefore site-scoped; this is one answer for the whole installation — one credential
 * table, one `wp_users`, one policy — chosen on a tab only the network administrator is
 * served. A subsite administrator may manage their own passkeys and may not decide
 * whether the installation offers them.
 */
class LoginSecuritySettingsController extends RestController {

	/** The settings `PUT …/settings/integrations` accepts, each an optional boolean. */
	private const INTEGRATION_FIELDS = array( 'woocommerce', 'account_menus', 'stacked_layout', 'shortcodes' );

	/** @var LoginSecurityPolicyService */
	private $policy;
	/** @var LoginSecurityReminderService */
	private $reminders;
	/** @var PublicSuffixListUpdater */
	private $suffix_list;

	public function __construct(
		LoginSecurityPolicyService $policy,
		LoginSecurityReminderService $reminders,
		PublicSuffixListUpdater $suffix_list
	) {
		$this->policy      = $policy;
		$this->reminders   = $reminders;
		$this->suffix_list = $suffix_list;
		parent::__construct();

		$this->rest_base = 'login-security/settings';
	}

	public function register_routes(): void {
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
					// Neither field is required and the callback refuses a body carrying
					// neither: changed method switches are saved independently, so a
					// write must never restate the other one's value and risk reverting a
					// change made between the read and this request.
					'args'                => array(
						'passkeys_enabled'   => array(
							'type' => 'boolean',
						),
						'two_factor_enabled' => array(
							'type' => 'boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/passkeys',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_passkeys' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_passkeys' ),
					'permission_callback' => $network,
					'args'                => array(
						'roles'             => self::roles_arg(),
						'rp_id_override'    => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => static function ( $value ) {
								return strtolower( trim( (string) $value ) );
							},
						),
						'allowed_hostnames' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'string' ),
						),
						'sign_count_mode'   => array(
							'type'     => 'string',
							'required' => true,
							'enum'     => PasskeyPolicy::SIGN_COUNT_MODES,
						),
					),
				),
			)
		);

		// The Public Suffix List behind the automatic relying party. Both routes act for
		// the installation — one list for every blog — and the second accepts nothing but
		// the opaque token the first handed out: the candidate list never travels through
		// the browser, in either direction.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/passkeys/public-suffix-list',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'update_public_suffix_list' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/passkeys/public-suffix-list/confirm',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'confirm_public_suffix_list' ),
					'permission_callback' => $network,
					'args'                => array(
						'token' => array(
							'type'     => 'string',
							'required' => true,
							'pattern'  => '^[a-f0-9]{64}$',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/two-factor',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_two_factor' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_two_factor' ),
					'permission_callback' => $network,
					'args'                => array(
						'roles'               => self::roles_arg(),
						'remember_device'     => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'xmlrpc_requires_2fa' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/general',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_general' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_general' ),
					'permission_callback' => $network,
					'args'                => array(
						'grace_period_days'    => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 0,
							'maximum'  => GeneralPolicy::MAX_GRACE_DAYS,
						),
						'allowlist'            => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'string' ),
						),
						'xmlrpc_auth_disabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'last_login_column'    => array(
							'type'     => 'boolean',
							'required' => true,
						),
						'new_device_alert'     => array(
							'type' => 'boolean',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/integrations',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_integrations' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_integrations' ),
					'permission_callback' => $network,
					// The Settings header saves the integration draft. Fields remain
					// optional; the callback refuses an empty update.
					'args'                => array_fill_keys(
						self::INTEGRATION_FIELDS,
						array( 'type' => 'boolean' )
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/login-security/notifications',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'send_reminders' ),
					'permission_callback' => $network,
					'args'                => array(
						'role'       => array(
							'type'     => 'string',
							'required' => true,
						),
						'url'        => array(
							'type'    => 'string',
							'default' => '',
						),
						'notify_all' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						// The `next_cursor` the previous batch of this run answered with.
						'cursor'     => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);
	}

	/**
	 * The per-role policy map both cards send.
	 *
	 * Validated here rather than in the service because this is where a request stops
	 * being a request: an unknown policy is refused by name, and an unknown **role** is
	 * accepted and then dropped by `MethodPolicy::store()` — a role is a fact about the
	 * blog, and refusing the whole save because one row named a role a plugin removed
	 * would leave the operator unable to save anything at all.
	 *
	 * @return array<string, mixed>
	 */
	private static function roles_arg(): array {
		return array(
			'type'              => 'object',
			'required'          => true,
			'validate_callback' => static function ( $value ) {
				if ( ! is_array( $value ) ) {
					return new \WP_Error(
						'rest_invalid_param',
						__( 'Send the role policies as an object', 'durabl' )
					);
				}

				foreach ( $value as $policy ) {
					if ( ! is_string( $policy ) || ! MethodPolicy::is_policy( $policy ) ) {
						return new \WP_Error(
							'rest_invalid_param',
							__( 'Each role must be Disabled, Optional or Required', 'durabl' )
						);
					}
				}

				return true;
			},
		);
	}

	/**
	 * Read the passkey policy.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_passkeys( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->policy->passkeys(), 200 );
	}

	/**
	 * Save the passkey policy: roles, relying party, allowed hostnames and sign-count mode.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_passkeys( $request ) {
		$saved = $this->policy->save_passkeys(
			array(
				'roles'             => (array) $request->get_param( 'roles' ),
				'rp_id_override'    => (string) $request->get_param( 'rp_id_override' ),
				'allowed_hostnames' => (array) $request->get_param( 'allowed_hostnames' ),
				'sign_count_mode'   => (string) $request->get_param( 'sign_count_mode' ),
			)
		);

		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $saved, 200 );
	}

	/**
	 * Download the Public Suffix List and store it or hold it for confirmation.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_public_suffix_list( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->suffix_list_answer( $this->suffix_list->update( wp_get_current_user() ) );
	}

	/**
	 * Store the Public Suffix List candidate held under the given confirmation token.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function confirm_public_suffix_list( $request ) {
		return $this->suffix_list_answer( $this->suffix_list->confirm( wp_get_current_user(), (string) $request->get_param( 'token' ) ) );
	}

	/**
	 * An update's answer, with the passkeys card re-read once a list is in use — the
	 * automatic relying party and the list summary may have moved, and the screen should
	 * not need a second request to show it. A held candidate changed nothing yet.
	 *
	 * @param array<string, mixed>|\WP_Error $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function suffix_list_answer( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( PublicSuffixListUpdater::STATUS_CONFIRMATION_REQUIRED !== $result['status'] ) {
			$result['passkeys'] = $this->policy->passkeys();
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Read the two-factor policy.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_two_factor( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->policy->two_factor(), 200 );
	}

	/**
	 * Save the two-factor policy: roles, remembered devices and XML-RPC enforcement.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_two_factor( $request ) {
		$saved = $this->policy->save_two_factor(
			array(
				'roles'               => (array) $request->get_param( 'roles' ),
				'remember_device'     => (bool) $request->get_param( 'remember_device' ),
				'xmlrpc_requires_2fa' => (bool) $request->get_param( 'xmlrpc_requires_2fa' ),
			)
		);

		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $saved, 200 );
	}

	/**
	 * Read the general login security settings.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_general( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->policy->general(), 200 );
	}

	/**
	 * Save the general login security settings.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_general( $request ) {
		$saved = $this->policy->save_general(
			array(
				'grace_period_days'    => (int) $request->get_param( 'grace_period_days' ),
				'allowlist'            => (array) $request->get_param( 'allowlist' ),
				'xmlrpc_auth_disabled' => (bool) $request->get_param( 'xmlrpc_auth_disabled' ),
				'last_login_column'    => (bool) $request->get_param( 'last_login_column' ),
				'new_device_alert'     => null === $request->get_param( 'new_device_alert' ) ? null : (bool) $request->get_param( 'new_device_alert' ),
			)
		);

		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $saved, 200 );
	}

	/**
	 * Read the login security integration switches.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_integrations( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->policy->integrations(), 200 );
	}

	/**
	 * Save the supplied login security integration switches.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_integrations( $request ) {
		$changes = array();

		foreach ( self::INTEGRATION_FIELDS as $field ) {
			$value = $request->get_param( $field );

			if ( null !== $value ) {
				$changes[ $field ] = (bool) $value;
			}
		}

		if ( array() === $changes ) {
			return ApiError::validation(
				'login_security_integrations_empty',
				__( 'Choose a setting to switch on or off', 'durabl' )
			);
		}

		$saved = $this->policy->save_integrations( $changes );

		return is_wp_error( $saved ) ? $saved : new \WP_REST_Response( $saved, 200 );
	}

	/**
	 * Email the members of a role who still owe a method it requires.
	 *
	 * The only route on this controller that *does* something rather than storing an
	 * answer, which is why it is a `POST`. `409 limit_exceeded` is the large-send
	 * confirmation: a run with more recipients than
	 * `LoginSecurityReminderService::CONFIRM_ABOVE` is refused until the same request
	 * carries `notify_all`, which the screen re-asks with; the per-run cap
	 * (`MAX_RECIPIENTS`) never refuses, it only truncates the run. One request sends one
	 * batch; the screen repeats it with the answer's `next_cursor` until that is `null`.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function send_reminders( $request ) {
		$result = $this->reminders->send(
			(string) $request->get_param( 'role' ),
			(string) $request->get_param( 'url' ),
			(bool) $request->get_param( 'notify_all' ),
			(int) $request->get_param( 'cursor' )
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	public function get_item( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * Switch passkeys or two-factor authentication on or off for the installation.
	 *
	 * Nothing is deleted either way. Credentials and factors already on file stay, so
	 * switching back on returns every account what it had registered — and switching off
	 * is a pause rather than a teardown, which is what makes it safe to try.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$passkeys   = $request->get_param( 'passkeys_enabled' );
		$two_factor = $request->get_param( 'two_factor_enabled' );

		if ( null === $passkeys && null === $two_factor ) {
			return ApiError::validation(
				'login_security_settings_empty',
				__( 'Choose a sign-in method to switch on or off', 'durabl' )
			);
		}

		// Both setters answer true for a value already stored (`NetworkOptions::put()`),
		// so asking for the state the installation is already in is a save and not a 500.
		if ( null !== $passkeys && ! PasskeyPolicy::set_passkeys_enabled( (bool) $passkeys ) ) {
			return ApiError::internal( 'login_security_settings_not_saved' );
		}

		if ( null !== $two_factor && ! TwoFactorPolicy::set_two_factor_enabled( (bool) $two_factor ) ) {
			return ApiError::internal( 'login_security_settings_not_saved' );
		}

		return new \WP_REST_Response( $this->state(), 200 );
	}

	/**
	 * What the login form currently offers, as both routes answer it.
	 *
	 * @return array{passkeys_enabled: bool, two_factor_enabled: bool}
	 */
	private function state(): array {
		return array(
			'passkeys_enabled'   => PasskeyPolicy::passkeys_enabled(),
			'two_factor_enabled' => TwoFactorPolicy::two_factor_enabled(),
		);
	}
}
