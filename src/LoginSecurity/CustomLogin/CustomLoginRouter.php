<?php

namespace Durabl\Plugin\LoginSecurity\CustomLogin;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\ResponseBuffer;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Serves the sign-in page at the custom path and closes the default addresses to
 * signed-out visitors ({@see CustomLoginSettings}).
 *
 * - **The custom path runs core's own `wp-login.php`** (or `wp-signup.php`, the
 *   registration path on a network) at the end of `wp_loaded`, as core's own file runs
 *   after the whole action, with `$pagenow` set at registration on `plugins_loaded`. Every check that asks "is this the login page"
 *   reads `$pagenow`, so the login limit, the second factor, reCAPTCHA, passkeys and the
 *   reset gate work unchanged on the new address.
 * - **Every link core and the plugin build to the old addresses is rewritten** in the
 *   three places they all pass through: `site_url`, `network_site_url` and `wp_redirect`
 *   (core redirects to the relative `wp-login.php?checkemail=…`). An emailed reset link
 *   therefore carries the custom path. So does every sign-in link a page shows a signed-out
 *   visitor (the Meta widget, `wp_login_form()`, the comment form): the move keeps
 *   scanners off the default addresses, it does not hide the new one from the site's pages.
 *   The one link left on `wp-login.php` is a protected post's password form, open there.
 *   A redirect is rewritten for a signed-out visitor only at the custom path itself.
 * - **A signed-out visitor at `wp-login.php`, `wp-signup.php`, `wp-register.php`, wp-admin or
 *   its `install.php` gets the chosen answer** before `auth_redirect()` could send them to
 *   the custom path: early on `wp_loaded`, and in the admin already on `setup_theme`, where
 *   the Customizer calls it.
 *   Left open: `admin-ajax.php`, `admin-post.php`, the password form of a protected post
 *   (`wp-login.php?action=postpass`), the plugin's own self-requests, anyone signed in, and
 *   a request in core's fatal-error recovery mode. The recovery email's link leads to the
 *   plain `wp-login.php`: core reads its token there before any plugin loads.
 *   Core's `/login`, `/admin` and `/dashboard` shortcuts are switched off, since they
 *   redirect to the login URL.
 * - **Paths are relative to each blog's home URL.** Without pretty permalinks a path
 *   does not reach WordPress, so the address is the query form `/?<path>`, accepted only
 *   then: with them any inbound link whose query names the path (`?ref=partner`) would
 *   open the sign-in page. PATHINFO permalinks (`/index.php/…`) take the query form too:
 *   core's is_login() looks for `/index.php` in the login URL, and an address holding it
 *   made every front-end request the login screen.
 */
final class CustomLoginRouter {

	public const SERVE_LOGIN        = 'login';
	public const SERVE_REGISTRATION = 'registration';

	/**
	 * What this request is served as, or null when it is not on a custom path.
	 *
	 * @var string|null
	 */
	private static $serving;

	/**
	 * Set while the router sends a visitor to an old address on purpose, and for the whole
	 * request of a signed-out visitor at an old address: no redirect is rewritten then.
	 *
	 * @var bool
	 */
	private static $raw_redirect = false;

	/**
	 * The buffer that captures the sign-up page; null until {@see self::require_signup_page()} opens it.
	 *
	 * @var ResponseBuffer|null
	 */
	private static $signup_buffer;

	public static function register(): void {
		self::$serving = null;
		// Whatever the switch: turning it on checks no stored path again.
		add_filter( 'subdirectory_reserved_names', array( self::class, 'reserve_paths' ) );
		if ( ! CustomLoginSettings::configured() ) {
			return;
		}

		// Each link follows the blog it leads to (`rewrite()`), so they are filtered on a blog
		// that keeps its default addresses too: its password-reset links lead to the main site.
		add_filter( 'site_url', array( self::class, 'filter_site_url' ), 10, 4 );
		add_filter( 'network_site_url', array( self::class, 'filter_network_site_url' ), 10, 2 );
		add_filter( 'wp_redirect', array( self::class, 'filter_redirect' ), 10, 1 );
		add_filter( 'update_welcome_email', array( self::class, 'filter_welcome_email' ), 10, 2 );
		add_filter( 'recovery_mode_begin_url', array( self::class, 'filter_recovery_mode_begin_url' ), 10, 1 );
		if ( ! CustomLoginSettings::active() ) {
			return;
		}

		self::$serving = self::match_request();
		if ( self::SERVE_REGISTRATION === self::$serving && is_multisite() ) {
			$GLOBALS['pagenow'] = 'wp-signup.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request is the sign-up page, served at another address.
		} elseif ( null !== self::$serving ) {
			$GLOBALS['pagenow'] = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the request is the login page, served at another address.
			// Core's is_login() looks for SCRIPT_NAME in wp_login_url(). Here it is index.php,
			// which the custom address does not hold: the address's own path stands in.
			$script                 = wp_parse_url( self::address( home_url( '/' ), CustomLoginSettings::login_path() ), PHP_URL_PATH );
			$_SERVER['SCRIPT_NAME'] = is_string( $script ) && '' !== $script ? $script : '/';
			if ( self::uses_query_form( null ) ) {
				add_filter( 'login_language_dropdown_args', array( self::class, 'keep_path_in_language_switcher' ) );
			}
		}
		if ( self::SERVE_REGISTRATION === self::$serving && ! is_multisite() ) {
			// A single site registers on wp-login.php's own form.
			$_GET['action']     = 'register';
			$_REQUEST['action'] = 'register';
		}

		remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		if ( is_admin() ) {
			// The Customizer's own `setup_theme()` (priority 10) calls auth_redirect(), which
			// would send a signed-out visitor to the custom path. Every admin answer is a
			// redirect and needs no theme, so it is given before that.
			add_action( 'setup_theme', array( self::class, 'answer_signed_out' ), 0 );
		}
		// Early, so no later `wp_loaded` handler redirects a signed-out visitor at an old
		// address to wp_login_url(). The custom path is served last: on core's own file every
		// `wp_loaded` handler has run before the page.
		add_action( 'wp_loaded', array( self::class, 'answer_signed_out' ), 1 );
		add_action( 'wp_loaded', array( self::class, 'serve' ), PHP_INT_MAX );
	}

	/**
	 * `subdirectory_reserved_names`: the stored paths, so a subdirectory network refuses a
	 * new site at one of them. Such a site would take `/<path>/` before the sign-in page could.
	 *
	 * @param mixed $names
	 * @return array<int|string, mixed>
	 */
	public static function reserve_paths( $names ): array {
		$paths = array( CustomLoginSettings::login_path(), CustomLoginSettings::registration_path() );

		return array_merge( (array) $names, array_values( array_diff( $paths, array( '' ) ) ) );
	}

	/** What this request is served as: {@see self::SERVE_LOGIN}, {@see self::SERVE_REGISTRATION} or null. */
	public static function serving(): ?string {
		return self::$serving;
	}

	/**
	 * Whether this request is at the custom sign-in address, whatever form it takes (the path,
	 * `/index.php/<path>`, the query form). The same answer {@see self::register()} files as
	 * {@see self::serving()} once the plugin has initialised, but computed from the request
	 * and the stored options only, so the firewall layers can ask it on `plugins_loaded` at
	 * priority 1, before the router has run. The registration path is not the sign-in form.
	 */
	public static function addresses_login_form(): bool {
		return CustomLoginSettings::active() && self::SERVE_LOGIN === self::match_request();
	}

	/**
	 * Serve the custom path.
	 */
	public static function serve(): void {
		if ( self::SERVE_LOGIN === self::$serving || ( self::SERVE_REGISTRATION === self::$serving && ! is_multisite() ) ) {
			self::serve_login();
		}
		if ( self::SERVE_REGISTRATION === self::$serving ) {
			self::serve_signup();
		}
	}

	/**
	 * Answer a signed-out visitor at an old address. In the admin it runs on `setup_theme`
	 * already, ahead of the Customizer's auth_redirect().
	 */
	public static function answer_signed_out(): void {
		if ( ! self::signed_out_at_old_address() ) {
			return;
		}
		// Nothing this visitor is sent to may name the custom path: not the answer below, nor
		// a redirect core issues on the way (`redirect_canonical()` turning `//wp-login.php`
		// into `/wp-login.php`, the password form's return to a referer at the old address).
		self::$raw_redirect = true;
		if ( self::is_old_address() ) {
			self::answer_old_address();
		}
	}

	/**
	 * Whether this request is a signed-out visitor at an old address: one of the closed
	 * addresses, or `wp-login.php` left open for a protected post's password form.
	 */
	private static function signed_out_at_old_address(): bool {
		if ( null !== self::$serving || is_user_logged_in() || WafExemptions::is_self_request() || self::in_recovery_mode() ) {
			return false;
		}

		return 'wp-login.php' === (string) ( $GLOBALS['pagenow'] ?? '' ) || self::is_old_address();
	}

	/**
	 * `site_url`: a link to `wp-login.php` (or `wp-signup.php`) of any blog.
	 *
	 * @param string   $url
	 * @param string   $path
	 * @param string   $scheme
	 * @param int|null $blog_id
	 */
	public static function filter_site_url( $url, $path, $scheme, $blog_id = null ): string {
		if ( ! is_string( $url ) || ! self::names_old_address( (string) $path ) ) {
			return (string) $url;
		}
		$blog_id = empty( $blog_id ) ? null : (int) $blog_id;

		return self::rewrite( $url, get_home_url( $blog_id, '/', self::scheme_of( $url ) ), $blog_id );
	}

	/**
	 * `network_site_url`: the main site's `wp-login.php`, which the password-reset and
	 * new-account emails link to, or on a subdirectory network the blog its path names
	 * (core's lost-password link is `network_site_url( '/<blog>/wp-login.php' )`).
	 *
	 * @param string $url
	 * @param string $path
	 */
	public static function filter_network_site_url( $url, $path ): string {
		if ( ! is_string( $url ) || ! self::names_old_address( (string) $path ) ) {
			return (string) $url;
		}
		$blog_id = self::blog_of_network_path( (string) $path );
		if ( null !== $blog_id ) {
			return self::rewrite( $url, get_home_url( $blog_id, '/', self::scheme_of( $url ) ), $blog_id );
		}

		return self::rewrite( $url, network_home_url( '/', self::scheme_of( $url ) ), self::main_site_id() );
	}

	/**
	 * The blog a subdirectory network's path names before the file (`/s1/wp-login.php` is
	 * the blog at `/s1/`), or null for the main site: on a subdomain network the path
	 * carries no blog, and a path no blog of this network has exactly is left to the main
	 * site (get_site_by_path() looks at the domain alone, so it can answer another network's).
	 */
	private static function blog_of_network_path( string $path ): ?int {
		$dir = strtolower( (string) preg_replace( '#(?:wp-login|wp-signup)\.php.*$#s', '', '/' . ltrim( $path, '/' ) ) );
		if ( '/' === $dir || ! is_multisite() || is_subdomain_install() ) {
			return null;
		}
		$network = get_network();
		if ( ! is_object( $network ) ) {
			return null;
		}
		$site = get_site_by_path( (string) $network->domain, $dir );
		if ( ! is_object( $site ) || strtolower( (string) $site->path ) !== $dir || get_current_network_id() !== (int) $site->network_id ) {
			return null;
		}
		$blog_id = (int) $site->blog_id;

		return self::main_site_id() === $blog_id ? null : $blog_id;
	}

	/**
	 * `wp_redirect`: core's own redirects to the old addresses, the relative ones
	 * included, in a request at the custom path or of a signed-in user. A location on
	 * another host is left alone. In a signed-out visitor's admin request — `admin-ajax.php`
	 * and `admin-post.php`, which stay open — a redirect to the sign-in address goes to
	 * the plain `wp-login.php` instead: core handlers there call auth_redirect(), whose
	 * `wp_login_url()` the `site_url` filter has already turned into the custom address.
	 *
	 * @param string $location
	 */
	public static function filter_redirect( $location ): string {
		if ( is_string( $location ) && null === self::$serving && ! is_user_logged_in() ) {
			$plain = self::plain_login_location( $location );
			if ( null !== $plain && is_admin() ) {
				return $plain;
			}
		}
		if ( self::$raw_redirect || ! is_string( $location ) || ! self::names_old_address( $location ) ) {
			return (string) $location;
		}
		// A signed-out visitor is sent to the custom path only from it. Elsewhere core's own
		// redirects would name it: `redirect_canonical()` turns `/wp-login.php.` or
		// `/index.php/wp-login.php`, which reach index.php and are no old address, into
		// `/wp-login.php`.
		if ( null === self::$serving && ! is_user_logged_in() ) {
			return $location;
		}
		$home = self::home_for_location( $location );

		return null === $home ? $location : self::rewrite( $location, $home[0], $home[1] );
	}

	/**
	 * `recovery_mode_begin_url`: the link in core's fatal-error email. Core enters recovery
	 * mode from wp-settings.php before any plugin loads, and only while `$pagenow` is
	 * `wp-login.php`: at the custom path it is not yet, so the link leads to the plain
	 * `wp-login.php`, with its query and without the custom path's own query key.
	 *
	 * @param string $url
	 */
	public static function filter_recovery_mode_begin_url( $url ): string {
		if ( ! is_string( $url ) ) {
			return (string) $url;
		}
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		$paths = array( CustomLoginSettings::login_path(), CustomLoginSettings::registration_path() );
		$args  = array();
		foreach ( is_string( $query ) && '' !== $query ? explode( '&', $query ) : array() as $arg ) {
			$name = strtolower( rawurldecode( (string) strstr( $arg . '=', '=', true ) ) );
			if ( '' !== $name && ! in_array( $name, $paths, true ) ) {
				$args[] = $arg;
			}
		}

		return self::plain_login_url() . ( array() === $args ? '' : '?' . implode( '&', $args ) );
	}

	/**
	 * `login_language_dropdown_args`, fired inside the sign-in page's language switcher
	 * while it is served in the query form. That form is a GET form, which replaces the
	 * whole query, so `?<path>` would be dropped and a language change would land on the
	 * home page: the path goes with it as a hidden field. Core prints nothing else a
	 * plugin can reach inside that form, so the field is printed from this filter.
	 *
	 * @param mixed $args
	 * @return mixed
	 */
	public static function keep_path_in_language_switcher( $args ) {
		$path = self::SERVE_REGISTRATION === self::$serving ? CustomLoginSettings::registration_path() : CustomLoginSettings::login_path();
		if ( '' !== $path ) {
			echo '<input type="hidden" name="' . esc_attr( $path ) . '" value="" />';
		}

		return $args;
	}

	/**
	 * `update_welcome_email`: the new site's welcome email, whose "Log in here" link core
	 * builds as the blog address followed by `wp-login.php`, past every URL filter.
	 *
	 * @param string $welcome_email
	 * @param int    $blog_id
	 */
	public static function filter_welcome_email( $welcome_email, $blog_id ): string {
		$address = get_blogaddress_by_id( (int) $blog_id );
		if ( ! is_string( $welcome_email ) || '' === $address ) {
			return (string) $welcome_email;
		}
		$home = get_home_url( (int) $blog_id, '/', self::scheme_of( $address ) );

		return (string) preg_replace_callback(
			'#' . preg_quote( $address . 'wp-login.php', '#' ) . '(?:\?[^\s<>"\']*)?#',
			static function ( array $link ) use ( $home, $blog_id ): string {
				return self::rewrite( $link[0], $home, (int) $blog_id );
			},
			$welcome_email
		);
	}

	/**
	 * The custom address of a sign-in or registration path on a blog: `<home>/<path>`, or
	 * `<home>/?<path>` without pretty permalinks or with PATHINFO ones (a server without URL
	 * rewriting), where `/` reaches index.php and the address holds no `/index.php`.
	 *
	 * @param string   $home    The blog's home URL, ending in a slash.
	 * @param string   $path    A stored path.
	 * @param int|null $blog_id The blog, null for the current one.
	 */
	public static function address( string $home, string $path, ?int $blog_id = null ): string {
		if ( self::uses_query_form( $blog_id ) ) {
			return trailingslashit( $home ) . '?' . $path;
		}

		return trailingslashit( $home ) . $path;
	}

	/**
	 * Rewrite a URL or a relative reference whose path ends in `wp-login.php` or
	 * `wp-signup.php` to the custom address; anything else, and any link to a blog that
	 * keeps its default addresses ({@see CustomLoginSettings::hosts_match()}), is returned as it is.
	 *
	 * @param string   $url     The URL.
	 * @param string   $home    The home URL of the blog it belongs to, ending in a slash.
	 * @param int|null $blog_id That blog, null for the current one.
	 */
	public static function rewrite( string $url, string $home, ?int $blog_id ): string {
		$fragment = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = (string) substr( $url, $hash );
			$url      = (string) substr( $url, 0, $hash );
		}
		$parts = explode( '?', $url, 2 );
		$query = isset( $parts[1] ) ? $parts[1] : '';

		if ( 1 !== preg_match( '#(?:^|/)(wp-login|wp-signup)\.php$#', $parts[0], $file ) || ! CustomLoginSettings::hosts_match( $blog_id ) ) {
			return $url . $fragment;
		}

		$path = self::path_for( $file[1], $query );
		if ( '' === $path ) {
			return $url . $fragment;
		}

		$target = self::address( $home, $path, $blog_id );
		if ( '' !== $query ) {
			$target .= ( Str::contains( $target, '?' ) ? '&' : '?' ) . $query;
		}

		return $target . $fragment;
	}

	/**
	 * Which custom path stands for an old address: the registration path for the
	 * registration form when one is set, the sign-in path for the rest of `wp-login.php`.
	 * Empty when the old address stays: a protected post's password form, which
	 * {@see self::is_old_address()} keeps open there, so its form never names the custom path.
	 *
	 * @param string $file  `wp-login` or `wp-signup`.
	 * @param string $query The address's query string.
	 */
	private static function path_for( string $file, string $query ): string {
		$registration = CustomLoginSettings::registration_path();

		if ( 'wp-signup' === $file ) {
			return $registration;
		}
		wp_parse_str( $query, $args );
		$action = isset( $args['action'] ) ? $args['action'] : null;
		if ( 'postpass' === $action && ! isset( $args['key'] ) && ! isset( $args['checkemail'] ) ) {
			return '';
		}
		if ( '' !== $registration && ! is_multisite() && 'register' === $action ) {
			return $registration;
		}

		return CustomLoginSettings::login_path();
	}

	/**
	 * Which custom path this request is on: the path itself under the blog's home path
	 * (`/index.php/<path>` too), or the query form on the home path where {@see self::address()}
	 * hands it out.
	 */
	private static function match_request(): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing on the address, nothing is changed.
		$path = self::request_path();
		$home = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$base = strtolower( rtrim( is_string( $home ) ? $home : '', '/' ) );

		$paths = array(
			self::SERVE_LOGIN        => CustomLoginSettings::login_path(),
			self::SERVE_REGISTRATION => CustomLoginSettings::registration_path(),
		);
		foreach ( $paths as $serve => $custom ) {
			if ( '' === $custom ) {
				continue;
			}
			if ( in_array( $path, array( $base . '/' . $custom, $base . '/index.php/' . $custom ), true ) ) {
				return $serve;
			}
			if ( self::uses_query_form( null ) && in_array( $path, array( $base, $base . '/index.php' ), true ) && isset( $_GET[ $custom ] ) ) {
				return $serve;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return null;
	}

	/**
	 * Whether this request is one of the closed addresses: `wp-login.php`, the admin and
	 * its install page, and `wp-signup.php` and `wp-register.php` where a registration path
	 * replaces them or a signed-out visitor cannot sign up there (always on a single site,
	 * where they only forward to the registration form).
	 */
	private static function is_old_address(): bool {
		if ( null !== self::$serving ) {
			return false;
		}
		$page = (string) ( $GLOBALS['pagenow'] ?? '' );

		if ( 'wp-login.php' === $page ) {
			// A protected post's password form posts here, from any theme. Core matches the
			// action exactly and leaves that branch for a `key` or `checkemail` in the query,
			// so any other request renders or redirects to the sign-in page.
			// phpcs:disable WordPress.Security.NonceVerification.Recommended -- routing on the address, nothing is changed.
			$postpass = isset( $_REQUEST['action'] ) && 'postpass' === $_REQUEST['action']
				&& ! isset( $_GET['key'] ) && ! isset( $_GET['checkemail'] );
			// phpcs:enable WordPress.Security.NonceVerification.Recommended

			return ! $postpass;
		}
		if ( 'wp-signup.php' === $page || self::is_register_request() ) {
			return ! is_multisite() || '' !== CustomLoginSettings::registration_path() || ! self::signed_out_can_sign_up();
		}
		if ( 'install.php' === $page && wp_installing() ) {
			// On an installed network the install page loads the network-active plugins and
			// links to wp_login_url(). It runs outside the admin, so is_admin() misses it.
			return true;
		}

		// Exempted by script, not by wp_doing_ajax(): core's async-upload.php and WooCommerce's
		// `?wc-ajax=` on any admin address also define DOING_AJAX, and auth_redirect() would
		// send a signed-out visitor there to the custom path.
		return is_admin()
			&& 'admin-ajax.php' !== $page
			&& ! Cron::doing_cron()
			&& 'admin-post.php' !== $page;
	}

	/**
	 * Whether a signed-out visitor can create an account at the network's sign-up page:
	 * core's `user` and `all` registration modes, read as `wp-signup.php` reads them. In
	 * `none` and `blog` modes the page only refuses them or asks them to sign in first,
	 * linking to the custom path, so it is closed to them.
	 */
	private static function signed_out_can_sign_up(): bool {
		$mode = apply_filters( 'wpmu_active_signup', get_site_option( 'registration', 'none' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter.

		return in_array( $mode, array( 'user', 'all' ), true );
	}

	/**
	 * Whether this request is for `wp-register.php`, the retired registration address. No
	 * such file ships: core's rewrite rule sends it to `index.php`, and `redirect_canonical()`
	 * redirects it to the registration form, which is at a custom path.
	 */
	private static function is_register_request(): bool {
		return 'wp-register.php' === basename( self::request_path() );
	}

	/**
	 * This request's path as WordPress reads it: `REQUEST_URI` before its query and
	 * fragment, decoded, lowercased, repeated slashes collapsed and no trailing slash.
	 * Core reads `//wp-register.php` as `/wp-register.php`; wp_parse_url() reads it as a
	 * network-path reference whose host is `wp-register.php` and whose path is empty, which
	 * let it past the closed addresses to a redirect naming the custom path. The URI is
	 * read with its control characters removed and every other byte kept, so the path is
	 * compared as the server received it.
	 */
	private static function request_path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? (string) filter_var( wp_unslash( $_SERVER['REQUEST_URI'] ), FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) : '';
		// A request line in absolute form names the scheme and host first.
		$uri  = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '', $uri );
		$path = (string) preg_replace( '/[?#].*$/s', '', $uri );

		return strtolower( rtrim( (string) preg_replace( '#/{2,}#', '/', rawurldecode( $path ) ), '/' ) );
	}

	private static function serve_login(): void {
		// The variables wp-login.php sets at its top level and its functions read as globals.
		global $error, $interim_login, $action, $user_login;

		self::forbid_caching();
		require ABSPATH . 'wp-login.php';
		exit;
	}

	private static function serve_signup(): void {
		// Keeps wp-blog-header.php, which wp-signup.php requires, from loading the theme a second time.
		global $wp_did_header;

		self::forbid_caching();
		$wp_did_header = true; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the page is served from inside wp-blog-header.php already.
		wp();
		// At its own address the page is a request for itself, which core does not
		// answer with a 404; at the custom path the query found nothing. Page caching
		// (`CacheHeaders::plan()`) replaces core's no-cache value on a 404 inside wp(),
		// so it is sent again before the 200.
		nocache_headers();
		status_header( 200 );
		self::require_signup_page( ABSPATH . 'wp-signup.php' );
		exit;
	}

	/**
	 * Require the sign-up page inside a buffer whose callback,
	 * {@see self::rewrite_signup_page()}, rewrites its two closed addresses as the buffer
	 * is flushed. When the page returns, any buffer it left open inside this one is
	 * flushed into it, and the buffer is closed here. Core's page also ends the request
	 * itself (`die()` on a redirect or a refusal); the buffer is then closed on `shutdown`
	 * by {@see self::close_signup_page()}, inside the response size counter's buffer
	 * ({@see ResponseBuffer::CLOSE_INNER}) and before core's `wp_ob_end_flush_all()`.
	 *
	 * @param string $file The sign-up page: core's `wp-signup.php`.
	 */
	private static function require_signup_page( string $file ): void {
		// wp-signup.php's top-level variables its functions read as globals, and the one
		// wp-blog-header.php reads in the scope it is required from.
		global $wp_did_header, $wp_query, $active_signup, $current_user, $blogname, $blog_title, $errors, $domain, $path;

		$buffer = new ResponseBuffer();
		if ( $buffer->open( array( self::class, 'rewrite_signup_page' ), 0 ) ) {
			self::$signup_buffer = $buffer;
			add_action( 'shutdown', array( self::class, 'close_signup_page' ), ResponseBuffer::CLOSE_INNER );
		}

		require $file;

		$level = $buffer->level();
		if ( null === $level ) {
			return;
		}
		while ( ob_get_level() > $level + 1 && $buffer->is_open() ) {
			ob_end_flush();
		}
		$buffer->close();
	}

	/**
	 * Flush and close the sign-up page's buffer when the page ended the request itself;
	 * the `shutdown` callback {@see self::require_signup_page()} books. Does nothing once
	 * the buffer is closed. See {@see ResponseBuffer::close()}.
	 */
	public static function close_signup_page(): void {
		if ( null !== self::$signup_buffer ) {
			self::$signup_buffer->close();
		}
	}

	/**
	 * The sign-up page prints two addresses no filter reaches: its forms post to the
	 * relative `wp-signup.php`, and a new site's confirmation links to that site's
	 * `wp-login.php`. Both are closed addresses, so both are pointed at the custom
	 * paths — the new site's in the query form, which works with or without its
	 * pretty permalinks. Also the output callback of the buffer the page is captured in:
	 * PHP passes the `PHP_OUTPUT_HANDLER_*` flags as a second argument, which is not read.
	 *
	 * @param string $html The page as printed.
	 */
	public static function rewrite_signup_page( $html ): string {
		$html  = (string) $html;
		$login = CustomLoginSettings::login_path();
		$html  = str_replace(
			'action="wp-signup.php"',
			'action="' . esc_url( self::address( home_url( '/' ), CustomLoginSettings::registration_path() ) ) . '"',
			$html
		);
		if ( '' === $login ) {
			return $html;
		}

		return (string) preg_replace( '#(href=["\'](?:https?:)?//[^"\'?\#]*/)wp-login\.php(?=["\'])#', '${1}?' . $login, $html );
	}

	private static function answer_old_address(): void {
		self::forbid_caching();

		switch ( CustomLoginSettings::old_address() ) {
			case CustomLoginSettings::OLD_HOME:
				wp_safe_redirect( home_url( '/' ) );
				exit;
			case CustomLoginSettings::OLD_REDIRECT:
				$target = CustomLoginSettings::redirect_url();
				if ( CustomLoginSettings::valid_redirect_url( $target ) ) {
					// The administrator chose the target, another host included.
					wp_redirect( $target ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- an administrator's own setting.
					exit;
				}
				break;
		}

		self::not_found();
	}

	/**
	 * The theme's own 404 page, as any unknown address gets.
	 */
	private static function not_found(): void {
		global $wp_query;

		if ( is_admin() || wp_installing() ) {
			// A theme cannot be rendered inside the admin (core draws its admin bar there
			// and fails), nor on the install page (core loads no theme while installing), so
			// the visitor is sent to wp-login.php, as the admin always does, and that address
			// answers with the 404. The URL is built from the stored option: `site_url()`
			// would hand out the custom path.
			self::$raw_redirect = true;
			wp_safe_redirect( self::plain_login_url() );
			exit;
		}

		if ( ! defined( 'WP_USE_THEMES' ) ) {
			define( 'WP_USE_THEMES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- core's own switch for the template loader.
		}
		wp();
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
		require ABSPATH . WPINC . '/template-loader.php';
		exit;
	}

	/**
	 * The plain `wp-login.php` for a location at this blog's custom sign-in address, its
	 * query and fragment kept; null for any other location. Compared without the scheme:
	 * wp_login_url() may use another one than home_url().
	 */
	private static function plain_login_location( string $location ): ?string {
		$path = CustomLoginSettings::login_path();
		if ( '' === $path ) {
			return null;
		}
		$strip   = static function ( string $url ): string {
			return (string) preg_replace( '#^[a-z][a-z0-9+.-]*:#i', '', $url );
		};
		$address = $strip( self::address( home_url( '/' ), $path ) );
		$rest    = $strip( $location );
		if ( 0 !== stripos( $rest, $address ) ) {
			return null;
		}
		$tail = (string) substr( $rest, strlen( $address ) );
		if ( 0 === strpos( $tail, '/' ) ) {
			$tail = (string) substr( $tail, 1 );
		}
		if ( '' !== $tail && ! in_array( $tail[0], array( '?', '&', '#' ), true ) ) {
			return null;
		}
		if ( 0 === strpos( $tail, '&' ) ) {
			// The query form's own key is gone: the rest of its query starts the plain one.
			$tail = '?' . substr( $tail, 1 );
		}

		return self::plain_login_url() . $tail;
	}

	/**
	 * This blog's `wp-login.php`, built from the stored `siteurl` option: `site_url()` would
	 * hand out the custom path.
	 */
	private static function plain_login_url(): string {
		return set_url_scheme( trailingslashit( (string) get_option( 'siteurl' ) ) . 'wp-login.php', 'login' );
	}

	/**
	 * Whether core runs this request in fatal-error recovery mode, entered through the
	 * emailed link: core validated the cookie before any plugin loaded.
	 */
	private static function in_recovery_mode(): bool {
		return wp_is_recovery_mode();
	}

	/** The answer depends on the visitor's session, so no page cache may keep it. */
	private static function forbid_caching(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page-cache plugins' shared signal.
		}
		nocache_headers();
	}

	private static function names_old_address( string $value ): bool {
		return Str::contains( $value, 'wp-login.php' ) || Str::contains( $value, 'wp-signup.php' );
	}

	/**
	 * The scheme a URL was built with, for the home URL standing in for it.
	 */
	private static function scheme_of( string $url ): string {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );

		return is_string( $scheme ) && '' !== $scheme ? strtolower( $scheme ) : 'relative';
	}

	/**
	 * The home URL and blog a redirect to an old address belongs to: this blog for a
	 * relative reference or this blog's own address, the main site for the network's.
	 * Null for anything else — another blog or another host is left alone.
	 *
	 * @return array{0: string, 1: int|null}|null
	 */
	private static function home_for_location( string $location ): ?array {
		$prefix = (string) preg_replace( '#(?:wp-login|wp-signup)\.php(?:[?\#].*)?$#s', '', $location );
		if ( '' === $prefix ) {
			return array( home_url( '/' ), null );
		}

		$scheme = self::scheme_of( $location );
		$owners = array(
			array( array( site_url( '/' ), home_url( '/' ) ), home_url( '/', $scheme ), null ),
			array( array( network_site_url( '/' ), network_home_url( '/' ) ), network_home_url( '/', $scheme ), self::main_site_id() ),
		);
		foreach ( $owners as list( $bases, $home, $blog_id ) ) {
			foreach ( $bases as $base ) {
				if ( self::same_base( $prefix, $base ) ) {
					return array( $home, $blog_id );
				}
			}
		}

		return null;
	}

	/**
	 * Whether the part of a location before the file name is a blog's base URL: compared
	 * without the scheme, and by path alone for a reference that carries no host.
	 */
	private static function same_base( string $prefix, string $base ): bool {
		$strip  = static function ( string $url ): string {
			return strtolower( trailingslashit( (string) preg_replace( '#^[a-z][a-z0-9+.-]*:#i', '', $url ) ) );
		};
		$prefix = $strip( $prefix );
		$base   = $strip( $base );

		if ( Str::starts_with( $prefix, '//' ) ) {
			return $prefix === $base;
		}
		$path = wp_parse_url( $base, PHP_URL_PATH );

		return trailingslashit( strtolower( is_string( $path ) ? $path : '/' ) ) === $prefix;
	}

	private static function main_site_id(): ?int {
		return is_multisite() ? (int) Network::main_site_id() : null;
	}

	/**
	 * Whether a blog's custom address is the query form `/?<path>`: without pretty
	 * permalinks, where a path does not reach WordPress, and with PATHINFO ones (core's
	 * WP_Rewrite::using_index_permalinks()), where `/index.php/<path>` would make core's
	 * is_login() true on every front-end request. The router serves that form only then.
	 */
	private static function uses_query_form( ?int $blog_id ): bool {
		$structure = self::permalink_structure( $blog_id );

		return '' === $structure || 1 === preg_match( '#^/*index\.php#', $structure );
	}

	private static function permalink_structure( ?int $blog_id ): string {
		$structure = null !== $blog_id && is_multisite() && get_current_blog_id() !== $blog_id
			? get_blog_option( $blog_id, 'permalink_structure' )
			: get_option( 'permalink_structure' );

		return is_string( $structure ) ? $structure : '';
	}
}
