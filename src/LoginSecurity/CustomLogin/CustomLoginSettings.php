<?php

namespace Durabl\Plugin\LoginSecurity\CustomLogin;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Login Security → Settings → Custom login URL: the stored answer and its rules.
 *
 * One answer for the installation, like the rest of the tab: the paths are relative to
 * each blog's own address, so every blog of a network moves its sign-in page to the
 * same path under its own home URL. Enforced by {@see CustomLoginRouter}.
 *
 * **The move is in force only with a sign-in path** ({@see self::active()}): the switch
 * can be on with no path yet, and then nothing moves. A blog whose Site Address and
 * WordPress Address differ in host keeps its default addresses ({@see self::hosts_match()}). The emergency constant
 * {@see self::DISABLE_CONSTANT}, set in `wp-config.php`, turns it off whatever is stored —
 * the way back in for an administrator who no longer knows the address.
 */
final class CustomLoginSettings {

	public const OPTION_ENABLED           = DURABL_PREFIX . 'custom_login_enabled';
	public const OPTION_LOGIN_PATH        = DURABL_PREFIX . 'custom_login_path';
	public const OPTION_REGISTRATION_PATH = DURABL_PREFIX . 'custom_login_registration_path';
	public const OPTION_OLD_ADDRESS       = DURABL_PREFIX . 'custom_login_old_address';
	public const OPTION_REDIRECT_URL      = DURABL_PREFIX . 'custom_login_redirect_url';

	/** Set to true in `wp-config.php` to serve the sign-in page at its default address again. */
	public const DISABLE_CONSTANT = 'DURABL_DISABLE_CUSTOM_LOGIN_URL';

	/** What a signed-out visitor gets at an old address. */
	public const OLD_NOT_FOUND = 'not_found';
	public const OLD_HOME      = 'home';
	public const OLD_REDIRECT  = 'redirect';

	public const OLD_ADDRESS_BEHAVIORS = array( self::OLD_NOT_FOUND, self::OLD_HOME, self::OLD_REDIRECT );

	public const DEFAULT_ENABLED     = false;
	public const DEFAULT_OLD_ADDRESS = self::OLD_NOT_FOUND;

	public const MAX_PATH_CHARS = 64;

	public const MAX_REDIRECT_URL_CHARS = 2048;

	/**
	 * Lowercase letters, digits, and single hyphens or underscores between them. `D`: a
	 * trailing newline is refused, not matched by `$`.
	 */
	public const PATH_PATTERN = '/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/D';

	/**
	 * Paths WordPress, its permalinks or a server already answer, and the redirects core
	 * itself makes from `/login`, `/admin` and `/dashboard`.
	 */
	private const RESERVED_PATHS = array(
		'admin',
		'author',
		'category',
		'comments',
		'dashboard',
		'embed',
		'feed',
		'index',
		'login',
		'page',
		'search',
		'sitemap',
		'tag',
		'trackback',
		'wp',
		'wp-activate',
		'wp-admin',
		'wp-content',
		'wp-cron',
		'wp-includes',
		'wp-json',
		'wp-login',
		'wp-signup',
		'wp-sitemap',
		'xmlrpc',
	);

	/**
	 * Names WordPress reads from a request's query string. The router also accepts the
	 * query form `/?<path>`, so a path from this list would serve the sign-in page for every
	 * link that carries the name (`/?s=…` is a search). Core's `WP::$public_query_vars` as
	 * of WordPress 7.1, then the names core adds or reads from `$_GET` on a front-end
	 * request. A name starting with `_` (`_wpnonce`) already fails `PATH_PATTERN`.
	 */
	private const QUERY_VAR_PATHS = array(
		'm',
		'p',
		'posts',
		'w',
		'cat',
		'withcomments',
		'withoutcomments',
		's',
		'search',
		'exact',
		'sentence',
		'calendar',
		'page',
		'paged',
		'more',
		'tb',
		'pb',
		'author',
		'order',
		'orderby',
		'year',
		'monthnum',
		'day',
		'hour',
		'minute',
		'second',
		'name',
		'category_name',
		'tag',
		'feed',
		'author_name',
		'pagename',
		'page_id',
		'error',
		'attachment',
		'attachment_id',
		'subpost',
		'subpost_id',
		'preview',
		'robots',
		'favicon',
		'taxonomy',
		'term',
		'cpage',
		'post_type',
		'embed',
		'rest_route',
		'sitemap-subtype',
		'sitemap-stylesheet',
		'preview_id',
		'preview_nonce',
		'replytocom',
		'unapproved',
		'moderation-hash',
		'customize_autosaved',
		'customize_changeset_uuid',
		'customize_messenger_channel',
		'customize_theme',
		'doing_wp_cron',
		'legacy-widget-preview',
		'wp_customize',
		'wp_scrape_key',
		'wp_scrape_nonce',
		'wp_site_preview',
		'wp_theme_preview',
	);

	public static function enabled(): bool {
		return '1' === (string) NetworkOptions::get( self::OPTION_ENABLED, (string) (int) self::DEFAULT_ENABLED );
	}

	public static function login_path(): string {
		return self::stored_path( self::OPTION_LOGIN_PATH );
	}

	public static function registration_path(): string {
		return self::stored_path( self::OPTION_REGISTRATION_PATH );
	}

	public static function old_address(): string {
		$value = (string) NetworkOptions::get( self::OPTION_OLD_ADDRESS, self::DEFAULT_OLD_ADDRESS );

		return in_array( $value, self::OLD_ADDRESS_BEHAVIORS, true ) ? $value : self::DEFAULT_OLD_ADDRESS;
	}

	public static function redirect_url(): string {
		$value = NetworkOptions::get( self::OPTION_REDIRECT_URL, '' );

		return is_string( $value ) ? $value : '';
	}

	/** Whether the emergency constant switches the move off. */
	public static function disabled_by_constant(): bool {
		return defined( self::DISABLE_CONSTANT ) && (bool) constant( self::DISABLE_CONSTANT );
	}

	/**
	 * Whether the move is switched on with a sign-in path and not by the constant. It is in
	 * force on every blog whose addresses share a host ({@see self::hosts_match()}).
	 */
	public static function configured(): bool {
		return self::enabled() && '' !== self::login_path() && ! self::disabled_by_constant();
	}

	/** Whether the sign-in page is served at the custom path on this request. */
	public static function active(): bool {
		return self::configured() && self::hosts_match();
	}

	/**
	 * Whether a blog's Site Address (`home`) and WordPress Address (`siteurl`) name the same
	 * host. The custom path lives under the home URL, so a sign-in there sets its cookies for
	 * the home host, while the dashboard and the passkey ceremonies run on the `siteurl`
	 * host: with two hosts the administrator would be sent back to the sign-in page for good.
	 * Paths may differ (WordPress in a subdirectory). The stored options are read, not
	 * `home_url()`/`site_url()`: they are autoloaded, are what core derives its cookie paths
	 * from, still honor `WP_HOME`/`WP_SITEURL`, and no URL filter (this router's own, or a
	 * language or domain plugin's per-request one) can change the answer.
	 *
	 * @param int|null $blog_id The blog, null for the current one.
	 */
	public static function hosts_match( ?int $blog_id = null ): bool {
		$other   = null !== $blog_id && is_multisite() && get_current_blog_id() !== $blog_id;
		$home    = $other ? get_blog_option( $blog_id, 'home' ) : get_option( 'home' );
		$siteurl = $other ? get_blog_option( $blog_id, 'siteurl' ) : get_option( 'siteurl' );
		$home    = is_string( $home ) ? wp_parse_url( $home, PHP_URL_HOST ) : null;
		$siteurl = is_string( $siteurl ) ? wp_parse_url( $siteurl, PHP_URL_HOST ) : null;

		return is_string( $home ) && '' !== $home && is_string( $siteurl ) && strtolower( $home ) === strtolower( $siteurl );
	}

	/**
	 * Why a path cannot be stored, or null when it can. The empty path is valid: it
	 * clears the setting.
	 *
	 * @param string $path  Already through {@see self::normalize_path()}.
	 * @param string $other The other path, which it must differ from.
	 */
	public static function path_error( string $path, string $other ): ?string {
		if ( '' === $path ) {
			return null;
		}
		if ( strlen( $path ) > self::MAX_PATH_CHARS || 1 !== preg_match( self::PATH_PATTERN, $path ) ) {
			return 'invalid';
		}
		if ( in_array( $path, self::RESERVED_PATHS, true ) || Str::starts_with( $path, 'wp-' ) ) {
			return 'reserved';
		}
		if ( in_array( $path, self::QUERY_VAR_PATHS, true ) ) {
			return 'query_var';
		}
		if ( $path === $other ) {
			return 'duplicate';
		}

		return null;
	}

	/**
	 * Whether a redirect target is an absolute http(s) URL that does not lead back to an
	 * address the move closes, nor to the custom path it hides.
	 *
	 * @param string        $url
	 * @param string[]|null $paths The custom paths to refuse, null for the stored ones.
	 */
	public static function valid_redirect_url( string $url, ?array $paths = null ): bool {
		if ( '' === $url || strlen( $url ) > self::MAX_REDIRECT_URL_CHARS ) {
			return false;
		}
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		$host   = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $scheme ) || ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) || ! is_string( $host ) || '' === $host ) {
			return false;
		}
		$path = wp_parse_url( $url, PHP_URL_PATH );
		$path = is_string( $path ) ? strtolower( rawurldecode( $path ) ) : '';

		return ! Str::contains( $path, 'wp-login.php' )
			&& ! Str::contains( $path, 'wp-signup.php' )
			&& ! Str::contains( $path, 'wp-register.php' )
			// On a single site it only forwards to the registration form, at the custom path.
			&& ! ( ! is_multisite() && Str::contains( $path, 'wp-activate.php' ) )
			&& ! Str::contains( $path . '/', '/wp-admin/' )
			&& ! self::names_custom_path( $url, $host, $path, $paths ?? array( self::login_path(), self::registration_path() ) );
	}

	/**
	 * Whether a URL on this site's or the main site's host names a custom path: as its last
	 * path segment (`/<path>`, `/index.php/<path>`, a subdirectory blog's `/<blog>/<path>`)
	 * or as a query key (`/?<path>`). A URL on another host is left alone.
	 *
	 * @param string   $url
	 * @param string   $host
	 * @param string   $path  The URL's path, decoded and lowercased.
	 * @param string[] $paths
	 */
	private static function names_custom_path( string $url, string $host, string $path, array $paths ): bool {
		$paths = array_diff( $paths, array( '' ) );
		if ( array() === $paths || ! in_array( strtolower( $host ), self::own_hosts(), true ) ) {
			return false;
		}
		$segments = explode( '/', rtrim( $path, '/' ) );
		if ( in_array( end( $segments ), $paths, true ) ) {
			return true;
		}
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( ! is_string( $query ) ) {
			return false;
		}
		parse_str( $query, $vars );
		foreach ( array_keys( $vars ) as $key ) {
			if ( in_array( strtolower( (string) $key ), $paths, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The hosts of this blog's and the main site's `home` and `siteurl`, lowercased. The
	 * stored options are read, as in {@see self::hosts_match()}.
	 *
	 * @return string[]
	 */
	private static function own_hosts(): array {
		$urls = array( get_option( 'home' ), get_option( 'siteurl' ) );
		if ( is_multisite() ) {
			$main   = (int) Network::main_site_id();
			$urls[] = get_blog_option( $main, 'home' );
			$urls[] = get_blog_option( $main, 'siteurl' );
		}
		$hosts = array();
		foreach ( $urls as $url ) {
			$host = is_string( $url ) ? wp_parse_url( $url, PHP_URL_HOST ) : null;
			if ( is_string( $host ) && '' !== $host ) {
				$hosts[] = strtolower( $host );
			}
		}

		return $hosts;
	}

	/**
	 * Store the settings given and leave the others alone. The values are validated by
	 * the caller; every change is logged as a warning naming the setting.
	 *
	 * @param array<string, mixed> $changes `enabled`, `login_path`, `registration_path`, `old_address_behavior`, `redirect_url`.
	 * @return bool Whether every given setting now holds its value.
	 */
	public static function save( array $changes ): bool {
		$saved = true;

		foreach ( self::fields() as $field => list( $option, $autoload ) ) {
			if ( ! array_key_exists( $field, $changes ) ) {
				continue;
			}

			$value  = 'enabled' === $field ? ( ! empty( $changes[ $field ] ) ? '1' : '0' ) : (string) $changes[ $field ];
			$before = NetworkOptions::get( $option, null );

			if ( ! NetworkOptions::put( $option, $value, $autoload ) ) {
				$saved = false;
				continue;
			}

			if ( (string) $before !== $value ) {
				// The paths are the point of the setting, so the log names the field only.
				Logger::log_warning(
					'[login-security] custom login ' . $field . ' changed',
					array( 'source' => 'settings' )
				);
			}
		}

		return $saved;
	}

	/**
	 * Field => its option and whether the request path reads it (the single-site
	 * autoload flag). The redirect target is read only when an old address is hit.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	private static function fields(): array {
		return array(
			'enabled'              => array( self::OPTION_ENABLED, true ),
			'login_path'           => array( self::OPTION_LOGIN_PATH, true ),
			'registration_path'    => array( self::OPTION_REGISTRATION_PATH, true ),
			'old_address_behavior' => array( self::OPTION_OLD_ADDRESS, true ),
			'redirect_url'         => array( self::OPTION_REDIRECT_URL, false ),
		);
	}

	/**
	 * A path as typed: surrounding spaces and slashes dropped, lowercased. Any other
	 * whitespace is kept, so {@see self::path_error()} refuses it rather than another
	 * path being stored. The save and the read both go through it.
	 *
	 * @param mixed $value
	 */
	public static function normalize_path( $value ): string {
		return strtolower( trim( is_string( $value ) ? $value : '', ' /' ) );
	}

	private static function stored_path( string $option ): string {
		$value = self::normalize_path( NetworkOptions::get( $option, '' ) );

		return null === self::path_error( $value, '' ) ? $value : '';
	}
}
