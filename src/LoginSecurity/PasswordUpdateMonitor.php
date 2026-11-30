<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\WeakPasswordRules;
use Durabl\Plugin\Service\WeakPasswordFindingService;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;

defined( 'ABSPATH' ) || exit;

/**
 * "Check passwords on update" (Login Security → Settings, Brute Force Protection
 * card): each password set or chosen on this installation is checked once, the
 * moment it is set, against {@see WeakPasswordRules::reasons()}, and the verdict is
 * handed to {@see WeakPasswordFindingService} — a weak one becomes a scanner finding,
 * a strong one resolves the account's open finding. **Only an account the service
 * acts on is judged at all** ({@see WeakPasswordFindingService::eligible()}: a super
 * administrator, or `edit_posts` on the main site through a role self-registration
 * does not hand out); any other account's password is not evaluated here and is
 * left to the scheduled scan. **Detection only: nothing here refuses or
 * fails a save.** Every callback returns what it was given and runs its whole body,
 * the option check included, inside a `try`. The check itself is synchronous and
 * costs the save a few queries; the report it may trigger is sent later, from cron
 * ({@see \Durabl\Plugin\Scanner\Notifications\ScanNotificationDispatcher::OUT_OF_SCAN_REPORT_HOOK}).
 *
 * **The plaintext exists only before hashing, so where it is read decides coverage:**
 * - `wp_set_password` (core since 6.2): every `wp_set_password()` call, which includes
 *   `reset_password()` — the lost-password form, the store's reset form, the Users
 *   screen's reset link. Not the rehash core performs while signing someone in
 *   (`doing_filter( 'authenticate' )`): the password did not change.
 * - `after_password_reset`: the same reset, for a site whose pluggable
 *   `wp_set_password()` does not fire the action, and on WordPress < 6.2, which has
 *   no such action. Deduplicated with it.
 * - **WordPress < 6.2 only**, `password_reset`: fired with the plaintext just before a
 *   reset form calls `wp_set_password()` — core's own `reset_password()`, and a store's
 *   reset form that never reaches `after_password_reset`. Kept until `shutdown`
 *   ({@see self::flush_reset()}) and judged there only if it verifies against the stored
 *   hash, since nothing after the write carries it. Any other direct
 *   `wp_set_password()` call is not covered there.
 * - `user_register` (WordPress 5.8+, which added the `$userdata` carrying the plaintext;
 *   below it account creations are left to the scheduled scan): a new account's chosen
 *   password, which `wp_insert_user()` still carries when the action fires — **only for
 *   an account created by
 *   someone who may create users** (`create_users`: the Add User screen, REST
 *   `POST /wp/v2/users` by an administrator) or from WP-CLI. A visitor's own
 *   registration (wp-login.php, network sign-up, a store or membership form) is not
 *   judged at creation; a password that account sets later is judged only once it is
 *   eligible, i.e. privileged by someone else's grant. **The verdict waits for
 *   `shutdown`** ({@see self::flush_created()}, priority 0): on a network
 *   `wpmu_create_user()` and the REST controller assign the final role *after*
 *   `user_register`, so judging there would grade every new administrator as the
 *   default subscriber. The plaintext stays in request memory until then — at most
 *   {@see self::MAX_CREATED} accounts per request, so a bulk import does not hold
 *   thousands — and is checked only if it still verifies against the stored hash.
 * - **`wp_update_user()` hashes before any hook sees the value**, so a profile save is
 *   caught where its caller still holds the plaintext — `user_profile_update_errors`
 *   (Profile / Edit User screens) and `rest_pre_insert_user` (REST
 *   `POST /wp/v2/users/<id>`) — and only stashed there. It is acted on at
 *   `profile_update`, once the stored hash has changed and verifies against the stash,
 *   so a save refused after the stash (a validation error, a filter returning a
 *   `WP_Error`) produces nothing. Any other `wp_update_user()` caller with a new
 *   password (WP-CLI `wp user update --user_pass`, a store's account-details form,
 *   another plugin) is **not** covered: no hook carries its plaintext.
 *
 * One check per account per request, whichever hooks fire. The stash is request-local
 * memory, dropped as soon as it is used; the password is never stored, logged, passed
 * to the service or put in a finding — the service receives the account and the
 * verdict's reason codes, which the finding's description is worded from.
 */
final class PasswordUpdateMonitor {

	/**
	 * Most account creations kept for {@see self::flush_created()} in one request; the
	 * rest of a bulk import is left to the scheduled scan.
	 */
	public const MAX_CREATED = 100;

	/**
	 * Plaintext passwords waiting for `profile_update` to confirm the save, by account —
	 * as typed, unslashed; {@see self::on_profile_update()} slashes them back to verify.
	 *
	 * @var array<int, string>
	 */
	private static $stash = array();

	/**
	 * Plaintext passwords of accounts created in this request, judged at `shutdown`
	 * once their roles are final, by account.
	 *
	 * @var array<int, string>
	 */
	private static $created = array();

	/**
	 * Plaintext passwords a reset form is about to write, by account, judged at `shutdown`
	 * once the write is in the table. WordPress < 6.2 only.
	 *
	 * @var array<int, string>
	 */
	private static $reset = array();

	/** Whether {@see self::flush_reset()} is hooked for this request.
	 *
	 * @var bool */
	private static $reset_flush_hooked = false;

	/** Whether {@see self::flush_created()} is hooked for this request.
	 *
	 * @var bool */
	private static $flush_hooked = false;

	/** Whether the creations past {@see self::MAX_CREATED} were logged for this request.
	 *
	 * @var bool */
	private static $overflow_logged = false;

	/**
	 * Accounts already checked in this request.
	 *
	 * @var array<int, true>
	 */
	private static $checked = array();

	/**
	 * Resolves the service that records a verdict; set by {@see self::register_hooks()}.
	 *
	 * @var (callable(): WeakPasswordFindingService)|null
	 */
	private static $resolve = null;

	/**
	 * Wire the hooks; the service graph is built only when a verdict is recorded.
	 *
	 * @param callable(): WeakPasswordFindingService $resolve
	 */
	public static function register_hooks( callable $resolve ): void {
		self::$resolve = $resolve;

		if ( WpVersion::at_least( '6.2' ) ) {
			add_action( 'wp_set_password', array( self::class, 'on_password_set' ), 10, 2 );
		} else {
			// WordPress < 6.2 has no `wp_set_password` action: the reset forms still announce
			// the plaintext just before writing it, and the write is confirmed at shutdown.
			add_action( 'password_reset', array( self::class, 'stash_reset' ), 10, 2 );
		}
		add_action( 'after_password_reset', array( self::class, 'on_password_reset' ), 10, 2 );
		if ( WpVersion::at_least( '5.8' ) ) {
			// Below 5.8 the action carries no `$userdata`, so no plaintext to judge.
			add_action( 'user_register', array( self::class, 'on_user_register' ), 10, 2 );
		}
		add_action( 'user_profile_update_errors', array( self::class, 'stash_profile_password' ), 10, 3 );
		add_filter( 'rest_pre_insert_user', array( self::class, 'stash_rest_password' ), 10, 1 );
		add_action( 'profile_update', array( self::class, 'on_profile_update' ), 10, 2 );
	}

	/**
	 * `wp_set_password`: the password was written for `$user_id`.
	 *
	 * @param mixed $password The plaintext just set.
	 * @param mixed $user_id
	 */
	public static function on_password_set(
		#[\SensitiveParameter]
		$password,
		$user_id = 0
	): void {
		try {
			// Core rehashes an outdated hash while signing the account in; same password.
			if ( doing_filter( 'authenticate' ) ) {
				return;
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $e );
			return;
		}

		self::check( (int) $user_id, $password, true );
	}

	/**
	 * `after_password_reset`: the lost-password flow finished.
	 *
	 * @param mixed $user
	 * @param mixed $new_pass
	 */
	public static function on_password_reset(
		$user,
		#[\SensitiveParameter]
		$new_pass = ''
	): void {
		if ( $user instanceof \WP_User ) {
			self::check( (int) $user->ID, $new_pass, true );
		}
	}

	/**
	 * `password_reset` (WordPress < 6.2): a reset form is about to write `$new_pass`. Kept
	 * for {@see self::flush_reset()}; never judged here, since the write may still fail.
	 *
	 * @param mixed $user
	 * @param mixed $new_pass
	 */
	public static function stash_reset(
		$user,
		#[\SensitiveParameter]
		$new_pass = ''
	): void {
		if ( ! $user instanceof \WP_User || ! is_string( $new_pass ) || '' === $new_pass ) {
			return;
		}

		$user_id = (int) $user->ID;
		if ( $user_id <= 0 || isset( self::$checked[ $user_id ] ) ) {
			return;
		}

		try {
			if ( ! LoginHardening::checking_passwords_on_update() ) {
				return;
			}

			self::$reset[ $user_id ] = $new_pass;
			if ( ! self::$reset_flush_hooked ) {
				self::$reset_flush_hooked = true;
				add_action( 'shutdown', array( self::class, 'flush_reset' ), 0 );
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $e );
		}
	}

	/**
	 * `shutdown` (WordPress < 6.2): judge the resets of this request that reached the
	 * table. One `after_password_reset` already judged is gone from the list; a password
	 * that does not verify was never written, or was replaced since, and is not judged.
	 */
	public static function flush_reset(): void {
		$reset       = self::$reset;
		self::$reset = array();

		foreach ( $reset as $user_id => $password ) {
			unset( $reset[ $user_id ] );

			if ( self::saved( (int) $user_id, $password ) ) {
				self::check( (int) $user_id, $password, true );
			}
		}
		unset( $password );
	}

	/**
	 * `user_register`: a new account. Kept for {@see self::flush_created()} when the
	 * creation is in scope ({@see self::creation_in_scope()}); never judged here, since
	 * the account's roles may not be final yet.
	 *
	 * @param mixed $user_id
	 * @param mixed $userdata What `wp_insert_user()` was given, password in plaintext.
	 */
	public static function on_user_register(
		$user_id,
		#[\SensitiveParameter]
		$userdata = array()
	): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! is_array( $userdata ) || ! isset( $userdata['user_pass'] )
			|| ! is_string( $userdata['user_pass'] ) || '' === $userdata['user_pass'] || isset( self::$checked[ $user_id ] ) ) {
			return;
		}

		try {
			if ( ! self::creation_in_scope() || ! LoginHardening::checking_passwords_on_update() ) {
				return;
			}

			if ( count( self::$created ) >= self::MAX_CREATED ) {
				if ( ! self::$overflow_logged ) {
					self::$overflow_logged = true;
					Logger::log_debug( 'Weak password check: account creations past the per-request limit are left to the scheduled scan.' );
				}
				return;
			}

			self::$created[ $user_id ] = $userdata['user_pass'];
			if ( ! self::$flush_hooked ) {
				self::$flush_hooked = true;
				add_action( 'shutdown', array( self::class, 'flush_created' ), 0 );
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $e );
		}
	}

	/**
	 * `shutdown`: judge the accounts created in this request, now that every role
	 * assignment of the request has run. Nothing to resolve — a new account has no
	 * finding. A password that no longer verifies was replaced later in the request by
	 * a path this class does not see, and is not judged.
	 */
	public static function flush_created(): void {
		$created       = self::$created;
		self::$created = array();

		foreach ( $created as $user_id => $password ) {
			unset( $created[ $user_id ] );

			if ( self::saved( (int) $user_id, $password ) ) {
				self::check( (int) $user_id, $password, false );
			}
		}
		unset( $password );
	}

	/**
	 * Whether `$password` is what the account's stored hash now holds.
	 *
	 * @param mixed $password
	 */
	private static function saved(
		int $user_id,
		#[\SensitiveParameter]
		$password
	): bool {
		try {
			$user = get_userdata( $user_id );

			return $user instanceof \WP_User && is_string( $password ) && wp_check_password( $password, $user->user_pass, $user_id );
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Weak password check: the saved password could not be confirmed.', array( 'exception' => get_class( $e ) ) );

			return false;
		}
	}

	/**
	 * `user_profile_update_errors`: the Profile / Edit User form, before
	 * `wp_update_user()` hashes. Stashed only; `profile_update` decides. `edit_user()`
	 * copies `$_POST['pass1']` into `user_pass` with its slashes, so the password as
	 * typed is the unslashed value.
	 *
	 * @param mixed $errors
	 * @param mixed $update Whether an existing account is being saved.
	 * @param mixed $user   The account as submitted; `user_pass` is set only when the
	 *                      form changes the password.
	 */
	public static function stash_profile_password(
		$errors,
		$update = false,
		#[\SensitiveParameter]
		$user = null
	): void {
		if ( (bool) $update && is_object( $user ) && ! empty( $user->ID ) && isset( $user->user_pass ) ) {
			self::stash( (int) $user->ID, is_string( $user->user_pass ) ? wp_unslash( $user->user_pass ) : null );
		}
	}

	/**
	 * `rest_pre_insert_user`: a REST update carrying a password, before
	 * `wp_update_user()` hashes. Stashed only; `profile_update` decides. REST parameters
	 * arrive unslashed, so the value is the password as typed — the controller slashes
	 * it on its way to `wp_update_user()`.
	 *
	 * @param mixed $prepared_user
	 * @return mixed The prepared user, unchanged.
	 */
	public static function stash_rest_password(
		#[\SensitiveParameter]
		$prepared_user
	) {
		if ( is_object( $prepared_user ) && ! empty( $prepared_user->ID ) && isset( $prepared_user->user_pass ) ) {
			self::stash( (int) $prepared_user->ID, $prepared_user->user_pass );
		}

		return $prepared_user;
	}

	/**
	 * `profile_update`: the save went through. Acts on a stashed password only when the
	 * stored hash changed and the stash verifies against it — what was checked is what
	 * was saved. Both stashing paths hand `wp_update_user()` a slashed value, and that
	 * slashed form is what core hashed, so it is the one verified; the rules judge the
	 * password as typed.
	 *
	 * @param mixed $user_id
	 * @param mixed $old_user_data The account before the save.
	 */
	public static function on_profile_update( $user_id, $old_user_data = null ): void {
		$user_id = (int) $user_id;
		if ( ! isset( self::$stash[ $user_id ] ) ) {
			return;
		}

		$password = self::$stash[ $user_id ];
		unset( self::$stash[ $user_id ] );

		try {
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User
				|| ( is_object( $old_user_data ) && isset( $old_user_data->user_pass ) && $old_user_data->user_pass === $user->user_pass )
				|| ! wp_check_password( wp_slash( $password ), $user->user_pass, $user_id ) ) {
				return;
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Weak password check: the saved password could not be confirmed.', array( 'exception' => get_class( $e ) ) );
			return;
		}

		self::check( $user_id, $password, true );
	}

	/** Forget the request's state. For tests: one PHPUnit process spans many requests. */
	public static function reset(): void {
		self::$stash              = array();
		self::$created            = array();
		self::$reset              = array();
		self::$flush_hooked       = false;
		self::$reset_flush_hooked = false;
		self::$overflow_logged    = false;
		self::$checked            = array();
		self::$resolve            = null;
	}

	/**
	 * Keep a submitted password until `profile_update` confirms the save — and only
	 * while the check is on, so nothing is held for a check that will not run.
	 *
	 * @param mixed $password
	 */
	private static function stash(
		int $user_id,
		#[\SensitiveParameter]
		$password
	): void {
		if ( $user_id <= 0 || ! is_string( $password ) || '' === $password || isset( self::$checked[ $user_id ] ) ) {
			return;
		}

		try {
			if ( LoginHardening::checking_passwords_on_update() ) {
				self::$stash[ $user_id ] = $password;
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $e );
		}
	}

	/**
	 * Whether an account creation is evaluated: by someone who may create users, or
	 * from WP-CLI, where whoever runs the command operates the installation. A visitor
	 * registering themselves is neither.
	 */
	private static function creation_in_scope(): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'create_users' );
	}

	/** Log a failure by exception class only: an exception message is not ours to vouch for. */
	private static function log_failure( \Throwable $e ): void {
		Logger::log_warning( 'Weak password check: the verdict could not be recorded.', array( 'exception' => get_class( $e ) ) );
	}

	/**
	 * Check one password for one account, once per request, and hand the verdict on.
	 *
	 * @param mixed $password
	 * @param bool  $resolve_if_strong Whether a strong verdict resolves an open finding
	 *                                 (false for a new account, which has none).
	 */
	private static function check(
		int $user_id,
		#[\SensitiveParameter]
		$password,
		bool $resolve_if_strong
	): void {
		if ( $user_id <= 0 || ! is_string( $password ) || '' === $password || isset( self::$checked[ $user_id ] ) ) {
			return;
		}

		try {
			if ( ! LoginHardening::checking_passwords_on_update() ) {
				return;
			}

			self::$checked[ $user_id ] = true;
			unset( self::$stash[ $user_id ], self::$created[ $user_id ], self::$reset[ $user_id ] );

			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User || ! WeakPasswordFindingService::eligible( $user ) ) {
				return;
			}

			$weak = array() !== WeakPasswordRules::reasons( $password, self::identity( $user ) );
			unset( $password );

			if ( null === self::$resolve ) {
				return;
			}

			$service = ( self::$resolve )();
			if ( $weak ) {
				$service->record_weak( $user );
			} elseif ( $resolve_if_strong ) {
				$service->resolve( $user );
			}
		} catch ( \Throwable $e ) {
			self::log_failure( $e );
		}
	}

	/**
	 * What the password must not repeat: the account's own names and the site's —
	 * this blog's and, on a network, the main site's. Shared with {@see StrongPasswordGuard},
	 * so a password it accepts is never reported here as weak.
	 *
	 * @param \WP_User|object $user
	 * @return array{login: string, email: string, names: string[], site_names: string[], site_hosts: string[]}
	 */
	public static function identity( $user ): array {
		$network = ScanSites::network_identity();

		return array(
			'login'      => (string) ( $user->user_login ?? '' ),
			'email'      => (string) ( $user->user_email ?? '' ),
			'names'      => array( (string) ( $user->display_name ?? '' ), (string) ( $user->user_nicename ?? '' ) ),
			'site_names' => array( CheckFinding::plain_text( (string) get_bloginfo( 'name' ) ), (string) $network['name'] ),
			'site_hosts' => array( (string) wp_parse_url( home_url(), PHP_URL_HOST ), (string) $network['host'] ),
		);
	}
}
