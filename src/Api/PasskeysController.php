<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\LoginSecurity\PasskeyPolicy;
use Durabl\Plugin\Service\PasskeyService;
use Durabl\Plugin\TwoFactor\TwoFactorService;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Passkeys: the credentials of **the account making the request**.
 *
 * **The only surface in the plugin whose subject is a user rather than a site**, and the
 * whole of its authorization follows from that: no route takes a user id, every one of
 * them resolves `wp_get_current_user()`, and there is deliberately no way to address
 * someone else's credentials. An administrator managing another account's passkeys would
 * be a second, larger permission model — and the useful half of it (revoking a lost
 * device) is already covered by that account's own screen and by deleting the user.
 *
 * Site-scoped for the same reason. A passkey proves a WordPress account, accounts are
 * installation-wide, and the account making this request is the one being served — so
 * there is nothing here a network capability would be *about*. The reach that matters is
 * the one the network administrator chooses for the whole page
 * ({@see \Durabl\Plugin\Access\SubsiteAccessPolicy}), applied to every route by
 * {@see RestController::require_all()}.
 *
 * **The role baseline is a signed-in session, not `manage_options`.** `MethodPolicy`
 * can require a passkey from any role, and a role without `manage_options` would
 * otherwise never be able to reach its own credentials — see
 * {@see \Durabl\Plugin\Admin\Admin::page_capability()} for the matching menu
 * relaxation.
 *
 * The unauthenticated sign-in half of the ceremony is not here: it belongs to the login
 * form, which has no logged-in user to serve.
 */
class PasskeysController extends RestController {

	/** @var PasskeyService */
	private $service;
	/** @var TwoFactorService */
	private $two_factor;

	public function __construct(
		PasskeyService $service,
		TwoFactorService $two_factor
	) {
		$this->service    = $service;
		$this->two_factor = $two_factor;
		parent::__construct();

		$this->rest_base = 'login-security/passkeys';
	}

	/** This account's own credentials — open to every signed-in user, see the class docblock. */
	public function permission_callback(): bool {
		return is_user_logged_in();
	}

	public function register_routes(): void {
		$own = $this->require_all();

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => $own,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/registration',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'begin_registration' ),
					'permission_callback' => $own,
					'args'                => array(
						'label'       => array(
							'type'     => 'string',
							'required' => true,
						),
						// The account's current second factor, when it holds one — see
						// PasskeyService::begin_registration().
						'factor_code' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/registration/complete',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'finish_registration' ),
					'permission_callback' => $own,
					'args'                => array(
						'token'      => array(
							'type'     => 'string',
							'required' => true,
						),
						'label'      => array(
							'type'     => 'string',
							'required' => true,
						),
						'credential' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/password-auth',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_password_auth' ),
					'permission_callback' => $own,
					'args'                => array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => $own,
					'args'                => array(
						'id'    => array(
							'type'     => 'integer',
							'required' => true,
						),
						'label' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => $own,
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * The account's own credentials, plus the ceiling the screen needs to know when to
	 * stop offering the add form, and what the account's roles make of passkeys:
	 * `policy` ({@see MethodPolicy}) and `requirement`
	 * ({@see MethodRequirement::describe()}, the facts `Admin\MethodRequirementNotice`
	 * words).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$user = $this->current_user();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$passkeys = $this->service->list_for_user( $user );

		return new \WP_REST_Response(
			array(
				'passkeys'      => $passkeys,
				'limit'         => PasskeyPolicy::MAX_PASSKEYS_PER_USER,
				// Whether the installation offers passkeys at all. The listing stays
				// readable either way — a credential on file is the account holder's, and
				// withholding it would leave a row only the database can reach — so this
				// is what tells the screen to stop offering the add form.
				'enabled'       => PasskeyPolicy::passkeys_enabled(),
				// The sign-in preference rides the listing: it is one card on the same
				// screen, and it changes meaning with the number of credentials beside it.
				'password_auth' => $this->service->password_auth( $user ),
				'policy'        => MethodPolicy::for_user( PasskeyPolicy::OPTION_ROLES, $user ),
				'requirement'   => MethodRequirement::for_user(
					$user,
					array() !== $passkeys,
					$this->two_factor->is_enabled( $user->ID )
				)->describe(),
			),
			200
		);
	}

	/**
	 * Start a registration: the options the browser hands to its authenticator.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function begin_registration( $request ) {
		$user = $this->current_user();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$result = $this->service->begin_registration(
			$user,
			(string) $request->get_param( 'label' ),
			(string) $request->get_param( 'factor_code' )
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Finish it: verify what the authenticator produced and store the credential.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function finish_registration( $request ) {
		$user = $this->current_user();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$credential = $request->get_param( 'credential' );

		if ( ! is_array( $credential ) ) {
			return ApiError::validation(
				'passkey_credential_invalid',
				__( 'The passkey response was incomplete. Please try again.', 'durabl' )
			);
		}

		$stored = $this->service->finish_registration(
			$user,
			(string) $request->get_param( 'token' ),
			$credential,
			(string) $request->get_param( 'label' )
		);

		return is_wp_error( $stored ) ? $stored : new \WP_REST_Response( $stored, 201 );
	}

	/**
	 * Rename one of the account's own credentials — the only field on a passkey its
	 * holder can edit, and the id is scoped to the caller inside the service's `UPDATE`
	 * exactly as the delete's is.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ) {
		$user = $this->current_user();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$renamed = $this->service->rename(
			$user,
			(int) $request->get_param( 'id' ),
			(string) $request->get_param( 'label' )
		);

		return is_wp_error( $renamed ) ? $renamed : new \WP_REST_Response( $renamed, 200 );
	}

	/**
	 * Remove one of the account's own credentials.
	 *
	 * The id is scoped to the caller inside the service's `DELETE`, not merely checked
	 * first: this is the one route here that addresses a row by number, so the account
	 * has to be part of the statement rather than of a decision in front of it.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ) {
		$user = $this->current_user();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$removed = $this->service->remove( $user, (int) $request->get_param( 'id' ) );

		return is_wp_error( $removed ) ? $removed : new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * Choose whether this account may still sign in with its password.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_password_auth( $request ) {
		$user = $this->current_user();

		if ( is_wp_error( $user ) ) {
			return $user;
		}

		$state = $this->service->set_password_auth( $user, (bool) $request->get_param( 'enabled' ) );

		return is_wp_error( $state ) ? $state : new \WP_REST_Response( $state, 200 );
	}

	/**
	 * The account being served.
	 *
	 * The baseline ({@see self::permission_callback()}) already refused a request with no
	 * signed-in session, so an absent user here is not an authorization outcome but a
	 * broken request context — a session that passed that check and then resolved to
	 * nobody. It is refused rather than defaulted, because every method below would
	 * otherwise operate on user `0`.
	 *
	 * @return \WP_User|\WP_Error
	 */
	private function current_user() {
		$user = wp_get_current_user();

		if ( ! $user instanceof \WP_User || $user->ID < 1 ) {
			return ApiError::unauthenticated(
				'passkey_no_account',
				__( 'Sign in again to manage your passkeys', 'durabl' )
			);
		}

		return $user;
	}
}
