<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Network;

defined( 'ABSPATH' ) || exit;

/**
 * Which roles may — or must — use a sign-in method. The mechanics only: each module
 * owns its own option key ({@see PasskeyPolicy::OPTION_ROLES},
 * {@see \Durabl\Plugin\TwoFactor\TwoFactorPolicy::OPTION_ROLES}), this decides what
 * a stored map means.
 *
 * **A role absent from the map is `optional`**, which is what makes the default safe:
 * a fresh install, a role added by a plugin after the policy was saved, and a policy
 * written before that role existed all land on "offered, not demanded" rather than on a
 * value nobody chose. Nothing is ever stored for a role that does not exist — roles come
 * and go with themes and plugins, and a stale entry would resurrect a decision about a
 * role whose meaning has changed.
 *
 * **The map is the network's**, like every other Login Security policy: one `wp_users`,
 * one login form, one answer.
 */
final class MethodPolicy {

	public const DISABLED = 'disabled';
	public const OPTIONAL = 'optional';
	public const REQUIRED = 'required';

	/** In the order the admin's select offers them. */
	public const POLICIES = array( self::DISABLED, self::OPTIONAL, self::REQUIRED );

	/** What an unwritten role means. See the class note. */
	public const FALLBACK = self::OPTIONAL;

	/**
	 * Rank used to resolve an account holding several roles: **the most permissive
	 * wins, and `required` outranks everything.**
	 *
	 * Two different reasons, which is why this is not a single ordering of strictness.
	 * `optional` beats `disabled` because WordPress capabilities are additive — a role
	 * that grants something is not revoked by a second role that does not — and the
	 * opposite reading lets one narrow role silently withdraw a sign-in method an
	 * account already uses. `required` beats both because it is a demand, not a grant:
	 * an administrator who is also a subscriber must still satisfy the administrator's
	 * policy.
	 */
	private const RANK = array(
		self::DISABLED => 0,
		self::OPTIONAL => 1,
		self::REQUIRED => 2,
	);

	/**
	 * The stored map, with everything unrecognised dropped.
	 *
	 * @return array<string, value-of<self::POLICIES>> role slug => policy
	 */
	public static function stored( string $option ): array {
		$raw = NetworkOptions::get( $option, array() );

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$map = array();

		foreach ( $raw as $role => $policy ) {
			if ( is_string( $role ) && '' !== $role && is_string( $policy ) && self::is_policy( $policy ) ) {
				$map[ $role ] = $policy;
			}
		}

		return $map;
	}

	/**
	 * This blog's roles, each resolved to its policy, in `wp_roles()`' own order.
	 *
	 * @return array<string, string> role slug => policy
	 */
	public static function for_roles( string $option ): array {
		$stored = self::stored( $option );
		$map    = array();

		foreach ( array_keys( wp_roles()->get_names() ) as $role ) {
			$map[ (string) $role ] = $stored[ $role ] ?? self::FALLBACK;
		}

		return $map;
	}

	public static function policy_for_role( string $option, string $role ): string {
		return self::stored( $option )[ $role ] ?? self::FALLBACK;
	}

	/**
	 * The policy in force for one account: the most permissive of its roles, with
	 * `required` on top — see {@see self::RANK}.
	 *
	 * An account holding **no** role on this blog falls back rather than being refused:
	 * a policy is about roles, and a user without one was never described by it.
	 */
	public static function for_user( string $option, \WP_User $user ): string {
		$stored = self::stored( $option );
		$best   = null;

		foreach ( self::roles_of( $user ) as $role ) {
			$policy = $stored[ $role ] ?? self::FALLBACK;

			if ( null === $best || self::RANK[ $policy ] > self::RANK[ $best ] ) {
				$best = $policy;
			}
		}

		return $best ?? self::FALLBACK;
	}

	/**
	 * Role slugs carrying `$policy`, in `wp_roles()`' order — what General's
	 * `required_roles` is built from.
	 *
	 * @return string[]
	 */
	public static function roles_with( string $option, string $policy ): array {
		return array_keys(
			array_filter(
				self::for_roles( $option ),
				static function ( $value ) use ( $policy ) {
					return $policy === $value;
				}
			)
		);
	}

	/**
	 * Store a map, keeping **only roles this blog actually defines** and only values
	 * that differ from the fallback.
	 *
	 * Both halves are deliberate. Dropping unknown roles is what stops a request
	 * inventing one, and dropping the fallback keeps the row describing decisions rather
	 * than restating the default for every role a theme adds.
	 *
	 * @param array<string, string> $roles role slug => policy
	 */
	public static function store( string $option, array $roles ): bool {
		$known = wp_roles()->get_names();
		$map   = array();

		foreach ( $roles as $role => $policy ) {
			if ( ! is_string( $role ) || ! isset( $known[ $role ] ) || ! is_string( $policy ) ) {
				continue;
			}

			if ( self::is_policy( $policy ) && self::FALLBACK !== $policy ) {
				$map[ $role ] = $policy;
			}
		}

		// Everything already stored for a role this blog does not define is kept: on a
		// network the blogs' role sets differ, and a save from one must not erase
		// another's policy.
		$kept = array_diff_key( self::stored( $option ), $known );

		return NetworkOptions::put( $option, array_merge( $kept, $map ), false );
	}

	/**
	 * Every role the account holds **anywhere on the installation**, not just here.
	 *
	 * `WP_User::$roles` is the current blog's, and that is the wrong scope for this
	 * question: one auth cookie is valid on every blog of a network (`COOKIE_DOMAIN` is
	 * the network's on a subdomain install, and a subfolder network is one host), so an
	 * administrator of blog A can sign in at blog B — where the account holds no role at
	 * all — and carry the cookie back. Reading one blog's roles would let any requirement
	 * be walked around by picking a blog the account is not a member of.
	 *
	 * Read from the capability rows rather than through `get_blogs_of_user()`, because
	 * what is wanted is the roles and not the blogs: one `get_user_meta()` call, which
	 * core has already cached, and the same scan it does. On single-site there is exactly
	 * one such row, so this needs no `is_multisite()` branch — the union is the current
	 * blog's roles there by construction.
	 *
	 * A capability row holds roles **and** directly granted capabilities under one key
	 * space, so each key is kept only if the blog the row belongs to defines it as a
	 * role — what core's `WP_User::$roles` does with `is_role()`. Without that, a
	 * capability granted by hand would resolve to `optional` and outrank `disabled`.
	 *
	 * A user object another plugin built by hand, and an account with no membership
	 * anywhere, both yield an empty list: a policy is about roles, and an account with
	 * none was never described by it.
	 *
	 * @return string[]
	 */
	public static function roles_of( \WP_User $user ): array {
		global $wpdb;

		$prefix = $wpdb->base_prefix;

		if ( $user->ID <= 0 || '' === $prefix ) {
			return self::own_roles( $user );
		}

		// The empty key is `get_metadata()`'s "everything", and it is spelled out rather
		// than omitted so the call keeps the two-argument shape every other read here has.
		$meta = get_user_meta( $user->ID, '', false );

		if ( ! is_array( $meta ) || array() === $meta ) {
			return self::own_roles( $user );
		}

		$pattern = '/^' . preg_quote( $prefix, '/' ) . '(\d+_)?capabilities$/';
		$roles   = array();

		foreach ( $meta as $key => $values ) {
			if ( ! is_string( $key ) || 1 !== preg_match( $pattern, $key, $found ) ) {
				continue;
			}

			$caps = maybe_unserialize( is_array( $values ) ? ( $values[0] ?? '' ) : $values );

			if ( ! is_array( $caps ) ) {
				continue;
			}

			// Group 1 is unset for the unnumbered row.
			$blog_id = isset( $found[1] ) ? (int) $found[1] : 0;
			$defined = self::defined_roles( $prefix, $blog_id );

			foreach ( array_keys( $caps ) as $role ) {
				if ( is_string( $role ) && '' !== $role && isset( $defined[ $role ] ) ) {
					$roles[ $role ] = true;
				}
			}
		}

		return array() === $roles ? self::own_roles( $user ) : array_keys( $roles );
	}

	/**
	 * Role slugs one blog defines, for telling roles from capabilities in its rows.
	 *
	 * The current blog answers from `wp_roles()`; any other is read from its own
	 * `user_roles` option, because on a network the blogs' role sets differ.
	 *
	 * @param string $prefix  The network's table prefix.
	 * @param int    $blog_id Blog the capability row belongs to; 0 for the unnumbered row.
	 * @return array<string, true> role slug => true
	 */
	private static function defined_roles( string $prefix, int $blog_id ): array {
		$main = (int) Network::main_site_id();
		$blog = $blog_id > 0 ? $blog_id : $main;

		if ( ! is_multisite() || get_current_blog_id() === $blog ) {
			$names = wp_roles()->get_names();

			return array_fill_keys( array_map( 'strval', array_keys( $names ) ), true );
		}

		$option = ( $blog_id > 0 ? $prefix . $blog_id . '_' : $prefix ) . 'user_roles';
		$stored = get_blog_option( $blog, $option, array() );

		return is_array( $stored )
			? array_fill_keys( array_map( 'strval', array_keys( $stored ) ), true )
			: array();
	}

	/**
	 * The object's own `roles`, for a user that has no rows to scan — a hand-built
	 * `WP_User`, or one whose meta could not be read.
	 *
	 * @return string[]
	 */
	private static function own_roles( \WP_User $user ): array {
		$roles = $user->roles;

		return is_array( $roles ) ? array_values( array_map( 'strval', $roles ) ) : array();
	}

	/**
	 * Whether the value is one of {@see self::POLICIES}.
	 *
	 * @phpstan-assert-if-true value-of<self::POLICIES> $value
	 */
	public static function is_policy( string $value ): bool {
		return in_array( $value, self::POLICIES, true );
	}
}
