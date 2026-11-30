<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\PendingRevoke;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Exception\OAuthException;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\TrafficmindService;

defined( 'ABSPATH' ) || exit;

/**
 * REST surface for connecting this install to the Trafficmind platform. The
 * connection is established with an emailed code (send → verify) and torn
 * down via revoke. All of it delegates to {@see TrafficmindService}.
 */
class TrafficmindController extends RestController {

	/** @var TrafficmindService */
	private $service;

	public function __construct( TrafficmindService $service ) {
		parent::__construct();
		$this->rest_base = 'durabl';
		$this->service   = $service;
	}

	public function register_routes(): void {
		// Connect and disconnect mutate the shared panel identity — one connection
		// per network.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/connect/email-code',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start_email_connect' ),
					'permission_callback' => $network,
					'args'                => array(
						'email'          => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_email',
						),
						'terms_accepted' => array(
							'type'              => 'boolean',
							'required'          => true,
							// Pass the value through unchanged: the default sanitizer
							// turns "1" or "true" into true, and only a JSON true
							// accepts the terms (start_email_connect()).
							'sanitize_callback' => static function ( $value ) {
								return $value;
							},
						),
						// The buyer's country from the Plans checkout: a new account
						// is billed in its currency. Absent from Settings' Connect.
						'country'        => array(
							'type'              => 'string',
							'required'          => false,
							'validate_callback' => static function ( $value ): bool {
								return is_string( $value ) && ( '' === $value || 1 === preg_match( '/\A[A-Za-z]{2}\z/', $value ) );
							},
							'sanitize_callback' => static function ( $value ): string {
								return strtoupper( (string) $value );
							},
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/connect/email-code/verify',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'verify_email_connect' ),
					'permission_callback' => $network,
					'args'                => array(
						'email'           => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_email',
						),
						'code'            => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'two_factor_code' => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/revoke',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'revoke' ),
					'permission_callback' => $this->require_all(
						Scope::requires( Scope::NETWORK ),
						InstallationTokenState::require_connection_owner( 'revoke_from_copy' )
					),
				),
			)
		);

		// Repeats a disconnect the panel did not confirm. It sends the token kept for
		// that purpose, never the connected one, and drops it on a copy of the site.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/revoke/retry',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'retry_revoke' ),
					'permission_callback' => $network,
				),
			)
		);

		// Drops the notice of a disconnect given up on; refused while the retries run.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/revoke/pending',
			array(
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'dismiss_pending_revoke' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	/**
	 * Email a 6-digit connect code to the account address — the password-less
	 * connect's first half (sign in, or register, with an email address and
	 * the emailed code). Resending is the same route posted again. The client
	 * must send `terms_accepted: true`:
	 * the screen that asks for the email shows the Terms of Service line, and
	 * the panel records the acceptance.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_email_connect( \WP_REST_Request $request ) {
		if ( true !== $request->get_param( 'terms_accepted' ) ) {
			return ApiError::validation( 'terms_required', __( 'Accept the Terms of Service and Privacy Policy to continue', 'durabl' ) );
		}

		try {
			$payload = $this->service->start_email_connect(
				(string) $request->get_param( 'email' ),
				(string) $request->get_param( 'country' )
			);
		} catch ( OAuthException $e ) {
			// The service names a refusal of the email address itself
			// (`invalid_email`); every other refusal keeps the route's code.
			return $this->connect_error( $e, 'email_code_failed' );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Failed to start the Trafficmind email-code connect.',
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return ApiError::internal(
				'email_code_failed',
				__( 'Could not start the connection with Trafficmind. Please try again.', 'durabl' )
			);
		}

		return new \WP_REST_Response( $payload, 200 );
	}

	/**
	 * Repeat a disconnect the panel did not confirm.
	 *
	 * @return \WP_REST_Response
	 */
	public function retry_revoke() {
		$outcome = $this->service->retry_revoke();

		return new \WP_REST_Response(
			array(
				'outcome' => $outcome,
				'status'  => PendingRevoke::summary(),
			),
			200
		);
	}

	/**
	 * Drop the notice of a disconnect the site gave up repeating. Idempotent: nothing
	 * pending answers the same as a dropped notice.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss_pending_revoke() {
		if ( ! PendingRevoke::dismiss() ) {
			return ApiError::precondition(
				'pending_revoke_retrying',
				__( 'Durabl is still retrying the disconnect. Use "Retry now" instead.', 'durabl' )
			);
		}

		return new \WP_REST_Response( array( 'status' => PendingRevoke::summary() ), 200 );
	}

	/**
	 * Check the emailed connect code and finish the connection in wp-admin —
	 * the password-less connect's second half. Answers `{ account_email }` on
	 * success and `{ two_factor_required: true }` (200) when the account wants
	 * its TOTP second factor; the client then retries this route with
	 * `two_factor_code` beside the still-valid email code.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function verify_email_connect( \WP_REST_Request $request ) {
		$code = trim( (string) $request->get_param( 'code' ) );
		if ( 1 !== preg_match( '/^\d{6}$/', $code ) ) {
			return ApiError::validation( 'invalid_code', __( 'This code is invalid or has expired', 'durabl' ) );
		}

		$two_factor_code = trim( (string) $request->get_param( 'two_factor_code' ) );
		if ( '' !== $two_factor_code && 1 !== preg_match( '/^\d{6}$/', $two_factor_code ) ) {
			return ApiError::validation( 'invalid_two_factor_code', __( 'This code is invalid or has expired', 'durabl' ) );
		}

		try {
			$payload = $this->service->verify_email_connect(
				(string) $request->get_param( 'email' ),
				$code,
				$two_factor_code
			);
		} catch ( OAuthException $e ) {
			if ( TrafficmindService::OWNER_CONFLICT_ERROR === $e->error_code ) {
				return $this->owner_conflict();
			}
			// The service names the panel's refusal of a wrong or expired code
			// (`invalid_code`) and of a wrong authenticator code
			// (`invalid_two_factor_code`); every other refusal keeps the route's
			// code.
			return $this->connect_error( $e, 'email_code_verify_failed' );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Failed to verify the Trafficmind email-code connect.',
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return ApiError::internal(
				'email_code_verify_failed',
				__( 'Could not complete the connection with Trafficmind. Please try again.', 'durabl' )
			);
		}

		return new \WP_REST_Response( $payload, 200 );
	}

	/**
	 * The answer for an email-code connect call the service refused: the code
	 * the service named, or `$code`, the route's own.
	 *
	 * A panel that cannot be reached or answers 5xx (502) is the upstream
	 * answer, which tells the client that the same call may be made again.
	 * Anything else is deliberately not an `ApiError` factory: each owns a
	 * fixed status, while this one is the exception's own (the panel's 4xx for
	 * a refused call, 400/403 for the state of the handshake, 500 otherwise).
	 * Its message is safe by `OAuthException`'s contract — enforced at its
	 * throw sites by `ErrorMessageLiteralTest`.
	 */
	private function connect_error( OAuthException $e, string $code ): \WP_Error {
		if ( 502 === $e->status ) {
			return ApiError::upstream( $code );
		}

		return new \WP_Error(
			'' !== $e->error_code ? $e->error_code : $code,
			$e->getMessage(),
			array( 'status' => $e->status )
		);
	}

	/**
	 * Disconnect this installation from the panel and revoke its token.
	 *
	 * The route's ownership condition refuses copied or unconfirmed installations
	 * before this handler can release the original's resources.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function revoke() {
		try {
			$confirmed = $this->service->revoke();

			// `confirmed: false` is the panel's silence, not a failure of the local
			// disconnect: the site is disconnected, and the retry is in the status.
			return new \WP_REST_Response(
				array(
					'ok'        => true,
					'confirmed' => $confirmed,
				),
				200
			);
		} catch ( OAuthException $e ) {
			// Deliberately not an `ApiError` factory: each owns a fixed status,
			// while the handshake's is the exception's own (400/403 for a stale or
			// forged one, the panel's for a refused exchange, 500/502 otherwise).
			// The message is safe by `OAuthException`'s contract — enforced at its
			// throw sites by `ErrorMessageLiteralTest`.
			return new \WP_Error(
				'revoke_failed',
				$e->getMessage(),
				array( 'status' => $e->status )
			);
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'Trafficmind OAuth revoke failed unexpectedly.',
				array(
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return ApiError::internal(
				'revoke_failed',
				__( 'Could not disconnect the Trafficmind account. Please try again.', 'durabl' )
			);
		}
	}

	/**
	 * The answer to a connect the panel refused because the installation is still
	 * connected under another account. When this site has a disconnect the panel did
	 * not confirm, that is the likely cause: it is repeated here, so the administrator
	 * is told the outcome instead of being sent to look for it.
	 *
	 * Short of a confirmation, the record as the attempt left it picks the reason, so
	 * it matches what the Settings notice offers: the retry while the token is kept (an
	 * attempt held by the tick included), only the other account or support once the
	 * failed attempt gave up. A confirmed repeat still ends this connect: the failed
	 * exchange tore the handshake down, so the administrator requests a new code.
	 */
	private function owner_conflict(): \WP_Error {
		if ( 'confirmed' === $this->service->retry_revoke() ) {
			return ApiError::precondition(
				'previous_disconnect_completed',
				__( 'The site was still connected to another Trafficmind account because its earlier disconnect was never confirmed. Durabl has completed it just now. Request a new code to connect the account.', 'durabl' )
			);
		}

		if ( PendingRevoke::can_retry() ) {
			return ApiError::precondition(
				'owned_by_another_account_pending',
				__( 'This site is still connected to another Trafficmind account because Trafficmind did not confirm its earlier disconnect. Durabl has not been able to complete it yet: use "Retry now" in the notice under Settings → General, or disconnect the site in that account.', 'durabl' )
			);
		}

		return ApiError::precondition(
			TrafficmindService::OWNER_CONFLICT_ERROR,
			__( 'This site is connected to another Trafficmind account. Sign in to that account and disconnect the site there, or contact support.', 'durabl' )
		);
	}
}
