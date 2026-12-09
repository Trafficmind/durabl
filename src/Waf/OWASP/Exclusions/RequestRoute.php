<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\LoginSecurity\CustomLogin\CustomLoginRouter;

defined( 'ABSPATH' ) || exit;

/**
 * The readings of a request the WordPress rule exclusions share: whether its path is one
 * of WordPress's own scripts, the `action` WordPress dispatches on, the sign-in form and its
 * handler, and where an argument was sent.
 *
 * **Where WordPress's scripts are.** A script is never matched against a path written
 * here. Its address is the one WordPress itself builds for it, and the request's path
 * must equal that address's path exactly (the address's trailing slash left out):
 *
 * - an admin script: `admin_url( $script )`; a dashboard screen also at
 *   `network_admin_url( $script )` and `user_admin_url( $script )` on a network;
 * - the sign-in form: `site_url( 'wp-login.php', 'login_post' )`, which core's forms post
 *   to; on a network also `network_site_url( 'wp-login.php', 'login_post' )`, which core
 *   builds the password-reset form's address from.
 *
 * The supported layouts follow from that: WordPress at the root or in a subdirectory, a
 * network with subfolder or subdomain sites (each blog's own addresses, as the request's
 * blog builds them), and wp-admin or the sign-in page moved by a filter on `site_url`,
 * `network_site_url`, `admin_url`, `network_admin_url` or `user_admin_url`. The plugin's
 * own custom sign-in address is matched by its router instead
 * (`CustomLoginRouter::addresses_login_form()`): its `site_url` filter is added on
 * `plugins_loaded` at priority 10, after the firewalls ran.
 *
 * **A sign-in page moved by the `login_url` filter alone is not covered, on purpose.**
 * That filter only changes where links point; the page it names is served by another
 * plugin's own handler (a membership or account page), which reads the posted password
 * itself. Excluding `pwd` there would leave third-party code reading an unscored value,
 * so such a page is scored in full. `wp-login.php` keeps its exclusion, since core's own
 * form still posts to `site_url( 'wp-login.php', 'login_post' )`.
 *
 * The exclusions run at `plugins_loaded` priority 1. The URL functions are loaded by then
 * and the current blog is set, so they answer as they do later in the request, with the
 * filters every plugin added while it was loaded. A filter added later (on `init`, by
 * the theme, or on `plugins_loaded` after priority 1) is not seen: a request to a script
 * only it moves is scored in full, never excluded by mistake.
 *
 * **Where an argument was sent.** An exclusion keyed on what PHP filled (`$_GET`, `$_POST`)
 * must agree with what the rules read (`ARGS_GET`, `ARGS_POST`, the raw query string and
 * body): PHP stops filling its arrays at `max_input_vars` while the rules read on, so an
 * argument can exist for one and not for the other. {@see self::sent_in_query()} and
 * {@see self::cut_short()} are those two readings.
 */
final class RequestRoute {

	/** The sign-in handler of `wp-login.php`. */
	const LOGIN_ACTION = 'login';

	/** The handlers of `wp-login.php` that read a new password (core runs both with one code). */
	const RESET_ACTIONS = array( 'resetpass', 'rp' );

	/** The handler `wp-login.php` runs whenever the query carries `checkemail`. */
	private const CHECK_EMAIL_ACTION = 'checkemail';

	/** The sign-in script, as core names it to the URL functions. */
	private const LOGIN_SCRIPT = 'wp-login.php';

	/** Where an argument is read from: the query, the body, or both (`$_REQUEST`). */
	const SOURCE_QUERY = 'query';
	const SOURCE_BODY  = 'body';
	const SOURCE_BOTH  = 'both';

	/**
	 * The dashboard screens that edit a user, relative to the admin URL — on a network also
	 * the network and user dashboards' ({@see self::is_dashboard_script()}) — and the
	 * `action` their form carries.
	 */
	private const PROFILE_SCREENS = array( 'profile.php', 'user-edit.php' );

	private const PROFILE_ACTION = 'update';

	/** Whether the path is exactly this site's admin script `$script` (`post.php`, `admin-ajax.php`, …). */
	public static function is_admin_script( string $path, string $script ): bool {
		return self::url_path( admin_url( $script ) ) === $path;
	}

	/**
	 * Whether the path is exactly the dashboard screen `$script` of this site, or on a
	 * network the same screen of the network or user dashboard.
	 */
	public static function is_dashboard_script( string $path, string $script ): bool {
		$urls = array( admin_url( $script ) );
		if ( is_multisite() ) {
			$urls[] = network_admin_url( $script );
			$urls[] = user_admin_url( $script );
		}

		return self::is_path_of( $path, $urls );
	}

	/**
	 * Whether the path is exactly the network admin's screen `$script`
	 * (`network_admin_url()`); never on a single site, which has no network admin.
	 */
	public static function is_network_admin_script( string $path, string $script ): bool {
		return is_multisite() && self::url_path( network_admin_url( $script ) ) === $path;
	}

	/**
	 * Whether the path lies under a dashboard: this site's admin URL, and on a network the
	 * network and user dashboards' (each the directory WordPress builds, its trailing slash kept).
	 */
	public static function is_under_dashboard( string $path ): bool {
		$urls = array( admin_url() );
		if ( is_multisite() ) {
			$urls[] = network_admin_url();
			$urls[] = user_admin_url();
		}

		foreach ( $urls as $url ) {
			if ( 0 === strpos( $path, self::url_path( (string) $url ) . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the path is exactly `wp-login.php` as WordPress addresses it on this site, or
	 * on a network as the network addresses it. Never the `wp_login_url()` path: see the
	 * class docblock.
	 */
	public static function is_login_script( string $path ): bool {
		$urls = array( site_url( self::LOGIN_SCRIPT, 'login_post' ) );
		if ( is_multisite() ) {
			$urls[] = network_site_url( self::LOGIN_SCRIPT, 'login_post' );
		}

		return self::is_path_of( $path, $urls );
	}

	/**
	 * Whether the path is exactly the path of one of the URLs.
	 *
	 * @param string[] $urls
	 */
	private static function is_path_of( string $path, array $urls ): bool {
		foreach ( $urls as $url ) {
			if ( self::url_path( (string) $url ) === $path ) {
				return true;
			}
		}

		return false;
	}

	/** A URL's path without its trailing slash; `''` for the root. */
	public static function url_path( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );

		return is_string( $path ) ? rtrim( $path, '/' ) : '';
	}

	/**
	 * The `action` WordPress dispatches on: `$_REQUEST` order, the body's over the query's.
	 * When both are present and differ, none — an exclusion keyed on one while WordPress
	 * runs the other would relax the rules for a handler they were not written for.
	 */
	public static function action( Request $request ): string {
		$query = $request->get_query_arg( 'action' );
		$body  = $request->get_body_arg( 'action' );

		if ( null !== $query && null !== $body && $query !== $body ) {
			return '';
		}

		$action = null !== $body ? $body : $query;

		return is_string( $action ) ? $action : '';
	}

	/**
	 * The handler `wp-login.php` runs, picked as core picks it: `checkemail` when the query names
	 * it, else `resetpass` when the query carries a `key` (both override any `action`), else the
	 * `action` sent, the sign-in (`login`) when none is sent or it is empty. Core also runs the
	 * sign-in for an `action` it does not know; that one is not followed here, so a theme's own
	 * `action` is scored in full. Null when the `action` is no string or the query and the body
	 * give two values, since which one WordPress runs is unclear.
	 */
	public static function login_action( Request $request ): ?string {
		if ( null !== $request->get_query_arg( 'checkemail' ) ) {
			return self::CHECK_EMAIL_ACTION;
		}
		if ( null !== $request->get_query_arg( 'key' ) ) {
			return self::RESET_ACTIONS[0];
		}

		$query = $request->get_query_arg( 'action' );
		$body  = $request->get_body_arg( 'action' );

		foreach ( array( $query, $body ) as $sent ) {
			if ( null !== $sent && ! is_string( $sent ) ) {
				return null;
			}
		}
		if ( null !== $query && null !== $body && $query !== $body ) {
			return null;
		}

		$action = null !== $body ? $body : $query;

		return null === $action || '' === $action ? self::LOGIN_ACTION : $action;
	}

	/**
	 * The method the REST server dispatches, upper-case: `_method` in the query, else the
	 * `X-HTTP-Method-Override` header, else the request's own (`WP_REST_Server::serve_request()`).
	 * `''` when the query names `_method` in a way PHP did not keep as a string, since which
	 * method WordPress runs is then unclear.
	 */
	public static function rest_method( Request $request ): string {
		$override = $request->get_query_arg( '_method' );
		if ( null !== $override ) {
			return is_string( $override ) ? strtoupper( $override ) : '';
		}
		if ( self::cut_short( $request, '_method', self::SOURCE_QUERY ) ) {
			return '';
		}

		$header = $request->get_header( 'X-HTTP-Method-Override' );

		return strtoupper( '' !== $header ? $header : $request->get_method() );
	}

	/**
	 * Whether the request addresses the sign-in form: `wp-login.php` where WordPress addresses
	 * it for this site or the network ({@see self::is_login_script()}), or the custom sign-in
	 * address.
	 */
	public static function is_login_form( Request $request ): bool {
		return self::is_login_script( $request->get_path() ) || CustomLoginRouter::addresses_login_form();
	}

	/** Whether the request saves a user on one of the screens that edit one (`action=update`). */
	public static function is_profile_update( Request $request ): bool {
		if ( self::PROFILE_ACTION !== self::action( $request ) ) {
			return false;
		}

		$path = $request->get_path();
		foreach ( self::PROFILE_SCREENS as $script ) {
			if ( self::is_dashboard_script( $path, $script ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the query carries the argument by either reading: `$_GET` holds it, or the raw
	 * query string the rules read (`ARGS_GET`) names it.
	 */
	public static function sent_in_query( Request $request, string $name ): bool {
		return self::php_holds( $request, $name, self::SOURCE_QUERY )
			|| in_array( $name, array_column( $request->args()->args_get(), 'name' ), true );
	}

	/**
	 * Whether the body carries the argument by any reading: `$_POST` holds it, the form or
	 * multipart body the rules read (`ARGS_POST`) names it, or a JSON body holds it as a
	 * top-level key (`json.<name>`), which the REST API reads before any other source.
	 */
	public static function sent_in_body( Request $request, string $name ): bool {
		if ( self::php_holds( $request, $name, self::SOURCE_BODY ) ) {
			return true;
		}

		$names = array_column( $request->args()->args_post(), 'name' );

		return in_array( $name, $names, true ) || in_array( 'json.' . $name, $names, true );
	}

	/**
	 * Whether skipping `$name` skips exactly the copy WordPress reads: a field read from both
	 * sources always; a field read from one only while the other does not carry it by either
	 * reading and PHP kept its own copy.
	 *
	 * @param string $source {@see self::SOURCE_QUERY}, {@see self::SOURCE_BODY} or {@see self::SOURCE_BOTH}.
	 */
	public static function reads_one_copy( Request $request, string $name, string $source ): bool {
		if ( self::SOURCE_BOTH === $source ) {
			return true;
		}

		if ( self::SOURCE_BODY === $source ) {
			return ! self::sent_in_query( $request, $name ) && ! self::cut_short( $request, $name, self::SOURCE_BODY );
		}

		return ! self::sent_in_body( $request, $name ) && ! self::cut_short( $request, $name, self::SOURCE_QUERY );
	}

	/**
	 * The names, as sent, of the body arguments whose body copy is the one WordPress reads: what
	 * {@see self::reads_one_copy()} answers for each with {@see self::SOURCE_BODY}, the query's
	 * names indexed once, so a body of many arguments costs one pass. A name the body sends is
	 * in `ARGS_POST` by definition, so it is cut short exactly when `$_POST` lacks it.
	 *
	 * @return list<string>
	 */
	public static function body_names_read( Request $request ): array {
		$query = array();
		foreach ( $request->args()->args_get() as $arg ) {
			$query[ $arg['name'] ] = true;
		}

		$read = array();
		foreach ( $request->args()->args_post() as $arg ) {
			$name = (string) $arg['name'];
			if ( isset( $read[ $name ] ) ) {
				continue;
			}
			$read[ $name ] = ! isset( $query[ $name ] )
				&& ! self::php_holds( $request, $name, self::SOURCE_QUERY )
				&& self::php_holds( $request, $name, self::SOURCE_BODY );
		}

		return array_map( 'strval', array_keys( array_filter( $read ) ) );
	}

	/**
	 * Whether the rules read the argument in `$source` (`ARGS_GET` or `ARGS_POST`) while PHP's
	 * array for that source (`$_GET` or `$_POST`) lacks it: the argument lies past PHP's input
	 * limits, so what the rules see is not what WordPress reads.
	 *
	 * @param string $source {@see self::SOURCE_QUERY} or {@see self::SOURCE_BODY}.
	 */
	public static function cut_short( Request $request, string $name, string $source ): bool {
		$sent = self::SOURCE_QUERY === $source ? $request->args()->args_get() : $request->args()->args_post();

		return ! self::php_holds( $request, $name, $source ) && in_array( $name, array_column( $sent, 'name' ), true );
	}

	/**
	 * Whether PHP's array for `$source` (`$_GET` or `$_POST`) holds the argument named `$name` as
	 * sent: `a[b][c]` is `$_POST['a']['b']['c']`. An empty index (`a[]`) holds whenever the array
	 * there holds anything, since which element it became cannot be told.
	 */
	private static function php_holds( Request $request, string $name, string $source ): bool {
		$base = strstr( $name, '[', true );
		$base = false === $base ? $name : $base;
		$read = self::SOURCE_QUERY === $source ? $request->get_query_arg( $base ) : $request->get_body_arg( $base );

		if ( $base === $name || null === $read ) {
			return null !== $read;
		}
		// Any other shape is one PHP stores under another name: not held.
		$path = (string) substr( $name, strlen( $base ) );
		if ( 1 !== preg_match( '/^(?:\[[^\[\]]*\])+$/', $path ) ) {
			return false;
		}
		preg_match_all( '/\[([^\[\]]*)\]/', $path, $keys );

		foreach ( $keys[1] as $key ) {
			if ( ! is_array( $read ) ) {
				return false;
			}
			if ( '' === $key ) {
				return array() !== $read;
			}
			if ( ! array_key_exists( $key, $read ) ) {
				return false;
			}
			$read = $read[ $key ];
		}

		return true;
	}
}
