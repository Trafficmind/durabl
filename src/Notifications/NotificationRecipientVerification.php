<?php

namespace Durabl\Plugin\Notifications;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Service\RestrictedKeyRegistration;
use Durabl\Plugin\Tools\OptionCache;

defined( 'ABSPATH' ) || exit;

/**
 * Platform verification of an address before it joins the saved notification
 * recipients. The panel keeps every recipient record under the site's restricted
 * key, with or without an account, so the key is registered before any recipient
 * call. A connected site calls with the installation token and sends the key as
 * proof; another site presents the key as the bearer. WordPress never generates
 * the code itself.
 */
class NotificationRecipientVerification {

	public const OPTION_VERIFIED = 'durabl_notify_verified_recipients';

	private const DIGITS = 6;

	/**
	 * Every option in this family, primed in one query on the first read.
	 *
	 * @return string[]
	 */
	public static function option_names(): array {
		return array( self::OPTION_VERIFIED );
	}

	/** @var PlatformConnection */
	private $connection;

	/** @var RestrictedKeyRegistration */
	private $keys;

	public function __construct( PlatformConnection $connection, RestrictedKeyRegistration $keys ) {
		$this->connection = $connection;
		$this->keys       = $keys;
	}

	/**
	 * Request a code, or return an already active address without sending one. `$client_ip`
	 * is the requesting administrator's address, which the code email shows (`''` sends none).
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function request( string $email, string $client_ip = '' ) {
		$email = self::normalize( $email );
		if ( '' === $email ) {
			return ApiError::validation(
				'invalid_email',
				__( 'Enter a valid email address', 'durabl' )
			);
		}

		if ( InstallationTokenState::ownership_unproven() ) {
			return $this->copy_error( 'notification_recipient_request_from_copy' );
		}

		$response = $this->with_platform_credential(
			function () use ( $email, $client_ip ): array {
				// The site's own address leaves the site here: its removal must reach the panel too.
				NotificationSettingsService::mark_site_recipient_shared( $email );
				return $this->connection->request_notification_recipient( $email, $client_ip );
			}
		);
		if ( is_array( $response ) ) {
			$this->remember_response( $response );
		}

		return $response;
	}

	/**
	 * Verify a code and remember that the address may be saved.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function verify( string $email, string $code ) {
		$email = self::normalize( $email );
		if ( '' === $email || 1 !== preg_match( '/^\d{' . self::DIGITS . '}$/', $code ) ) {
			return ApiError::permission(
				'invalid_code',
				__( 'The verification code is invalid or has expired', 'durabl' )
			);
		}

		if ( InstallationTokenState::ownership_unproven() ) {
			return $this->copy_error( 'notification_recipient_verify_from_copy' );
		}

		$response = $this->with_platform_credential(
			function () use ( $email, $code ): array {
				NotificationSettingsService::mark_site_recipient_shared( $email );
				return $this->connection->verify_notification_recipient( $email, $code );
			}
		);
		if ( is_array( $response ) ) {
			$this->remember_response( $response );
		}

		return $response;
	}

	/**
	 * Request a code that removes an existing additional recipient.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function request_unsubscribe( string $email, string $client_ip ) {
		$email = self::normalize( $email );
		if ( '' === $email ) {
			return ApiError::validation( 'invalid_email', __( 'Enter a valid email address', 'durabl' ) );
		}
		if ( InstallationTokenState::ownership_unproven() ) {
			return $this->copy_error( 'notification_unsubscribe_from_copy' );
		}
		return $this->with_platform_credential(
			function () use ( $email, $client_ip ): array {
				return $this->connection->request_notification_unsubscribe( $email, $client_ip );
			}
		);
	}

	/**
	 * Verify a removal code. Local settings are changed only after this succeeds.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function verify_unsubscribe( string $email, string $code ) {
		$email = self::normalize( $email );
		if ( '' === $email || 1 !== preg_match( '/^\d{' . self::DIGITS . '}$/', $code ) ) {
			return ApiError::permission( 'invalid_code', __( 'The verification code is invalid or has expired', 'durabl' ) );
		}
		if ( InstallationTokenState::ownership_unproven() ) {
			return $this->copy_error( 'notification_unsubscribe_from_copy' );
		}
		return $this->with_platform_credential(
			function () use ( $email, $code ): array {
				return $this->connection->verify_notification_unsubscribe( $email, $code );
			}
		);
	}

	/** Forget local verification after the platform confirms an unsubscribe. */
	public function complete_unsubscribe( string $email ): void {
		self::forget_verified( self::normalize( $email ) );
	}

	/**
	 * Delete a recipient on the platform and forget its local verification. An
	 * absent upstream recipient is already deleted; local verification is forgotten
	 * even when upstream cleanup fails, so re-adding the address requires verification.
	 * A possible copy only forgets the local verification: the panel recipient belongs
	 * to the original installation.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function delete( string $email ) {
		$email = self::normalize( $email );
		if ( '' === $email ) {
			return array();
		}
		if ( InstallationTokenState::ownership_unproven() ) {
			self::forget_verified( $email );
			return array();
		}

		try {
			return $this->with_platform_credential(
				function () use ( $email ): array {
					return $this->connection->delete_notification_recipient( $email );
				}
			);
		} catch ( ApiException $exception ) {
			if ( 404 === $exception->status ) {
				return array();
			}

			throw $exception;
		} finally {
			self::forget_verified( $email );
		}
	}

	/**
	 * Addresses in a proposed list which have not been verified by the platform.
	 *
	 * @param string[] $proposed
	 * @return string[]
	 */
	public function unverified_new( array $proposed ): array {
		$verified = self::verified_addresses();
		$missing  = array();
		foreach ( $proposed as $email ) {
			$key = strtolower( (string) $email );
			if ( ! isset( $verified[ $key ] ) ) {
				$missing[] = (string) $email;
			}
		}

		return $missing;
	}

	/**
	 * The subset of an address list verified by the platform.
	 *
	 * @param string[] $emails
	 * @return string[]
	 */
	public static function verified_only( array $emails ): array {
		$verified = self::verified_addresses();
		$active   = array();
		foreach ( $emails as $email ) {
			$key = strtolower( (string) $email );
			if ( isset( $verified[ $key ] ) ) {
				$active[] = (string) $email;
			}
		}

		return $active;
	}

	/**
	 * Forget the local verification of the addresses the panel reported as not
	 * verified under the site's restricted key, after a notification it accepted. The addresses
	 * stay on the saved list and receive nothing until they are verified again. Only
	 * the given addresses change; the log names how many, never which.
	 *
	 * Reads and writes the verified option without a lock: a verification that lands
	 * between the read and the write can be lost, and the address is then verified again.
	 *
	 * @param string[] $emails
	 */
	public static function forget_unverified( array $emails ): void {
		if ( array() === $emails ) {
			return;
		}

		$verified = self::verified_addresses();
		$before   = count( $verified );
		foreach ( $emails as $email ) {
			$email = self::normalize( (string) $email );
			if ( '' !== $email ) {
				unset( $verified[ $email ] );
			}
		}
		$forgotten = $before - count( $verified );
		if ( 0 === $forgotten ) {
			return;
		}

		update_option( self::OPTION_VERIFIED, array_values( $verified ), false );
		Logger::log_warning(
			'[messages] The notification service reported recipients that are not verified under the site\'s restricted key.',
			array( 'count' => $forgotten )
		);
	}

	/**
	 * Addresses removed from a proposed list, compared case-insensitively.
	 *
	 * @param string[] $current
	 * @param string[] $proposed
	 * @return string[]
	 */
	public function removed( array $current, array $proposed ): array {
		$remaining = array();
		foreach ( $proposed as $email ) {
			$remaining[ strtolower( (string) $email ) ] = true;
		}
		$removed = array();
		foreach ( $current as $email ) {
			$key = strtolower( (string) $email );
			if ( ! isset( $remaining[ $key ] ) ) {
				$removed[] = (string) $email;
			}
		}

		return $removed;
	}

	/**
	 * Refuse a panel mutation from a site that cannot prove it owns the connection.
	 */
	private function copy_error( string $code ): \WP_Error {
		return ApiError::precondition(
			$code,
			__( 'This site may be a copy of the connected site. Deactivate Durabl on the copy, or confirm the connection address in Durabl Settings if the original site has moved.', 'durabl' )
		);
	}

	/**
	 * Run one recipient call with the restricted key registered, and retry it once
	 * when the panel refused the key: a 401 to the key as the bearer (no account), or
	 * a 409 `restricted_key_required` to the key sent as proof beside the account
	 * token. Either refusal has already handed the key back to registration, so the
	 * key is registered again first; the panel reactivates a key it retired for
	 * inactivity, and the key's records come back with it. Never more than one retry:
	 * a second refusal propagates. Any other failure propagates as it is.
	 *
	 * @param callable(): array<string,mixed> $call
	 * @return array<string,mixed>|\WP_Error
	 */
	private function with_platform_credential( callable $call ) {
		$error = $this->ensure_platform_credential();
		if ( null !== $error ) {
			return $error;
		}

		// The credential is chosen when the call goes out; a 401 to the account token
		// raises the reconnect flag and is not the key's refusal.
		$key_is_bearer = ! AccessGate::connected();
		try {
			$result = $call();
			RecipientKeyRegistration::proof_accepted();
			return $result;
		} catch ( ApiException $exception ) {
			$refused = $key_is_bearer ? 401 === $exception->status : $exception->is_restricted_key_required();
			if ( ! $refused ) {
				throw $exception;
			}
		}

		$error = $this->ensure_platform_credential();
		if ( null !== $error ) {
			return $error;
		}

		$result = $call();
		RecipientKeyRegistration::proof_accepted();
		return $result;
	}

	/**
	 * Register the restricted key, with or without an account: the panel keeps the
	 * recipient records under it in every state.
	 */
	private function ensure_platform_credential(): ?\WP_Error {
		$state = $this->keys->ensure();
		if ( RestrictedKeyRegistration::READY === $state ) {
			return null;
		}
		if ( RestrictedKeyRegistration::REJECTED === $state ) {
			return ApiError::permission(
				'notification_recipient_credential',
				__( 'The site could not be registered for email verification. Contact support.', 'durabl' )
			);
		}

		return ApiError::rate_limited(
			'notification_recipient_unavailable',
			__( 'The verification service is temporarily unavailable. Try again shortly.', 'durabl' )
		);
	}

	/**
	 * Remember a recipient the panel reports as active.
	 *
	 * @param array<string,mixed> $response
	 */
	private function remember_response( array $response ): void {
		$email = self::normalize( (string) ( $response['email'] ?? '' ) );
		if ( '' !== $email && ! empty( $response['verified'] ) ) {
			self::mark_verified( $email );
		}
	}

	private static function normalize( string $email ): string {
		$email = strtolower( trim( sanitize_email( $email ) ) );

		return '' !== $email && (bool) is_email( $email ) ? $email : '';
	}

	private static function mark_verified( string $email ): void {
		$verified         = self::verified_addresses();
		$key              = strtolower( $email );
		$verified[ $key ] = $email;
		update_option( self::OPTION_VERIFIED, array_values( $verified ), false );
	}

	private static function forget_verified( string $email ): void {
		$verified = self::verified_addresses();
		unset( $verified[ strtolower( $email ) ] );
		update_option( self::OPTION_VERIFIED, array_values( $verified ), false );
	}

	/**
	 * The locally remembered verified addresses, keyed in lower case. Before the
	 * option's first write, the saved recipient list is the legacy verified set.
	 *
	 * @return array<string,string>
	 */
	private static function verified_addresses(): array {
		OptionCache::prime( self::option_names() );
		$stored = get_option( self::OPTION_VERIFIED, null );
		if ( null === $stored ) {
			$stored = get_option( NotificationSettingsService::OPTION_RECIPIENTS, array() );
		}
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$verified = array();
		foreach ( $stored as $email ) {
			$email = self::normalize( (string) $email );
			if ( '' !== $email ) {
				$verified[ $email ] = $email;
			}
		}

		return $verified;
	}
}
