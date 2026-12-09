<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\ActionLog\AuthEvents;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\QuickActions\PasswordResetGate;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Service\CompromisedPasswordService;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * "Check passwords at sign-in" (Login Security → Settings, Brute Force Protection card):
 * after WordPress has accepted a password, it is looked up in the known data breaches
 * ({@see CompromisedPasswordService}, only a five-character SHA-1 prefix leaves the site),
 * for administrators only or for every account that can publish posts
 * ({@see LoginHardening::checking_compromised_on_login()}).
 *
 * A breached password marks the account for a reset ({@see PasswordResetGate::require_for()},
 * reason {@see PasswordResetGate::REASON_COMPROMISED}) and records one audit event; the gate,
 * later on the same filter, then refuses the sign-in and emails the reset link. A clean
 * answer is remembered per account, bound to the password hash it was given for, for
 * {@see self::RECHECK_INTERVAL}: a changed or rehashed password no longer matches and is
 * checked at its next sign-in.
 *
 * `authenticate` at {@see self::PRIORITY}: after core's password check (20) and reCAPTCHA
 * (90), so a refused attempt never reaches the lookup, and before the reset gate (100), so
 * the gate sees the mark in the same request. Only a `WP_User` with a password reaches the
 * lookup, and a passkey run or an application password never does. **Fail-open**: an
 * unknown answer lets the sign-in through, writes one log line and pauses the check for
 * the whole installation ({@see self::PAUSE_TRANSIENT}), so an outage neither slows every
 * sign-in by a timeout nor writes a line per sign-in, and a spent quota is not asked
 * again before it can answer. The plaintext is never stored or logged.
 */
final class CompromisedPasswordSignInGuard {

	public const PRIORITY = 95;

	/** How long a clean answer stands for an unchanged password. */
	public const RECHECK_INTERVAL = 7 * DAY_IN_SECONDS;

	/** `{fp: HMAC of the password hash checked, at: Unix time}` after a clean answer. */
	public const META_CHECKED = DURABL_PREFIX . 'password_breach_checked';

	/** Set while lookups are paused after an unknown answer; network-wide, like the quota. */
	public const PAUSE_TRANSIENT = DURABL_PREFIX . 'breach_sign_in_pause';

	/** The pause while the platform refuses the site's key and the site has no account. */
	public const PAUSE_KEY_REJECTED = HOUR_IN_SECONDS;

	/** The pause after a 429 without `Retry-After`: the panel's daily caps send none. */
	public const PAUSE_RATE_LIMITED = HOUR_IN_SECONDS;

	/** The pause after any other failure: a timeout, a 5xx, an answer that could not be read. */
	public const PAUSE_DEFAULT = 15 * MINUTE_IN_SECONDS;

	/** The bounds a 429's `Retry-After` is held to. */
	private const PAUSE_MIN = MINUTE_IN_SECONDS;
	private const PAUSE_MAX = DAY_IN_SECONDS;

	/** The `WP_Error` code of a sign-in refused because a found breach could not be recorded. */
	public const ERROR_CODE = 'durabl_compromised_sign_in_unavailable';

	/**
	 * Resolves the lookup; set by {@see self::register_hooks()}.
	 *
	 * @var (callable(): CompromisedPasswordService)|null
	 */
	private static $resolve = null;

	/**
	 * Resolves the audit log; set by {@see self::register_hooks()}.
	 *
	 * @var (callable(): ActionLogsService)|null
	 */
	private static $log = null;

	/**
	 * Wire the filter; neither graph is built unless an account in scope is due a lookup.
	 *
	 * @param callable(): CompromisedPasswordService $resolve
	 * @param callable(): ActionLogsService          $log
	 */
	public static function register_hooks( callable $resolve, callable $log ): void {
		self::$resolve = $resolve;
		self::$log     = $log;

		add_filter( 'authenticate', array( self::class, 'check' ), self::PRIORITY, 3 );
	}

	/** Forget the wiring. For tests. */
	public static function reset(): void {
		self::$resolve = null;
		self::$log     = null;
	}

	/**
	 * `authenticate`: look the accepted password up when it is due.
	 *
	 * @param \WP_User|\WP_Error|mixed $user     What the chain resolved so far.
	 * @param mixed                    $username
	 * @param mixed                    $password The password as submitted (slashed for a form post).
	 * @return \WP_User|\WP_Error|mixed
	 */
	public static function check(
		$user,
		$username = '',
		#[\SensitiveParameter]
		$password = ''
	) {
		// The free test first: a failed attempt and a plain `wp-login.php` load reach this
		// filter too, and the setting is not autoloaded or primed.
		if ( ! $user instanceof \WP_User || ! is_string( $password ) || '' === $password ) {
			return $user;
		}

		$mode = LoginHardening::checking_compromised_on_login();
		if ( LoginHardening::COMPROMISED_OFF === $mode || null === self::$resolve ) {
			return $user;
		}

		if ( PasskeySession::is_verified_run( $user, $password ) || SignInContext::is_application_password_sign_in( $user, $password ) ) {
			return $user;
		}

		$user_id = (int) $user->ID;
		if ( PasswordResetGate::required( $user_id ) ) {
			return $user;
		}

		// Core rehashes an outdated hash inside its own callback and clears the cache, while
		// the object handed down the chain keeps the old one: read the hash now in force.
		$fresh = get_userdata( $user_id );
		if ( ! $fresh instanceof \WP_User || self::checked_recently( $fresh ) ) {
			return $user;
		}

		$capability = CompromisedPasswordGuard::MODE_CAPABILITIES[ $mode ] ?? null;
		if ( null === $capability || ! PasswordScope::covers( $user_id, array(), $capability ) ) {
			return $user;
		}

		// Without an account and without "Breached password check" nothing may be sent:
		// skip before the password is hashed again, and pause nothing, so a grant applies
		// to the next sign-in.
		if ( ! CompromisedPasswordService::lookup_permitted() ) {
			return $user;
		}

		if ( false !== get_site_transient( self::PAUSE_TRANSIENT ) ) {
			return $user;
		}

		// Whatever put a `WP_User` here, only the account's own password is looked up.
		if ( ! wp_check_password( $password, $fresh->user_pass, $user_id ) ) {
			return $user;
		}

		$failure = null;
		try {
			$service = ( self::$resolve )();
			// A form post arrives slashed, an API request (XML-RPC, REST, GraphQL, Basic-Auth)
			// as typed: unslashing the latter would strip a real backslash from the lookup.
			$verdict = $service->is_compromised(
				SignInContext::is_api_request() ? $password : wp_unslash( $password ),
				CompromisedPasswordService::SIGN_IN_TIMEOUT_SECONDS
			);
			$failure = null === $verdict ? $service->last_failure() : null;
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Compromised password check at sign-in failed; the sign-in continues.',
				array(
					'reason'    => 'exception',
					'exception' => get_class( $e ),
				)
			);
			$verdict = null;
			$failure = array(
				'reason'      => 'exception',
				'retry_after' => null,
			);
		}
		unset( $password );

		if ( false === $verdict ) {
			update_user_meta(
				$user_id,
				self::META_CHECKED,
				array(
					'fp' => self::fingerprint( $fresh->user_pass ),
					'at' => time(),
				)
			);
			return $user;
		}

		if ( true === $verdict ) {
			return self::hold( $user, $fresh );
		}

		self::pause( $failure );

		return $user;
	}

	/**
	 * Hold further lookups off after an unknown answer, for as long as asking again could
	 * not be answered either. The service has already logged an HTTP failure; it logs an
	 * unusable credential at debug level only, so a refused key's line is written here.
	 *
	 * @param array{reason: string, retry_after: int|null}|null $failure
	 */
	private static function pause( ?array $failure ): void {
		$reason      = (string) ( $failure['reason'] ?? 'unknown' );
		$retry_after = $failure['retry_after'] ?? null;

		// A missing consent is a local state, not an outage: asking again costs nothing,
		// and a pause would only delay a grant.
		if ( CompromisedPasswordService::FAILURE_NOT_CONSENTED === $reason ) {
			return;
		}

		if ( CompromisedPasswordService::FAILURE_KEY_REJECTED === $reason ) {
			$seconds = self::PAUSE_KEY_REJECTED;
			Logger::log_warning( 'Compromised password check at sign-in skipped: the service refused this site\'s key. Connect a Trafficmind account to use the check.', array( 'reason' => $reason ) );
		} elseif ( 'rate_limited' === $reason ) {
			$seconds = null === $retry_after ? self::PAUSE_RATE_LIMITED : min( max( (int) $retry_after, self::PAUSE_MIN ), self::PAUSE_MAX );
		} else {
			$seconds = self::PAUSE_DEFAULT;
		}

		set_site_transient( self::PAUSE_TRANSIENT, $reason, $seconds );
	}

	/**
	 * Mark the account and record it; the reset gate later on this filter does the rest.
	 *
	 * @param \WP_User $user What the chain resolved, returned unchanged once the mark is in place.
	 * @return \WP_User|\WP_Error
	 */
	private static function hold( \WP_User $user, \WP_User $fresh ) {
		if ( ! PasswordResetGate::require_for( $fresh, PasswordResetGate::REASON_COMPROMISED ) ) {
			Logger::log_error( 'Compromised password found at sign-in, but the reset requirement could not be stored.', array( 'user_id' => (int) $fresh->ID ) );

			// Letting the account in with a password known to be breached is the one outcome
			// this check exists to prevent, so a mark that did not land refuses the sign-in.
			return new \WP_Error( self::ERROR_CODE, __( '<strong>Error:</strong> We could not complete your sign-in. Please try again in a moment.', 'durabl' ) );
		}

		delete_user_meta( (int) $fresh->ID, self::META_CHECKED );

		// Nobody is signed in yet: name the account as the record's actor.
		if ( null !== self::$log ) {
			( self::$log )()->act_as( (int) $fresh->ID );
		}
		do_action( AuthEvents::HOOK, AuthEvents::PASSWORD_COMPROMISED, $fresh, array( 'source' => 'sign_in' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return $user;
	}

	/** Whether a clean answer stands for the hash the account has now. */
	private static function checked_recently( \WP_User $user ): bool {
		$marker = get_user_meta( (int) $user->ID, self::META_CHECKED, true );
		if ( ! is_array( $marker ) || ! isset( $marker['fp'], $marker['at'] ) || ! is_string( $marker['fp'] ) ) {
			return false;
		}

		$age = time() - (int) $marker['at'];

		return $age >= 0 && $age < self::RECHECK_INTERVAL
			&& hash_equals( self::fingerprint( (string) $user->user_pass ), $marker['fp'] );
	}

	/** A keyed digest of the password hash, so the marker holds no second copy of it. */
	private static function fingerprint( string $hash ): string {
		return hash_hmac( 'sha256', $hash, wp_salt( 'auth' ) );
	}
}
