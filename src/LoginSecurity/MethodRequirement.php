<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\TwoFactor\TwoFactorPolicy;

defined( 'ABSPATH' ) || exit;

/**
 * What one account owes the installation's sign-in policy, and whether it is owed *yet*.
 *
 * The whole decision behind the login gate lives here rather than in the gate, because
 * it is the half that has to be read and tested on its own: a gate that refuses a
 * sign-in it should have let through is a lockout, and a lockout is not something to
 * discover from a bug report.
 *
 * **Two rules carry the safety of the feature.**
 *
 * The first is {@see self::enforceable()}: the gate never refuses a sign-in it cannot
 * offer a way out of. If the installation's 2FA switch is off there is nothing the login
 * page can enrol, so a role that requires a passkey — registrable only from a session the
 * person does not have — simply is not enforced. A demand nobody can satisfy is a locked
 * door, not a policy.
 *
 * The second is that **a passkey stands in for a required second factor only where it
 * leaves no password sign-in behind it**. Where a role requires passkeys alone, a passkey
 * meets the demand. Where it requires both, a passkey meets it only while the account's
 * password sign-in is off ({@see PasskeyPolicy::password_auth_enabled()} false): a passkey
 * sign-in stands in for the code step ({@see \Durabl\Plugin\TwoFactor\LoginChallenge}
 * yields to a verified {@see PasskeySession} run), but an account that registers a passkey
 * and keeps its password still signs in with that password, and the requirement is about
 * what the password sign-in is followed by — counting the passkey there would let a
 * breached password through with no second step. Such an account owes the second factor
 * until it turns password sign-in off. Where a role requires only two-factor
 * authentication a passkey does not satisfy it at all.
 */
final class MethodRequirement {

	/**
	 * When this account was first found to owe a method — the start of its grace period.
	 *
	 * Per account rather than per policy, and minted at the first sign-in that sees the
	 * debt: an account that has never signed in has not been told and is not at risk,
	 * while a network-wide stamp would spend an absent person's grace in their absence.
	 * Cleared once nothing is owed, so a *new* requirement starts a fresh clock instead
	 * of being instantly overdue.
	 */
	public const META_GRACE_STARTED = DURABL_PREFIX . 'login_security_grace_started';

	/**
	 * Days of grace granted to **this account alone**, overriding
	 * {@see GeneralPolicy::grace_days()}.
	 *
	 * Written only by an administrator acting on one person (`Admin\GracePeriodControl`),
	 * which is what makes its presence the answer to "may this grace be revoked": the
	 * automatic period belongs to the policy and is not an administrator's to take back
	 * from one user, while a favour granted by hand is theirs to withdraw. Wordfence
	 * draws the same line.
	 *
	 * Cleared alongside {@see self::META_GRACE_STARTED} once nothing is owed, so a
	 * requirement added later starts on the installation's own figure rather than on an
	 * override somebody granted for a different reason months ago.
	 */
	public const META_GRACE_DAYS = DURABL_PREFIX . 'login_security_grace_days';

	/**
	 * The methods this account's roles require.
	 *
	 * @var string[] {@see EnrollmentStatsProvider} keys.
	 */
	public $methods;

	/** Whether the account satisfies none of them.
	 *
	 * @var bool */
	public $owed;

	/** When the grace period ends, or 0 while it has not started.
	 *
	 * @var int */
	public $grace_ends_at;

	/**
	 * Built through the named constructors below.
	 *
	 * @param string[] $methods
	 */
	private function __construct( array $methods, bool $owed, int $grace_ends_at ) {
		$this->methods       = $methods;
		$this->owed          = $owed;
		$this->grace_ends_at = $grace_ends_at;
	}

	/** Nothing is required of this account. */
	public static function none(): self {
		return new self( array(), false, 0 );
	}

	/**
	 * What `$user` owes, reading the stored policy and the account's own enrolments.
	 *
	 * @param bool|(\Closure(): bool) $has_passkey Whether the account holds a credential. A closure is
	 *                                            only called once the policy says passkeys are
	 *                                            required, so a caller on a hot path can pass the
	 *                                            count as a closure and skip the query when the
	 *                                            answer is `none()` anyway.
	 * @param bool                    $has_2fa    Whether the account holds an active second factor.
	 */
	public static function for_user( \WP_User $user, $has_passkey, bool $has_2fa ): self {
		$methods = array();

		if ( PasskeyPolicy::passkeys_enabled()
			&& MethodPolicy::REQUIRED === MethodPolicy::for_user( PasskeyPolicy::OPTION_ROLES, $user ) ) {
			$methods[] = EnrollmentStatsProvider::PASSKEYS;
		}

		if ( TwoFactorPolicy::two_factor_enabled()
			&& MethodPolicy::REQUIRED === MethodPolicy::for_user( TwoFactorPolicy::OPTION_ROLES, $user ) ) {
			$methods[] = EnrollmentStatsProvider::TWO_FACTOR;
		}

		if ( array() === $methods ) {
			return self::none();
		}

		$wants_passkey = in_array( EnrollmentStatsProvider::PASSKEYS, $methods, true );
		$wants_2fa     = in_array( EnrollmentStatsProvider::TWO_FACTOR, $methods, true );

		if ( $has_passkey instanceof \Closure ) {
			$has_passkey = $wants_passkey && (bool) $has_passkey();
		}

		// Where a second factor is required too, a passkey meets it only for an account
		// that no longer signs in with its password (see the class doc).
		$passkey_meets = $has_passkey && $wants_passkey
			&& ( ! $wants_2fa || ! PasskeyPolicy::password_auth_enabled( $user, true ) );

		$held = $passkey_meets || ( $has_2fa && $wants_2fa );

		if ( $held ) {
			return new self( $methods, false, 0 );
		}

		return new self( $methods, true, self::grace_ends_at( $user ) );
	}

	/**
	 * Whether the login gate may act on this.
	 *
	 * Only once the grace period has started *and* run out, and only while **the gate can
	 * satisfy the demand it is enforcing** — which means two-factor authentication has to
	 * be one of the methods the role requires.
	 *
	 * A passkey requirement is therefore not enforced here at all, and that is the point
	 * rather than a gap. A passkey can only be registered from a session the person does
	 * not have, so the login page can enrol nothing but a second factor; holding someone
	 * there and taking a second factor as payment would quietly swap an operator's
	 * explicit choice of a phishing-resistant method for an emailed code — and then let
	 * them through for good, because the next sign-in short-circuits on the factor they
	 * now hold. Refusing to enforce what cannot be enrolled keeps both halves honest: the
	 * demand stays owed, and the reminder email, the admin notice and the Users column go
	 * on reporting it.
	 */
	public function enforceable(): bool {
		return $this->owed
			&& in_array( EnrollmentStatsProvider::TWO_FACTOR, $this->methods, true )
			&& $this->grace_ends_at > 0
			&& time() >= $this->grace_ends_at;
	}

	/**
	 * The deadline a reader is given: the end of a grace period that is still running,
	 * or null where there is no date to plan around — nothing owed, a clock that never
	 * started, or a period already over (enforced or not).
	 *
	 * `Admin\MethodRequirementNotice` and the self-service payloads ({@see self::describe()})
	 * both read it, so the two never name different dates.
	 */
	public function announced_deadline(): ?int {
		return $this->owed && $this->grace_ends_at > 0 && time() < $this->grace_ends_at
			? $this->grace_ends_at
			: null;
	}

	/**
	 * The account's standing as the self-service screens report it.
	 *
	 * `locks_out` is {@see self::enforceable()} — the same test that decides whether the
	 * admin notice speaks of losing access — and `deadline` is
	 * {@see self::announced_deadline()}, an absolute Unix timestamp. `deadline_text` is
	 * that moment as {@see self::format_deadline()} words it, so a screen quotes the date
	 * the admin notice prints instead of formatting it in the browser's own zone.
	 *
	 * @return array{owed: bool, deadline: int|null, deadline_text: string|null, locks_out: bool, methods: string[]}
	 */
	public function describe(): array {
		$deadline = $this->announced_deadline();

		return array(
			'owed'          => $this->owed,
			'deadline'      => $deadline,
			'deadline_text' => null === $deadline ? null : self::format_deadline( $deadline ),
			'locks_out'     => $this->enforceable(),
			'methods'       => $this->methods,
		);
	}

	/** A deadline in the site's own date and time format and time zone. */
	public static function format_deadline( int $timestamp ): string {
		return (string) Time::date(
			get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
			$timestamp
		);
	}

	/** Whole days left, 0 once the period is over or never started. */
	public function days_left(): int {
		if ( $this->grace_ends_at <= 0 ) {
			return 0;
		}

		return (int) max( 0, ceil( ( $this->grace_ends_at - time() ) / DAY_IN_SECONDS ) );
	}

	/**
	 * Start the clock if it is not running, and stop it once nothing is owed.
	 *
	 * Called from the sign-in path, which is the only moment the account is present to
	 * be told: the login screen, and the session gate for a session another plugin or
	 * the passkey ceremony created. Writing it anywhere else — a cron sweep, the
	 * settings save — would spend the grace of people who were not there to hear about
	 * it. {@see self::grant()} is the one other writer, and it is an administrator's
	 * explicit act.
	 */
	public function stamp( \WP_User $user ): void {
		if ( ! $this->owed ) {
			// Only when there is something to clear. `delete_user_meta()` runs a SELECT
			// even for a key that is not there, and this is on the path of every sign-in
			// by every account without a factor — including on installations that
			// require nothing of anyone, which is most of them. The two reads below are
			// already in the user-meta cache `get_userdata()` primed.
			if ( self::started_at( $user ) > 0 ) {
				delete_user_meta( $user->ID, self::META_GRACE_STARTED );
			}

			if ( null !== self::granted_days( $user->ID ) ) {
				delete_user_meta( $user->ID, self::META_GRACE_DAYS );
			}

			return;
		}

		if ( self::started_at( $user ) > 0 ) {
			return;
		}

		$started             = time();
		$this->grace_ends_at = $started + self::grace_days_for( $user->ID ) * DAY_IN_SECONDS;

		update_user_meta( $user->ID, self::META_GRACE_STARTED, $started );
	}

	/**
	 * Start this account's clock again for `$days`, whatever it was before.
	 *
	 * The way back in for someone whose authenticator is gone: they sign in with the
	 * password, the requirement holds off for `$days`, and they set a new factor up.
	 * Deliberately **not** a way to remove the factor — that would be an administrator
	 * switching off someone else's second factor, which is the thing the second factor
	 * exists to make impossible.
	 */
	public static function grant( \WP_User $user, int $days ): void {
		$days = max( 0, min( GeneralPolicy::MAX_GRACE_DAYS, $days ) );

		update_user_meta( $user->ID, self::META_GRACE_DAYS, $days );
		update_user_meta( $user->ID, self::META_GRACE_STARTED, time() );
	}

	/**
	 * Take a granted grace period back, leaving the requirement due now.
	 *
	 * Stored as **zero days rather than by deleting the override**: the clock stays where
	 * it was, so the account reads as overdue immediately, and zero is a figure
	 * {@see GeneralPolicy} already treats as a real answer ("required from now"). Deleting
	 * it instead would hand the account the installation's default period back, which is
	 * the opposite of what the button says.
	 */
	public static function revoke( \WP_User $user ): void {
		update_user_meta( $user->ID, self::META_GRACE_DAYS, 0 );
	}

	/**
	 * Whether there is a granted grace period to take back.
	 *
	 * Only one an administrator granted, and only while it still grants something — see
	 * {@see self::META_GRACE_DAYS}.
	 */
	public static function revokable( int $user_id ): bool {
		return self::granted_days( $user_id ) > 0;
	}

	/** Days this account gets, its own override or the installation's figure. */
	public static function grace_days_for( int $user_id ): int {
		$granted = self::granted_days( $user_id );

		return null === $granted ? GeneralPolicy::grace_days() : $granted;
	}

	/** The stored override, or null when the account has none. */
	private static function granted_days( int $user_id ): ?int {
		$stored = get_user_meta( $user_id, self::META_GRACE_DAYS, true );

		return '' === $stored || null === $stored ? null : (int) $stored;
	}

	/**
	 * Whether this account's clock has ever been started — one meta read, and the cheap
	 * first question for anything on a hot path.
	 *
	 * Only the sign-in path ({@see self::stamp()}, from the login screen and from the
	 * session gate) and {@see self::grant()} write the stamp, so a `false` here is the
	 * whole answer: the clock has never started, and nothing may be enforced against
	 * the account.
	 */
	public static function grace_started( int $user_id ): bool {
		return (int) get_user_meta( $user_id, self::META_GRACE_STARTED, true ) > 0;
	}

	private static function grace_ends_at( \WP_User $user ): int {
		$started = self::started_at( $user );

		return $started > 0 ? $started + self::grace_days_for( $user->ID ) * DAY_IN_SECONDS : 0;
	}

	private static function started_at( \WP_User $user ): int {
		return (int) get_user_meta( $user->ID, self::META_GRACE_STARTED, true );
	}
}
