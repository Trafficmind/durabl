<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Notifications\Report\ReportFormat;
use Durabl\Plugin\Repository\Query\UserMetaSwap;

defined( 'ABSPATH' ) || exit;

/**
 * Six-digit codes emailed to the address the email factor was set up with — never to
 * whatever `user_email` reads now, which a stolen session can change — and, while a new
 * address is being proven, to that one. Sent through {@see AccountMail}.
 *
 * A code authorises one action — its purpose — and the email says which, so the owner can
 * tell what someone is attempting. Each user has two slots, stored as
 * `sent:expires:failures:purpose:hash` in user meta: one for the code that proves a new
 * address (setting up the method, or moving it to the account's new email) and one for
 * every other purpose, so a sign-in on another device never replaces the code a setup is
 * waiting for. A new code replaces the previous one in its slot. The hash covers the
 * purpose and the address it went to, so a code never proves another action or another
 * address. A code is accepted once, only before it expires, and is dropped after
 * MAX_FAILURES wrong guesses — on top of the attempt budget every check of an active
 * factor draws on. Consuming and counting go through compare-and-swap, so a parallel
 * burst cannot use one code twice or skip the failure count.
 *
 * A sent message is one the site handed on, not one that arrived: backup codes stay the
 * way in when mail does not.
 */
class EmailCode {

	public const META = DURABL_PREFIX . '2fa_email_code';

	/**
	 * The slot of the code proving a new address.
	 */
	public const META_NEW_ADDRESS = DURABL_PREFIX . '2fa_email_code_new';

	public const ERROR_SEND_FAILED = 'two_factor_email_failed';
	public const ERROR_WAIT        = 'two_factor_email_wait';

	public const PURPOSE_SIGN_IN        = 'sign_in';
	public const PURPOSE_SETUP          = 'setup';
	public const PURPOSE_SWITCH         = 'switch';
	public const PURPOSE_DISABLE        = 'disable';
	public const PURPOSE_RECOVERY_CODES = 'recovery_codes';
	public const PURPOSE_ADDRESS        = 'address';
	public const PURPOSE_PASSKEY        = 'passkey';

	/**
	 * The purposes the account's own screen may ask a code for; a sign-in code comes only
	 * from the sign-in code step.
	 */
	public const REQUESTABLE_PURPOSES = array(
		self::PURPOSE_SETUP,
		self::PURPOSE_SWITCH,
		self::PURPOSE_DISABLE,
		self::PURPOSE_RECOVERY_CODES,
		self::PURPOSE_ADDRESS,
		self::PURPOSE_PASSKEY,
	);

	public const DIGITS = 6;

	/**
	 * Seconds a code stays valid.
	 */
	public const TTL = 600;

	/**
	 * Seconds before another code may be sent.
	 */
	public const RESEND_AFTER = 30;

	/**
	 * Wrong guesses a code survives.
	 */
	public const MAX_FAILURES = 5;

	private const SWAP_TRIES = 5;

	/** @var UserMetaSwap */
	private $meta;
	/** @var AccountMail */
	private $mail;

	public function __construct(
		UserMetaSwap $meta,
		AccountMail $mail
	) {
		$this->meta = $meta;
		$this->mail = $mail;
	}

	/**
	 * Mints a code and emails it, unless one was sent less than RESEND_AFTER seconds ago.
	 * The send is claimed by compare-and-swap, so of a parallel burst only one request
	 * mails a code.
	 *
	 * @param string $address where the code goes
	 * @param string $purpose one of the PURPOSE_* constants
	 * @return int|\WP_Error seconds until the next send is allowed
	 */
	public function send( \WP_User $user, string $address, string $purpose ) {
		if ( ! (bool) is_email( $address ) ) {
			return ApiError::precondition(
				'two_factor_email_missing',
				__( 'This account has no valid email address to send a code to', 'durabl' )
			);
		}

		$slot   = self::slot( $purpose );
		$stored = $this->meta->read( $user->ID, $slot );
		$wait   = null === $stored ? 0 : self::wait_after( self::decode( $stored ) );
		if ( $wait > 0 ) {
			return self::wait( $wait );
		}

		$code = str_pad( (string) random_int( 0, ( 10 ** self::DIGITS ) - 1 ), self::DIGITS, '0', STR_PAD_LEFT );
		$now  = time();
		$row  = self::encode( $now, $now + self::TTL, 0, $purpose, self::hash( $user->ID, $purpose, $address, $code ) );

		$claimed = null === $stored
			? add_user_meta( $user->ID, $slot, $row, true )
			: $this->meta->swap( $user->ID, $slot, $stored, $row );
		if ( ! (bool) $claimed ) {
			return self::wait( self::RESEND_AFTER );
		}

		$sent = $this->mail->send_template(
			$user,
			$address,
			'verification-code',
			function () use ( $code, $purpose ): array {
				return $this->message( $code, $purpose );
			},
			'verification_code'
		);
		if ( ! $sent ) {
			delete_user_meta( $user->ID, $slot );

			// Proving a new address, the factor cannot be relied on to deliver yet.
			if ( self::PURPOSE_SETUP === $purpose ) {
				return ApiError::internal(
					self::ERROR_SEND_FAILED,
					__( 'The verification email could not be sent. Check the site’s email configuration, or use an authenticator app instead.', 'durabl' )
				);
			}

			return ApiError::internal(
				self::ERROR_SEND_FAILED,
				__( 'The verification email could not be sent. Check the site’s email configuration, or use a backup code.', 'durabl' )
			);
		}

		return self::RESEND_AFTER;
	}

	/**
	 * Seconds until another code for `$purpose` may be sent; 0 when one may be sent now.
	 */
	public function resend_in( int $user_id, string $purpose ): int {
		$stored = $this->meta->read( $user_id, self::slot( $purpose ) );
		if ( null === $stored ) {
			return 0;
		}

		return self::wait_after( self::decode( $stored ) );
	}

	/**
	 * Whether a code for `$purpose` that can still be accepted is waiting.
	 */
	public function pending( int $user_id, string $purpose ): bool {
		$stored = $this->meta->read( $user_id, self::slot( $purpose ) );
		if ( null === $stored ) {
			return false;
		}

		$state = self::decode( $stored );

		return self::usable( $state ) && $purpose === $state['purpose'];
	}

	/**
	 * Accepts `$code` once if it is the current, unexpired code sent to `$address` for
	 * `$purpose`; counts a wrong guess otherwise. The waiting code is left alone when it
	 * was sent for another action.
	 */
	public function consume( int $user_id, string $code, string $address, string $purpose ): bool {
		if ( 1 !== preg_match( '/^\d{' . self::DIGITS . '}$/', $code ) ) {
			return false;
		}

		$slot = self::slot( $purpose );

		for ( $try = 0; $try < self::SWAP_TRIES; $try++ ) {
			$stored = $this->meta->read( $user_id, $slot );
			if ( null === $stored ) {
				return false;
			}

			$state = self::decode( $stored );
			if ( ! self::usable( $state ) || $purpose !== $state['purpose'] ) {
				return false;
			}

			if ( hash_equals( $state['hash'], self::hash( $user_id, $purpose, $address, $code ) ) ) {
				// Spent, with `sent` kept so the resend wait still applies.
				return $this->meta->swap( $user_id, $slot, $stored, self::spent( $state ) );
			}

			$failures = $state['failures'] + 1;
			$next     = $failures >= self::MAX_FAILURES
				? self::spent( $state )
				: self::encode( $state['sent'], $state['expires'], $failures, $state['purpose'], $state['hash'] );

			if ( $this->meta->swap( $user_id, $slot, $stored, $next ) ) {
				return false;
			}
		}

		return false;
	}

	/**
	 * `a***@example.com`: enough to recognise the address, not to harvest it — for the
	 * sign-in code form, which anyone holding the password reaches.
	 */
	public static function mask( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at || 0 === $at ) {
			return '';
		}

		return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
	}

	/**
	 * The slot a code for `$purpose` lives in.
	 */
	private static function slot( string $purpose ): string {
		return self::PURPOSE_SETUP === $purpose ? self::META_NEW_ADDRESS : self::META;
	}

	/**
	 * Data for the verification-code template. The action-specific introduction
	 * stays here because it is part of the code's authorization semantics.
	 *
	 * @return array<string,string>
	 */
	private function message( string $code, string $purpose ): array {
		$site    = TwoFactorService::issuer();
		$request = Request::instance();

		return array(
			'site'         => $site,
			'purpose'      => $purpose,
			'intro'        => sprintf( self::intro( $purpose ), $site ),
			'code'         => $code,
			'requested_at' => ReportFormat::datetime( time() ),
			'ip'           => $request->is_ip_vouched() ? $request->get_ip() : '',
			'expires'      => sprintf(
				/* translators: %d: minutes the code stays valid. */
				__( 'The code expires in %d minutes and works only once.', 'durabl' ),
				intdiv( self::TTL, MINUTE_IN_SECONDS )
			),
		);
	}

	/**
	 * What the code authorises, with `%s` for the site's name.
	 */
	private static function intro( string $purpose ): string {
		switch ( $purpose ) {
			case self::PURPOSE_SIGN_IN:
				/* translators: %s: the site's name. */
				return __( 'Use this code to finish signing in to %s:', 'durabl' );
			case self::PURPOSE_SETUP:
				/* translators: %s: the site's name. */
				return __( 'Use this code to confirm this address for your verification codes on %s:', 'durabl' );
			case self::PURPOSE_SWITCH:
				/* translators: %s: the site's name. */
				return __( 'Use this code to change how you verify your sign-ins on %s:', 'durabl' );
			case self::PURPOSE_DISABLE:
				/* translators: %s: the site's name. */
				return __( 'Use this code to turn off two-factor authentication for your account on %s:', 'durabl' );
			case self::PURPOSE_RECOVERY_CODES:
				/* translators: %s: the site's name. */
				return __( 'Use this code to replace your backup codes on %s:', 'durabl' );
			case self::PURPOSE_ADDRESS:
				/* translators: %s: the site's name. */
				return __( 'Use this code to send your verification codes for %s to a new email address:', 'durabl' );
			case self::PURPOSE_PASSKEY:
				/* translators: %s: the site's name. */
				return __( 'Use this code to add a passkey to your account on %s:', 'durabl' );
			default:
				throw new \InvalidArgumentException( 'Unknown verification code purpose.' );
		}
	}

	/**
	 * Seconds until the code after `$state` may be sent.
	 *
	 * @param array{sent: int, expires: int, failures: int, purpose: string, hash: string} $state
	 */
	private static function wait_after( array $state ): int {
		return max( 0, $state['sent'] + self::RESEND_AFTER - time() );
	}

	private static function wait( int $seconds ): \WP_Error {
		return ApiError::rate_limited(
			self::ERROR_WAIT,
			__( 'A code was sent a moment ago. Wait a few seconds before requesting another one.', 'durabl' ),
			array( 'retry_after' => $seconds )
		);
	}

	/**
	 * Whether the stored code can still be accepted.
	 *
	 * @param array{sent: int, expires: int, failures: int, purpose: string, hash: string} $state
	 */
	private static function usable( array $state ): bool {
		return '' !== $state['hash'] && $state['expires'] > time() && $state['failures'] < self::MAX_FAILURES;
	}

	/**
	 * Bound to the user, the purpose and the address, keyed by the site's salt: a leaked
	 * row is no code.
	 */
	private static function hash( int $user_id, string $purpose, string $address, string $code ): string {
		return hash_hmac( 'sha256', $user_id . '|' . $purpose . '|' . strtolower( $address ) . '|' . $code, wp_salt( 'auth' ) );
	}

	private static function encode( int $sent, int $expires, int $failures, string $purpose, string $hash ): string {
		return $sent . ':' . $expires . ':' . $failures . ':' . $purpose . ':' . $hash;
	}

	/**
	 * The row of a code that can no longer be accepted; `sent` keeps the resend wait.
	 *
	 * @param array{sent: int, expires: int, failures: int, purpose: string, hash: string} $state
	 */
	private static function spent( array $state ): string {
		return self::encode( $state['sent'], 0, 0, $state['purpose'], '' );
	}

	/**
	 * Anything that is not `sent:expires:failures:purpose:hash` reads as a spent code.
	 *
	 * @return array{sent: int, expires: int, failures: int, purpose: string, hash: string}
	 */
	private static function decode( string $stored ): array {
		if ( 1 !== preg_match( '/^(\d+):(\d+):(\d+):([a-z_]+):([a-f0-9]*)$/', $stored, $parts ) ) {
			return array(
				'sent'     => 0,
				'expires'  => 0,
				'failures' => 0,
				'purpose'  => '',
				'hash'     => '',
			);
		}

		return array(
			'sent'     => (int) $parts[1],
			'expires'  => (int) $parts[2],
			'failures' => (int) $parts[3],
			'purpose'  => $parts[4],
			'hash'     => $parts[5],
		);
	}
}
