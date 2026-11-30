<?php

namespace Durabl\Plugin\ActionLog;

use Durabl\Plugin\LoginSecurity\PasskeyRegisteredNotice;
use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Model\Passkey;
use Durabl\Plugin\Service\ActionLogsService;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * Authentication events beyond the sign-ins themselves (those are read from Login
 * Security's history): second factors and passkeys set up, changed and removed — by the
 * account holder or by an administrator — application passwords, sign-outs, a session
 * an administrator ended, and a password the sign-in check found in a known data breach.
 *
 * Login Security reports its own changes through {@see self::HOOK}, so it never depends
 * on the log.
 */
final class AuthEvents {

	/** `do_action( HOOK, $type, \WP_User $account, array $data )`, after the change is made. */
	public const HOOK = DURABL_PREFIX . 'login_security_event';

	public const TWO_FACTOR_ENABLED         = 'two_factor_enabled';
	public const TWO_FACTOR_CHANGED         = 'two_factor_changed';
	public const TWO_FACTOR_DISABLED        = 'two_factor_disabled';
	public const TWO_FACTOR_RESET           = 'two_factor_reset';
	public const RECOVERY_CODES_REGENERATED = 'recovery_codes_regenerated';
	public const PASSKEY_ADDED              = 'passkey_added';
	public const PASSKEY_REMOVED            = 'passkey_removed';
	public const PASSKEYS_REMOVED           = 'passkeys_removed';
	public const PASSWORD_SIGN_IN_ENABLED   = 'password_sign_in_enabled';
	public const PASSWORD_SIGN_IN_DISABLED  = 'password_sign_in_disabled';
	public const APP_PASSWORD_CREATED       = 'application_password_created';
	public const APP_PASSWORD_DELETED       = 'application_password_deleted';
	public const LOGGED_OUT                 = 'user_logged_out';
	public const PASSWORD_COMPROMISED       = 'password_compromised_at_sign_in';
	public const SESSION_ENDED              = 'session_ended';
	public const ALL_SESSIONS_ENDED         = 'all_sessions_ended';

	/** @var callable(): ActionLogsService */
	private static $log;

	/**
	 * Hook the events; `$log` resolves the action log when one fires.
	 *
	 * @param callable(): ActionLogsService $log
	 */
	public static function register_hooks( callable $log ): void {
		self::$log = $log;

		add_action( self::HOOK, array( self::class, 'on_event' ), 10, 3 );
		add_action( PasskeyRegisteredNotice::HOOK, array( self::class, 'on_passkey_added' ), 10, 2 );
		add_action( 'wp_create_application_password', array( self::class, 'on_app_password_created' ), 10, 2 );
		add_action( 'wp_delete_application_password', array( self::class, 'on_app_password_deleted' ), 10, 2 );
		add_action( 'wp_logout', array( self::class, 'on_logout' ) );
	}

	/**
	 * {@see self::HOOK}.
	 *
	 * @param string               $type
	 * @param \WP_User             $account
	 * @param array<string, mixed> $data
	 */
	public static function on_event( $type, $account, $data = array() ): void {
		if ( $account instanceof \WP_User ) {
			self::add( (string) $type, $account, is_array( $data ) ? $data : array() );
		}
	}

	/**
	 * A passkey was registered.
	 *
	 * @param \WP_User $user
	 * @param Passkey  $passkey
	 */
	public static function on_passkey_added( $user, $passkey ): void {
		if ( $user instanceof \WP_User ) {
			self::add( self::PASSKEY_ADDED, $user, array( 'label' => $passkey instanceof Passkey ? $passkey->label : '' ) );
		}
	}

	/**
	 * `wp_create_application_password` (WordPress 5.6+).
	 *
	 * @param int                  $user_id
	 * @param array<string, mixed> $item
	 */
	public static function on_app_password_created( $user_id, $item = array() ): void {
		self::add_for_id( self::APP_PASSWORD_CREATED, (int) $user_id, array( 'label' => is_array( $item ) ? (string) ( $item['name'] ?? '' ) : '' ) );
	}

	/**
	 * `wp_delete_application_password` (WordPress 5.6+).
	 *
	 * @param int                  $user_id
	 * @param array<string, mixed> $item
	 */
	public static function on_app_password_deleted( $user_id, $item = array() ): void {
		self::add_for_id( self::APP_PASSWORD_DELETED, (int) $user_id, array( 'label' => is_array( $item ) ? (string) ( $item['name'] ?? '' ) : '' ) );
	}

	/**
	 * `wp_logout`. The session is gone by then, so the account is named as the actor.
	 *
	 * @param int $user_id Passed from WordPress 5.5.
	 */
	public static function on_logout( $user_id = 0 ): void {
		$user = get_userdata( (int) $user_id );
		if ( $user instanceof \WP_User && null !== self::$log ) {
			( self::$log )()->act_as( $user->ID );
			self::add( self::LOGGED_OUT, $user );
		}
	}

	/**
	 * The label and description of one of these events, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		$user  = $event->subject;
		$label = (string) ( $event->data['label'] ?? '' );

		switch ( $event->type ) {
			case self::TWO_FACTOR_ENABLED:
				/* translators: 1: username, 2: "an authenticator app" or "email codes". */
				return array( __( '2FA activated on user', 'durabl' ), sprintf( __( 'Two-factor authentication with %2$s was turned on for %1$s', 'durabl' ), $user, self::method_name( $event ) ) );
			case self::TWO_FACTOR_CHANGED:
				/* translators: 1: username, 2: "an authenticator app" or "email codes". */
				return array( __( '2FA method changed', 'durabl' ), sprintf( __( 'The second factor of %1$s is now %2$s', 'durabl' ), $user, self::method_name( $event ) ) );
			case self::TWO_FACTOR_DISABLED:
				/* translators: %s: username. */
				return array( __( '2FA deactivated on user', 'durabl' ), sprintf( __( 'Two-factor authentication was turned off for %s', 'durabl' ), $user ) );
			case self::TWO_FACTOR_RESET:
				/* translators: %s: username. */
				return array( __( '2FA reset by administrator', 'durabl' ), sprintf( __( 'An administrator reset two-factor authentication for %s and signed the account out everywhere', 'durabl' ), $user ) );
			case self::RECOVERY_CODES_REGENERATED:
				/* translators: %s: username. */
				return array( __( 'Backup codes regenerated', 'durabl' ), sprintf( __( 'New backup codes were issued to %s; the old ones no longer work', 'durabl' ), $user ) );
			case self::PASSKEY_ADDED:
				/* translators: 1: passkey name, 2: username. */
				return array( __( 'Passkey added', 'durabl' ), sprintf( __( 'The passkey "%1$s" was added to %2$s', 'durabl' ), $label, $user ) );
			case self::PASSKEY_REMOVED:
				/* translators: %s: username. */
				return array( __( 'Passkey removed', 'durabl' ), sprintf( __( 'A passkey was removed from %s', 'durabl' ), $user ) );
			case self::PASSKEYS_REMOVED:
				/* translators: 1: number of passkeys, 2: username. */
				return array( __( 'Passkeys removed by administrator', 'durabl' ), sprintf( __( 'An administrator removed %1$d passkeys from %2$s and signed the account out everywhere', 'durabl' ), (int) ( $event->data['count'] ?? 0 ), $user ) );
			case self::PASSWORD_SIGN_IN_ENABLED:
				/* translators: %s: username. */
				return array( __( 'Password sign-in turned on', 'durabl' ), sprintf( __( '%s can sign in with a password again', 'durabl' ), $user ) );
			case self::PASSWORD_SIGN_IN_DISABLED:
				/* translators: %s: username. */
				return array( __( 'Password sign-in turned off', 'durabl' ), sprintf( __( '%s now signs in with passkeys only', 'durabl' ), $user ) );
			case self::APP_PASSWORD_CREATED:
				/* translators: 1: application password name, 2: username. */
				return array( __( 'Application password created', 'durabl' ), sprintf( __( 'The application password "%1$s" was created for %2$s', 'durabl' ), $label, $user ) );
			case self::APP_PASSWORD_DELETED:
				/* translators: 1: application password name, 2: username. */
				return array( __( 'Application password revoked', 'durabl' ), sprintf( __( 'The application password "%1$s" of %2$s was revoked', 'durabl' ), $label, $user ) );
			case self::LOGGED_OUT:
				/* translators: %s: username. */
				return array( __( 'User logged out', 'durabl' ), sprintf( __( '%s signed out', 'durabl' ), $user ) );
			case self::SESSION_ENDED:
				/* translators: %s: username. */
				return array( __( 'User session ended', 'durabl' ), sprintf( __( 'One session of %s was ended from Login Security → Activity', 'durabl' ), $user ) );
			case self::ALL_SESSIONS_ENDED:
				// One entry per batch of the run: a large installation is signed out in several.
				$ended    = (int) ( $event->data['ended_sessions'] ?? 0 );
				$accounts = (int) ( $event->data['accounts'] ?? 0 );
				$skipped  = (int) ( $event->data['skipped'] ?? 0 );

				return array(
					__( 'Users logged out', 'durabl' ),
					Sentences::join(
						/* translators: %d: number of sessions. */
						sprintf( _n( 'Log out all users in Login Security → Activity ended %d session, except the administrator\'s current session', 'Log out all users in Login Security → Activity ended %d sessions, except the administrator\'s current session', $ended, 'durabl' ), $ended ),
						/* translators: %d: number of users. */
						sprintf( _n( '%d user was signed out', '%d users were signed out', $accounts, 'durabl' ), $accounts ),
						$skipped > 0
							/* translators: %d: number of users. */
							? sprintf( _n( '%d user this administrator may not manage stayed signed in', '%d users this administrator may not manage stayed signed in', $skipped, 'durabl' ), $skipped )
							: ''
					),
				);
			case self::PASSWORD_COMPROMISED:
				/* translators: %s: username. */
				return array( __( 'Compromised password detected', 'durabl' ), sprintf( __( '%s signed in with a password found in a known data breach; a password reset is now required', 'durabl' ), $user ) );
		}

		return array();
	}

	private static function method_name( ActionLogEvent $event ): string {
		return 'email' === ( $event->data['method'] ?? '' ) ? __( 'email codes', 'durabl' ) : __( 'an authenticator app', 'durabl' );
	}

	/**
	 * Record an event about an account given by id.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add_for_id( string $type, int $user_id, array $data ): void {
		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User ) {
			self::add( $type, $user, $data );
		}
	}

	/**
	 * Record one event about an account, named by its login.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add( string $type, \WP_User $user, array $data = array() ): void {
		if ( null !== self::$log ) {
			( self::$log )()->add( ActionLogsService::CATEGORY_AUTHENTICATION, $type, $user->user_login, array( 'user_id' => $user->ID ) + $data );
		}
	}
}
