<?php

namespace Durabl\Plugin\Notifications\Events\Login;

use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Notifications\Events\DeferredDispatch;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationEvent;

defined( 'ABSPATH' ) || exit;

/**
 * `login.new_admin`: a user was created with, or granted, the Administrator role.
 *
 * Sources are core's own role hooks — `set_user_role` (account creation and the role dropdown),
 * `add_user_role` and, on a network, `granted_super_admin` (role `super_admin`). Hooks of every
 * writer fire them: the Users screen, a REST call, WP-CLI, another plugin's code. A change that
 * leaves the account an administrator it already was (`set_user_role` with the role among the old
 * ones) is not an event, and one account and role is one event per request, whichever hooks
 * reported it.
 *
 * **Site initialization is not an event.** Creating a site makes its owner the site's administrator
 * (`add_user_to_blog( $site, $owner, 'administrator' )`); that assignment is skipped, and only that one:
 * - WordPress 5.1+: core assigns the role inside its own `wp_initialize_site` handler (priority 10).
 *   `on_site_initializing()` (priority 9) opens a window for that site and its owner, and
 *   `on_site_initialized()` (priority 11) closes it. An administrator assignment of that owner on that
 *   site inside the window is skipped.
 * - WordPress < 5.1: `wpmu_create_blog()` assigns the role first and fires `wpmu_new_blog` with the
 *   site and the owner afterwards, and it leaves `wp_installing()` true for the rest of the request. An
 *   assignment made while `wp_installing()` is true is therefore held, keyed by site and account,
 *   `on_legacy_new_blog()` drops the held one of the created site's owner, and the rest is queued on
 *   `shutdown` before {@see DeferredDispatch} sends.
 * `wp_installing()` alone is not the test: `wp-activate.php` defines `WP_INSTALLING`, and an invited
 * administrator activated there (`add_new_user_to_blog()`) is a real event.
 *
 * `created_by` is the signed-in user, '' for WP-CLI, cron or a visitor; an account that made itself
 * an administrator is not its own author. The hot path is one string comparison: the switch is read
 * only for the administrator role.
 */
final class NewAdminNotifier {

	public const ROLE_ADMINISTRATOR = 'administrator';
	public const ROLE_SUPER_ADMIN   = 'super_admin';

	/**
	 * The `<user id>|<role>` pairs queued in this request.
	 *
	 * @var array<string, true>
	 */
	private static $seen = array();

	/**
	 * `<site id>|<user id>` of the site initialization in progress (WordPress 5.1+), '' outside one.
	 *
	 * @var string
	 */
	private static $initializing = '';

	/**
	 * Administrator assignments made while `wp_installing()` is true on WordPress < 5.1, keyed
	 * `<site id>|<user id>`, each with its user id.
	 *
	 * @var array<string, int>
	 */
	private static $held = array();

	public static function register(): void {
		add_action( 'set_user_role', array( self::class, 'on_set_role' ), 20, 3 );
		add_action( 'add_user_role', array( self::class, 'on_add_role' ), 20, 2 );
		add_action( 'granted_super_admin', array( self::class, 'on_super_admin' ), 20, 1 );
		if ( WpVersion::at_least( '5.1' ) ) {
			// Around core's own `wp_initialize_site` handler (priority 10), which assigns the owner's role.
			add_action( 'wp_initialize_site', array( self::class, 'on_site_initializing' ), 9, 2 );
			add_action( 'wp_initialize_site', array( self::class, 'on_site_initialized' ), 11, 0 );

			return;
		}

		// WordPress < 5.1: `wpmu_new_blog` fires after `wpmu_create_blog()` assigned the owner's role.
		// It is not subscribed to on 5.1+, where it is deprecated and every subscriber costs a notice.
		add_action( 'wpmu_new_blog', array( self::class, 'on_legacy_new_blog' ), 10, 2 );
	}

	/**
	 * `wp_initialize_site` at priority 9: core's handler is about to make `$args['user_id']` the
	 * administrator of `$site`.
	 *
	 * @param mixed $site
	 * @param mixed $args
	 */
	public static function on_site_initializing( $site = null, $args = array() ): void {
		$site_id = is_object( $site ) && isset( $site->id ) ? (int) $site->id : 0;
		$user_id = is_array( $args ) && isset( $args['user_id'] ) ? (int) $args['user_id'] : 0;

		self::$initializing = $site_id > 0 && $user_id > 0 ? self::key( $site_id, $user_id ) : '';
	}

	/** `wp_initialize_site` at priority 11: core's handler is done. */
	public static function on_site_initialized(): void {
		self::$initializing = '';
	}

	/**
	 * `wpmu_new_blog` (WordPress < 5.1): the owner's role assignment held for this site was site
	 * initialization.
	 *
	 * @param mixed $blog_id
	 * @param mixed $user_id
	 */
	public static function on_legacy_new_blog( $blog_id = 0, $user_id = 0 ): void {
		unset( self::$held[ self::key( (int) $blog_id, (int) $user_id ) ] );
	}

	/**
	 * `shutdown`, just before {@see DeferredDispatch}: queue the held assignments that were not site
	 * initialization (WordPress < 5.1).
	 */
	public static function release_held(): void {
		$held       = self::$held;
		self::$held = array();
		foreach ( $held as $user_id ) {
			self::notify( $user_id, self::ROLE_ADMINISTRATOR );
		}
	}

	/**
	 * `set_user_role`.
	 *
	 * @param mixed $user_id
	 * @param mixed $role
	 * @param mixed $old_roles
	 */
	public static function on_set_role( $user_id = 0, $role = null, $old_roles = array() ): void {
		if ( self::ROLE_ADMINISTRATOR !== $role || ( is_array( $old_roles ) && in_array( self::ROLE_ADMINISTRATOR, $old_roles, true ) ) ) {
			return;
		}

		self::administrator_assigned( (int) $user_id );
	}

	/**
	 * `add_user_role`.
	 *
	 * @param mixed $user_id
	 * @param mixed $role
	 */
	public static function on_add_role( $user_id = 0, $role = '' ): void {
		if ( self::ROLE_ADMINISTRATOR === $role ) {
			self::administrator_assigned( (int) $user_id );
		}
	}

	/**
	 * `granted_super_admin`.
	 *
	 * @param mixed $user_id
	 */
	public static function on_super_admin( $user_id = 0 ): void {
		self::notify( (int) $user_id, self::ROLE_SUPER_ADMIN );
	}

	/** Forget what this request queued. For tests. */
	public static function reset(): void {
		self::$seen         = array();
		self::$initializing = '';
		self::$held         = array();
	}

	/**
	 * The administrator role was assigned on the current site: an event unless site initialization did it.
	 */
	private static function administrator_assigned( int $user_id ): void {
		$key = self::key( get_current_blog_id(), $user_id );
		if ( $user_id <= 0 || $key === self::$initializing ) {
			return;
		}

		if ( ! WpVersion::at_least( '5.1' ) && wp_installing() ) {
			// Decided on `wpmu_new_blog`, which comes after the assignment: hold it until the end of the request.
			if ( array() === self::$held ) {
				add_action( 'shutdown', array( self::class, 'release_held' ), DeferredDispatch::PRIORITY - 1, 0 );
			}
			self::$held[ $key ] = $user_id;

			return;
		}

		self::notify( $user_id, self::ROLE_ADMINISTRATOR );
	}

	private static function key( int $site_id, int $user_id ): string {
		return $site_id . '|' . $user_id;
	}

	private static function notify( int $user_id, string $role ): void {
		$key = $user_id . '|' . $role;
		if ( $user_id <= 0 || isset( self::$seen[ $key ] ) || ! EventSettings::is_enabled( EventCatalogue::LOGIN_NEW_ADMIN ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		self::$seen[ $key ] = true;

		$actor           = wp_get_current_user();
		$by_other        = $actor->ID > 0 && $actor->ID !== $user_id;
		$created_by      = $by_other ? LoginEventFacts::login( $actor ) : '';
		$data            = array(
			'user_id'     => $user_id,
			'user_login'  => LoginEventFacts::login( $user ),
			'role'        => $role,
			'created_by'  => $created_by,
			'ip'          => LoginEventFacts::request_ip(),
			'cli'         => defined( 'WP_CLI' ) && WP_CLI,
			// Registered within the last minute: an account created as an administrator, not a promotion.
			'new_account' => isset( $user->user_registered ) && strtotime( (string) $user->user_registered . ' UTC' ) >= time() - MINUTE_IN_SECONDS,
			'occurred_at' => LoginEventFacts::now(),
		);
		$created_by_name = $by_other ? LoginEventFacts::display_name( $actor ) : '';
		if ( '' !== $created_by_name && $created_by_name !== $created_by ) {
			$data['created_by_name'] = $created_by_name;
		}

		$masked = LoginEventFacts::masked_address( (string) ( $user->user_email ?? '' ) );
		if ( '' !== $masked ) {
			$data = array_slice( $data, 0, 2, true ) + array( 'masked_address' => $masked ) + array_slice( $data, 2, null, true );
		}

		DeferredDispatch::queue( new NotificationEvent( EventCatalogue::LOGIN_NEW_ADMIN, $data ) );
	}
}
