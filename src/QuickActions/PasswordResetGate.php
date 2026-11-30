<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\AccountMail;
use Durabl\Plugin\Waf\LoginLimit\LoginHardening;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\OriginAuth;

defined( 'ABSPATH' ) || exit;

/**
 * Holds an account the Reset passwords action marked until it sets a new password.
 * The sign-in breach check marks an account the same way ({@see self::REASON_COMPROMISED}),
 * and only the wording tells the two apart: nobody was signed out then, and no
 * administrator asked for anything.
 *
 * The mark is user meta holding the password hash the account had when it was marked:
 * its presence is the requirement, its value is what the new password must differ from.
 * It goes once the password changes by any route — the reset form, "Lost your password?",
 * an administrator's edit.
 *
 * Every way in is closed while it is there, and the reset form is only ever reached from
 * an emailed link: the password is what the action assumes may have leaked, and so may
 * be a second factor the attacker enrolled or a device they had remembered.
 * - `wp-login.php` with the right password emails the account the link and shows core's
 *   "check your email" screen. No code is asked first: the mailbox is the proof, and
 *   anyone could have asked for the same email through "Lost your password?".
 * - Every other sign-in — the shop form, XML-RPC, a passkey — is refused with a pointer
 *   to "Lost your password?".
 * - An application password is refused, and a session some other plugin creates is
 *   refused at `attach_session_information`.
 *
 * `authenticate` runs at 100, after the login limiter (99), and is registered before the
 * second factor's own callback at the same priority, so a marked account is never asked
 * for a code or offered an enrolment.
 */
class PasswordResetGate {

	public const META = 'durabl_password_reset_required';

	public const ERROR_CODE = 'durabl_password_reset_required';

	/** When the last link was emailed (Unix time). */
	public const META_MAILED = 'durabl_password_reset_mailed_at';

	/**
	 * Why the account was marked: {@see self::REASON_ADMIN} or {@see self::REASON_COMPROMISED}.
	 * It changes what the account is told, never what is enforced, and goes with the mark.
	 */
	public const META_REASON = 'durabl_password_reset_reason';

	/** An administrator ran Reset passwords. */
	public const REASON_ADMIN = 'admin';

	/** The password was found in a known data breach when the account signed in with it. */
	public const REASON_COMPROMISED = 'compromised';

	/**
	 * How long a sent link stands before a sign-in mails a new one. Each email issues a new
	 * reset key and voids the one before it, so without a pause anyone holding the leaked
	 * password could keep the owner's links dead by signing in again and again.
	 */
	public const MAIL_INTERVAL = 900;

	/** @var (callable(class-string): object)|null */
	private static $make;

	/**
	 * Hook the gate in.
	 *
	 * @param callable(class-string): object $make Resolves a service by its class name, only when a marked account signs in.
	 */
	public static function register_hooks( callable $make ): void {
		self::$make = $make;

		add_filter( 'authenticate', array( self::class, 'hold_sign_in' ), 100, 1 );
		add_filter( 'attach_session_information', array( self::class, 'refuse_session' ), 10, 2 );
		add_action( 'wp_authenticate_application_password_errors', array( self::class, 'refuse_application_password' ), 10, 2 );
		add_action( 'validate_password_reset', array( self::class, 'refuse_old_password' ), 10, 2 );
		add_action( 'after_password_reset', array( self::class, 'clear' ), 10, 1 );
		// WooCommerce's My Account reset fires `after_password_reset` only from 10.9 on.
		add_action( 'woocommerce_customer_reset_password', array( self::class, 'clear' ), 10, 1 );
		add_action( 'profile_update', array( self::class, 'clear_on_password_change' ), 10, 2 );
	}

	/**
	 * Mark the account and record why; the latest reason wins, so an administrator's
	 * reset of an account marked for a breach tells it about the administrator.
	 *
	 * @param string $reason {@see self::REASON_ADMIN} or {@see self::REASON_COMPROMISED}.
	 * @return bool Whether the account is marked: `update_user_meta()` also answers false for a mark already there.
	 */
	public static function require_for( \WP_User $user, string $reason = self::REASON_ADMIN ): bool {
		$marked = false !== update_user_meta( $user->ID, self::META, $user->user_pass )
			|| (string) get_user_meta( $user->ID, self::META, true ) === $user->user_pass;

		if ( $marked ) {
			update_user_meta( $user->ID, self::META_REASON, $reason );
		}

		return $marked;
	}

	public static function required( int $user_id ): bool {
		return '' !== (string) get_user_meta( $user_id, self::META, true );
	}

	/** Why the account was marked; a mark from before the reason was stored is an administrator's. */
	public static function reason( int $user_id ): string {
		return self::REASON_COMPROMISED === get_user_meta( $user_id, self::META_REASON, true )
			? self::REASON_COMPROMISED
			: self::REASON_ADMIN;
	}

	/**
	 * Keep a marked account from signing in.
	 *
	 * @param \WP_User|\WP_Error|mixed $user What the chain resolved so far.
	 * @return \WP_User|\WP_Error|mixed
	 */
	public static function hold_sign_in( $user ) {
		if ( ! $user instanceof \WP_User || ! self::required( (int) $user->ID ) ) {
			return $user;
		}

		// While login errors are masked the redirect would tell a right password from a
		// wrong one just as the refusal text does: the link is still mailed, and the
		// refusal below reaches the form as the mask's one sentence.
		if ( self::is_login_submission() && self::link_on_its_way( $user ) && ! LoginHardening::masking() ) {
			wp_safe_redirect( add_query_arg( 'checkemail', 'confirm', wp_login_url() ) );
			exit;
		}

		if ( self::compromised( (int) $user->ID ) ) {
			return new \WP_Error(
				self::ERROR_CODE,
				sprintf(
					/* translators: %s: URL of the "Lost your password?" form. */
					__( '<strong>Error:</strong> Your password was found in a known data breach and must be changed. <a href="%s">Set a new password</a> to sign in.', 'durabl' ),
					esc_url( wp_lostpassword_url() )
				)
			);
		}

		return new \WP_Error(
			self::ERROR_CODE,
			sprintf(
				/* translators: %s: URL of the "Lost your password?" form. */
				__( '<strong>Error:</strong> An administrator requires you to set a new password. <a href="%s">Set a new password</a> to sign in again.', 'durabl' ),
				esc_url( wp_lostpassword_url() )
			)
		);
	}

	/**
	 * Refuse a session another plugin creates for a marked account.
	 *
	 * @param array<string, mixed> $session The session being created.
	 * @param int|null             $user_id Its account.
	 * @return array<string, mixed>
	 */
	public static function refuse_session( $session, $user_id = null ) {
		if ( is_numeric( $user_id ) && self::required( (int) $user_id ) ) {
			wp_die(
				self::compromised( (int) $user_id )
					? esc_html__( 'Your password was found in a known data breach. Set a new password before you sign in.', 'durabl' )
					: esc_html__( 'An administrator requires you to set a new password before you sign in again', 'durabl' ),
				'',
				array( 'response' => 403 )
			);
		}

		return $session;
	}

	/**
	 * Refuse an application password for a marked account.
	 *
	 * @param \WP_Error     $error Errors core collects for the application password.
	 * @param \WP_User|null $user  Its account.
	 */
	public static function refuse_application_password( $error, $user = null ): void {
		if ( $error instanceof \WP_Error && $user instanceof \WP_User && self::required( (int) $user->ID ) ) {
			$error->add(
				self::ERROR_CODE,
				self::compromised( (int) $user->ID )
					? __( 'The password of this account was found in a known data breach and must be changed first.', 'durabl' )
					: __( 'An administrator requires this account to set a new password first.', 'durabl' )
			);
		}
	}

	/**
	 * Refuse the password the account had when it was marked.
	 *
	 * @param \WP_Error                $errors Errors of the reset form.
	 * @param \WP_User|\WP_Error|mixed $user   The account the reset key resolved to.
	 */
	public static function refuse_old_password( $errors, $user = null ): void {
		if ( ! $errors instanceof \WP_Error || ! $user instanceof \WP_User ) {
			return;
		}

		$old = (string) get_user_meta( $user->ID, self::META, true );
		if ( '' === $old ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- the reset form's own fields, compared with a hash and never stored; core hashes the slashed form, so both spellings are checked.
		// `pass1` is core's reset form, `password_1` WooCommerce's.
		foreach ( array( 'pass1', 'password_1' ) as $field ) {
			$posted = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? $_POST[ $field ] : '';
			if ( '' !== $posted && ( wp_check_password( $posted, $old ) || wp_check_password( wp_unslash( $posted ), $old ) ) ) {
				$errors->add( self::ERROR_CODE, __( '<strong>Error:</strong> Choose a password different from your previous one', 'durabl' ) );
				return;
			}
		}
		// phpcs:enable
	}

	/**
	 * Drop the mark once a reset went through.
	 *
	 * @param \WP_User|mixed $user The account that reset its password.
	 */
	public static function clear( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::drop_mark( (int) $user->ID );
		}
	}

	/**
	 * Drop the mark when a save changed the password.
	 *
	 * @param int            $user_id       The saved account.
	 * @param \WP_User|mixed $old_user_data The account as it was before the save.
	 */
	public static function clear_on_password_change( $user_id, $old_user_data = null ): void {
		if ( ! $old_user_data instanceof \WP_User || ! self::required( (int) $user_id ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );
		if ( $user instanceof \WP_User && $user->user_pass !== $old_user_data->user_pass ) {
			self::drop_mark( (int) $user_id );
		}
	}

	/** The mark, its reason and the mailed-at stamp go together. */
	private static function drop_mark( int $user_id ): void {
		delete_user_meta( $user_id, self::META );
		delete_user_meta( $user_id, self::META_REASON );
		delete_user_meta( $user_id, self::META_MAILED );
	}

	/**
	 * Make sure the account has a live link to core's reset form: true when one was sent
	 * now or within {@see self::MAIL_INTERVAL}.
	 *
	 * A sign-in and the queued email can reach this for one account at once, and each new
	 * key voids the last, so the check and the send run under a per-account lock; whoever
	 * waits finds the link already on its way.
	 *
	 * @param string|null $site The site name to show; the current one when null.
	 */
	public static function email_link( \WP_User $user, AccountMail $mail, bool $credentials_removed = false, ?string $site = null ): bool {
		$lock = 'password_reset_mail_' . $user->ID;
		$send = static function () use ( $user, $mail, $credentials_removed, $site ): bool {
			return self::mailed_recently( (int) $user->ID ) || self::send_link( $user, $mail, $credentials_removed, $site );
		};

		$sent = NamedLock::with_network( $lock, 0, $send );
		if ( null !== $sent ) {
			return $sent;
		}

		// Someone else is mailing this account right now. A server without advisory locks
		// refuses every lock and nobody holds this one: send unserialised then.
		return NamedLock::held_network( $lock ) || $send();
	}

	private static function send_link( \WP_User $user, AccountMail $mail, bool $credentials_removed, ?string $site ): bool {
		// wp-config.php may build the site URL from the request's Host: a reset key is mailed only on a saved host.
		$login_url = network_site_url( 'wp-login.php', 'login' );
		if ( '' === OriginAuth::blog_saved_host_url( $login_url, is_multisite() ? (int) Network::main_site_id() : 0 ) ) {
			Logger::log_warning( '[quick-actions] password reset email not sent: the login URL is not on a saved host', array( 'domain' => OriginAuth::normalize_host( (string) wp_parse_url( $login_url, PHP_URL_HOST ) ) ) );
			return false;
		}

		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return false;
		}

		$url         = self::reset_url( $user, $key );
		$site        = $site ?? self::site_name();
		$compromised = self::compromised( (int) $user->ID );

		$sent = $mail->send_template(
			$user,
			(string) $user->user_email,
			'password-reset',
			array(
				'site'                => $site,
				'reset_url'           => $url,
				'compromised'         => $compromised,
				'credentials_removed' => $credentials_removed,
			),
			'quick_action_password_reset'
		);

		if ( $sent ) {
			update_user_meta( $user->ID, self::META_MAILED, time() );
		}

		return $sent;
	}

	/** Whether the account was marked for a breached password rather than by an administrator. */
	private static function compromised( int $user_id ): bool {
		return self::REASON_COMPROMISED === self::reason( $user_id );
	}

	/** Whether a link went out within {@see self::MAIL_INTERVAL}; a new one would void it. */
	public static function mailed_recently( int $user_id ): bool {
		$at = (int) get_user_meta( $user_id, self::META_MAILED, true );

		return $at > 0 && time() - $at < self::MAIL_INTERVAL;
	}

	/** Whether the account has a live link: one sent within MAIL_INTERVAL, or one sent now. */
	private static function link_on_its_way( \WP_User $user ): bool {
		if ( self::mailed_recently( (int) $user->ID ) ) {
			return true;
		}

		$mail = null !== self::$make ? ( self::$make )( AccountMail::class ) : null;

		return $mail instanceof AccountMail && self::email_link( $user, $mail );
	}

	/** The current site's name, as the email shows it. */
	public static function site_name(): string {
		return wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
	}

	public static function reset_url( \WP_User $user, string $key ): string {
		return network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $user->user_login ), 'login' );
	}

	/** Whether this is `wp-login.php`'s own login POST. */
	private static function is_login_submission(): bool {
		return isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow']
			&& function_exists( 'login_header' )
			&& 'login' === ( $GLOBALS['action'] ?? '' );
	}
}
