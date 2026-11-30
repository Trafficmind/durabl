<?php

namespace Durabl\Plugin\CacheHeaders;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Repository\Query\CommentActivity;
use Durabl\Plugin\Service\CacheInvalidationService;

defined( 'ABSPATH' ) || exit;

/**
 * The request-path half of Caching → Configuration → Page caching: exactly one
 * `Cache-Control` on an anonymous front-end GET/HEAD response whose page type is known,
 * built from the site's one page lifetime.
 *
 * - Sent through the `wp_headers` filter, before core calls `header()`: the value and
 *   the removal of `Expires` land in one array, so nothing is sent twice, and every
 *   later `nocache_headers()` (WooCommerce's cart, `wp_die()`, `session_start()`)
 *   still overrides it — the safe direction. WordPress before 6.1 sends headers before
 *   the main query runs, so the page type is unknown there; that range sends on `wp`
 *   at priority 0 instead, which is still ahead of those overrides.
 * - Never on a personalised response ({@see self::allows()}); never over a
 *   `Cache-Control` someone else set, except core's own no-cache value on an anonymous
 *   404, which this replaces ({@see self::plan()}).
 * - A redirect loses the value this request sent for the page, wherever it is issued, so a
 *   page lifetime never rides on a temporary redirect. A 301/308 on `template_redirect`
 *   (canonical, old slug, a guessed 404 permalink) gets the page lifetime instead —
 *   unless someone else's `Cache-Control` stands, `nocache_headers()` included.
 * - `max-age=0`, with the lifetime in `s-maxage` for the edge and other shared caches,
 *   and the stale windows switched on in the settings.
 * - Sent only while the edge can purge the pages it keeps: the `caching` add-on and a
 *   linked zone ({@see CacheInvalidationService::is_active()}), and only once the
 *   administrator switches page caching on.
 */
final class CacheHeaders {

	public const HEADER                 = 'Cache-Control';
	public const RESPONSE_SCOPE_HEADER  = 'Tm-Cache-Response-Scope';
	public const RESPONSE_SCOPE_REQUEST = 'request';
	private const SET_COOKIE_HEADER     = 'Set-Cookie';

	/** The value sent when the lifetime is zero. */
	public const NO_CACHE = 'no-cache, no-store, must-revalidate';

	/** The redirect statuses that are permanent, and so may be cached. */
	private const PERMANENT_REDIRECTS = array( 301, 308 );

	/** Cookie name prefixes that personalise an anonymous visitor's page. */
	private const PERSONAL_COOKIES = array(
		'comment_author_',
		'wp-postpass_',
		'woocommerce_items_in_cart',
		'wp_woocommerce_session_',
		'woocommerce_cart_hash',
		// The Recently Viewed widget renders the visitor's own history from it on any page.
		'woocommerce_recently_viewed',
	);

	/** The only characters a value built here may hold — defense in depth before `header()`. */
	private const VALUE_PATTERN = '/^[a-z0-9=, -]+$/';

	/**
	 * The value this request sent for the page, so a redirect can tell it apart from a
	 * value someone else set; null when it sent none.
	 *
	 * @var string|null
	 */
	private static $sent = null;

	public static function register_hooks(): void {
		// The signal is read by the edge alone, so only a site linked to a zone sends
		// it. Linked, not proxied: the edge may already serve the site while the stored
		// assignment status still lags the DNS. It remains active when Page caching is
		// off: an older shared entry may still be retained by the edge for its stale
		// windows.
		if ( AccessGate::domain_linked() ) {
			if ( WpVersion::at_least( '6.1' ) ) {
				add_filter( 'wp_headers', array( self::class, 'filter_response_scope' ), 20, 1 );
			} else {
				add_action( 'wp', array( self::class, 'send_response_scope' ), 0 );
			}
		}

		if ( ! CacheHeaderSettings::enabled() || ! CacheInvalidationService::is_active() ) {
			return;
		}

		self::$sent = null;

		if ( WpVersion::at_least( '6.1' ) ) {
			add_filter( 'wp_headers', array( self::class, 'filter_wp_headers' ), 20, 1 );
		} else {
			add_action( 'wp', array( self::class, 'send_on_wp' ), 0 );
		}

		add_filter( 'wp_redirect_status', array( self::class, 'filter_redirect_status' ), 20, 1 );
	}

	/**
	 * Mark an answer for a signed-in WordPress user as request-specific before
	 * core sends its headers. A cookie name alone cannot establish this context.
	 *
	 * @param mixed $headers
	 * @return mixed
	 */
	public static function filter_response_scope( $headers ) {
		if ( ! is_array( $headers ) || ! is_user_logged_in() ) {
			return $headers;
		}

		foreach ( array_keys( $headers ) as $name ) {
			if ( 0 === strcasecmp( (string) $name, self::RESPONSE_SCOPE_HEADER ) ) {
				unset( $headers[ $name ] );
			}
		}

		$headers[ self::RESPONSE_SCOPE_HEADER ] = self::RESPONSE_SCOPE_REQUEST;

		return $headers;
	}

	/** WordPress before 6.1 sends its header array before the main query runs. */
	public static function send_response_scope(): void {
		if ( ! headers_sent() && is_user_logged_in() ) {
			header( self::RESPONSE_SCOPE_HEADER . ': ' . self::RESPONSE_SCOPE_REQUEST, true );
		}
	}

	/**
	 * `wp_headers`: the page's value in the array core is about to send.
	 *
	 * @param mixed $headers
	 * @return mixed
	 */
	public static function filter_wp_headers( $headers ) {
		if ( ! is_array( $headers ) ) {
			return $headers;
		}

		foreach ( $headers as $name => $value ) {
			if ( 0 === strcasecmp( (string) $name, self::SET_COOKIE_HEADER ) ) {
				return $headers;
			}
		}

		$existing = null;
		foreach ( $headers as $name => $value ) {
			if ( 0 === strcasecmp( (string) $name, self::HEADER ) ) {
				$existing = (string) $value;
				unset( $headers[ $name ] );
			}
		}

		$value = self::page_value( $existing ?? self::sent_header( self::HEADER ) );
		if ( null === $value || 1 !== preg_match( self::VALUE_PATTERN, $value ) ) {
			if ( null !== $existing ) {
				$headers[ self::HEADER ] = $existing;
			}

			return $headers;
		}

		$headers[ self::HEADER ] = $value;
		if ( self::NO_CACHE !== $value ) {
			foreach ( array_keys( $headers ) as $name ) {
				if ( 0 === strcasecmp( (string) $name, 'Expires' ) ) {
					unset( $headers[ $name ] );
				}
			}
			header_remove( 'Expires' );
		}

		self::$sent = $value;

		return $headers;
	}

	/** `wp` at 0, WordPress before 6.1 only: the page's value, once the main query ran. */
	public static function send_on_wp(): void {
		if ( headers_sent() ) {
			return;
		}

		$value = self::page_value( self::sent_header( self::HEADER ) );
		if ( null === $value ) {
			return;
		}

		self::send( $value );
		self::$sent = $value;
	}

	/**
	 * `wp_redirect_status`: the page lifetime on a permanent redirect, and no page
	 * lifetime on any other. Never changes the status.
	 *
	 * @param mixed $status
	 * @return mixed
	 */
	public static function filter_redirect_status( $status ) {
		if ( headers_sent() ) {
			return $status;
		}

		$action = self::redirect_plan(
			(int) $status,
			self::sent_header( self::HEADER ),
			self::$sent,
			self::redirect_value()
		);

		if ( null === $action ) {
			return $status;
		}

		if ( '' === $action ) {
			header_remove( self::HEADER );
			self::$sent = null;

			return $status;
		}

		self::send( $action );
		self::$sent = $action;

		return $status;
	}

	/**
	 * What to do with `Cache-Control` on a redirect: a value to send, `''` to remove
	 * the page's own, or null to leave the response alone.
	 *
	 * Only a header this request set, or none, is ours. Core's no-cache value is not: on
	 * a 404 this request has already replaced it (and it is `$sent`), so standing on
	 * a redirect it was put there on purpose, after us.
	 *
	 * @param string|null $current   The `Cache-Control` already set, if any.
	 * @param string|null $sent      The value this request sent for the page, if any.
	 * @param string|null $directive The redirect's value; null when the redirect may not get it.
	 */
	public static function redirect_plan( int $status, ?string $current, ?string $sent, ?string $directive ): ?string {
		if ( null !== $current && $current !== $sent ) {
			return null;
		}

		if ( null !== $directive && in_array( $status, self::PERMANENT_REDIRECTS, true ) ) {
			return $directive;
		}

		return null !== $current ? '' : null;
	}

	/**
	 * Whether a `Cache-Control` value may be set, and which: the page's value when
	 * nothing is set, or when core's no-cache value stands on a `not_found` page.
	 * Null leaves the response alone.
	 */
	public static function plan( string $directive, ?string $existing, string $type, string $no_cache ): ?string {
		if ( null === $existing || '' === trim( $existing ) ) {
			return $directive;
		}

		return 'not_found' === $type && $existing === $no_cache ? $directive : null;
	}

	/**
	 * The `Cache-Control` value of the settings, after the pagination factor (`$paged`,
	 * from the second page on) and the old-age multiplier (`$months` full months since
	 * the content changed), clamped to the shared-cache limit.
	 *
	 * The browser gets `max-age=0` and shared caches get `s-maxage`; a lifetime of 0 is
	 * not cached at all. Only feeds and permanent redirects may add the enabled
	 * `stale-while-revalidate` window; an HTML page never carries it.
	 *
	 * @param array{ttl: int, stale_if_error: bool, stale_while_revalidate: bool} $settings
	 */
	public static function directive( array $settings, int $factor, int $paged, int $months = 0, bool $allow_stale_while_revalidate = false ): string {
		$s = (int) $settings[ CacheHeaderSettings::FIELD_TTL ];

		if ( $factor > 0 && $paged > 1 ) {
			$s += min( $factor * ( $paged - 1 ), 10 * $s );
		}

		if ( $months > 0 ) {
			$s = intdiv( $s * ( $months + 12 ), 12 );
		}

		$shared = min( $s, CacheHeaderSettings::TTL_MAX_SECONDS );
		if ( 0 === $shared ) {
			return self::NO_CACHE;
		}

		$parts = array( 'max-age=0', 's-maxage=' . $shared );

		if ( $allow_stale_while_revalidate && ! empty( $settings[ CacheHeaderSettings::FIELD_STALE_WHILE_REVALIDATE ] ) ) {
			$parts[] = 'stale-while-revalidate=' . CacheHeaderSettings::STALE_WHILE_REVALIDATE_SECONDS;
		}

		if ( ! empty( $settings[ CacheHeaderSettings::FIELD_STALE_IF_ERROR ] ) ) {
			$parts[] = 'stale-if-error=' . CacheHeaderSettings::STALE_IF_ERROR_SECONDS;
		}

		return implode( ', ', $parts );
	}

	/**
	 * Whether a request may get a cacheable value at all. Pure: the facts are read by
	 * {@see self::facts()}.
	 *
	 * @param array{method: string, flags: bool[], cookies: string[], set_cookie: bool, moderation_link: bool} $facts
	 */
	public static function allows( array $facts ): bool {
		if ( ! in_array( strtoupper( $facts['method'] ), array( 'GET', 'HEAD' ), true ) ) {
			return false;
		}

		if ( in_array( true, $facts['flags'], true ) || $facts['set_cookie'] ) {
			return false;
		}

		foreach ( $facts['cookies'] as $name ) {
			foreach ( self::PERSONAL_COOKIES as $prefix ) {
				if ( 0 === strpos( (string) $name, $prefix ) ) {
					return false;
				}
			}
		}

		// A moderation link shows the author their own pending comment; core gives it
		// its own short lifetime.
		return ! $facts['moderation_link'];
	}

	/** The page type the main query resolved to, or null for one that gets no header. */
	public static function page_type(): ?string {
		// A sitemap sets no conditional of its own, so `WP_Query` reads it as the home page.
		if ( '' !== (string) get_query_var( 'sitemap' ) || '' !== (string) get_query_var( 'sitemap-stylesheet' ) ) {
			return null;
		}
		if ( is_feed() ) {
			return 'feeds';
		}
		if ( is_404() ) {
			return 'not_found';
		}
		if ( is_front_page() && ! is_paged() ) {
			return 'front';
		}
		if ( is_attachment() ) {
			return 'attachments';
		}
		if ( is_single() ) {
			return 'posts';
		}
		if ( is_page() ) {
			return 'pages';
		}
		if ( is_home() ) {
			return 'index';
		}
		if ( is_category() ) {
			return 'categories';
		}
		if ( is_tag() ) {
			return 'tags';
		}
		if ( is_author() ) {
			return 'authors';
		}
		if ( is_search() ) {
			return 'search';
		}
		if ( is_date() || is_tax() || is_post_type_archive() ) {
			return 'archives';
		}

		return null;
	}

	/**
	 * The value this request's page should carry, given the `Cache-Control` already
	 * set; null when it carries none from here.
	 */
	private static function page_value( ?string $existing ): ?string {
		$type = self::page_type();
		if ( null === $type || ! self::allows( self::facts() ) ) {
			return null;
		}

		$factor    = CacheHeaderSettings::PAGINATION_FACTORS[ $type ] ?? 0;
		$months    = in_array( $type, CacheHeaderSettings::OLD_AGE_TYPES, true ) ? self::content_age_months() : 0;
		$directive = self::directive( CacheHeaderSettings::get(), $factor, (int) get_query_var( 'paged' ), $months, 'feeds' === $type );

		return self::plan( $directive, $existing, $type, self::core_no_cache() );
	}

	/**
	 * The value of a redirect that may carry one: issued on
	 * `template_redirect`, for a request that may get a cacheable value at all. Public
	 * so the tests pin both gates.
	 */
	public static function redirect_value(): ?string {
		if ( ! doing_action( 'template_redirect' ) || ! self::allows( self::facts() ) ) {
			return null;
		}

		return self::directive( CacheHeaderSettings::get(), 0, 0, 0, true );
	}

	/**
	 * The request as {@see self::allows()} reads it. Public so the tests pin how each
	 * WordPress condition becomes an exclusion.
	 *
	 * @return array{method: string, flags: bool[], cookies: string[], set_cookie: bool, moderation_link: bool}
	 */
	public static function facts(): array {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$post   = get_queried_object();

		$flags = array(
			is_user_logged_in(),
			is_admin(),
			is_preview(),
			is_customize_preview(),
			is_trackback(),
			is_robots(),
			is_embed(),
			$post instanceof \WP_Post && '' !== (string) $post->post_password,
		);

		if ( function_exists( 'is_cart' ) && function_exists( 'is_checkout' ) && function_exists( 'is_account_page' ) ) {
			$flags[] = (bool) is_cart() || (bool) is_checkout() || (bool) is_account_page();
		}

		return array(
			'method'          => $method,
			'flags'           => $flags,
			'cookies'         => array_map( 'strval', array_keys( $_COOKIE ) ),
			'set_cookie'      => null !== self::sent_header( self::SET_COOKIE_HEADER ),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only presence is read, nothing is acted on.
			'moderation_link' => isset( $_GET['unapproved'], $_GET['moderation-hash'] ),
		);
	}

	/**
	 * Full months since the queried post or its newest approved comment changed, in
	 * UTC; 0 when unknown.
	 */
	private static function content_age_months(): int {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return 0;
		}

		$changed = strtotime( $post->post_modified_gmt . ' UTC' );

		if ( (int) $post->comment_count > 0 ) {
			$commented = CommentActivity::latest_approved_gmt( (int) $post->ID );
			if ( null !== $commented ) {
				$changed = max( (int) $changed, (int) strtotime( $commented . ' UTC' ) );
			}
		}

		if ( false === $changed || $changed <= 0 ) {
			return 0;
		}

		$then = new \DateTimeImmutable( '@' . $changed );
		$diff = $then->diff( new \DateTimeImmutable( '@' . time() ) );

		return 0 !== $diff->invert ? 0 : $diff->y * 12 + $diff->m;
	}

	/** Core's no-cache `Cache-Control`, after its `nocache_headers` filter. */
	private static function core_no_cache(): string {
		$headers = wp_get_nocache_headers();

		return isset( $headers['Cache-Control'] ) ? (string) $headers['Cache-Control'] : '';
	}

	/** A header already handed to PHP, by name; null when none is. */
	private static function sent_header( string $name ): ?string {
		$prefix = strtolower( $name ) . ':';

		foreach ( headers_list() as $line ) {
			if ( 0 === strpos( strtolower( $line ), $prefix ) ) {
				return trim( (string) substr( $line, strlen( $prefix ) ) );
			}
		}

		return null;
	}

	/** Send a value built here, dropping `Expires` beside a cacheable one. */
	private static function send( string $value ): void {
		if ( 1 !== preg_match( self::VALUE_PATTERN, $value ) ) {
			return;
		}

		header( self::HEADER . ': ' . $value, true );
		if ( self::NO_CACHE !== $value ) {
			header_remove( 'Expires' );
		}
	}
}
