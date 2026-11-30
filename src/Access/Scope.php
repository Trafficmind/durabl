<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * How far a piece of the plugin reaches — one site, or everything the network
 * shares — and everything that follows from it: which capability it demands,
 * whether the current user has it, which admin serves its screens and where a
 * link to them points.
 *
 * The capability counterpart to {@see NetworkOptions}, which draws the same line
 * on the storage side. Static and container-less, so admin bootstrap can call it
 * as freely as a REST permission callback.
 */
final class Scope {

	/**
	 * One site's own data: the rows it owns in the network's shared tables
	 * ({@see \Durabl\Plugin\Repository\Query\BlogScope}) and its per-blog options.
	 */
	public const SITE = 'site';

	/**
	 * State every site on the network shares — the panel connection, the
	 * subscription, the bound domain, the edge zone. On single-site there is no
	 * network and this resolves to the site answer throughout.
	 */
	public const NETWORK = 'network';

	/**
	 * The capability a scope demands, and the only place the plugin names these
	 * strings for its admin and API surface.
	 *
	 * Anything but {@see self::SITE} is treated as network-wide, so an
	 * unrecognised scope fails closed.
	 */
	public static function capability( string $scope ): string {
		if ( self::SITE === $scope ) {
			return 'manage_options';
		}

		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/** Whether the current user may act at this scope. */
	public static function permitted( string $scope ): bool {
		return current_user_can( self::capability( $scope ) );
	}

	/**
	 * The refusal for a scope the current user may not act at, `null` when they
	 * may — for a handler whose own branch decides the scope, which a 0-arg route
	 * condition cannot see.
	 */
	public static function denied( string $scope ): ?\WP_Error {
		if ( self::permitted( $scope ) ) {
			return null;
		}

		return ApiError::permission(
			'rest_forbidden',
			__( 'This is shared by every site on the network and is available only to a network administrator', 'durabl' )
		);
	}

	/**
	 * Route condition for {@see \Durabl\Plugin\Api\RestController::require_all()}.
	 *
	 * Only `requires( self::NETWORK )` is meaningful at a call site — the role
	 * baseline `require_all()` already applies *is* the site scope.
	 *
	 * @return callable(): (true|\WP_Error)
	 */
	public static function requires( string $scope ): callable {
		return static function () use ( $scope ) {
			return self::denied( $scope ) ?? true;
		};
	}

	/**
	 * Whether the admin being rendered serves pages at this scope. Network pages
	 * live in the network admin; single-site has one admin and it serves both.
	 *
	 * Withholding registration is what closes a page — an unregistered `?page=`
	 * slug has no reachable URL, a registered-then-hidden one does.
	 */
	public static function served_here( string $scope ): bool {
		if ( self::SITE === $scope ) {
			return true;
		}

		return ! is_multisite() || is_network_admin();
	}

	/**
	 * Whether the screen being rendered may act on what the network shares — the
	 * capability **and** the admin serving it.
	 *
	 * {@see self::permitted()} answers only the first half, and on a subsite screen
	 * that is not the question the UI is asking: a super administrator browsing a
	 * subsite's Durabl pages holds `manage_network_options` everywhere, so a
	 * capability-only flag would offer them the network's own controls on a screen
	 * that has none of the network's pages registered. This is the flag the admin
	 * bootstrap sends the frontend, so what a subsite screen offers is the same for
	 * every administrator who can reach it.
	 *
	 * Single-site is unchanged: one admin, which serves every scope.
	 */
	public static function manages_network_here(): bool {
		return self::served_here( self::NETWORK ) && self::permitted( self::NETWORK );
	}

	/**
	 * Whether this installation is a network at all.
	 *
	 * The one fact a screen sometimes needs *beyond* its own reach: a control that
	 * configures what the network's **other** blogs are offered
	 * ({@see SubsiteAccessPolicy}) is meaningless where there are none, and no reach
	 * question can say so — the network admin and single-site answer every one of them
	 * identically, which is the whole point of the rest of this class. It lives here
	 * because this class is where the plugin's multisite policy decisions live; an
	 * admin page or a REST controller must not ask `is_multisite()` itself.
	 */
	public static function network_installation(): bool {
		return is_multisite();
	}

	/**
	 * The capability a menu entry registers under, which must satisfy the admin it
	 * is served from as well as its own scope: the network admin is a super-admin
	 * surface, so everything served there takes the network capability.
	 */
	public static function menu_capability( string $scope ): string {
		return self::capability( is_network_admin() ? self::NETWORK : $scope );
	}

	/**
	 * Absolute URL of an admin page at this scope.
	 *
	 * Network pages resolve to the network admin wherever the link is built —
	 * `self_admin_url()` cannot serve the callers that need this, since the
	 * checkout return URL is assembled while serving a REST request, where the
	 * network-admin context is never set.
	 *
	 * @param string $path Admin-relative path, e.g. `admin.php?page=durabl-settings`.
	 */
	public static function admin_url( string $scope, string $path ): string {
		if ( self::SITE === $scope ) {
			return self_admin_url( $path );
		}

		return is_multisite() ? network_admin_url( $path ) : admin_url( $path );
	}
}
