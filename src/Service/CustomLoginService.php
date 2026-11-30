<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginRouter;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings → Custom login URL: the card's answer and its save.
 *
 * A save is partial — the card stores each path from its own button and the rest from
 * the Settings draft — and refused as a whole when any field it carries is not valid,
 * each refused field named in `data.params`.
 */
class CustomLoginService {

	/** The fields `save()` accepts. */
	public const FIELDS = array( 'enabled', 'login_path', 'registration_path', 'old_address_behavior', 'redirect_url' );

	/**
	 * The stored settings, plus what the card shows beside them.
	 *
	 * @return array<string, mixed>
	 */
	public function state(): array {
		$home         = home_url( '/' );
		$login        = CustomLoginSettings::login_path();
		$registration = CustomLoginSettings::registration_path();

		return array(
			'enabled'              => CustomLoginSettings::enabled(),
			'login_path'           => $login,
			'registration_path'    => $registration,
			'old_address_behavior' => CustomLoginSettings::old_address(),
			'redirect_url'         => CustomLoginSettings::redirect_url(),
			// What the path fields are prefixed with: this site's address without the scheme.
			'address_prefix'       => (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', CustomLoginRouter::address( $home, '' ) ),
			'login_url'            => '' === $login ? null : CustomLoginRouter::address( $home, $login ),
			'registration_url'     => '' === $registration ? null : CustomLoginRouter::address( $home, $registration ),
			'registration_open'    => self::registration_open(),
			'multisite'            => is_multisite(),
			'disabled_by_constant' => CustomLoginSettings::disabled_by_constant(),
			// This site keeps its default addresses: its Site and WordPress Addresses differ in host.
			'host_mismatch'        => ! CustomLoginSettings::hosts_match(),
		);
	}

	/**
	 * Store the fields given and leave the others alone.
	 *
	 * @param array<string, mixed> $input Field => value, only the fields sent; `enabled`
	 *                                    a bool and `old_address_behavior` one of the
	 *                                    behaviors, both checked by the route.
	 * @return array<string, mixed>|\WP_Error The stored answer.
	 */
	public function save( array $input ) {
		$changes = array_intersect_key( $input, array_flip( self::FIELDS ) );
		if ( array() === $changes ) {
			return ApiError::validation( 'custom_login_empty', __( 'Choose a setting to change', 'durabl' ) );
		}

		$errors = array();

		foreach ( array( 'login_path', 'registration_path' ) as $field ) {
			if ( ! array_key_exists( $field, $changes ) ) {
				continue;
			}
			$changes[ $field ] = CustomLoginSettings::normalize_path( $changes[ $field ] );
			$other_field       = 'login_path' === $field ? 'registration_path' : 'login_path';
			$other             = array_key_exists( $other_field, $changes )
				? CustomLoginSettings::normalize_path( $changes[ $other_field ] )
				: ( 'login_path' === $other_field ? CustomLoginSettings::login_path() : CustomLoginSettings::registration_path() );

			$error = CustomLoginSettings::path_error( $changes[ $field ], $other );
			if ( null === $error && '' !== $changes[ $field ] && self::path_is_query_var( $changes[ $field ] ) ) {
				$error = 'query_var';
			}
			if ( null === $error && '' !== $changes[ $field ] && self::path_taken( $changes[ $field ] ) ) {
				$error = 'taken';
			}
			if ( null !== $error ) {
				$errors[ $field ] = self::path_message( $error );
			}
		}

		if ( array_key_exists( 'redirect_url', $changes ) ) {
			$changes['redirect_url'] = trim( is_string( $changes['redirect_url'] ) ? $changes['redirect_url'] : '' );
			if ( '' !== $changes['redirect_url'] ) {
				// The paths this save leaves in force.
				$paths = array(
					array_key_exists( 'login_path', $changes ) ? (string) $changes['login_path'] : CustomLoginSettings::login_path(),
					array_key_exists( 'registration_path', $changes ) ? (string) $changes['registration_path'] : CustomLoginSettings::registration_path(),
				);
				if ( CustomLoginSettings::valid_redirect_url( $changes['redirect_url'], $paths ) ) {
					$changes['redirect_url'] = esc_url_raw( $changes['redirect_url'], array( 'http', 'https' ) );
				} else {
					$errors['redirect_url'] = __( 'Enter a full http or https address that is not a sign-in or admin page', 'durabl' );
				}
			}
		}

		$behavior = array_key_exists( 'old_address_behavior', $changes ) ? (string) $changes['old_address_behavior'] : CustomLoginSettings::old_address();
		$redirect = array_key_exists( 'redirect_url', $changes ) ? (string) $changes['redirect_url'] : CustomLoginSettings::redirect_url();
		if ( CustomLoginSettings::OLD_REDIRECT === $behavior && '' === $redirect && ! isset( $errors['redirect_url'] ) ) {
			$errors['redirect_url'] = __( 'Enter the address to send visitors to', 'durabl' );
		}

		if ( array() !== $errors ) {
			return ApiError::validation(
				'custom_login_invalid',
				__( 'Check the highlighted custom login settings', 'durabl' ),
				array( 'params' => $errors )
			);
		}

		if ( array_key_exists( 'enabled', $changes ) ) {
			$changes['enabled'] = (bool) $changes['enabled'];
		}

		return CustomLoginSettings::save( $changes )
			? $this->state()
			: ApiError::internal( 'custom_login_not_saved' );
	}

	/**
	 * Whether this site reads the path as a query variable beyond core's own list in
	 * {@see CustomLoginSettings::path_error()}: one a post type or taxonomy registered
	 * (`product`, `product_cat`), or one a plugin adds on `query_vars` (the shop's account
	 * endpoints). Checked on save only: the list is complete only after `init`, and the
	 * stored path is read before it.
	 */
	private static function path_is_query_var( string $path ): bool {
		$wp   = $GLOBALS['wp'] ?? null;
		$vars = is_object( $wp ) && isset( $wp->public_query_vars ) && is_array( $wp->public_query_vars ) ? $wp->public_query_vars : array();
		// WordPress applies this filter only when it parses a front-end request, so it is applied here too.
		$vars = apply_filters( 'query_vars', $vars ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.

		return is_array( $vars ) && in_array( $path, $vars, true );
	}

	/**
	 * Whether something already answers the path: a file or directory of that name the web
	 * server serves past WordPress ({@see self::path_on_disk()}), a published page or post of any blog
	 * (the path is routed on every blog of a network, ahead of the blog's own page), or —
	 * on a subdirectory network — a site of the network, which would take the request
	 * before the sign-in page could. Past `wp_is_large_network()` the blogs are not walked
	 * and only this blog's pages are checked. A stored path is not taken by being
	 * reserved: the router reserves it ({@see CustomLoginRouter::reserve_paths()}).
	 */
	private static function path_taken( string $path ): bool {
		if ( self::path_on_disk( $path ) || self::page_uses( $path ) ) {
			return true;
		}
		if ( ! is_multisite() ) {
			return false;
		}
		$current = get_current_blog_id();
		$taken   = false;
		NetworkSites::each_blog(
			static function ( int $blog_id ) use ( $path, $current, &$taken ): void {
				$taken = $taken || ( $current !== $blog_id && self::page_uses( $path ) );
			},
			'custom_login_path_taken'
		);
		if ( $taken ) {
			return true;
		}
		if ( is_subdomain_install() ) {
			return false;
		}
		$stored = array( CustomLoginSettings::login_path(), CustomLoginSettings::registration_path() );
		if ( in_array( $path, get_subdirectory_reserved_names(), true ) && ! in_array( $path, $stored, true ) ) {
			return true;
		}
		$network = get_network();
		$sites   = get_sites(
			array(
				'network_id' => get_current_network_id(),
				'path'       => ( null !== $network ? $network->path : '/' ) . $path . '/',
				'fields'     => 'ids',
				'number'     => 1,
			)
		);

		return array() !== $sites && (int) reset( $sites ) !== (int) Network::main_site_id();
	}

	/**
	 * Whether a file or directory of that name sits in the folder serving the home URL's
	 * root, or in ABSPATH where WordPress has a directory of its own: the web server answers
	 * it before WordPress (`.htaccess` rewrites only what is neither), so the card would
	 * show an address that never opens the sign-in page. The folder is
	 * {@see ManagedRobotsTxt::home_root()}, not `get_home_path()`, which reads the running
	 * script and misses WordPress in its own directory on a REST request.
	 *
	 * @param string $abspath WordPress's own folder; `ABSPATH`, named for the tests.
	 */
	private static function path_on_disk( string $path, string $abspath = ABSPATH ): bool {
		$roots = array(
			ManagedRobotsTxt::home_root( $abspath, (string) get_option( 'home', '' ), (string) get_option( 'siteurl', '' ) ),
			rtrim( str_replace( '\\', '/', $abspath ), '/' ) . '/',
		);
		foreach ( array_unique( $roots ) as $root ) {
			if ( file_exists( $root . $path ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether a page or post of the blog switched to answers the path. */
	private static function page_uses( string $path ): bool {
		return null !== get_page_by_path( $path, OBJECT, array_values( get_post_types( array( 'public' => true ) ) ) );
	}

	private static function path_message( string $error ): string {
		switch ( $error ) {
			case 'reserved':
				return __( 'WordPress already uses this address', 'durabl' );
			case 'query_var':
				return __( 'WordPress already uses this name in its addresses', 'durabl' );
			case 'duplicate':
				return __( 'Use different paths for sign-in and registration', 'durabl' );
			case 'taken':
				return __( 'A page or site already uses this address', 'durabl' );
			default:
				return sprintf(
					/* translators: %d: the maximum number of characters. */
					__( 'Use up to %d lowercase letters, numbers, hyphens and underscores', 'durabl' ),
					CustomLoginSettings::MAX_PATH_CHARS
				);
		}
	}

	/** Whether visitors can register: the network's sign-up setting, or the site's. */
	private static function registration_open(): bool {
		if ( is_multisite() ) {
			return 'none' !== get_site_option( 'registration', 'none' );
		}

		return (bool) get_option( 'users_can_register' );
	}
}
