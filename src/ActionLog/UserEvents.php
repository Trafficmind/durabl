<?php

namespace Durabl\Plugin\ActionLog;

use Durabl\Plugin\Model\ActionLogEvent;
use Durabl\Plugin\Service\ActionLogsService;

defined( 'ABSPATH' ) || exit;

/**
 * Users & permissions events: accounts created, deleted and changed, roles added and
 * removed, super admin rights granted and revoked.
 *
 * Hooked on every request but cheap: the log is resolved only when one of these fires.
 */
final class UserEvents {

	public const USER_CREATED        = 'user_created';
	public const USER_DELETED        = 'user_deleted';
	public const ROLE_ADDED          = 'role_added';
	public const ROLE_REMOVED        = 'role_removed';
	public const EMAIL_CHANGED       = 'user_email_changed';
	public const PASSWORD_CHANGED    = 'user_password_changed';
	public const PASSWORD_RESET      = 'user_password_reset';
	public const SUPER_ADMIN_GRANTED = 'super_admin_granted';
	public const SUPER_ADMIN_REVOKED = 'super_admin_revoked';

	/** @var callable(): ActionLogsService */
	private static $log;

	/**
	 * Role events of accounts being created, by user: `wp_insert_user()` sets the role
	 * before `user_register`, and the log should read "created", then "role added".
	 *
	 * @var array<int, array<int, array{0: string, 1: string}>>
	 */
	private static $pending_roles = array();

	/** @var bool Whether `wp_insert_user()` is creating an account right now. */
	private static $creating = false;

	/**
	 * Role events already recorded in this request, keyed `user|type|role`: `set_role()`
	 * fires `add_user_role`/`remove_user_role` itself on newer WordPress, then `set_user_role`.
	 *
	 * @var array<string, true>
	 */
	private static $seen = array();

	/**
	 * Whether this is a network: `wpmu_create_user()` takes the role `wp_insert_user()`
	 * gave back after `user_register`, so the held roles wait for the end of the request.
	 *
	 * @var bool
	 */
	private static $network = false;

	/**
	 * Hook the events; `$log` resolves the action log when one fires.
	 *
	 * @param callable(): ActionLogsService $log
	 */
	public static function register_hooks( callable $log ): void {
		self::$log     = $log;
		self::$network = is_multisite();

		add_filter( 'wp_pre_insert_user_data', array( self::class, 'on_pre_insert' ), 10, 2 );
		add_action( 'user_register', array( self::class, 'on_register' ) );
		add_action( 'set_user_role', array( self::class, 'on_set_role' ), 10, 3 );
		add_action( 'add_user_role', array( self::class, 'on_add_role' ), 10, 2 );
		add_action( 'remove_user_role', array( self::class, 'on_remove_role' ), 10, 2 );
		add_action( 'profile_update', array( self::class, 'on_profile_update' ), 10, 2 );
		add_action( 'after_password_reset', array( self::class, 'on_password_reset' ) );
		add_action( 'granted_super_admin', array( self::class, 'on_super_admin_granted' ) );
		add_action( 'revoked_super_admin', array( self::class, 'on_super_admin_revoked' ) );
		// On a network `wp_delete_user()` only removes the account from one site; the
		// account itself goes through `wpmu_delete_user()`.
		add_action( self::$network ? 'wpmu_delete_user' : 'delete_user', array( self::class, 'on_delete' ) );
		if ( self::$network ) {
			add_action( 'wpmu_new_user', array( self::class, 'on_network_user_created' ) );
		}
		// Ahead of the log's own write at 10.
		add_action( 'shutdown', array( self::class, 'flush_all' ), 9 );
	}

	/**
	 * `user_register`.
	 *
	 * @param int $user_id
	 */
	public static function on_register( $user_id ): void {
		self::$creating = false;
		self::act_as( (int) $user_id );
		self::add( self::USER_CREATED, (int) $user_id );
		// On a network the roles are written at shutdown, unless `wpmu_new_user` drops them.
		if ( ! self::$network ) {
			self::flush_pending( (int) $user_id );
		}
	}

	/**
	 * `wpmu_new_user`: `wpmu_create_user()` has just removed the role `wp_insert_user()`
	 * gave the account — it has none until it is added to a site, which records its own.
	 *
	 * @param int $user_id
	 */
	public static function on_network_user_created( $user_id ): void {
		unset( self::$pending_roles[ (int) $user_id ] );
		// The same role given on a site later in this request is a new event.
		foreach ( array_keys( self::$seen ) as $key ) {
			if ( 0 === strpos( $key, (int) $user_id . '|' ) ) {
				unset( self::$seen[ $key ] );
			}
		}
	}

	/**
	 * `wp_pre_insert_user_data` (WordPress 4.9+): an account is about to be created.
	 * Returns the data untouched.
	 *
	 * @param array<string, mixed> $data
	 * @param bool                 $update
	 * @return array<string, mixed>
	 */
	public static function on_pre_insert( $data, $update = true ) {
		if ( ! $update ) {
			self::$creating = true;
		}

		return $data;
	}

	/** `shutdown`: the roles no registration in this request picked up. */
	public static function flush_all(): void {
		self::flush_pending( 0 );
	}

	/** Write the roles still waiting, for one account or, with 0, all of them. */
	private static function flush_pending( int $user_id ): void {
		foreach ( self::$pending_roles as $id => $roles ) {
			if ( 0 !== $user_id && $id !== $user_id ) {
				continue;
			}
			unset( self::$pending_roles[ $id ] );
			foreach ( $roles as $event ) {
				self::add( $event[0], $id, array( 'role' => $event[1] ) + ActionLogsService::site() );
			}
		}
	}

	/**
	 * `set_user_role`: the roles the account lost, then the one it got.
	 *
	 * @param int         $user_id
	 * @param string|null $role
	 * @param string[]    $old_roles
	 */
	public static function on_set_role( $user_id, $role = null, $old_roles = array() ): void {
		if ( ! is_string( $role ) ) {
			return;
		}

		$old_roles = is_array( $old_roles ) ? $old_roles : array();

		foreach ( $old_roles as $old ) {
			if ( $old !== $role ) {
				self::role_event( self::ROLE_REMOVED, (int) $user_id, (string) $old );
			}
		}
		if ( '' !== $role && ! in_array( $role, $old_roles, true ) ) {
			// No roles before is also how WordPress below 4.9 creates an account.
			self::role_event( self::ROLE_ADDED, (int) $user_id, $role, array() === $old_roles );
		}
	}

	/**
	 * `add_user_role`.
	 *
	 * @param int    $user_id
	 * @param string $role
	 */
	public static function on_add_role( $user_id, $role = '' ): void {
		if ( ! is_scalar( $role ) || '' === (string) $role ) {
			return;
		}

		self::role_event( self::ROLE_ADDED, (int) $user_id, (string) $role );
	}

	/**
	 * `remove_user_role`.
	 *
	 * @param int    $user_id
	 * @param string $role
	 */
	public static function on_remove_role( $user_id, $role = '' ): void {
		if ( ! is_scalar( $role ) || '' === (string) $role ) {
			return;
		}

		self::role_event( self::ROLE_REMOVED, (int) $user_id, (string) $role );
	}

	/**
	 * One role added or removed, once per request whichever hook reported it; held for
	 * `user_register` while the account is being created.
	 */
	private static function role_event( string $type, int $user_id, string $role, bool $new_account = false ): void {
		$key = $user_id . '|' . $type . '|' . $role;
		if ( isset( self::$seen[ $key ] ) ) {
			return;
		}
		self::$seen[ $key ] = true;

		if ( self::$creating || $new_account ) {
			self::$pending_roles[ $user_id ][] = array( $type, $role );
			return;
		}
		self::add( $type, $user_id, array( 'role' => $role ) + ActionLogsService::site() );
	}

	/**
	 * Only the changes worth a record; the addresses and passwords themselves are not kept.
	 *
	 * @param int           $user_id
	 * @param \WP_User|null $old_user
	 */
	public static function on_profile_update( $user_id, $old_user = null ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user instanceof \WP_User || ! $old_user instanceof \WP_User ) {
			return;
		}

		if ( $user->user_email !== $old_user->user_email ) {
			self::add( self::EMAIL_CHANGED, (int) $user_id );
		}
		if ( $user->user_pass !== $old_user->user_pass ) {
			self::add( self::PASSWORD_CHANGED, (int) $user_id );
		}
	}

	/**
	 * `after_password_reset`.
	 *
	 * @param \WP_User $user
	 */
	public static function on_password_reset( $user ): void {
		if ( $user instanceof \WP_User ) {
			self::act_as( (int) $user->ID );
			self::add( self::PASSWORD_RESET, (int) $user->ID );
		}
	}

	/**
	 * `granted_super_admin`.
	 *
	 * @param int $user_id
	 */
	public static function on_super_admin_granted( $user_id ): void {
		self::add( self::SUPER_ADMIN_GRANTED, (int) $user_id );
	}

	/**
	 * `revoked_super_admin`.
	 *
	 * @param int $user_id
	 */
	public static function on_super_admin_revoked( $user_id ): void {
		self::add( self::SUPER_ADMIN_REVOKED, (int) $user_id );
	}

	/**
	 * `delete_user` on a single site, `wpmu_delete_user` on a network.
	 *
	 * @param int $user_id
	 */
	public static function on_delete( $user_id ): void {
		self::add( self::USER_DELETED, (int) $user_id );
	}

	/**
	 * The label and description of one of these events, or `[]` for another type.
	 *
	 * @return array{0?: string, 1?: string}
	 */
	public static function texts( ActionLogEvent $event ): array {
		$subject = $event->subject;
		$user_id = (int) ( $event->data['user_id'] ?? 0 );
		$role    = self::role_name( (string) ( $event->data['role'] ?? '' ) );

		switch ( $event->type ) {
			case self::USER_CREATED:
				/* translators: 1: username, 2: user ID. */
				return array( __( 'User created', 'durabl' ), sprintf( __( 'A user with the username %1$s (ID %2$d) was created', 'durabl' ), $subject, $user_id ) );
			case self::USER_DELETED:
				/* translators: 1: username, 2: user ID. */
				return array( __( 'User deleted', 'durabl' ), sprintf( __( 'The user %1$s (ID %2$d) was deleted', 'durabl' ), $subject, $user_id ) );
			case self::ROLE_ADDED:
				/* translators: 1: role name, 2: username. */
				return array( __( 'Role added to user', 'durabl' ), sprintf( __( 'The role %1$s was added to %2$s', 'durabl' ), $role, $subject ) );
			case self::ROLE_REMOVED:
				/* translators: 1: role name, 2: username. */
				return array( __( 'Role removed from user', 'durabl' ), sprintf( __( 'The role %1$s was removed from %2$s', 'durabl' ), $role, $subject ) );
			case self::EMAIL_CHANGED:
				/* translators: %s: username. */
				return array( __( 'Email changed', 'durabl' ), sprintf( __( 'The email address of %s was changed', 'durabl' ), $subject ) );
			case self::PASSWORD_CHANGED:
				/* translators: %s: username. */
				return array( __( 'Password changed', 'durabl' ), sprintf( __( 'The password of %s was changed', 'durabl' ), $subject ) );
			case self::PASSWORD_RESET:
				/* translators: %s: username. */
				return array( __( 'Password reset', 'durabl' ), sprintf( __( 'The password of %s was reset', 'durabl' ), $subject ) );
			case self::SUPER_ADMIN_GRANTED:
				/* translators: %s: username. */
				return array( __( 'Super admin granted', 'durabl' ), sprintf( __( 'Super admin rights were granted to %s', 'durabl' ), $subject ) );
			case self::SUPER_ADMIN_REVOKED:
				/* translators: %s: username. */
				return array( __( 'Super admin revoked', 'durabl' ), sprintf( __( 'Super admin rights were revoked from %s', 'durabl' ), $subject ) );
		}

		return array();
	}

	/** A role's translated name, or the key itself for a role this site does not define. */
	public static function role_name( string $role ): string {
		if ( '' === $role ) {
			return '';
		}
		$names = wp_roles()->get_names();

		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
	}

	/**
	 * A sign-up or a password reset happens signed out: the record is then about the
	 * account itself, so the personal data requests for that account find it.
	 */
	private static function act_as( int $user_id ): void {
		if ( 0 === get_current_user_id() && null !== self::$log ) {
			( self::$log )()->act_as( $user_id );
		}
	}

	/**
	 * Record one event about an account, named by its login.
	 *
	 * @param array<string, mixed> $data
	 */
	private static function add( string $type, int $user_id, array $data = array() ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || null === self::$log ) {
			return;
		}

		( self::$log )()->add( ActionLogsService::CATEGORY_USERS, $type, $user->user_login, array( 'user_id' => $user_id ) + $data );
	}
}
