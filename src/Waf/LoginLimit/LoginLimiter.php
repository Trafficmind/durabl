<?php

namespace Durabl\Plugin\Waf\LoginLimit;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\LoginSecurity\CompromisedPasswordSignInGuard;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\QuickActions\PasswordResetGate;
use Durabl\Plugin\TwoFactor\LoginChallenge;
use Durabl\Plugin\Waf\BlockMessage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Brute force protection: an IP that runs up `max_attempts` failed logins — or
 * `max_resets` password-reset requests — within `count_window_minutes` is refused
 * every further login and reset for `lockout_minutes`. A login attempt under a
 * username that does not exist can lock the IP out on the spot: always when it is
 * on the operator's blocked-username list, and for any unknown name when
 * `lock_invalid_usernames` is on.
 *
 * **Not a firewall layer, and deliberately outside {@see \Durabl\Plugin\Waf\WafKernel}.**
 * It hooks WordPress's own authentication (`authenticate` / `wp_login_failed`)
 * and password reset (`lostpassword_post`), so it covers everything that goes
 * through `wp_authenticate()` — the login form on every blog and XML-RPC — plus
 * `retrieve_password()`, and stays on when the domain is proxied: the edge sees a
 * POST to `wp-login.php`, never whether the password was wrong.
 *
 * **Keyed by the resolved client IP, never by the username alone.** A per-account
 * lock would let anyone who knows an administrator's login lock them out of their
 * own site by typing it wrong five times. The blocked-username list only decides
 * *whether* a failure locks at once; what it locks is still the IP (on a shared IP,
 * the IP and that name).
 *
 * **A shared IP is counted and locked per username only** ({@see Request::is_ip_shared()}):
 * an undeclared CDN — a public peer inside the published ranges of a preset that is not
 * selected and whose notice was not dismissed — puts every visitor of one edge node on
 * its address, so any lock on the address as a whole would let an anonymous client lock
 * every sign-in and password reset through that edge out, administrators included, and
 * no allowlist entry could exempt them, since the address the plugin sees is the edge's.
 * Each (IP, name) pair therefore gets `max_attempts`/`max_resets`, and nothing locks the
 * address itself. The cost is accepted and stated: from such an address a password spray
 * across usernames is bounded per name, not in total — and since anyone can relay a
 * request through a public CDN, a site that is not behind it gets that keying too until
 * the operator dismisses the notice ({@see UndeclaredProxySignal}). On a site that is
 * behind the CDN, selecting its preset removes the exposure: visitors then resolve to
 * their own addresses. A private peer is never shared, not even one resolution fell back
 * to on an X-Real-IP / X-Forwarded-For conflict: only clients that forged a header land
 * there, so it is counted and locked address-wide like any client
 * ({@see \Durabl\Plugin\Tools\Ip\IpResolver::is_shared_peer()}). The same verdict
 * decides {@see \Durabl\Plugin\Api\RestThrottle}'s shared-IP policy on the passkey
 * sign-in and shop pre-check routes, so widening it widens those too.
 * The name is the account's login whichever way it was typed ({@see self::name_key()}),
 * so one account has one budget across its login, its email and every refusal path.
 *
 * **An IPv6 client is its /64, not its address** ({@see IpUtil::subject()}): one
 * subscriber holds the whole /64, and a counter per address would let them rotate
 * to a fresh one on every guess — never reaching the limit, and leaving one state
 * row behind per guess. Everyone on that /64 therefore shares one budget and one
 * lockout, the same trade-off as a NAT behind one IPv4 address.
 *
 * **Network-scoped throughout.** The settings are the network's (configured
 * on Login Security's Settings tab, which only the network admin is served), and
 * the per-IP state is a
 * *site* transient: every blog of a network has its own `wp-login.php`, so a
 * per-blog counter would hand an attacker `max_attempts` guesses per blog against
 * the one shared `wp_users` table. The counter is serialised per IP on a network
 * {@see NamedLock}, because a brute-force run is concurrent by nature and the
 * transient fallback is a read-then-write.
 */
class LoginLimiter {

	public const OPTION_ENABLED                = DURABL_PREFIX . 'login_limit_enabled';
	public const OPTION_MAX_ATTEMPTS           = DURABL_PREFIX . 'login_limit_max_attempts';
	public const OPTION_MAX_RESETS             = DURABL_PREFIX . 'login_limit_max_resets';
	public const OPTION_COUNT_WINDOW_MINUTES   = DURABL_PREFIX . 'login_limit_count_window_minutes';
	public const OPTION_LOCKOUT_MINUTES        = DURABL_PREFIX . 'login_limit_lockout_minutes';
	public const OPTION_LOCK_INVALID_USERNAMES = DURABL_PREFIX . 'login_limit_lock_invalid_usernames';
	public const OPTION_BLOCKED_USERNAMES      = DURABL_PREFIX . 'login_limit_blocked_usernames';

	public const DEFAULT_ENABLED                = true;
	public const DEFAULT_MAX_ATTEMPTS           = 3;
	public const DEFAULT_MAX_RESETS             = 3;
	public const DEFAULT_COUNT_WINDOW_MINUTES   = 240;
	public const DEFAULT_LOCKOUT_MINUTES        = 240;
	public const DEFAULT_LOCK_INVALID_USERNAMES = false;

	public const MIN_ATTEMPTS        = 1;
	public const MAX_ATTEMPTS        = 100;
	public const MIN_WINDOW_MINUTES  = 1;
	public const MAX_WINDOW_MINUTES  = 1440;
	public const MIN_LOCKOUT_MINUTES = 1;
	public const MAX_LOCKOUT_MINUTES = 1440;

	/** Blocked-username list bounds; 60 is `wp_users.user_login`'s own width. */
	public const MAX_BLOCKED_USERNAMES      = 200;
	public const MAX_BLOCKED_USERNAME_CHARS = 60;

	/**
	 * The `WP_Error` codes `wp_authenticate()` answers with for a name no account
	 * carries — what the two immediate lockouts key on.
	 */
	private const UNKNOWN_USER_CODES = array( 'invalid_username', 'invalid_email' );

	/**
	 * The codes of an actual credential failure — a wrong password or an unknown
	 * account — the only failures the shared brute-force list is asked about.
	 */
	private const CREDENTIAL_CODES = array( 'incorrect_password', 'invalid_username', 'invalid_email' );

	/** The `WP_Error` code of a refused attempt — also how {@see self::record_failure()} skips it. */
	public const ERROR_CODE = 'durabl_login_locked';

	/**
	 * `wp_login_failed` codes that are not a failed attempt: this class's own refusal, and
	 * the second-factor refusal ({@see LoginChallenge::ERROR_REQUIRED}), which only ever
	 * answers an account whose credential the chain has already accepted — counting it
	 * would charge the account's owner, and everyone behind the same address, a guess for
	 * every sign-in a form could not finish (the shop form submitted without its script,
	 * XML-RPC with the second factor required, a REST sign-in). A wrong *code* still counts:
	 * it arrives as the code check's own error. The two password-reset refusals answer an
	 * accepted password too: the reset gate's, and the sign-in breach check's when the
	 * reset mark could not be stored ({@see CompromisedPasswordSignInGuard::ERROR_CODE}).
	 */
	private const UNCOUNTED_CODES = array( self::ERROR_CODE, LoginChallenge::ERROR_REQUIRED, PasswordResetGate::ERROR_CODE, CompromisedPasswordSignInGuard::ERROR_CODE );

	/**
	 * Fired once when a client is locked out — on the attempt that reached the
	 * limit, never on the refusals that follow. Arguments: the client IP (the
	 * lock covers its {@see IpUtil::subject()}), one of the `REASON_*` values, the
	 * lockout in seconds, the username as entered ('' when none was; clipped to
	 * {@see self::MAX_BLOCKED_USERNAME_CHARS}), and the hash the lock's state row is
	 * named by ({@see self::subject_hash()}, over the *unclipped* name — the one
	 * reliable handle on the lock, since the clipped name no longer hashes to it).
	 * {@see LockoutIndex} subscribes to it to list active lockouts on the admin screen.
	 */
	public const LOCKOUT_HOOK = DURABL_PREFIX . 'login_lockout';

	/** Why a client was locked out — carried by {@see self::LOCKOUT_HOOK} and each refusal's log entry. */
	public const REASON_FAILURES         = 'failures';
	public const REASON_RESETS           = 'resets';
	public const REASON_UNKNOWN_USERNAME = 'unknown_username';
	/** Locked after one failure because the address is on the shared brute-force list ({@see SharedBruteForce}). */
	public const REASON_SHARED_BRUTEFORCE = SharedBruteForce::CATEGORY;

	/** Site-transient prefix; the key is completed with `md5( IpUtil::subject( ip ) )`. */
	private const STATE_PREFIX = DURABL_PREFIX . 'login_limit_';

	/**
	 * Late enough that every core and third-party authenticator has answered: a
	 * lockout must win over a correct password, or it would only ever stop the
	 * guesses that were wrong anyway.
	 */
	private const AUTHENTICATE_PRIORITY = 99;

	/** Seconds to wait for the per-IP lock before counting without it. */
	private const LOCK_TIMEOUT = 2;

	/**
	 * {@see self::name_key()}'s answers for this request, by name as passed. One failed
	 * attempt asks for the same name several times (the refusal, the counter, the hook),
	 * and core caches only the lookups that find an account — a spray of unknown names
	 * would otherwise pay up to two uncached user queries per ask.
	 *
	 * @var array<string, string>
	 */
	private static $name_keys = array();

	/**
	 * Whether this request's failure installed a lock because of the shared brute-force
	 * list — read by the login journal, which writes the failure's row after this class
	 * counted it ({@see self::shared_lock_triggered()}).
	 *
	 * @var bool
	 */
	private static $shared_lock_triggered = false;

	public static function register_hooks(): void {
		add_filter( 'authenticate', array( self::class, 'refuse_locked' ), self::AUTHENTICATE_PRIORITY, 3 );
		add_filter( 'wp_authenticate_user', array( self::class, 'refuse_locked_user' ), self::AUTHENTICATE_PRIORITY, 1 );
		add_action( 'wp_login_failed', array( self::class, 'record_failure' ), 10, 2 );
		add_action( 'lostpassword_post', array( self::class, 'limit_password_reset' ), 10, 2 );
	}

	// ── Settings ───────────────────────────────────────────────────────────

	public static function is_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED );
	}

	public static function max_attempts(): int {
		return self::clamp( (int) NetworkOptions::get( self::OPTION_MAX_ATTEMPTS, self::DEFAULT_MAX_ATTEMPTS ), self::MIN_ATTEMPTS, self::MAX_ATTEMPTS );
	}

	public static function max_resets(): int {
		return self::clamp( (int) NetworkOptions::get( self::OPTION_MAX_RESETS, self::DEFAULT_MAX_RESETS ), self::MIN_ATTEMPTS, self::MAX_ATTEMPTS );
	}

	public static function count_window_minutes(): int {
		return self::clamp( (int) NetworkOptions::get( self::OPTION_COUNT_WINDOW_MINUTES, self::DEFAULT_COUNT_WINDOW_MINUTES ), self::MIN_WINDOW_MINUTES, self::MAX_WINDOW_MINUTES );
	}

	public static function lockout_minutes(): int {
		return self::clamp( (int) NetworkOptions::get( self::OPTION_LOCKOUT_MINUTES, self::DEFAULT_LOCKOUT_MINUTES ), self::MIN_LOCKOUT_MINUTES, self::MAX_LOCKOUT_MINUTES );
	}

	public static function lock_invalid_usernames(): bool {
		return (bool) NetworkOptions::get( self::OPTION_LOCK_INVALID_USERNAMES, self::DEFAULT_LOCK_INVALID_USERNAMES );
	}

	/**
	 * The blocked-username list as stored, normalised on the way out too: a row
	 * written by hand (or by an older build) must not widen what the save refuses.
	 *
	 * @return string[]
	 */
	public static function blocked_usernames(): array {
		$stored = NetworkOptions::get( self::OPTION_BLOCKED_USERNAMES, array() );

		return self::normalize_usernames( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Sanitise, drop empties and over-long names, de-duplicate case-insensitively
	 * (keeping the first spelling) and cap the count.
	 *
	 * `sanitize_user()` because `wp_login_failed` hands over the name *after*
	 * `wp_authenticate()` ran it through that (`José` arrives as `Jose`), so a name
	 * stored any other way could never match. Length is counted in characters, the
	 * way the route schema's `maxLength` counts it — in bytes a multibyte name the
	 * schema accepted would be dropped here in silence.
	 *
	 * @param mixed[] $names
	 * @return string[]
	 */
	public static function normalize_usernames( array $names ): array {
		$seen = array();
		$kept = array();

		foreach ( $names as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			$name = trim( sanitize_user( $name ) );
			$fold = mb_strtolower( $name, 'UTF-8' );
			if ( '' === $name || mb_strlen( $name, 'UTF-8' ) > self::MAX_BLOCKED_USERNAME_CHARS || isset( $seen[ $fold ] ) ) {
				continue;
			}
			$seen[ $fold ] = true;
			$kept[]        = $name;
			if ( count( $kept ) >= self::MAX_BLOCKED_USERNAMES ) {
				break;
			}
		}

		return $kept;
	}

	/**
	 * Autoload off: the settings are read on a login attempt, never on an ordinary
	 * request, so they have no business in the `alloptions` bundle.
	 *
	 * @param array{enabled: bool, max_attempts: int, max_resets: int, count_window_minutes: int, lockout_minutes: int, lock_invalid_usernames: bool, blocked_usernames: string[]} $settings
	 */
	public static function save_settings( array $settings ): void {
		NetworkOptions::update( self::OPTION_ENABLED, $settings['enabled'] ? 1 : 0, false );
		NetworkOptions::update( self::OPTION_MAX_ATTEMPTS, self::clamp( $settings['max_attempts'], self::MIN_ATTEMPTS, self::MAX_ATTEMPTS ), false );
		NetworkOptions::update( self::OPTION_MAX_RESETS, self::clamp( $settings['max_resets'], self::MIN_ATTEMPTS, self::MAX_ATTEMPTS ), false );
		NetworkOptions::update( self::OPTION_COUNT_WINDOW_MINUTES, self::clamp( $settings['count_window_minutes'], self::MIN_WINDOW_MINUTES, self::MAX_WINDOW_MINUTES ), false );
		NetworkOptions::update( self::OPTION_LOCKOUT_MINUTES, self::clamp( $settings['lockout_minutes'], self::MIN_LOCKOUT_MINUTES, self::MAX_LOCKOUT_MINUTES ), false );
		NetworkOptions::update( self::OPTION_LOCK_INVALID_USERNAMES, $settings['lock_invalid_usernames'] ? 1 : 0, false );
		NetworkOptions::update( self::OPTION_BLOCKED_USERNAMES, self::normalize_usernames( $settings['blocked_usernames'] ), false );
	}

	/**
	 * Store the master switch alone; every other setting keeps its stored value.
	 * Autoload off, as in {@see self::save_settings()}.
	 */
	public static function save_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_ENABLED, $enabled ? 1 : 0, false );
	}

	// ── Hooks ──────────────────────────────────────────────────────────────

	/**
	 * `authenticate` filter: refuse any credential attempt from a locked-out IP,
	 * whatever the authenticators before it answered.
	 *
	 * A call with neither a username nor a password is passed through untouched:
	 * `wp-login.php` runs `wp_signon()` on a plain page load too, and that is also
	 * where the auth-cookie check answers — a lockout is about guessing, not about
	 * a signed-in visitor opening the login screen.
	 *
	 * @param \WP_User|\WP_Error|null $user
	 * @param mixed                   $username
	 * @param mixed                   $password
	 * @return \WP_User|\WP_Error|null
	 */
	public static function refuse_locked( $user, $username = '', $password = '' ) {
		if ( '' === (string) $username && '' === (string) $password ) {
			return $user;
		}

		$ip = self::client_ip();
		if ( null === $ip ) {
			return $user;
		}

		$username = is_scalar( $username ) ? (string) $username : '';
		$lock     = self::lock_on( $ip, $username );
		if ( null === $lock ) {
			return $user;
		}

		self::record_refusal( 'login', $username, $lock['state'], $lock['remaining'] );

		return self::locked_error( $lock['remaining'], $lock['state']['reason'] );
	}

	/**
	 * `wp_authenticate_user` filter: the same refusal, one step deeper. Core's
	 * username and email authenticators run it once the account is found and
	 * before the password is checked, so it also reaches a plugin that calls
	 * `wp_authenticate_username_password()` itself instead of going through
	 * `wp_authenticate()` and the `authenticate` filter.
	 *
	 * Only refuses, never counts: such a flow skips `wp_login_failed` too, and a
	 * failure seen nowhere else cannot be told apart from one counted already.
	 *
	 * @param \WP_User|\WP_Error $user
	 * @return \WP_User|\WP_Error
	 */
	public static function refuse_locked_user( $user ) {
		if ( ! $user instanceof \WP_User ) {
			return $user;
		}

		$ip = self::client_ip();
		if ( null === $ip ) {
			return $user;
		}

		$lock = self::lock_on( $ip, $user->user_login );
		if ( null === $lock ) {
			return $user;
		}

		self::record_refusal( 'login', $user->user_login, $lock['state'], $lock['remaining'] );

		return self::locked_error( $lock['remaining'], $lock['state']['reason'] );
	}

	/**
	 * `wp_login_failed`: count one failure for the client IP, and lock it out once
	 * the count reaches the limit. The refusals this class issues itself are not
	 * counted — an attacker hammering a locked IP must not keep extending the lock —
	 * and neither is a second-factor refusal ({@see self::UNCOUNTED_CODES}): the
	 * password was right.
	 *
	 * A failure under a username no account carries locks the IP out at once when
	 * the name is on the blocked list, or when `lock_invalid_usernames` is on. Only
	 * an *unknown* name: listing `admin` must not lock out the
	 * administrator who really is called that, and a typo in a real name is a
	 * wrong password, not a probe. On a shared IP that lock lands on the (IP, name)
	 * pair alone, so a username scanner there spends one lockout per name it probes.
	 *
	 * The count lives for `count_window_minutes` from the latest failure: failures
	 * further apart than that never add up. A successful sign-in deliberately does
	 * **not** reset it: on a site with open registration an attacker would
	 * otherwise log into their own account between guesses and never reach the limit.
	 *
	 * @param mixed $username The name as typed — only compared with the blocked list.
	 * @param mixed $error    The `WP_Error` `wp_authenticate()` answered with (WP 5.4+; before
	 *                        it, {@see LoginFailureError} supplies it).
	 */
	public static function record_failure( $username = '', $error = null ): void {
		$error = LoginFailureError::resolve( $username, $error );
		if ( $error instanceof \WP_Error && in_array( LoginHardening::original_code( $error ), self::UNCOUNTED_CODES, true ) ) {
			return;
		}

		$ip = self::client_ip();
		if ( null === $ip ) {
			return;
		}

		// The code behind LoginHardening's mask, when it rewrote this error.
		$immediate = $error instanceof \WP_Error
			&& in_array( LoginHardening::original_code( $error ), self::UNKNOWN_USER_CODES, true )
			&& self::locks_unknown_name( is_string( $username ) ? $username : '' );

		self::count(
			$ip,
			'failures',
			$immediate ? 1 : self::max_attempts(),
			$immediate ? self::REASON_UNKNOWN_USERNAME : self::REASON_FAILURES,
			is_string( $username ) ? $username : '',
			$immediate ? 0 : self::shared_listing_end( $ip, $error )
		);
	}

	/**
	 * When this failure's address leaves the shared brute-force list, `0` when the
	 * list does not apply: not a credential failure, a site that does not take part,
	 * an address that is not vouched, public and unshared, or a limit that already
	 * locks on the first failure (that lock keeps its own reason). The panel is asked
	 * here, before any limiter lock is taken.
	 *
	 * @param mixed $error
	 */
	private static function shared_listing_end( string $ip, $error ): int {
		if (
			! $error instanceof \WP_Error
			|| ! in_array( LoginHardening::original_code( $error ), self::CREDENTIAL_CODES, true )
			|| self::max_attempts() <= 1
			|| ! SharedBruteForce::participating()
			|| ! SharedBruteForce::eligible( Request::instance() )
		) {
			return 0;
		}

		$until = SharedBruteForce::listed_until( $ip );

		// The answer may have taken a while: sharing switched off meanwhile wins.
		return $until > time() && SharedBruteForce::participating() ? $until : 0;
	}

	/**
	 * `lostpassword_post`: refuse a reset request from a locked-out IP, and count
	 * the rest — every request, whether or not the account exists, since probing
	 * which addresses have one is what an attacker uses the form for. The request
	 * that reaches the limit is still served; the lock applies from the next one,
	 * the same way the failure that reaches the login limit has already happened.
	 *
	 * A signed-in user who can edit users is neither refused nor counted: that is
	 * an administrator sending resets from the Users screen, not a stranger. Nor is
	 * a submission with the field left empty — it names no account, so it probes
	 * nothing and sends no mail.
	 *
	 * A refused request answers with the lockout and nothing else: core has already
	 * put `invalid_email` in `$errors` for an address no account carries, and next
	 * to the lockout it would tell a missing account from a real one — past the
	 * login-error mask, and for as long as the IP stays locked, since a refused
	 * request is not counted.
	 *
	 * @param mixed $errors    The `WP_Error` `retrieve_password()` stops on when it is non-empty.
	 * @param mixed $user_data The account the request names, `false` when none does (WP 5.4+;
	 *                         before it, {@see ResetRequestAccount} resolves it as core does).
	 */
	public static function limit_password_reset( $errors = null, $user_data = false ): void {
		if ( current_user_can( 'edit_users' ) ) {
			return;
		}

		if ( $errors instanceof \WP_Error && in_array( 'empty_username', $errors->get_error_codes(), true ) ) {
			return;
		}

		$ip = self::client_ip();
		if ( null === $ip ) {
			return;
		}

		$user_data = ResetRequestAccount::resolve( $user_data );
		$username  = $user_data instanceof \WP_User ? $user_data->user_login : self::submitted_reset_login();
		$lock      = self::lock_on( $ip, $username );
		if ( null !== $lock ) {
			if ( $errors instanceof \WP_Error ) {
				$locked = self::locked_error( $lock['remaining'], $lock['state']['reason'] );
				$errors->remove( 'invalid_email' );
				$errors->add( self::ERROR_CODE, $locked->get_error_message() );
			}
			self::record_refusal( 'reset', $username, $lock['state'], $lock['remaining'] );
			return;
		}

		self::count( $ip, 'resets', self::max_resets(), self::REASON_RESETS, $username );
	}

	// ── State ──────────────────────────────────────────────────────────────

	/**
	 * Add one to `$ip`'s `$counter` (`failures` or `resets`) and lock the IP out
	 * once it reaches `$limit`. Both counters share one state row and one window:
	 * the window restarts on the latest event of either kind.
	 *
	 * On a shared IP only the (IP, name) row is counted — an unknown name's immediate lock
	 * included, which therefore lands on that pair only — and an event that carries no
	 * name is not counted at all: the address's own row is never written from a shared
	 * IP, because a lock there would refuse everyone behind the edge.
	 *
	 * `$shared_until` is when the address leaves the shared brute-force list, `0` when
	 * it is not on it; it never applies to a shared IP.
	 *
	 * @param 'failures'|'resets' $counter
	 */
	private static function count( string $ip, string $counter, int $limit, string $reason, string $username, int $shared_until = 0 ): void {
		if ( ! Request::instance()->is_ip_shared() ) {
			self::count_subject( self::hash_for( $ip, '' ), $ip, $counter, $limit, $reason, $username, $shared_until );
			return;
		}

		$name = self::name_key( $username );
		if ( '' !== $name ) {
			self::count_subject( self::hash_for( $ip, $name ), $ip, $counter, $limit, $reason, $username );
		}
	}

	/**
	 * Count one event in the state row named by `$subject` (a {@see self::subject_hash()})
	 * and lock it once `$counter` reaches `$limit`; {@see self::LOCKOUT_HOOK} then fires
	 * with `$username`.
	 *
	 * An address on the shared brute-force list (`$shared_until` still ahead) is locked
	 * on this failure even below `$limit`, for the configured lockout but never past its
	 * listing, and under {@see self::REASON_SHARED_BRUTEFORCE}. A failure that reaches
	 * `$limit` anyway keeps the ordinary reason and lockout, and an existing lock is
	 * never shortened or replaced.
	 *
	 * @param 'failures'|'resets' $counter
	 */
	private static function count_subject( string $subject, string $ip, string $counter, int $limit, string $reason, string $username, int $shared_until = 0 ): void {
		$key     = self::STATE_PREFIX . $subject;
		$window  = self::count_window_minutes() * MINUTE_IN_SECONDS;
		$lockout = self::lockout_minutes() * MINUTE_IN_SECONDS;
		$locked  = false;

		// Answers true so that with_network()'s null can only mean "lock not had".
		$count = static function () use ( $key, $counter, $limit, $window, $shared_until, &$reason, &$lockout, &$locked ): bool {
			// refuse_locked() read this state before the lock was taken; without
			// dropping that snapshot every concurrent failure writes the same N+1.
			NetworkOptions::forget_site_transient( $key );
			$state = self::read_state( $key );
			$now   = time();

			if ( self::locked_until( $state ) > $now ) {
				return true;
			}
			// A shared lock the site no longer applies is dropped, not resumed later.
			if ( self::REASON_SHARED_BRUTEFORCE === $state['reason'] ) {
				$state['locked_until'] = 0;
				$state['reason']       = '';
			}

			$state[ $counter ] += 1;
			$shared             = false;
			if ( $state[ $counter ] < $limit ) {
				// Rechecked here: the listing may have ended while the lock was awaited.
				if ( $shared_until <= $now ) {
					set_site_transient( $key, $state, $window );
					return true;
				}
				$shared  = true;
				$reason  = self::REASON_SHARED_BRUTEFORCE;
				$lockout = min( $lockout, $shared_until - $now );
			}

			// A shared lock keeps the ordinary counts, so a short one cannot restart
			// the address's count toward the ordinary limit; they expire with the window.
			set_site_transient(
				$key,
				array(
					'failures'     => $shared ? $state['failures'] : 0,
					'resets'       => $shared ? $state['resets'] : 0,
					'locked_until' => $now + $lockout,
					'reason'       => $reason,
				),
				$shared ? max( $lockout, $window ) : $lockout
			);
			$locked = true;

			return true;
		};

		// A lock that could not be had in time (or a server without advisory locks)
		// must not become a free guess: count unserialised rather than not at all.
		if ( null === NamedLock::with_network( 'login_limit_' . $subject, self::LOCK_TIMEOUT, $count ) ) {
			$count();
		}

		// The failure that installed a shared lock keeps its wrong-password answer, but
		// is logged as the block it caused: the reason is not visible otherwise.
		if ( $locked && self::REASON_SHARED_BRUTEFORCE === $reason ) {
			self::$shared_lock_triggered = true;
			self::set_login_limit_verdict( 'login', $reason, $username );
		}

		// Outside the lock: a subscriber (a mail, a log write) must not hold up
		// every other attempt from this client.
		if ( $locked ) {
			do_action( self::LOCKOUT_HOOK, $ip, $reason, $lockout, self::clip_username( $username ), $subject ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}
	}

	/**
	 * Whether this request comes from a locked-out IP — the answer both refusals
	 * give. `$username` is what the attempt names: it only matters for a shared IP,
	 * which is locked per name only.
	 */
	public static function request_locked_out( string $username = '' ): bool {
		$ip = self::client_ip();

		return null !== $ip && self::remaining_lockout( $ip, $username ) > 0;
	}

	/**
	 * The lock this request's client answers to when it signs in as `$username`, `null`
	 * when there is none: `subject` addresses it ({@see self::lift()}), `until` is when it
	 * ends and `reason` why it was written.
	 *
	 * @return array{subject: string, until: int, reason: string}|null
	 */
	public static function current_lock( string $username ): ?array {
		$ip = self::client_ip();
		if ( null === $ip ) {
			return null;
		}

		$lock = self::lock_on( $ip, $username );
		if ( null === $lock ) {
			return null;
		}

		return array(
			'subject' => self::subject_hash( $ip, $username ),
			'until'   => time() + $lock['remaining'],
			'reason'  => $lock['state']['reason'],
		);
	}

	/**
	 * The subject this request's client is counted and locked under when it signs in as
	 * `$username`, `null` when the limit does not apply to it (switched off, no client IP,
	 * an allowlisted address).
	 */
	public static function request_subject( string $username ): ?string {
		$ip = self::client_ip();

		return null === $ip ? null : self::subject_hash( $ip, $username );
	}

	/**
	 * Seconds left on `$ip`'s lockout (on a shared IP, the one for `$username`), `0` when
	 * it is not locked out.
	 */
	public static function remaining_lockout( string $ip, string $username = '' ): int {
		$lock = self::lock_on( $ip, $username );

		return null === $lock ? 0 : $lock['remaining'];
	}

	/**
	 * The lock an attempt from `$ip` under `$username` answers to: the address's own row,
	 * or on a shared IP the (IP, name) row alone — `null` when it is not locked, and always
	 * on a shared IP for an attempt that carries no name.
	 *
	 * A shared IP never reads the address's own row: a lock written there while the same
	 * peer read as unshared (before the preset ranges arrived, or while that CDN's notice
	 * stood dismissed) must not refuse everyone behind the edge either.
	 *
	 * @return array{state: array{failures: int, resets: int, locked_until: int, reason: string}, remaining: int}|null
	 */
	private static function lock_on( string $ip, string $username ): ?array {
		$name = '';
		if ( Request::instance()->is_ip_shared() ) {
			$name = self::name_key( $username );
			if ( '' === $name ) {
				return null;
			}
		}

		$state     = self::read_state( self::STATE_PREFIX . self::hash_for( $ip, $name ) );
		$remaining = self::remaining( $state );

		return $remaining > 0
			? array(
				'state'     => $state,
				'remaining' => $remaining,
			)
			: null;
	}

	/**
	 * Seconds left on the lockout stored under `$subject` (a {@see self::subject_hash()}),
	 * `0` when it is not locked out or the value is not a subject at all. For the
	 * admin screen, which addresses a lockout by the hash its state row is named by
	 * ({@see LockoutIndex}) rather than by an IP it cannot re-key.
	 */
	public static function remaining_for_subject( string $subject ): int {
		if ( ! self::is_subject( $subject ) ) {
			return 0;
		}

		return self::remaining( self::read_state( self::STATE_PREFIX . $subject ) );
	}

	/**
	 * Lift the lockout stored under `$subject`: its state row is deleted, so the
	 * counters start again from zero and the next attempt from that client is
	 * served. Taken under the same per-subject lock the counter writes under, so a
	 * failure being counted at that moment cannot write the lock back.
	 *
	 * @return bool Whether `$subject` was a well-formed subject (the row may already
	 *              have expired; deleting nothing is not a failure).
	 */
	public static function lift( string $subject ): bool {
		if ( ! self::is_subject( $subject ) ) {
			return false;
		}

		$key    = self::STATE_PREFIX . $subject;
		$delete = static function () use ( $key ): bool {
			delete_site_transient( $key );

			return true;
		};

		if ( null === NamedLock::with_network( 'login_limit_' . $subject, self::LOCK_TIMEOUT, $delete ) ) {
			$delete();
		}

		return true;
	}

	/** Whether `$value` has the shape of a {@see self::subject_hash()}: 32 lowercase hex digits. */
	public static function is_subject( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $value );
	}

	/**
	 * Seconds left on a stored state's lockout, `0` when it holds none.
	 *
	 * @param array{failures: int, resets: int, locked_until: int, reason: string} $state As {@see self::read_state()} answers it.
	 */
	private static function remaining( array $state ): int {
		return max( 0, self::locked_until( $state ) - time() );
	}

	/**
	 * When the lock in `$state` ends. A lock the shared brute-force list alone
	 * installed applies only while the site takes part in the list: one that was
	 * disconnected, stopped sharing or switched protection off no longer refuses
	 * on its behalf, whatever {@see LockoutIndex} still lists.
	 *
	 * @param array{failures: int, resets: int, locked_until: int, reason: string} $state
	 */
	private static function locked_until( array $state ): int {
		if ( self::REASON_SHARED_BRUTEFORCE === $state['reason'] && $state['locked_until'] > 0 && ! SharedBruteForce::participating() ) {
			return 0;
		}

		return $state['locked_until'];
	}

	/**
	 * Mark this request as refused by the lockout, so Live Traffic and WAF →
	 * Events show it as a block rather than a wrong password, and answer it with
	 * a 429 where that is safe ({@see self::send_refusal_status()}).
	 *
	 * @param string                  $form      `login` or `reset`.
	 * @param string                  $username  As entered; clipped to a login's width.
	 * @param array{reason?: string} $state     The state that refused it.
	 * @param int                     $remaining Seconds left on the lockout.
	 */
	private static function record_refusal( string $form, string $username, array $state, int $remaining ): void {
		self::send_refusal_status( $remaining );
		self::set_login_limit_verdict( $form, $state['reason'] ?? '', $username );
	}

	/**
	 * Whether this request's failure was locked out because of the shared brute-force
	 * list. The login journal stores the reason on that failure's row.
	 */
	public static function shared_lock_triggered(): bool {
		return self::$shared_lock_triggered;
	}

	/**
	 * Mark this request as a login-limit block for Live Traffic and WAF → Events. A
	 * shared brute-force block is recorded even on a proxied domain, where the request
	 * log is otherwise left to the edge ({@see SharedBruteForce::record_request()}).
	 */
	private static function set_login_limit_verdict( string $form, string $reason, string $username ): void {
		Request::instance()->set_verdict(
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_LOGIN_LIMIT,
			array(
				'login_limit' => array(
					'form'     => $form,
					'reason'   => $reason,
					'username' => self::clip_username( $username ),
				),
			)
		);

		if ( self::REASON_SHARED_BRUTEFORCE === $reason ) {
			SharedBruteForce::record_request();
		}
	}

	/**
	 * Answer a refusal on `wp-login.php` with `429 Too Many Requests` and a
	 * `Retry-After`, instead of the 200 a wrong password gets — the same status
	 * the rate limit answers with, and what a log watcher or a client can act on.
	 * The page is still the login form with the lockout error; only the status
	 * changes, and `wp-login.php` authenticates before it prints anything.
	 *
	 * Nowhere else: XML-RPC reports failures as a fault inside a 200 and its
	 * clients are not built for another status, and an AJAX or theme login form
	 * commonly reads any non-2xx as a network failure and hides the message.
	 */
	private static function send_refusal_status( int $remaining ): void {
		if ( ! self::on_login_screen() ) {
			return;
		}

		// status_header() checks headers_sent() itself; the extra header needs its own.
		status_header( 429 );
		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . max( 1, $remaining ) );
		}
	}

	/** Whether this request is `wp-login.php`'s own page, not XML-RPC or an AJAX form. */
	private static function on_login_screen(): bool {
		return 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' )
			&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			&& ! wp_doing_ajax();
	}

	/**
	 * A username as entered, cut to `wp_users.user_login`'s width: it is what an
	 * attacker typed, so it is bounded before it reaches a log row or a hook.
	 */
	private static function clip_username( string $username ): string {
		return mb_substr( trim( $username ), 0, self::MAX_BLOCKED_USERNAME_CHARS, 'UTF-8' );
	}

	/**
	 * The IP's stored failure count and lockout end, zeroed when absent or malformed.
	 *
	 * @return array{failures: int, resets: int, locked_until: int, reason: string}
	 */
	private static function read_state( string $key ): array {
		$state = get_site_transient( $key );
		$state = is_array( $state ) ? $state : array();

		return array(
			'failures'     => max( 0, (int) ( $state['failures'] ?? 0 ) ),
			'resets'       => max( 0, (int) ( $state['resets'] ?? 0 ) ),
			'locked_until' => max( 0, (int) ( $state['locked_until'] ?? 0 ) ),
			'reason'       => is_string( $state['reason'] ?? null ) ? $state['reason'] : '',
		);
	}

	/**
	 * Whether a login under this unknown name locks the IP out on the spot.
	 *
	 * An oracle by construction, and accepted as one: because only an *unknown*
	 * name locks at once, the next attempt being refused tells the sender the name
	 * has no account — past {@see LoginHardening}'s masked error, at the price of
	 * one lockout per name probed. Locking known names too would hand anyone an
	 * administrator's lockout for the typing of their login; the screen says so
	 * beside the switch instead.
	 */
	private static function locks_unknown_name( string $username ): bool {
		$username = mb_strtolower( trim( $username ), 'UTF-8' );
		if ( '' === $username ) {
			return false;
		}

		if ( self::lock_invalid_usernames() ) {
			return true;
		}

		foreach ( self::blocked_usernames() as $blocked ) {
			if ( mb_strtolower( $blocked, 'UTF-8' ) === $username ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The refusal a locked-out IP gets, from the login form and the reset form alike.
	 *
	 * The operator's block message ({@see BlockMessage}) follows our own text, on a
	 * line of its own. Core prints a login error's message as HTML, which is why that
	 * text arrives escaped from {@see BlockMessage::html()} and is never added raw.
	 */
	private static function locked_error( int $remaining, string $reason = '' ): \WP_Error {
		$minutes = (int) ceil( $remaining / MINUTE_IN_SECONDS );
		if ( self::REASON_SHARED_BRUTEFORCE === $reason ) {
			// One wrong password was enough here, so "too many attempts" would be untrue.
			$message = sprintf(
				/* translators: %d: number of minutes until the next login attempt is allowed */
				_n(
					'<strong>Error:</strong> Sign-in from your network address is temporarily blocked because of suspicious activity reported for it. Please try again in %d minute.',
					'<strong>Error:</strong> Sign-in from your network address is temporarily blocked because of suspicious activity reported for it. Please try again in %d minutes.',
					$minutes,
					'durabl'
				),
				$minutes
			);
		} else {
			$message = sprintf(
				/* translators: %d: number of minutes until the next login attempt is allowed */
				_n(
					'<strong>Error:</strong> Too many failed sign-in attempts. Try again in %d minute.',
					'<strong>Error:</strong> Too many failed sign-in attempts. Try again in %d minutes.',
					$minutes,
					'durabl'
				),
				$minutes
			);
		}

		// Only on the login page: an XML-RPC fault or an AJAX form would print the markup.
		if ( self::on_login_screen() ) {
			$message .= '<br /><a href="' . esc_url( LockoutUnlock::request_url() ) . '">' . esc_html__( 'Unlock your access', 'durabl' ) . '</a>';
		}

		$custom = BlockMessage::html();
		if ( '' !== $custom ) {
			$message .= '<br />' . $custom;
		}

		return new \WP_Error( self::ERROR_CODE, $message );
	}

	/**
	 * The hash both the state row and its lock are named by: the client's
	 * {@see IpUtil::subject()}, so every address of one IPv6 /64 lands on one row —
	 * and, when this request's IP is shared ({@see Request::is_ip_shared()}) and a
	 * name is given, the per-name row's {@see self::name_key()} beside it. An empty
	 * name, or an unshared IP, names the address's own row.
	 *
	 * Public for {@see LockoutIndex}, which records a lockout under this hash from
	 * inside the same request — the only place the shared-IP verdict behind it is known.
	 */
	public static function subject_hash( string $ip, string $username ): string {
		return self::hash_for( $ip, Request::instance()->is_ip_shared() ? self::name_key( $username ) : '' );
	}

	/** {@see self::subject_hash()} for a name already folded by {@see self::name_key()}; `''` for the address's own row. */
	private static function hash_for( string $ip, string $name ): string {
		$subject = IpUtil::subject( $ip );
		$subject = '' !== $subject ? $subject : $ip;

		return md5( '' === $name ? $subject : $subject . "\n" . $name );
	}

	/**
	 * The name a shared IP's per-name row is keyed by: the login of the account the typed
	 * name signs in to — by login first, then by email the way core's email authenticator
	 * resolves it — or the typed name itself when no account carries it, folded the way
	 * {@see self::normalize_usernames()} folds a name. `''` for no name.
	 *
	 * One account therefore has one budget whether it is attacked under its login, its
	 * email or a case variant of either, and every reader agrees on the row: the counter
	 * and {@see self::refuse_locked()} see the name as typed, {@see self::refuse_locked_user()}
	 * and the reset form the account's login. Keyed by the name as typed, an attacker
	 * alternating login and email had twice the budget, and a lock counted under the email
	 * was invisible to the `wp_authenticate_user` refusal. Asked only for a shared IP.
	 */
	private static function name_key( string $username ): string {
		if ( isset( self::$name_keys[ $username ] ) ) {
			return self::$name_keys[ $username ];
		}

		self::$name_keys[ $username ] = self::lookup_name_key( $username );

		return self::$name_keys[ $username ];
	}

	/** {@see self::name_key()} without the per-request memo. */
	private static function lookup_name_key( string $username ): string {
		$name = trim( sanitize_user( $username ) );
		if ( '' === $name ) {
			return '';
		}

		$user = get_user_by( 'login', $name );
		if ( ! $user instanceof \WP_User && false !== strpos( $name, '@' ) ) {
			$user = get_user_by( 'email', $name );
		}
		if ( $user instanceof \WP_User && '' !== (string) $user->user_login ) {
			$name = (string) $user->user_login;
		}

		return mb_strtolower( $name, 'UTF-8' );
	}

	/**
	 * The login or email a reset request names when no account carries it — what a
	 * shared IP's reset budget is keyed by, through `sanitize_user()` like every
	 * name {@see self::subject_hash()} folds.
	 */
	private static function submitted_reset_login(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- lostpassword_post runs inside core's own reset handler; this only names the counter.
		$login = isset( $_POST['user_login'] ) && is_string( $_POST['user_login'] ) ? sanitize_user( wp_unslash( $_POST['user_login'] ) ) : '';

		return trim( $login );
	}

	/**
	 * The IP the limit applies to, or `null` when it does not apply to this
	 * request at all: switched off, no resolvable client IP, or an address the
	 * operator allowlisted on Access Rules — an `allow` rule is "this client is
	 * trusted", and every other layer honours it the same way.
	 */
	private static function client_ip(): ?string {
		if ( ! self::is_enabled() ) {
			return null;
		}

		$request = Request::instance();
		$ip      = $request->get_ip();

		if ( '' === $ip || WafExemptions::is_allowlisted( $request ) ) {
			return null;
		}

		return $ip;
	}

	private static function clamp( int $value, int $min, int $max ): int {
		return max( $min, min( $max, $value ) );
	}
}
