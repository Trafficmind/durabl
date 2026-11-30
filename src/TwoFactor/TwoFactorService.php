<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\LoginSecurity\MethodPolicy;
use Durabl\Plugin\LoginSecurity\MethodRequirement;
use Durabl\Plugin\Notifications\Events\Login\LoginEventFacts;
use Durabl\Plugin\Repository\PasskeyRepository;
use Durabl\Plugin\Repository\Query\UserMetaSwap;
use Durabl\Plugin\Tools\Ip\GeoIpResolver;

defined( 'ABSPATH' ) || exit;

/**
 * A user's own second factor — an authenticator app (TOTP) or codes sent by email — with
 * setup, activation, the code check behind sign-in and behind every change to it, and
 * single-use backup codes. Stored in user meta, which is installation-wide like the account.
 *
 * States: none → pending (method chosen, not yet proven) → active. Only an active factor
 * is asked for at sign-in, so an abandoned setup locks nobody out. Switching the method of
 * an active factor takes a valid code of the current one, then the same proof of the new
 * one; the current factor stays in force until then. Moving an email factor to the
 * account's new address is the same two-step switch, offered only while the two differ.
 *
 * Every check of an active factor draws on one attempt budget, shared by the sign-in code
 * step and the REST routes. The budget and the single use of each code are updated by
 * compare-and-swap, so concurrent requests cannot get around either. Whoever knows the
 * password can spend the budget and keep the owner locked out; activation is not counted.
 */
class TwoFactorService {

	public const META_SECRET           = DURABL_PREFIX . '2fa_secret';
	public const META_PENDING_SECRET   = DURABL_PREFIX . '2fa_pending_secret';
	public const META_RECOVERY         = DURABL_PREFIX . '2fa_recovery_codes';
	public const META_LAST_STEP        = DURABL_PREFIX . '2fa_last_step';
	public const META_ENABLED_AT       = DURABL_PREFIX . '2fa_enabled_at';
	public const META_ATTEMPTS         = DURABL_PREFIX . '2fa_attempts';
	public const META_METHOD           = DURABL_PREFIX . '2fa_method';
	public const META_PENDING_METHOD   = DURABL_PREFIX . '2fa_pending_method';
	public const META_PENDING_UNTIL    = DURABL_PREFIX . '2fa_pending_until';
	public const META_PENDING_EMAIL    = DURABL_PREFIX . '2fa_pending_email';
	public const META_EMAIL            = DURABL_PREFIX . '2fa_email';
	public const META_FAILURES         = DURABL_PREFIX . '2fa_failures';
	public const META_FAILURE_ATTEMPTS = DURABL_PREFIX . '2fa_failure_attempts';

	public const METHOD_TOTP  = 'totp';
	public const METHOD_EMAIL = 'email';
	public const METHODS      = array( self::METHOD_TOTP, self::METHOD_EMAIL );

	/**
	 * Fired with the user, the previous address and the new one once an email factor has
	 * moved to the account's new address.
	 */
	public const ADDRESS_UPDATED_HOOK = DURABL_PREFIX . '2fa_address_updated';

	/**
	 * Fired with the account id and the code's purpose (`EmailCode::PURPOSE_*`) once, by the wrong code
	 * that used up the attempt budget: from there every check is refused until the window ends. Not
	 * fired again for the refusals after it.
	 */
	public const LOCKED_HOOK = DURABL_PREFIX . '2fa_locked';

	public const ERROR_INVALID_CODE = 'two_factor_invalid_code';
	public const ERROR_LOCKED       = 'two_factor_locked';

	public const RECOVERY_CODE_COUNT  = 10;
	public const RECOVERY_CODE_LENGTH = 10;

	/**
	 * Letters and digits without look-alikes (0/o, 1/l/i): about 49 bits per code.
	 */
	private const RECOVERY_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

	/**
	 * Checks allowed per window. The first window lasts FAILURE_WINDOW seconds; each
	 * window that ends exhausted doubles the next, up to MAX_WINDOW, and each window that
	 * ends with no failure halves it again. A correct code resets the count, not the length.
	 */
	public const MAX_FAILURES   = 5;
	public const FAILURE_WINDOW = 900;
	public const MAX_WINDOW     = DAY_IN_SECONDS;

	/**
	 * Seconds an unfinished setup stays completable. An abandoned switch of method must
	 * not wait indefinitely for whoever gets hold of the session next.
	 */
	public const PENDING_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * The keys of a setup in progress.
	 */
	private const PENDING_KEYS = array(
		self::META_PENDING_SECRET,
		self::META_PENDING_METHOD,
		self::META_PENDING_UNTIL,
		self::META_PENDING_EMAIL,
	);

	/**
	 * The level at which the window length reaches MAX_WINDOW.
	 */
	private const MAX_LEVEL = 7;

	/**
	 * Compare-and-swap attempts before a contended check is refused.
	 */
	private const SWAP_TRIES = 5;

	/** @var UserMetaSwap */
	private $meta;

	/** @var EmailCode */
	private $email;

	/** @var PasskeyRepository */
	private $passkeys;

	public function __construct( UserMetaSwap $meta, EmailCode $email, PasskeyRepository $passkeys ) {
		$this->meta     = $meta;
		$this->email    = $email;
		$this->passkeys = $passkeys;
	}

	public function is_enabled( int $user_id ): bool {
		return null !== $this->active_method( $user_id );
	}

	/**
	 * The active factor's method, or null when 2FA is off. A secret with no recorded
	 * method is TOTP.
	 */
	public function active_method( int $user_id ): ?string {
		if ( self::METHOD_EMAIL === get_user_meta( $user_id, self::META_METHOD, true ) ) {
			return self::METHOD_EMAIL;
		}

		return '' !== (string) get_user_meta( $user_id, self::META_SECRET, true ) ? self::METHOD_TOTP : null;
	}

	/**
	 * When the active factor was turned on; null while 2FA is off.
	 */
	public function enabled_at( int $user_id ): ?int {
		$enabled_at = (int) get_user_meta( $user_id, self::META_ENABLED_AT, true );

		return $this->is_enabled( $user_id ) && $enabled_at > 0 ? $enabled_at : null;
	}

	/**
	 * Where an active email factor sends its codes; '' when the account has none.
	 */
	public function email_factor_address( int $user_id ): string {
		return self::METHOD_EMAIL === $this->active_method( $user_id ) ? $this->bound_email( $user_id ) : '';
	}

	/**
	 * Whether the account's email has moved away from the address its email factor sends
	 * codes to. Read from the two values themselves, so a change made by any path counts —
	 * a plugin, WP-CLI or a direct database write as much as the profile screen.
	 */
	public function address_mismatch( \WP_User $user ): bool {
		$bound = $this->email_factor_address( $user->ID );
		$now   = (string) $user->user_email;

		return '' !== $bound && (bool) is_email( $now ) && 0 !== strcasecmp( $bound, $now );
	}

	/**
	 * The My 2FA tab's state, for the account's own screen: `email` is where codes go (or
	 * would go), `account_email` the account's own address while it differs from that.
	 *
	 * `enabled` is the account's own factor and `feature_enabled` the installation's
	 * switch; they are reported apart because they disagree in the case that matters —
	 * a factor on file that the login form is currently not asking for. Collapsing them
	 * would make the tab offer a setup to an account that already has one.
	 *
	 * `policy` is what this account's roles make of the method ({@see MethodPolicy}) and
	 * `requirement` what it owes across both methods ({@see MethodRequirement::describe()});
	 * the passkey count behind the latter is only queried when a role requires passkeys.
	 *
	 * @return array{enabled: bool, feature_enabled: bool, method: string|null, email: string, email_mismatch: bool, account_email: string, enabled_at: int|null, recovery_codes_remaining: int, recovery_codes_total: int, user_login: string, display_name: string, issuer: string, policy: string, requirement: array{owed: bool, deadline: int|null, locks_out: bool, methods: string[]}}
	 */
	public function status( \WP_User $user ): array {
		$method   = $this->active_method( $user->ID );
		$enabled  = null !== $method;
		$mismatch = $this->address_mismatch( $user );

		return array(
			'enabled'                  => $enabled,
			'feature_enabled'          => TwoFactorPolicy::two_factor_enabled(),
			'method'                   => $method,
			'email'                    => self::METHOD_EMAIL === $method ? $this->bound_email( $user->ID ) : (string) $user->user_email,
			'email_mismatch'           => $mismatch,
			'account_email'            => $mismatch ? (string) $user->user_email : '',
			'enabled_at'               => $this->enabled_at( $user->ID ),
			'recovery_codes_remaining' => $enabled ? count( $this->recovery_hashes( $user->ID ) ) : 0,
			'recovery_codes_total'     => self::RECOVERY_CODE_COUNT,
			'user_login'               => $user->user_login,
			'display_name'             => $user->display_name,
			'issuer'                   => self::issuer(),
			'policy'                   => MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, $user ),
			'requirement'              => MethodRequirement::for_user(
				$user,
				function () use ( $user ): bool {
					return $this->passkeys->count_for_user( $user->ID ) > 0;
				},
				$enabled
			)->describe(),
		);
	}

	/**
	 * A short, stable fingerprint of the account's **current** factor, `''` when it has
	 * none.
	 *
	 * Exists so a remembered device can be revoked by re-enrolment without storing
	 * anything: the stored secret is resealed on every activation and the method row is
	 * rewritten on every switch, so hashing the two gives a value that is constant while
	 * the factor is and different the moment it is replaced.
	 *
	 * The sealed secret never leaves this class — only its hash does — and the hash is
	 * truncated, because what the caller needs is a change detector and not a second
	 * copy of the credential.
	 *
	 * An email factor has no secret (`activate()` deletes it), so the method and address
	 * alone would be identical after a disable and re-enable. Its activation time is
	 * folded in for that case, which `forget()` clears and every activation rewrites.
	 */
	public static function factor_fingerprint( int $user_id ): string {
		$method = (string) get_user_meta( $user_id, self::META_METHOD, true );
		$secret = (string) get_user_meta( $user_id, self::META_SECRET, true );
		$email  = (string) get_user_meta( $user_id, self::META_EMAIL, true );

		if ( '' === $method && '' === $secret ) {
			return '';
		}

		$since = '' === $secret ? (string) get_user_meta( $user_id, self::META_ENABLED_AT, true ) : '';

		return substr( hash( 'sha256', $method . '|' . $secret . '|' . $email . ( '' === $since ? '' : '|' . $since ) ), 0, 32 );
	}

	/**
	 * Starts setting up `$method`, replacing any earlier unfinished setup: mints a pending
	 * TOTP secret, or emails a code. With 2FA already on this switches the method, and
	 * `$code` must be a valid code of the current factor. Email to email moves the factor
	 * to the account's current address, and is refused while that is where codes go, or
	 * once it is no longer `$expected_email` — the address the owner was shown and agreed
	 * to, which a stolen session could otherwise swap between that screen and this request.
	 *
	 * @return array{method: string, secret: string, otpauth_uri: string, issuer: string, account: string}|array{method: string, email: string, resend_in: int}|\WP_Error
	 */
	public function begin_setup(
		\WP_User $user,
		string $method = self::METHOD_TOTP,
		string $code = '',
		string $expected_email = '',
		bool $enforce_role_policy = true
	) {
		if ( ! TwoFactorPolicy::two_factor_enabled() ) {
			return self::feature_disabled();
		}

		// A role the policy closes may not *start* a factor. An account that already has
		// one keeps it, and is still asked for it at sign-in: the policy withdraws an
		// offer, and taking a factor away from someone using it would be a downgrade
		// nobody asked for — `disable()` is theirs to call when they want it gone.
		//
		// **The sign-in gate passes false, and only it**: there the account is already
		// being refused entry until it holds a second factor, so a role policy that
		// closes the one method the login page can enrol would be a door with no key.
		// The policy decides what the settings screens offer; the gate's job is to
		// strand nobody.
		if ( $enforce_role_policy
			&& MethodPolicy::DISABLED === MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, $user ) ) {
			return self::role_not_allowed();
		}

		if ( ! in_array( $method, self::METHODS, true ) ) {
			return ApiError::validation(
				'two_factor_unknown_method',
				__( 'Choose an authenticator app or email.', 'durabl' )
			);
		}

		if ( $this->is_enabled( $user->ID ) ) {
			if ( '' === $code ) {
				return self::already_enabled();
			}

			// Checked before the code, which would otherwise be spent on a refusal.
			$moving = self::METHOD_EMAIL === $method && self::METHOD_EMAIL === $this->active_method( $user->ID );
			if ( $moving && ! $this->address_mismatch( $user ) ) {
				return ApiError::precondition(
					'two_factor_email_unchanged',
					__( 'Your verification codes already go to your account’s email address', 'durabl' )
				);
			}
			if ( $moving && 0 !== strcasecmp( $expected_email, (string) $user->user_email ) ) {
				return ApiError::precondition(
					'two_factor_email_moved',
					__( 'Your account’s email address has changed since this page was loaded. Check the new address and try again.', 'durabl' )
				);
			}

			$verified = $this->verify_active( $user->ID, $code, $moving ? EmailCode::PURPOSE_ADDRESS : EmailCode::PURPOSE_SWITCH );
			if ( true !== $verified ) {
				return $verified;
			}
		}

		if ( self::METHOD_EMAIL === $method ) {
			return $this->begin_email_setup( $user );
		}

		$secret = Totp::generate_secret();
		update_user_meta( $user->ID, self::META_PENDING_SECRET, SecretBox::seal( $secret ) );
		delete_user_meta( $user->ID, self::META_PENDING_EMAIL );
		$this->mark_pending( $user->ID, self::METHOD_TOTP );

		$issuer = self::issuer();

		return array(
			'method'      => self::METHOD_TOTP,
			'secret'      => $secret,
			'otpauth_uri' => Totp::provisioning_uri( $secret, $issuer, $user->user_login ),
			'issuer'      => $issuer,
			'account'     => $user->user_login,
		);
	}

	/**
	 * Records email as the pending method, bound to the account's address as it is now,
	 * and sends the code that proves it.
	 *
	 * @return array{method: string, email: string, resend_in: int}|\WP_Error
	 */
	private function begin_email_setup( \WP_User $user ) {
		$address  = (string) $user->user_email;
		$previous = (string) get_user_meta( $user->ID, self::META_PENDING_EMAIL, true );

		delete_user_meta( $user->ID, self::META_PENDING_SECRET );
		update_user_meta( $user->ID, self::META_PENDING_EMAIL, $address );
		$this->mark_pending( $user->ID, self::METHOD_EMAIL );

		// Going back and forth between the screens must not send a code each time — unless
		// the address changed, since the waiting code went somewhere else.
		$resend_in = $this->email->resend_in( $user->ID, EmailCode::PURPOSE_SETUP );
		if ( 0 === $resend_in || ! $this->email->pending( $user->ID, EmailCode::PURPOSE_SETUP ) || 0 !== strcasecmp( $previous, $address ) ) {
			$resend_in = $this->email->send( $user, $address, EmailCode::PURPOSE_SETUP );
			if ( is_wp_error( $resend_in ) ) {
				return $resend_in;
			}
		}

		return array(
			'method'    => self::METHOD_EMAIL,
			'email'     => $address,
			'resend_in' => $resend_in,
		);
	}

	private function mark_pending( int $user_id, string $method ): void {
		update_user_meta( $user_id, self::META_PENDING_METHOD, $method );
		update_user_meta( $user_id, self::META_PENDING_UNTIL, time() + self::PENDING_TTL );
	}

	/**
	 * The address the active email factor was set up with; '' when there is none.
	 */
	private function bound_email( int $user_id ): string {
		return (string) get_user_meta( $user_id, self::META_EMAIL, true );
	}

	/**
	 * Emails a code for `$purpose`: to the address of the email setup in progress, or to
	 * the bound address of an active email factor for any other action.
	 *
	 * @param string $purpose one of the EmailCode::PURPOSE_* constants
	 * @return array{email: string, resend_in: int}|\WP_Error
	 */
	public function send_email_code( \WP_User $user, string $purpose ) {
		// While the feature is off the only actions left are leaving and adding a passkey —
		// the factor stays on file and a passkey added then would stand in for it the day
		// the switch is turned back on, so its proof is asked for either way. A setup or a
		// switch would be mailed for a route that refuses it anyway.
		if (
			EmailCode::PURPOSE_DISABLE !== $purpose
			&& EmailCode::PURPOSE_PASSKEY !== $purpose
			&& ! TwoFactorPolicy::two_factor_enabled()
		) {
			return self::feature_disabled();
		}

		if ( EmailCode::PURPOSE_SETUP === $purpose ) {
			if ( self::METHOD_EMAIL !== $this->pending_method( $user->ID ) ) {
				return self::setup_missing();
			}

			$address = (string) get_user_meta( $user->ID, self::META_PENDING_EMAIL, true );
		} else {
			if ( self::METHOD_EMAIL !== $this->active_method( $user->ID ) ) {
				return ApiError::precondition(
					'two_factor_email_not_used',
					__( 'This account does not use email for two-factor authentication', 'durabl' )
				);
			}

			$address = $this->bound_email( $user->ID );
		}

		$resend_in = $this->email->send( $user, $address, $purpose );
		if ( is_wp_error( $resend_in ) ) {
			return $resend_in;
		}

		return array(
			'email'     => $address,
			'resend_in' => $resend_in,
		);
	}

	/**
	 * Makes the pending method active once a code proves it. Issues backup codes when 2FA
	 * was off; a switch of method keeps the existing ones.
	 *
	 * @return array{recovery_codes?: string[]}|\WP_Error
	 */
	public function activate( \WP_User $user, string $code ) {
		// A setup started before the switch was turned off must not finish into a factor
		// no sign-in would ask for.
		if ( ! TwoFactorPolicy::two_factor_enabled() ) {
			return self::feature_disabled();
		}

		$was_enabled = $this->is_enabled( $user->ID );
		$pending     = $this->pending_method( $user->ID );

		if ( null === $pending ) {
			// A setup that ran out of time says so, rather than "already enabled".
			$expired = '' !== (string) get_user_meta( $user->ID, self::META_PENDING_METHOD, true );

			return $was_enabled && ! $expired ? self::already_enabled() : self::setup_missing();
		}

		$previous = $this->email_factor_address( $user->ID );

		if ( self::METHOD_EMAIL === $pending ) {
			$address = (string) get_user_meta( $user->ID, self::META_PENDING_EMAIL, true );
			if ( '' === $address || ! $this->email->consume( $user->ID, self::normalize_code( $code ), $address, EmailCode::PURPOSE_SETUP ) ) {
				return self::invalid_code();
			}

			update_user_meta( $user->ID, self::META_EMAIL, $address );
			update_user_meta( $user->ID, self::META_METHOD, self::METHOD_EMAIL );
			delete_user_meta( $user->ID, self::META_SECRET );
			delete_user_meta( $user->ID, self::META_LAST_STEP );
		} else {
			$sealed = (string) $this->meta->read( $user->ID, self::META_PENDING_SECRET );
			$secret = '' === $sealed ? null : SecretBox::open( $sealed );
			if ( null === $secret || '' === $secret ) {
				return self::setup_missing();
			}

			$step = Totp::match_step( $secret, self::normalize_code( $code ) );
			if ( null === $step ) {
				return self::invalid_code();
			}

			// Claimed by compare-and-swap, as the emailed code is consumed: of a parallel
			// pair only one activates and issues backup codes.
			if ( ! $this->meta->swap( $user->ID, self::META_PENDING_SECRET, $sealed, '' ) ) {
				return self::setup_missing();
			}

			update_user_meta( $user->ID, self::META_SECRET, $sealed );
			update_user_meta( $user->ID, self::META_LAST_STEP, $step );
			update_user_meta( $user->ID, self::META_METHOD, self::METHOD_TOTP );
			delete_user_meta( $user->ID, self::META_EMAIL );
			delete_user_meta( $user->ID, EmailCode::META );
			delete_user_meta( $user->ID, EmailCode::META_NEW_ADDRESS );
		}

		update_user_meta( $user->ID, self::META_ENABLED_AT, time() );
		foreach ( self::PENDING_KEYS as $key ) {
			delete_user_meta( $user->ID, $key );
		}

		$current = $this->email_factor_address( $user->ID );
		if ( '' !== $previous && '' !== $current && 0 !== strcasecmp( $previous, $current ) ) {
			do_action( self::ADDRESS_UPDATED_HOOK, $user, $previous, $current ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		do_action( AuthEvents::HOOK, $was_enabled ? AuthEvents::TWO_FACTOR_CHANGED : AuthEvents::TWO_FACTOR_ENABLED, $user, array( 'method' => $pending ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return $was_enabled ? array() : array( 'recovery_codes' => $this->issue_recovery_codes( $user->ID ) );
	}

	/**
	 * The method a setup in progress is for, or null — also once PENDING_TTL has passed.
	 * A pending secret with no recorded method is TOTP.
	 */
	private function pending_method( int $user_id ): ?string {
		$until = (int) get_user_meta( $user_id, self::META_PENDING_UNTIL, true );
		if ( $until > 0 && $until < time() ) {
			return null;
		}

		$method = (string) get_user_meta( $user_id, self::META_PENDING_METHOD, true );
		if ( in_array( $method, self::METHODS, true ) ) {
			return $method;
		}

		return '' !== (string) get_user_meta( $user_id, self::META_PENDING_SECRET, true ) ? self::METHOD_TOTP : null;
	}

	/**
	 * Turns 2FA off; requires a valid code.
	 *
	 * **Deliberately not gated on {@see TwoFactorPolicy::two_factor_enabled()}**, the way
	 * removing a passkey is not: it is the one action whose purpose is to leave, and
	 * closing it while the feature is off would leave an account holding a factor it
	 * cannot clear from any screen. The code is still required — the factor is still on
	 * file, and the switch is the network administrator's decision, not proof of identity.
	 *
	 * @return true|\WP_Error
	 */
	public function disable( \WP_User $user, string $code ) {
		$verified = $this->verify_active( $user->ID, $code, EmailCode::PURPOSE_DISABLE );
		if ( true !== $verified ) {
			return $verified;
		}

		$this->forget( $user->ID );
		do_action( AuthEvents::HOOK, AuthEvents::TWO_FACTOR_DISABLED, $user, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return true;
	}

	/**
	 * Replaces every backup code; requires a valid code.
	 *
	 * @return array{recovery_codes: string[]}|\WP_Error
	 */
	public function regenerate_recovery_codes( \WP_User $user, string $code ) {
		if ( ! TwoFactorPolicy::two_factor_enabled() ) {
			return self::feature_disabled();
		}

		$verified = $this->verify_active( $user->ID, $code, EmailCode::PURPOSE_RECOVERY_CODES );
		if ( true !== $verified ) {
			return $verified;
		}

		$codes = $this->issue_recovery_codes( $user->ID );
		do_action( AuthEvents::HOOK, AuthEvents::RECOVERY_CODES_REGENERATED, $user, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return array( 'recovery_codes' => $codes );
	}

	/**
	 * Checks a code of the active factor — from the authenticator app or the email — or a
	 * backup code, counted against the user's attempt budget.
	 *
	 * @param string $purpose the action the code authorises (EmailCode::PURPOSE_*); an
	 *                        emailed code is accepted only for the one it was sent for
	 * @return true|\WP_Error
	 */
	public function verify_active( int $user_id, string $code, string $purpose ) {
		if ( ! $this->is_enabled( $user_id ) ) {
			return ApiError::precondition(
				'two_factor_not_enabled',
				__( 'Two-factor authentication is not enabled for this account', 'durabl' )
			);
		}

		// Counted before the code is checked, so each check of a parallel burst has its
		// own place in the budget.
		$attempt = $this->reserve_attempt( $user_id );
		if ( null === $attempt ) {
			return self::busy();
		}

		if ( $attempt > self::MAX_FAILURES ) {
			return self::locked_out();
		}

		$digits = self::normalize_code( $code );
		if ( 1 !== preg_match( '/^\d{' . Totp::DIGITS . '}$/', $digits ) ) {
			$accepted = $this->consume_recovery_code( $user_id, $code );
		} elseif ( self::METHOD_EMAIL === $this->active_method( $user_id ) ) {
			$accepted = $this->email->consume( $user_id, $digits, $this->bound_email( $user_id ), $purpose );
		} else {
			$accepted = $this->verify_totp( $user_id, $digits );
		}

		// The wrong-code notice is shown at sign-in and speaks of sign-ins only.
		$sign_in = EmailCode::PURPOSE_SIGN_IN === $purpose;

		if ( $accepted ) {
			$this->release_attempts( $user_id );
			if ( $sign_in ) {
				delete_user_meta( $user_id, self::META_FAILURES );
				delete_user_meta( $user_id, self::META_FAILURE_ATTEMPTS );
			}

			return true;
		}

		if ( $sign_in ) {
			$this->record_failure( $user_id );
		}

		if ( $attempt >= self::MAX_FAILURES ) {
			// Only the check that took the last place gets here: the ones past it were refused above.
			do_action( self::LOCKED_HOOK, $user_id, $purpose ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

			return self::locked_out();
		}

		return self::invalid_code();
	}

	/**
	 * Wrong sign-in codes entered since the last sign-in, and when the latest was: what the
	 * owner is told before entering theirs. Informational, so a lost update under a
	 * parallel burst only undercounts.
	 *
	 * @return array{count: int, last: int}
	 */
	public function recent_failures( int $user_id ): array {
		$stored = (string) get_user_meta( $user_id, self::META_FAILURES, true );
		if ( 1 !== preg_match( '/^(\d+):(\d+)$/', $stored, $parts ) ) {
			return array(
				'count' => 0,
				'last'  => 0,
			);
		}

		return array(
			'count' => (int) $parts[1],
			'last'  => (int) $parts[2],
		);
	}

	/**
	 * When the exhausted attempt window ends, or 0 while the account is not paused.
	 */
	public function paused_until( int $user_id ): int {
		$stored = $this->meta->read( $user_id, self::META_ATTEMPTS );
		if ( null === $stored ) {
			return 0;
		}

		list( $since, $count, $level ) = self::decode_budget( $stored );
		$until                         = $since + self::window_length( $level );

		return $count >= self::MAX_FAILURES && $until > time() ? $until : 0;
	}

	/**
	 * The latest wrong sign-in codes, newest first, with their addresses as Anonymize IP
	 * stored them.
	 * Informational like {@see self::recent_failures()}: a lost update under a
	 * parallel burst only undercounts.
	 *
	 * @return array<int, array{at: int, ip: string, country?: string}>
	 */
	public function recent_failure_attempts( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META_FAILURE_ATTEMPTS, true );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$rows = array();
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$at = (int) ( $row['at'] ?? 0 );
			$ip = (string) ( $row['ip'] ?? '' );
			if ( $at <= 0 || '' === $ip ) {
				continue;
			}
			$attempt = array(
				'at' => $at,
				'ip' => $ip,
			);
			$country = strtoupper( trim( (string) ( $row['country'] ?? '' ) ) );
			if ( 1 === preg_match( '/^[A-Z]{2}$/', $country ) ) {
				$attempt['country'] = $country;
			}
			$rows[] = $attempt;
		}

		return array_slice( $rows, 0, self::MAX_FAILURES );
	}

	private function record_failure( int $user_id ): void {
		$now      = time();
		$failures = $this->recent_failures( $user_id );

		update_user_meta( $user_id, self::META_FAILURES, ( $failures['count'] + 1 ) . ':' . $now );

		$ip      = Request::instance()->get_ip();
		$attempt = array(
			'at' => $now,
			'ip' => LoginEventFacts::ip( $ip ),
		);
		$country = strtoupper( GeoIpResolver::country_for( $ip ) );
		if ( 1 === preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$attempt['country'] = $country;
		}
		$attempts = $this->recent_failure_attempts( $user_id );
		array_unshift( $attempts, $attempt );
		update_user_meta( $user_id, self::META_FAILURE_ATTEMPTS, array_slice( $attempts, 0, self::MAX_FAILURES ) );
	}

	/**
	 * Takes the next place in the user's window, opening the next window once the
	 * current one has passed.
	 *
	 * @return int|null the place taken, or null when every swap lost to another request
	 */
	private function reserve_attempt( int $user_id ): ?int {
		$now = time();

		for ( $try = 0; $try < self::SWAP_TRIES; $try++ ) {
			$stored = $this->meta->read( $user_id, self::META_ATTEMPTS );
			if ( null === $stored ) {
				add_user_meta( $user_id, self::META_ATTEMPTS, self::encode_budget( 0, 0, 0 ), true );
				continue;
			}

			list( $since, $count, $level ) = self::decode_budget( $stored );

			if ( $since + self::window_length( $level ) <= $now ) {
				if ( $count >= self::MAX_FAILURES ) {
					$level = min( $level + 1, self::MAX_LEVEL );
				} elseif ( 0 === $count ) {
					$level = max( $level - 1, 0 );
				}
				$since = $now;
				$count = 0;
			}

			if ( $this->meta->swap( $user_id, self::META_ATTEMPTS, $stored, self::encode_budget( $since, $count + 1, $level ) ) ) {
				return $count + 1;
			}
		}

		return null;
	}

	/**
	 * Gives back the place a correct code took, and every earlier one in the window.
	 */
	private function release_attempts( int $user_id ): void {
		for ( $try = 0; $try < self::SWAP_TRIES; $try++ ) {
			$stored = $this->meta->read( $user_id, self::META_ATTEMPTS );
			if ( null === $stored ) {
				return;
			}

			list( $since, $count, $level ) = self::decode_budget( $stored );
			if ( 0 === $count || $this->meta->swap( $user_id, self::META_ATTEMPTS, $stored, self::encode_budget( $since, 0, $level ) ) ) {
				return;
			}
		}
	}

	private static function window_length( int $level ): int {
		return (int) min( self::FAILURE_WINDOW * ( 2 ** $level ), self::MAX_WINDOW );
	}

	private static function encode_budget( int $since, int $count, int $level ): string {
		return $since . ':' . $count . ':' . $level;
	}

	/**
	 * `since:count:level`; anything else reads as a fresh budget.
	 *
	 * @return array{int, int, int}
	 */
	private static function decode_budget( string $stored ): array {
		if ( 1 !== preg_match( '/^(\d+):(\d+):(\d+)$/', $stored, $parts ) ) {
			return array( 0, 0, 0 );
		}

		return array( (int) $parts[1], (int) $parts[2], min( (int) $parts[3], self::MAX_LEVEL ) );
	}

	/**
	 * Deletes all of the user's 2FA meta.
	 */
	public function forget( int $user_id ): void {
		$keys = array_merge( self::PENDING_KEYS, array( self::META_SECRET, self::META_EMAIL, self::META_FAILURES, self::META_FAILURE_ATTEMPTS, self::META_METHOD, self::META_RECOVERY, self::META_LAST_STEP, self::META_ENABLED_AT, self::META_ATTEMPTS, EmailCode::META, EmailCode::META_NEW_ADDRESS ) );

		foreach ( $keys as $key ) {
			delete_user_meta( $user_id, $key );
		}
	}

	private function verify_totp( int $user_id, string $code ): bool {
		$secret = SecretBox::open( (string) get_user_meta( $user_id, self::META_SECRET, true ) );
		$last   = $this->meta->read( $user_id, self::META_LAST_STEP );
		if ( null === $secret || '' === $secret || null === $last ) {
			return false;
		}

		// Each time step is accepted once, so an observed code cannot be replayed.
		$step = Totp::match_step( $secret, $code, (int) $last );

		return null !== $step && $this->meta->swap( $user_id, self::META_LAST_STEP, $last, (string) $step );
	}

	private function consume_recovery_code( int $user_id, string $code ): bool {
		$candidate = self::normalize_recovery( $code );
		$stored    = $this->meta->read( $user_id, self::META_RECOVERY );
		if ( self::RECOVERY_CODE_LENGTH !== strlen( $candidate ) || null === $stored ) {
			return false;
		}

		$hash   = self::hash_recovery( $candidate );
		$hashes = self::hash_list( maybe_unserialize( $stored ) );

		foreach ( $hashes as $index => $known ) {
			if ( hash_equals( $known, $hash ) ) {
				unset( $hashes[ $index ] );

				return $this->meta->swap( $user_id, self::META_RECOVERY, $stored, (string) maybe_serialize( array_values( $hashes ) ) );
			}
		}

		return false;
	}

	/**
	 * Stores the hashes of a fresh set and returns the only plaintext copy.
	 *
	 * @return string[]
	 */
	private function issue_recovery_codes( int $user_id ): array {
		$max    = strlen( self::RECOVERY_ALPHABET ) - 1;
		$hashes = array();
		$issued = 0;

		while ( $issued < self::RECOVERY_CODE_COUNT ) {
			$code = '';
			for ( $i = 0; $i < self::RECOVERY_CODE_LENGTH; $i++ ) {
				$code .= self::RECOVERY_ALPHABET[ random_int( 0, $max ) ];
			}

			if ( ! isset( $hashes[ $code ] ) ) {
				$hashes[ $code ] = self::hash_recovery( $code );
				++$issued;
			}
		}

		update_user_meta( $user_id, self::META_RECOVERY, array_values( $hashes ) );

		// Keys that are all digits come back as ints from array_keys().
		return array_map( 'strval', array_keys( $hashes ) );
	}

	/**
	 * The unused backup codes' hashes.
	 *
	 * @return string[]
	 */
	private function recovery_hashes( int $user_id ): array {
		return self::hash_list( get_user_meta( $user_id, self::META_RECOVERY, true ) );
	}

	/**
	 * The hash strings in a stored backup-code list.
	 *
	 * @param mixed $stored
	 * @return string[]
	 */
	private static function hash_list( $stored ): array {
		return is_array( $stored ) ? array_values( array_filter( $stored, 'is_string' ) ) : array();
	}

	private static function invalid_code(): \WP_Error {
		return ApiError::validation(
			self::ERROR_INVALID_CODE,
			__( 'The code you entered is incorrect. Please try again.', 'durabl' )
		);
	}

	private static function role_not_allowed(): \WP_Error {
		return ApiError::precondition(
			'two_factor_role_not_allowed',
			__( 'Two-factor authentication is not available for your role on this site', 'durabl' )
		);
	}

	private static function feature_disabled(): \WP_Error {
		return ApiError::precondition(
			'two_factor_disabled',
			__( 'Two-factor authentication is turned off for this site', 'durabl' )
		);
	}

	private static function already_enabled(): \WP_Error {
		return ApiError::precondition(
			'two_factor_already_enabled',
			__( 'Two-factor authentication is already enabled for this account', 'durabl' )
		);
	}

	private static function setup_missing(): \WP_Error {
		return ApiError::precondition(
			'two_factor_setup_missing',
			__( 'The setup has expired. Start the two-factor setup again.', 'durabl' )
		);
	}

	private static function locked_out(): \WP_Error {
		return ApiError::rate_limited(
			self::ERROR_LOCKED,
			__( 'Too many incorrect codes. Try again later.', 'durabl' )
		);
	}

	private static function busy(): \WP_Error {
		return ApiError::rate_limited(
			'two_factor_busy',
			__( 'The code could not be checked right now. Please try again.', 'durabl' )
		);
	}

	/**
	 * Unsalted: ~49 random bits rule out a preimage search, and a `wp-config.php` salt
	 * would void the codes on a salt rotation, when they are most needed.
	 */
	private static function hash_recovery( string $code ): string {
		return hash( 'sha256', 'durabl-2fa-recovery|' . $code );
	}

	private static function normalize_code( string $code ): string {
		return preg_replace( '/\s+/', '', $code ) ?? '';
	}

	private static function normalize_recovery( string $code ): string {
		return strtolower( preg_replace( '/[\s-]+/', '', $code ) ?? '' );
	}

	/**
	 * The name 2FA presents itself under — the authenticator entry's issuer and the code
	 * emails' subject: the network's name on multisite, the site's otherwise.
	 */
	public static function issuer(): string {
		// On single-site `site_name` does not exist and the blog name is the fallback.
		$name = (string) get_site_option( 'site_name', get_bloginfo( 'name' ) );
		$name = trim( wp_specialchars_decode( $name, ENT_QUOTES ) );

		if ( '' === $name ) {
			$name = (string) wp_parse_url( network_home_url(), PHP_URL_HOST );
		}

		// A colon would split the `issuer:account` label in two.
		return str_replace( ':', '', $name );
	}
}
