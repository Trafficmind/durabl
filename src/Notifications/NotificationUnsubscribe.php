<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\InstallationState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Scanner\ScanSites;

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates platform confirmation with the local additional-recipient list, behind the public
 * unsubscribe form (`durabl-unsubscribe/v1`).
 *
 * **The answer does not depend on whether the address is listed.** The supported model:
 *
 * - `request()` answers every valid address with the same `200` body, {@see self::code_requested()}:
 *   an address off the list, the owner's and the site's own unverified address (no panel call), and
 *   a listed address whatever happened upstream — a code sent, the panel's cooldown or daily limit
 *   (`429 code_cooldown`, `email_code_limit_reached`, also when the panel answers them with `200`),
 *   a restricted key still registering or refused, the possible-copy refusal, any other panel error,
 *   a timeout or a throw.
 * - `verify()` answers every failure for any address with the refusal an address off the list gets,
 *   `403 invalid_code` ({@see self::invalid_code()}): a wrong or lapsed code, the panel's attempt
 *   limit, the key or the possible-copy refusal, any other panel error or a throw. Only a code the
 *   panel accepted removes the address and answers with the panel's body.
 * - An invalid address is a `400` before anything is looked up: it depends on the input alone.
 * - The real cause of a listed address's failure is logged by its error code only (never the
 *   address or the panel's text), {@see self::log_refusal()}.
 * - **Timing is not uniform** (accepted): a listed address waits for the panel round trip, an
 *   address off the list does not, so the response time can tell them apart. No answer is held
 *   to a minimum time, because a hold would keep a PHP worker and its database connection busy
 *   for every anonymous request. The routes' per-client limit (`RestThrottle`, 10 a minute)
 *   bounds how many addresses one client can test.
 *
 * The cost: a visitor whose request the panel refused is shown the code step and receives no code;
 * a mistyped or lapsed code and a limit reached read alike.
 */
class NotificationUnsubscribe {

	/** The lifetime of a removal code the uniform answer announces, in seconds. */
	public const CODE_TTL_SECONDS = 900;

	/** @var NotificationSettingsService */
	private $settings;

	/** @var NotificationRecipientVerification */
	private $verification;

	public function __construct( NotificationSettingsService $settings, NotificationRecipientVerification $verification ) {
		$this->settings     = $settings;
		$this->verification = $verification;
	}

	/**
	 * Request a code to remove an existing additional recipient. The list is the main site's,
	 * as the dispatcher reads it, whichever blog serves the request. The answer is the same for
	 * every valid address (see the class comment).
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function request( string $email, string $client_ip ) {
		$email = self::normalize( $email );
		if ( '' === $email ) {
			return ApiError::validation( 'invalid_email', __( 'Enter a valid email address', 'durabl' ) );
		}

		ScanSites::within(
			ScanSites::main_site_id(),
			function () use ( $email, $client_ip ): void {
				$this->request_on_main_site( $email, $client_ip );
			}
		);

		return self::code_requested( $email );
	}

	/**
	 * Verify a code and remove the additional recipient from the main site's list. Every failure
	 * is the same `403 invalid_code` (see the class comment).
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function verify( string $email, string $code ) {
		$result = ScanSites::within(
			ScanSites::main_site_id(),
			function () use ( $email, $code ): ?array {
				return $this->verify_on_main_site( $email, $code );
			}
		);
		if ( null !== $result ) {
			return $result;
		}

		return self::invalid_code();
	}

	/**
	 * Ask the panel for a code on the blog whose recipient list is current; a failure is logged,
	 * never answered.
	 */
	private function request_on_main_site( string $email, string $client_ip ): void {
		if ( ! $this->is_additional_recipient( $email ) ) {
			return;
		}

		try {
			$result = $this->verification->request_unsubscribe( $email, $client_ip );
			if ( is_wp_error( $result ) ) {
				self::log_refusal( 'request', (string) $result->get_error_code(), self::error_status( $result ) );
			}
		} catch ( ApiException $exception ) {
			self::log_refusal( 'request', self::request_failure_code( $exception ), $exception->status, $exception->type );
		} catch ( \Throwable $throwable ) {
			self::log_refusal( 'request', 'notification_unsubscribe_request_failed', 0, null, get_class( $throwable ) );
		}
	}

	/**
	 * Verify the code on the blog whose recipient list is current: the panel's body once it
	 * accepted the code, `null` for every failure.
	 *
	 * @return array<string,mixed>|null
	 */
	private function verify_on_main_site( string $email, string $code ): ?array {
		$email = self::normalize( $email );
		if ( '' === $email || ! $this->is_additional_recipient( $email ) ) {
			return null;
		}

		try {
			$response = $this->verification->verify_unsubscribe( $email, $code );
		} catch ( ApiException $exception ) {
			self::log_refusal( 'verify', self::verify_failure_code( $exception ), $exception->status, $exception->type );

			return null;
		} catch ( \Throwable $throwable ) {
			self::log_refusal( 'verify', 'notification_unsubscribe_verify_failed', 0, null, get_class( $throwable ) );

			return null;
		}
		if ( is_wp_error( $response ) ) {
			self::log_refusal( 'verify', (string) $response->get_error_code(), self::error_status( $response ) );

			return null;
		}

		$remaining = array();
		foreach ( $this->settings->saved_recipients() as $recipient ) {
			if ( strtolower( $recipient ) !== $email ) {
				$remaining[] = $recipient;
			}
		}
		$this->settings->update( array( 'recipients' => $remaining ) );
		$this->verification->complete_unsubscribe( $email );

		return $response;
	}

	/**
	 * The one answer of `request()` for every valid address.
	 *
	 * @return array{email:string,verified:bool,expires_in:int}
	 */
	private static function code_requested( string $email ): array {
		return array(
			'email'      => $email,
			'verified'   => false,
			'expires_in' => self::CODE_TTL_SECONDS,
		);
	}

	/** The one refusal of `verify()`, for every address and every cause. */
	private static function invalid_code(): \WP_Error {
		return ApiError::permission( 'invalid_code', __( 'The verification code is invalid or has expired', 'durabl' ) );
	}

	/** The plugin's code for a panel refusal of a code request. */
	private static function request_failure_code( ApiException $exception ): string {
		if ( 429 === $exception->status ) {
			return 'code_cooldown' === $exception->type ? 'notification_unsubscribe_cooldown' : 'notification_unsubscribe_request_limited';
		}

		return 'notification_unsubscribe_request_failed';
	}

	/** The plugin's code for a panel refusal of a code check. */
	private static function verify_failure_code( ApiException $exception ): string {
		if ( 403 === $exception->status ) {
			return 'invalid_code';
		}
		if ( 429 === $exception->status ) {
			return 'notification_unsubscribe_verify_limited';
		}

		return 'notification_unsubscribe_verify_failed';
	}

	private static function error_status( \WP_Error $error ): int {
		$data = $error->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
	}

	/**
	 * Log why a listed address's request or check failed: codes and the status only. The address
	 * and the panel's message (which can name it) are never logged.
	 */
	private static function log_refusal( string $call, string $code, int $status, ?string $type = null, ?string $exception = null ): void {
		$context = array(
			'call'       => $call,
			'error_code' => $code,
			'status'     => $status,
		);
		if ( null !== $type && '' !== $type ) {
			$context['type'] = $type;
		}
		if ( null !== $exception ) {
			$context['exception'] = $exception;
		}
		Logger::log_warning( '[messages] A notification unsubscribe request was refused.', $context );
	}

	private function is_additional_recipient( string $email ): bool {
		$owner = strtolower( trim( sanitize_email( InstallationState::account_email() ) ) );
		if ( '' !== $owner && $owner === $email ) {
			return false;
		}
		foreach ( $this->settings->recipients() as $recipient ) {
			if ( strtolower( $recipient ) === $email ) {
				return true;
			}
		}
		return false;
	}

	private static function normalize( string $email ): string {
		$email = strtolower( trim( sanitize_email( $email ) ) );
		return '' !== $email && (bool) is_email( $email ) ? $email : '';
	}
}
