<?php

namespace Durabl\Plugin\RequestLog;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\RequestLog\StaticAssets\CssUrlRewriter;
use Durabl\Plugin\RequestLog\StaticAssets\HtaccessRewriteRules;
use Durabl\Plugin\Tools\Filesystem\Stream;
use Durabl\Plugin\Tools\LoopbackDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Serves static files routed through the `/tm-assets/` prefix so they pass through
 * PHP and land in `wp_durabl_request_logs`.
 *
 * Why this exists: the web server answers static requests directly (the root
 * .htaccess only forwards to `index.php` what is neither a file nor a
 * directory), so PHP never boots and {@see RequestRecorder} never sees them —
 * which is why the log has no rows for images, CSS or JS.
 * {@see \Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter} rewrites
 * asset URLs to a prefix that maps to no real directory, so those requests fall
 * through to `index.php` with no server configuration at all, and this class
 * answers them.
 *
 * Registration constraints (load-order invariants, not preferences — both are
 * encoded in {@see \Durabl\Plugin\Waf\WafKernel::register()}):
 *  - It MUST run after `plugins_loaded` priority -1, where
 *    {@see RequestRecorder::inspect()} registers the shutdown commit handler.
 *    Intercepting earlier means no log row at all. The `exit` here is safe:
 *    shutdown handlers still run after exit, so `commit()` writes the row.
 *  - It runs at priority 2 — after all eight firewalls, so asset requests are
 *    subject to the same WAF chain as everything else, and before the `Plugin`
 *    composition root (priority 10), so nothing else is built for a request
 *    that only returns a file.
 *  - Like the WAF layers it is **not** registered while the domain is served
 *    through the Trafficmind edge: this class exists to produce a `request_logs`
 *    row, and a proxied domain writes none locally. The URL rewriter switches off
 *    on the same condition, so no prefixed URLs are emitted there either — HTML
 *    cached from before the switch 404s until the page cache is purged.
 *
 * The verdict is deliberately left unset, so `commit()` falls back to
 * {@see RequestLogType::SYSTEM_TYPE_PROXY}. {@see RequestLogType::SYSTEM_TYPES}
 * is a closed vocabulary shared with the panel and the metric conditions — a
 * static asset is ordinary proxied traffic, not a new system type.
 */
final class StaticAssetProxy {

	/**
	 * Feature gate. Read here and by the URL rewriter — one source of truth.
	 *
	 * **Network-scoped**, like the other two below: whether a prefixed URL reaches PHP is a
	 * property of the server in front of the install, not of a blog, and the screen that
	 * carries these switches is a network administrator's
	 * ({@see \Durabl\Plugin\Service\LiveTrafficSettingsService}). Read through
	 * {@see NetworkOptions} throughout, and autoloaded on single-site for the reason
	 * {@see self::create_defaults()} gives.
	 */
	public const OPTION_ENABLED = DURABL_PREFIX . 'static_proxy_enabled';

	/**
	 * The same feature for wp-admin, on its own switch.
	 *
	 * Separate rather than one flag for both surfaces because the two carry very
	 * different traffic and very different cost. The front end is what a visitor
	 * sees and what the reports are about; wp-admin is a handful of logged-in
	 * editors, but it enqueues far more assets per page (the React admin build
	 * alone), so turning it on triples the page's PHP requests to answer a
	 * question about staff traffic. Whoever wants one rarely wants the other.
	 */
	public const OPTION_ADMIN_ENABLED = DURABL_PREFIX . 'static_proxy_admin_enabled';

	public const DEFAULT_ENABLED       = false;
	public const DEFAULT_ADMIN_ENABLED = false;

	/**
	 * Emit prefixed URLs with {@see self::COMPAT_SUFFIX} appended, for servers that answer
	 * static extensions before PHP ever runs.
	 *
	 * An nginx location like `location ~* \.(css|js|jpg|png)$ { expires max; }` with no
	 * `try_files` and no `fastcgi_pass` is picked by **extension** regardless of path, so
	 * `/tm-assets/…/a.jpg` is looked up on disk and 404s without PHP starting at all. The
	 * only lever left is the URL: a URI ending `.jpg.tmproxy` matches no extension regex
	 * and falls through to `index.php`.
	 *
	 * **Not an operator setting — the plugin decides.**
	 * {@see \Durabl\Plugin\Tools\StaticProxyProbe::calibrate()} writes whichever shape
	 * answered, when a surface is switched on and daily afterwards
	 * ({@see StaticProxyCalibration}), because the answer can change under the site. Left
	 * on where it is not needed it costs an odd-looking URL; left off where it is needed
	 * every asset 404s — hence seeded **on** in {@see self::create_defaults()}.
	 *
	 * It is a suffix and emphatically **not** a trailing slash: a slash moves the base
	 * relative references inside a proxied CSS or JS file resolve against
	 * (`…/css/a.css/fonts/x.woff`), which would 404 every font on *every* server. Those
	 * references are reached by rewriting the file instead — see
	 * {@see \Durabl\Plugin\RequestLog\StaticAssets\CssUrlRewriter}; a path a script
	 * builds at runtime stays out of reach.
	 *
	 * {@see self::match()} strips the suffix unconditionally, so HTML cached while this
	 * was on keeps resolving after it is switched off.
	 */
	public const OPTION_COMPAT_SUFFIX = DURABL_PREFIX . 'static_proxy_compat_suffix';

	/**
	 * What {@see self::OPTION_COMPAT_SUFFIX} appends to a prefixed URL: not an extension
	 * any server rule matches (so no `.tmp`, `.bak`, `.txt`), untouched by a CDN or
	 * reverse proxy, and still shaped like a filename so relative references resolve
	 * against the same directory.
	 *
	 * Stripped in {@see self::match()} and {@see self::canonical_path()}, so one file never
	 * resolves — or logs — under two paths.
	 */
	public const COMPAT_SUFFIX = '.tmproxy';

	/** One-time challenge for a signed calibration request. */
	public const PROBE_HEADER = 'X-Durabl-Static-Proxy-Probe';

	/**
	 * URL path prefix the rewriter prepends; maps to no real directory.
	 *
	 * **Must not collide with a directory name that occurs in the wild.** This was
	 * `/assets/` and that broke two things at once, because plugins and themes name
	 * their own asset folders exactly that:
	 *  - {@see \Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter::should_rewrite_path()}
	 *    refuses any path already carrying the prefix (its idempotency guard), so
	 *    every file under a real `…/assets/…` directory was silently left
	 *    unrewritten — i.e. never logged, which is the whole point of the feature;
	 *  - {@see self::match()} claims any path containing the prefix and
	 *    {@see self::send_not_found()} ends it with a hard 404, so a *page* whose
	 *    slug path contained `assets` stopped resolving while the feature was on.
	 * Both failures are silent and neither is reproducible on a bare install, so
	 * keep this prefix implausible as a real folder name.
	 */
	public const PREFIX = '/tm-assets/';

	/** Reserved segment for subdirectory Multisite routing. */
	public const MULTISITE_PREFIX = '/tm-assets.proxy/';

	/** Return the prefix for URLs emitted in the current site context. */
	public static function url_prefix(): string {
		if ( ! is_multisite() || is_subdomain_install() ) {
			return self::PREFIX;
		}

		$home_path = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return rtrim( $home_path, '/' ) . self::MULTISITE_PREFIX;
	}

	/** Recognize both emitted proxy markers without consulting WordPress. */
	public static function has_proxy_prefix( string $path ): bool {
		return false !== strpos( $path, self::PREFIX ) || false !== strpos( $path, self::MULTISITE_PREFIX );
	}

	/**
	 * Extensions this proxy will serve, mapped to the `Content-Type` it sends.
	 *
	 * A whitelist, never a blacklist — the document root also holds .php files,
	 * wp-config backups, .sql dumps and .env files, and this handler answers
	 * before any server-level deny rule that would normally cover them.
	 *
	 * The types are declared here rather than resolved with `wp_check_filetype()`,
	 * which reads {@see wp_get_mime_types()} — the **upload** allowlist. Script,
	 * font and SVG types are deliberately absent from it (they are not uploadable),
	 * so it returns `false` for `js`, `mjs`, `map`, `svg`, `woff`, `woff2`, `ttf`,
	 * `otf` and `eot`, and every one of those would go out as
	 * `application/octet-stream`. (The media types below *are* in that map — they
	 * are uploadable — but they are declared here too so one table answers the
	 * whole question.) That is not cosmetic: browsers refuse to execute
	 * a module script under that type, and `sent_mime_type` is what
	 * {@see RequestType::resolve()} classifies on, so the `js`/`font`/`img`
	 * buckets this feature exists to fill would stay empty for the commonest
	 * assets on the site.
	 *
	 * Content is never sniffed either (no `finfo`): the declared type follows the
	 * name, because guessing from the bytes of an attacker-supplied upload is how
	 * a `.png` starts being served as something executable.
	 */
	private const ALLOWED_EXTENSIONS = array(
		// Images.
		'webp'  => 'image/webp',
		'avif'  => 'image/avif',
		'png'   => 'image/png',
		'jpg'   => 'image/jpeg',
		'jpeg'  => 'image/jpeg',
		'gif'   => 'image/gif',
		'svg'   => 'image/svg+xml',
		'ico'   => 'image/vnd.microsoft.icon',
		// Styles and scripts.
		'css'   => 'text/css',
		'js'    => 'text/javascript',
		'mjs'   => 'text/javascript',
		'map'   => 'application/json',
		// Fonts.
		'woff'  => 'font/woff',
		'woff2' => 'font/woff2',
		'ttf'   => 'font/ttf',
		'otf'   => 'font/otf',
		'eot'   => 'application/vnd.ms-fontobject',
		// Media. Types taken from WordPress' own upload map (`wp_get_mime_types()`)
		// so a proxied response declares a file exactly as WordPress does when it
		// accepts the upload — anything else and a browser would be told one thing
		// by the media library and another by this handler.
		//
		// Serving these needs the `Range` support in {@see self::send_file()}: a
		// player issues a ranged request the moment it starts, and seeking is
		// nothing but ranged requests. Do not add a media type without checking
		// that it is still there.
		'mp4'   => 'video/mp4',
		'm4v'   => 'video/mp4',
		'webm'  => 'video/webm',
		'ogv'   => 'video/ogg',
		'mov'   => 'video/quicktime',
		'mkv'   => 'video/x-matroska',
		'avi'   => 'video/avi',
		'mpeg'  => 'video/mpeg',
		'mpg'   => 'video/mpeg',
		'3gp'   => 'video/3gpp',
		'3g2'   => 'video/3gpp2',
		'flv'   => 'video/x-flv',
		'wmv'   => 'video/x-ms-wmv',
		'mp3'   => 'audio/mpeg',
		'm4a'   => 'audio/mpeg',
		'aac'   => 'audio/aac',
		'ogg'   => 'audio/ogg',
		'oga'   => 'audio/ogg',
		'wav'   => 'audio/wav',
		'flac'  => 'audio/flac',
		'mka'   => 'audio/x-matroska',
		'wma'   => 'audio/x-ms-wma',
	);

	/** Bytes per read while streaming a response body. */
	private const CHUNK_BYTES = 262144;

	/**
	 * Directory-level web-server config files that can blanket-deny access to
	 * everything below them. Read by {@see self::is_access_protected()}.
	 */
	private const ACCESS_CONFIG_FILES = array( '.htaccess', 'web.config' );

	/**
	 * How much of such a file is inspected. The cap is what keeps a hostile or
	 * merely enormous `.htaccess` off the request path; a config bigger than this
	 * is not parsed at all and counts as protecting its directory, because a deny
	 * past the cap is a deny this class would otherwise miss.
	 */
	private const ACCESS_CONFIG_MAX_BYTES = 65536;

	/**
	 * Per-request reuse of configuration reads while URLs are emitted. A directory with
	 * no config costs one short key, so the entry bound covers far more directories than
	 * any page references; the byte bound keeps large configs from piling up. Neither
	 * changes an answer — a read past them is simply not kept.
	 */
	private const ACCESS_CONFIG_CACHE_ENTRIES = 4096;
	private const ACCESS_CONFIG_CACHE_BYTES   = 1048576;

	/**
	 * Directives that mean "not servable to an anonymous client", tested against
	 * whatever is in scope for the requested file.
	 *
	 * Each is anchored to the start of a line, so a commented-out or quoted mention
	 * does not count. The proxy answers every client from the same PHP process and
	 * cannot present a password, a cookie the server tests or the operator's
	 * address, so any condition on the client is one it cannot reproduce. Every
	 * `Require` but an unconditional grant therefore counts — authentication,
	 * addresses, `local`, `env`, `expr`, `method` and negations alike — and so does
	 * every `Deny from`, whichever clients it names, mod_ssl's `SSLRequire` and
	 * `SSLRequireSSL`, and a `<RequireNone>` section, inside which even
	 * `Require all granted` denies everyone. mod_ssl's `SSLVerifyClient require`
	 * counts too: the proxy presents no client certificate.
	 */
	private const DENY_DIRECTIVES = array(
		// Apache 2.4: any authorization requirement except `Require all granted`.
		'/^[ \t]*Require[ \t]+(?!all[ \t]+granted(?:[ \t]|$))\S/mi',
		'/^[ \t]*<[ \t]*RequireNone\b/mi',
		// Apache 2.2: any denied client, `all`, an address or an `env=` variable.
		'/^[ \t]*Deny(?:[ \t]|$)/mi',
		'/^[ \t]*AuthType[ \t]+\S/mi',
		// mod_ssl: an expression over the request or the connection, HTTPS only, or a
		// client certificate.
		'/^[ \t]*SSLRequire(?:SSL)?(?:[ \t]|$)/mi',
		'/^[ \t]*SSLVerifyClient[ \t]+(?!(?:none|optional|optional_no_ca)[ \t]*$)\S/mi',
	);

	/** IIS blanket denials, in ASP.NET or URL Authorization attribute order. */
	private const IIS_DENY = '/<deny\b[^>]*\busers\s*=\s*["\']\*["\']|<add\b(?=[^>]*\baccessType\s*=\s*["\']Deny["\'])(?=[^>]*\busers\s*=\s*["\']\*["\'])[^>]*>/i';

	/**
	 * Restrictions `Satisfy Any` does not lift for an anonymous client: `Satisfy Any`
	 * accepts either the host check or authentication, so it reopens a directory only
	 * while the host check passes everyone. A denied client, a `mutual-failure` order
	 * or a `<RequireNone>` section fails that check for someone, and mod_ssl's
	 * requirements are not part of it at all.
	 */
	private const SATISFY_ANY_EXCEPTIONS = '/^[ \t]*(?:Deny(?:[ \t]|$)|Order[ \t]+(?!(?:deny,allow|allow,deny)[ \t]*$)\S|SSLRequire(?:SSL)?(?:[ \t]|$)|SSLVerifyClient[ \t]+(?!(?:none|optional|optional_no_ca)[ \t]*$)\S|<[ \t]*RequireNone\b)/mi';

	/**
	 * The two directive families a `<Files>` block can replace for the files it covers.
	 *
	 * The mod_access_compat module has no per-directory merge, so a section holding any `Order`,
	 * `Allow` or `Deny` replaces the parent's host check, including `Satisfy`. mod_authz_core's
	 * default `AuthMerging Off` lets a section's own `Require` replace the parent's
	 * authorization, which makes the parent's `AuthType` moot.
	 * Neither family lifts the other, and nothing lifts mod_ssl's requirements. Each
	 * pattern matches a whole line, so the same one detects and removes the family.
	 */
	private const HOST_FAMILY  = '/^[ \t]*(?:Order|Allow|Deny|Satisfy)\b.*$/mi';
	private const AUTHZ_FAMILY = '/^[ \t]*(?:Require|AuthType)\b.*$/mi';

	/** Whether the feature is on for the front end. */
	public static function is_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, self::DEFAULT_ENABLED );
	}

	/** Whether the feature is on for wp-admin. */
	public static function is_admin_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ADMIN_ENABLED, self::DEFAULT_ADMIN_ENABLED );
	}

	/** Whether emitted URLs carry {@see self::COMPAT_SUFFIX}. See {@see self::OPTION_COMPAT_SUFFIX}. */
	public static function is_compat_suffix_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_COMPAT_SUFFIX );
	}

	/**
	 * Whether either surface is on.
	 *
	 * What {@see \Durabl\Plugin\Waf\WafKernel::register()} gates the serving
	 * half on: the two switches decide which pages *emit* prefixed URLs, but a
	 * prefixed URL that nothing answers is a 404, so the handler has to be
	 * registered as soon as any surface can produce one. Gating it on the
	 * front-end switch alone would 404 every admin asset while only the admin
	 * switch was on.
	 */
	public static function is_enabled_anywhere(): bool {
		return self::is_enabled() || self::is_admin_enabled();
	}

	/**
	 * Whether a URL path names something this proxy is able to serve.
	 *
	 * The rewriter must ask before prefixing a URL: it and this handler have to
	 * agree on the same set, or a URL gets pointed at a prefix that then refuses
	 * it and the asset 404s where it used to load. `wp-content/uploads` is full of
	 * types absent from {@see self::ALLOWED_EXTENSIONS} — pdf, mp4, mp3, zip,
	 * office documents — so this is the difference between the feature logging
	 * assets and the feature breaking every download link on the site.
	 *
	 * Callers pass a query-free path: both `rewrite_url()` (via `wp_parse_url`)
	 * and `rewrite_content()` (its capture stops at `?`) already produce that
	 * shape.
	 */
	public static function is_servable_extension( string $path ): bool {
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );

		return isset( self::ALLOWED_EXTENSIONS[ $extension ] );
	}

	/**
	 * Seed the switch as off.
	 *
	 * Called from {@see \Durabl\Plugin\Service\LiveTrafficSettingsService::create_defaults()},
	 * because this is one switch on that settings screen. Autoloaded, and it has to stay
	 * that way: {@see self::is_enabled()} is read at `plugins_loaded` on **every** request —
	 * by {@see \Durabl\Plugin\Waf\WafKernel::register()} and again by the URL rewriter —
	 * so an autoload=off row would cost a dedicated SELECT per request (the trap
	 * `ChallengeService::ensure_enabled_autoloaded()` exists to repair for the challenge
	 * gate). On a network there is no autoload column at all and the bulk prime is what
	 * keeps the read free, which is why all three keys are listed in
	 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}.
	 *
	 * `claim()` rather than `add()`: activation runs on every blog of a network and
	 * `wp_sitemeta` has no unique index to make a bare insert safe.
	 */
	public static function create_defaults(): void {
		NetworkOptions::claim( self::OPTION_ENABLED, (int) self::DEFAULT_ENABLED, true );
		NetworkOptions::claim( self::OPTION_ADMIN_ENABLED, (int) self::DEFAULT_ADMIN_ENABLED, true );

		// Seeded **on** while both surfaces are off: the value reaches no browser before
		// the switch-on calibrates, and until the probe has run the safe assumption is
		// the server that needs it.
		//
		// Seeded **off** where a surface is already on — only reachable through
		// `Upgrader`, i.e. an install that has been serving plain prefixed URLs to
		// somebody's satisfaction. Seeding 1 there would move every asset URL to the
		// suffixed shape on the update itself, through caches that then hold it, over a
		// question this install has already answered. The daily calibration asks again.
		NetworkOptions::claim( self::OPTION_COMPAT_SUFFIX, self::is_enabled_anywhere() ? 0 : 1, true );
	}

	/**
	 * Flip the switch.
	 *
	 * Stored as 1/0 rather than a bool so the row round-trips as the same scalar
	 * whatever the option cache does with it, matching `CdnSettingsService`.
	 */
	public static function set_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_ENABLED, $enabled ? 1 : 0, true );
	}

	/** Flip the wp-admin switch. */
	public static function set_admin_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_ADMIN_ENABLED, $enabled ? 1 : 0, true );
	}

	/** Flip the URL-suffix compatibility switch. */
	public static function set_compat_suffix_enabled( bool $enabled ): void {
		NetworkOptions::update( self::OPTION_COMPAT_SUFFIX, $enabled ? 1 : 0, true );
	}

	/**
	 * Entry point wired onto `plugins_loaded` (priority 2) from
	 * {@see \Durabl\Plugin\Waf\WafKernel::register()}.
	 */
	public static function inspect(): void {
		$request = Request::instance();
		$path    = $request->get_path();

		$relative = self::match( $path );
		if ( null === $relative ) {
			return;
		}

		// Declared before the file is resolved, so a missing asset is logged under
		// its real URL too — a 404 on /wp-content/… is the useful row, a 404 on
		// /tm-assets/wp-content/… only records our own prefix.
		$canonical = self::canonical_path( $path );
		$request->set_canonical_path( $canonical );

		// A static file answers reads and nothing else. The web server would have
		// refused the rest; serving a file's bytes in response to a DELETE is a
		// surprise nobody asked for, and the row still records the attempt.
		$method = strtoupper( $request->get_method() );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			self::send_method_not_allowed();
		}

		$file = self::resolve_file( $relative );

		if ( null === $file ) {
			self::send_not_found();
		}

		self::send_file( $file, self::rewritten_body( $file, $canonical ) );
	}

	/**
	 * The request path with the proxy prefix taken back out — the URL this asset
	 * is reachable at when the feature is off.
	 *
	 * Keep the original path percent-encoded for the recorder. Both routes carry
	 * the complete origin path after the marker. The Multisite route also carries
	 * a public site path before the marker so WordPress loads the right blog.
	 *
	 * Public because it is the inverse of this class's own prefix — the one piece
	 * of knowledge that says a logged row and the asset's real URL are the same
	 * thing — and it is pinned by a test.
	 */
	public static function canonical_path( string $path ): string {
		$route = self::request_route( $path );
		if ( null === $route ) {
			return $path;
		}

		$canonical = substr( $path, 0, $route['position'] )
			. '/'
			. ltrim( (string) substr( $path, $route['position'] + strlen( $route['prefix'] ) ), '/' );

		// The row is supposed to read as the asset's real URL, which carries no suffix;
		// otherwise one file logs under two paths depending on a switch.
		return self::strip_compat_suffix( $canonical );
	}

	/**
	 * Returns the requested file path relative to the install root, or null when
	 * this request does not belong to the proxy.
	 *
	 * `Request::get_path()` is the raw URI minus the query string, so it is still
	 * percent-encoded — decode before touching the filesystem.
	 *
	 * The prefix is located rather than matched at offset 0 because the rewriter
	 * only substitutes `scheme://host` in a URL: on a subdirectory install the
	 * site's base path survives *after* the prefix (`/tm-assets/blog/wp-content/…`),
	 * so that base path is stripped from the remainder to get back to an
	 * install-root-relative path.
	 *
	 * **The base path comes from `site_url()`, not `home_url()`,** because the
	 * remainder is about to be resolved against ABSPATH and it is the *install*
	 * URL that maps onto ABSPATH. The two agree on an ordinary install and diverge
	 * in the "give WordPress its own directory" layout (`siteurl` = `/wp`,
	 * `home` = `/`), where `WP_CONTENT_URL` defaults to `siteurl . '/wp-content'`
	 * — so asset paths carry the install subdirectory. Stripping the home path
	 * there removes nothing, leaves `wp/` in the remainder and joins it onto an
	 * ABSPATH that already ends in `wp/`, producing `…/wp/wp/wp-content/…`: a path
	 * that never exists, so every asset on the site 404s. Do not "simplify" this
	 * back to `home_url()` to match
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter::to_rel_path()} —
	 * that helper builds storage keys, not filesystem paths, so the distinction
	 * does not bite there.
	 *
	 * Public as the testable seam for the URL-to-install-path mapping: the only
	 * other way in is {@see self::inspect()}, which ends in `exit`.
	 */
	public static function match( string $path ): ?string {
		$route = self::request_route( $path );
		if ( null === $route ) {
			return null;
		}

		// Stripped whatever {@see self::OPTION_COMPAT_SUFFIX} currently says: HTML cached
		// while it was on outlives the switch, and nothing on disk carries the suffix.
		$encoded = (string) substr( $path, $route['position'] + strlen( $route['prefix'] ) );
		// Encoded separators and invalid escapes can map differently at the origin.
		// Keep a claimed request in the proxy so the resolver returns a generic 404.
		if ( 0 !== preg_match( '/%(?:2f|5c|00)|%(?![0-9a-f]{2})/i', $encoded ) ) {
			return '';
		}
		$remainder = self::strip_compat_suffix( rawurldecode( $encoded ) );

		$base_path = trim( rawurldecode( (string) wp_parse_url( site_url(), PHP_URL_PATH ) ), '/' );
		if ( '' !== $base_path && Str::starts_with( $remainder, $base_path . '/' ) ) {
			$remainder = (string) substr( $remainder, strlen( $base_path ) + 1 );
		}

		return $remainder;
	}

	/**
	 * Match the legacy prefix or the complete prefix for the current subdirectory site.
	 *
	 * @return array{prefix:string,position:int}|null
	 */
	private static function request_route( string $path ): ?array {
		$legacy    = strpos( $path, self::PREFIX );
		$multisite = strpos( $path, self::MULTISITE_PREFIX );
		if ( false !== $multisite ) {
			$prefix = self::url_prefix();
			if ( self::PREFIX !== $prefix && 0 === strpos( $path, $prefix ) ) {
				return array(
					'prefix'   => $prefix,
					'position' => 0,
				);
			}
			if ( false === $legacy || $legacy > $multisite ) {
				return null;
			}
		}

		return false === $legacy ? null : array(
			'prefix'   => self::PREFIX,
			'position' => $legacy,
		);
	}

	/** Whether a URL path can be emitted through the proxy on this request. */
	public static function is_proxyable_url_path( string $path, bool $early = true ): bool {
		if ( '' === $path || '/' !== $path[0] || '' === ABSPATH ) {
			return false;
		}
		$relative = self::match( self::PREFIX . substr( $path, 1 ) );
		if ( null === $relative ) {
			return false;
		}

		// Early stylesheet emission must not invoke theme or upload filters.
		return null !== self::resolve_file( $relative, null, $early ? self::constant_roots() : null, true );
	}

	/** Whether the URL path maps to the bundled runtime asset families and both can be proxied. */
	public static function is_runtime_asset_path_proxyable( string $path ): bool {
		if ( ! defined( 'DURABL_PLUGIN_DIR' ) || '' === ABSPATH || '' === $path
			|| '/' !== $path[0] || '/' !== substr( $path, -1 ) ) {
			return false;
		}
		$relative = self::match( self::PREFIX . substr( $path, 1, -1 ) );
		$root     = realpath( ABSPATH );
		$assets   = realpath( DURABL_PLUGIN_DIR . 'assets' );
		if ( null === $relative || ! self::is_valid_relative_path( $relative ) || ! is_string( $root ) || ! is_string( $assets ) ) {
			return false;
		}
		$expected = rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		if ( $assets !== $expected ) {
			return false;
		}
		$roots = self::constant_roots();
		foreach ( array( 'flags', 'promo' ) as $family ) {
			$directory = $assets . DIRECTORY_SEPARATOR . $family;
			if ( realpath( $directory ) !== $directory || ! self::within_servable_root( $directory, $roots )
				|| self::is_directory_access_protected( $directory, null, $root, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The bytes to serve when they are not the file's own — today, a stylesheet whose own
	 * references have been routed through the prefix ({@see CssUrlRewriter}).
	 *
	 * Null means "serve the file as it is", which is also the answer for an unchanged
	 * stylesheet, so the streaming path with its `Range` support stays in play.
	 */
	private static function rewritten_body( string $file, string $canonical_path ): ?string {
		if ( 'css' !== strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) )
			|| (int) filesize( $file ) > CssUrlRewriter::MAX_BYTES ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Raw bytes of a local stylesheet on the request path; WP_Filesystem is not loaded this early and would ask for credentials.
		$css = @file_get_contents( $file );
		if ( ! is_string( $css ) ) {
			return null;
		}

		$rewritten = CssUrlRewriter::rewrite( $css, $canonical_path, self::site_origin() );

		return $rewritten === $css ? null : $rewritten;
	}

	/**
	 * This site's `scheme://host[:port]`, base path left off — the anchor the URL rewriter
	 * substitutes, and what tells a reference pointing back here from a third-party one.
	 */
	public static function site_origin(): string {
		$parts  = (array) wp_parse_url( home_url( '/' ) );
		$scheme = (string) ( $parts['scheme'] ?? 'https' );
		$host   = (string) ( $parts['host'] ?? '' );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		return $scheme . '://' . $host . $port;
	}

	/**
	 * The inverse of what
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter::finish_url()}
	 * appends, so the served file and the logged row are the same whether the switch is on
	 * or off. The suffix is only ever the last thing in the path, and no caller still has
	 * a query string here.
	 */
	private static function strip_compat_suffix( string $path ): string {
		return Str::ends_with( $path, self::COMPAT_SUFFIX )
			? (string) substr( $path, 0, -strlen( self::COMPAT_SUFFIX ) )
			: $path;
	}

	/**
	 * Maps an install-root-relative path to an absolute file, or null when it
	 * does not resolve to something servable.
	 *
	 * @param string        $relative Install-root-relative path, from {@see self::match()}.
	 * @param string|null   $root     Install root. Production never passes it — it is the
	 *                                seam the wiring test needs, because WP_Mock defines
	 *                                `ABSPATH` as `''` for the whole suite (before this
	 *                                project's bootstrap can), so the resolver refuses it
	 *                                before `realpath()` can use the working directory.
	 *                                Pointing the suite's ABSPATH
	 *                                at a real directory instead is not an option: it
	 *                                reclassifies every scanner fixture as core.
	 * @param string[]|null $roots    Content roots. The same seam for the same reason:
	 *                                the default pair ({@see self::constant_roots()} +
	 *                                {@see self::relocated_roots()}) reads WP constants
	 *                                and `wp_get_upload_dir()`, neither of which answers
	 *                                under WP_Mock. Passing a list also collapses the two
	 *                                stages into one, which is what a fixture layout wants.
	 */
	private static function resolve_file( string $relative, ?string $root = null, ?array $roots = null, bool $emission = false ): ?string {
		$located = self::locate_file( $relative, $root, $roots );

		return null === $located || self::is_access_protected( $located['file'], $located['root'], $emission ) ? null : $located['file'];
	}

	/**
	 * Every check of {@see self::resolve_file()} but the access configuration.
	 *
	 * @param string[]|null $roots Content roots, as for {@see self::resolve_file()}.
	 * @return array{file:string,root:string}|null The file and the install root it was found under.
	 */
	private static function locate_file( string $relative, ?string $root, ?array $roots ): ?array {
		if ( ! self::is_valid_relative_path( $relative ) ) {
			return null;
		}

		$abspath = ABSPATH;
		$root    = $root ?? ( '' === $abspath ? false : realpath( $abspath ) );
		if ( ! is_string( $root ) || '' === $root ) {
			return null;
		}

		// Refuse aliases as well as escapes: a symlink can bypass configuration on
		// the requested path if only the resolved path's ancestors are inspected.
		$prefix    = rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		$candidate = $prefix . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
		$file      = realpath( $candidate );
		if ( false === $file || $file !== $candidate || ! Str::starts_with( $file, $prefix ) || ! is_file( $file ) ) {
			return null;
		}

		// Readability is checked here, not where the file is opened: send_file() has
		// already emitted Content-Length by then, so a failed fopen() would leave the
		// client with a 200 promising bytes that never arrive.
		//
		// Ahead of the location test on purpose: this pair is two filesystem calls and
		// touches no WP API, so a request for something this proxy never serves is turned
		// away before {@see self::relocated_roots()} could fire a third-party filter.
		if ( ! self::is_servable_extension( $file ) || ! is_readable( $file ) ) {
			return null;
		}

		// The install root is not the servable set: this handler answers ahead of the
		// web server, so it must not reach further than the half that hands out the
		// URLs. See {@see self::is_servable_location()}.
		if ( ! self::is_servable_location( $file, $roots, $root ) ) {
			return null;
		}

		return array(
			'file' => $file,
			'root' => $root,
		);
	}

	/**
	 * Which local access configuration keeps a URL path off the proxy, for the
	 * switch-on diagnosis. Reads the live configuration, as serving does.
	 *
	 * @param string $path Original URL path of an asset, `/wp-content/…` form.
	 * @return string|null Null when the local policy does not refuse the file, or the path
	 *                     names no servable file. Otherwise the refusing file's path
	 *                     relative to the verified document root (`.htaccess`,
	 *                     `wp-content/.htaccess`), or '' when no single file is
	 *                     responsible — an unverified document root, or a walk that
	 *                     never reached it. Never an absolute
	 *                     path: the answer is shown on screen and written to the log.
	 */
	public static function access_refusal_for_url_path( string $path ): ?string {
		if ( '' === $path || '/' !== $path[0] || '' === ABSPATH ) {
			return null;
		}
		$relative = self::match( self::PREFIX . substr( $path, 1 ) );
		$located  = null === $relative ? null : self::locate_file( $relative, null, self::constant_roots() );
		if ( null === $located ) {
			return null;
		}

		$refusal = self::directory_access_refusal( dirname( $located['file'] ), basename( $located['file'] ), $located['root'], false );
		if ( null === $refusal || '' === $refusal ) {
			return $refusal;
		}

		$document_root = self::access_document_root( $located['root'] );
		$prefix        = null === $document_root ? null : rtrim( $document_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;

		return null !== $prefix && Str::starts_with( $refusal, $prefix )
			? str_replace( DIRECTORY_SEPARATOR, '/', (string) substr( $refusal, strlen( $prefix ) ) )
			: basename( $refusal );
	}
	/** A decoded URL path must name one unambiguous install-relative location. */
	private static function is_valid_relative_path( string $relative ): bool {
		if ( false !== strpos( $relative, "\0" ) || false !== strpos( $relative, '\\' ) ) {
			return false;
		}
		foreach ( explode( '/', $relative ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether an already-resolved file sits somewhere this proxy may serve out of — the
	 * serving half's copy of the roots
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\AbstractUrlRewriter::content_roots()}
	 * (plus {@see \Durabl\Plugin\Tools\UrlRewriting\StaticProxyUrlRewriter::extra_content_roots()}'s
	 * `wp-admin`) lets the rewriting half prefix.
	 *
	 * **The two halves have to name the same set.** Confinement to the install root is
	 * a path-traversal guard, not a scope: it still leaves every allowed-extension file
	 * anywhere under ABSPATH readable on a `/tm-assets/…` URL — the install root's own
	 * files, a `wp-snapshots/` or `backup/` directory a host drops beside them, a
	 * deploy's stray `.map`, anything an operator parked in the docroot — none of which
	 * this feature ever emits a URL for. Nothing here is served that was not already
	 * reachable at its real URL on a default server, so this narrowing is not what makes
	 * those files safe; it keeps the alternative read channel no wider than the feature
	 * that needs it, which matters most where the check below cannot see the server's
	 * own rules ({@see self::is_access_protected()} reads `.htaccess`/`web.config` and
	 * nothing else, so an nginx or Caddy deny is invisible to it).
	 *
	 * **Two stages, and the order is the point.** {@see self::constant_roots()} answers
	 * from constants alone; only a file it does not claim reaches
	 * {@see self::relocated_roots()}, which is the half that fires WP filters. In the
	 * canonical layout the themes and uploads directories live *under* `WP_CONTENT_DIR`,
	 * so the first stage answers every real asset a *site* emits a URL for — but the
	 * second is **not** unreachable, because the path is the client's to pick: any
	 * readable allowed-extension file outside the constant roots takes a request there.
	 * Hence the shortcut between them. A caller supplying `$roots` (the test seam)
	 * collapses both into that one list.
	 *
	 * @param string[]|null $roots
	 * @param string|null   $install_root Symlink-resolved ABSPATH, when the caller has it
	 *                                    ({@see self::resolve_file()} always does). Only
	 *                                    the shortcut uses it; without it the shortcut is
	 *                                    skipped and the answer is unchanged.
	 */
	private static function is_servable_location( string $file, ?array $roots = null, ?string $install_root = null ): bool {
		if ( null !== $roots ) {
			return self::within_servable_root( $file, $roots );
		}

		if ( self::within_servable_root( $file, self::constant_roots() ) ) {
			return true;
		}

		// A file sitting *directly* in the install root cannot be inside a content root:
		// a root is always a directory below ABSPATH (the rewriting half drops one that
		// reduces to `''` for the same reason), so the second stage cannot change this
		// answer and only costs its filters. Without the shortcut `/favicon.ico` — the
		// one allowed-extension file a default docroot reliably holds — would let any
		// visitor fire `theme_root`/`upload_dir` callbacks at `plugins_loaded` priority 2
		// on demand. It narrows the exposure rather than closing it: a readable asset in
		// a `wp-snapshots/` tree still reaches stage two, which is the trade
		// {@see self::relocated_roots()} documents.
		if ( null !== $install_root && dirname( $file ) === $install_root ) {
			return false;
		}

		return self::within_servable_root( $file, self::relocated_roots() );
	}

	/**
	 * The roots derivable without calling a filtered WP API: `wp-includes`, `wp-admin`
	 * and the three content constants.
	 *
	 * `WP_CONTENT_DIR` is what makes this the stage that answers almost always — the
	 * theme root and the uploads directory both sit under it unless a site has moved
	 * them out, so an ordinary asset never needs the second stage at all.
	 *
	 * An empty list serves nothing rather than falling back to ABSPATH, and cannot occur
	 * on a real install: `ABSPATH . WPINC` resolves whenever `realpath( ABSPATH )` did.
	 *
	 * @return string[] Absolute, symlink-resolved directories, deduplicated.
	 */
	private static function constant_roots(): array {
		$paths = array( ABSPATH . WPINC, ABSPATH . 'wp-admin' );

		foreach ( array( 'WP_CONTENT_DIR', 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $constant ) {
			if ( defined( $constant ) ) {
				$paths[] = (string) constant( $constant );
			}
		}

		return self::real_dirs( $paths );
	}

	/**
	 * The two roots a site can move out from under `WP_CONTENT_DIR` — the theme root and
	 * the uploads directory — which can only be found by asking WordPress.
	 *
	 * **Kept behind {@see self::constant_roots()} because asking is not free and not
	 * inert.** `get_theme_root()` applies the `theme_root` filter and
	 * `wp_get_upload_dir()` the `upload_dir` filter, and this runs at `plugins_loaded`
	 * priority 2 — earlier than anything else in this plugin calls either (the rewriter
	 * waits for `template_redirect`/`admin_init`), and earlier than WordPress itself ever
	 * does. Third-party callbacks on `upload_dir` are common (media offload, multilingual,
	 * multisite) and register at file load, so they are already attached and would run
	 * here, on a path whose whole premise is that nothing else is built for a request that
	 * only returns a file ({@see self::inspect()} runs before the composition root for
	 * exactly that reason). Behind the first stage no *asset* request reaches them — but a
	 * request is not an asset request, and a client naming any readable allowed-extension
	 * file outside the constant roots does reach them. {@see self::is_servable_location()}
	 * shortcuts the one such file a default docroot always has (`/favicon.ico`, and
	 * everything else lying directly in the install root); what is left is a file in a
	 * stray directory, which a caller has to know is there.
	 *
	 * **Timing caveat, and it fails the safe way.** Even here the filters registered
	 * *inside* a `plugins_loaded` callback have not run yet, so a root relocated by one of
	 * those is not in the list and its assets 404 through the proxy — visible, recoverable
	 * and one switch away, where the opposite default would be a silent widening.
	 *
	 * @return string[] Absolute, symlink-resolved directories, deduplicated.
	 */
	private static function relocated_roots(): array {
		$paths = array( (string) get_theme_root() );

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$paths[] = (string) $uploads['basedir'];
		}

		return self::real_dirs( $paths );
	}

	/**
	 * `realpath()`s and deduplicates a list of candidate directories, dropping what does
	 * not resolve. Resolved because the file being tested is, and a content root reached
	 * through a symlink would otherwise never prefix-match its own files.
	 *
	 * @param string[] $paths
	 * @return string[]
	 */
	private static function real_dirs( array $paths ): array {
		$dirs = array();
		foreach ( $paths as $path ) {
			$real = realpath( $path );
			if ( is_string( $real ) ) {
				$dirs[ $real ] = true;
			}
		}

		return array_keys( $dirs );
	}

	/**
	 * Whether an already-resolved file sits inside one of the given roots — the test
	 * {@see self::is_servable_location()} applies to each of its two stages.
	 *
	 * Compared with a trailing separator appended, so `…/wp-content-old/x.png` is not
	 * claimed by a `…/wp-content` root — the same prefix trap `resolve_file()`'s install-root
	 * test avoids, and the reason a root is never matched bare.
	 *
	 * @param string[] $roots
	 */
	private static function within_servable_root( string $file, array $roots ): bool {
		foreach ( $roots as $root ) {
			$root = rtrim( $root, DIRECTORY_SEPARATOR );
			if ( '' !== $root && Str::starts_with( $file, $root . DIRECTORY_SEPARATOR ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A server-family hint for the settings warning, not an access-policy verdict.
	 *
	 * Local `.htaccess` and `web.config` checks run independently of this hint.
	 * Server, reverse-proxy and application rules outside those files remain invisible,
	 * including an nginx proxy in front of Apache. The warning appears on every server.
	 * Core's Apache global includes LiteSpeed; an unknown server returns false.
	 */
	public static function access_rules_visible(): bool {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- `$is_IIS` is core's own global, set in wp-includes/vars.php.
		global $is_apache, $is_IIS;

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- as above.
		return ! empty( $is_apache ) || ! empty( $is_IIS );
	}

	/**
	 * Whether a directory above this file blanket-denies web access to everything
	 * below it.
	 *
	 * **This handler answers before any server-level rule that would normally cover
	 * the file.** The request arrives on a `/tm-assets/…` URL, so a deny attached to
	 * the real path never fires, and without this check any allowed-extension file
	 * under ABSPATH is readable by anyone who knows the path. That is not a
	 * theoretical set: WooCommerce paid downloads (`uploads/woocommerce_uploads/`),
	 * WPForms and Gravity Forms entry uploads and membership plugins all drop a
	 * blanket-deny `.htaccess` into their directory and serve the file through a PHP
	 * gatekeeper that checks the order or the login. The media types in
	 * {@see self::ALLOWED_EXTENSIONS} are exactly what paid downloads are.
	 *
	 * The rule this enforces: **never serve what the origin web server would
	 * refuse.** A file behind a blanket deny is already unreachable at its real URL,
	 * so refusing it here restores the status quo rather than removing access — and
	 * the answer is {@see self::send_not_found()}, which neither confirms the file
	 * exists nor hints that a gate turned it down.
	 *
	 * `<Files>` / `<FilesMatch>` blocks are evaluated **against the requested
	 * filename** rather than dropped, because both directions of that decision are
	 * wrong in the wild:
	 *  - dropping every scoped block reads `deny from all` + `<Files ~ "\.(jpe?g|png)$">
	 *    Allow from all` — what Easy Digital Downloads writes into
	 *    `uploads/edd/` — as a sealed directory, so public images 404 the moment
	 *    the feature is switched on;
	 *  - keeping every scoped block reads the near-universal `<Files *.php>
	 *    Require all denied` hardening as a blanket deny, so *every* asset 404s.
	 * Matching the block's own pattern against the basename settles both: the same
	 * EDD directory serves its `.png` and refuses its `.mp4`, exactly as Apache does.
	 *
	 * Every unreadable, oversized or unparsable config answers "protected". This is
	 * the one place in this class where an error costs a leak of somebody's paid
	 * content, and the opposite failure — a 404 on an asset — is visible and
	 * recoverable.
	 *
	 * Two limits remain, both erring towards refusing rather than leaking: an nginx
	 * site keeps its deny rules outside the docroot, where this cannot see them (the
	 * plugins above still write the `.htaccess`, so their directories stay
	 * protected — and {@see self::access_rules_visible()} is what tells the operator
	 * the rest is on them), and a gatekeeper that guards its files with nothing but a
	 * PHP check has nothing here to detect. Inspect `.htaccess` up to the verified
	 * document root, which also covers WordPress installed in its own directory.
	 * `web.config` keeps its existing scope below ABSPATH.
	 */
	private static function is_access_protected( string $file, string $root, bool $emission = false ): bool {
		return self::is_directory_access_protected( dirname( $file ), basename( $file ), $root, $emission );
	}

	/** Check an ancestor chain for one filename, or an entire family when name is null. */
	private static function is_directory_access_protected( string $directory, ?string $name, string $root, bool $emission ): bool {
		return null !== self::directory_access_refusal( $directory, $name, $root, $emission );
	}

	/**
	 * What in an ancestor chain refuses a filename, or an entire family when name is null.
	 *
	 * @return string|null Null when nothing refuses. Otherwise the absolute path of the
	 *                     refusing configuration file, or '' when no single file is
	 *                     responsible (an unverified document root).
	 */
	private static function directory_access_refusal( string $directory, ?string $name, string $root, bool $emission ): ?string {
		$document_root = self::access_document_root( $root );
		if ( null === $document_root ) {
			return '';
		}

		$install_prefix = rtrim( $root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		$start          = $directory;

		while ( true ) {
			$below_install = Str::starts_with( $directory, $install_prefix ) && $directory !== $root;
			// Deny-only rewrite rules match the path relative to their config's directory.
			$path = null === $name ? null : str_replace(
				DIRECTORY_SEPARATOR,
				'/',
				( $start === $directory ? '' : substr( $start, strlen( rtrim( $directory, DIRECTORY_SEPARATOR ) ) + 1 ) . DIRECTORY_SEPARATOR ) . $name
			);
			foreach ( $below_install ? self::ACCESS_CONFIG_FILES : array( '.htaccess' ) as $config_name ) {
				$contents = self::access_config( $directory, $config_name, $below_install ? null : $document_root, $root, $emission );
				// A shared base cannot be verified against a filename-scoped rule.
				if ( false === $contents || ( is_string( $contents ) && '' !== $contents && (
					( null === $name && 0 !== preg_match( '/<\s*\/?\s*(?:Files(?:Match)?|location)\b/i', $contents ) )
					|| ( '.htaccess' === $config_name
						? self::denies_access_to( $contents, $name ?? '' ) || HtaccessRewriteRules::forbids( $contents, $path )
						: self::matches( self::IIS_DENY, $contents, true ) )
				) ) ) {
					return rtrim( $directory, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . $config_name;
				}
			}

			if ( $directory === $document_root ) {
				return null;
			}

			$parent = dirname( $directory );
			if ( $parent === $directory ) {
				return '';
			}
			$directory = $parent;
		}
	}

	/** Get the trusted ancestor through which Apache-compatible requests are mapped. */
	private static function access_document_root( string $root ): ?string {
		global $is_apache;

		// A server-owned filesystem path, verified as an ancestor below: kept as it is when it
		// holds no control character (a NUL included), else read as absent.
		$path     = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] )
			? (string) filter_var( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[^\x00-\x1F\x7F]+\z/' ) ) )
			: '';
		$absolute = Str::starts_with( $path, '/' ) || ( DIRECTORY_SEPARATOR === '\\' && 1 === preg_match( '~\A(?:[a-z]:[/\\\\]|\\\\\\\\)~i', $path ) );
		if ( $absolute && false === strpos( $path, "\0" ) ) {
			$document_root = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unavailable server mapping is handled below.
			if ( is_string( $document_root ) && is_dir( $document_root )
				&& ( $root === $document_root || Str::starts_with( $root, rtrim( $document_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR ) ) ) {
				return $document_root;
			}
		}

		return empty( $is_apache ) ? $root : null;
	}

	/** Stock rewrites are recognized only in the directory mapped to the site's home. */
	private static function stock_rewrite_base( string $directory, string $document_root ): ?string {
		$home = is_multisite() ? network_home_url( '/' ) : home_url( '/' );
		$path = wp_parse_url( $home, PHP_URL_PATH );
		if ( false === $path || ( is_string( $path ) && '' !== $path && ! Str::starts_with( $path, '/' ) ) ) {
			return null;
		}

		$relative = is_string( $path ) ? trim( $path, '/' ) : '';
		if ( '' === $relative ) {
			return $directory === $document_root ? '/' : null;
		}

		$decoded = rawurldecode( $relative );
		if ( ! self::is_valid_relative_path( $decoded ) || 0 !== preg_match( '/[\s\x00-\x1f\x7f]|%(?:2f|5c)|%(?![0-9a-f]{2})/i', $relative ) ) {
			return null;
		}

		$public_directory = rtrim( $document_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $decoded );

		return $directory === $public_directory ? '/' . $relative . '/' : null;
	}

	/** Derive a simple core path only when the routing directory contains the install. */
	private static function stock_core_prefix( string $directory, string $root ): ?string {
		if ( $directory === $root ) {
			return '';
		}
		$prefix = rtrim( $directory, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		if ( ! Str::starts_with( $root, $prefix ) ) {
			return null;
		}
		$relative = str_replace( DIRECTORY_SEPARATOR, '/', (string) substr( $root, strlen( $prefix ) ) );
		return 1 === preg_match( '~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~', $relative ) ? $relative . '/' : null;
	}

	/**
	 * Read one configuration and refuse unverified rewrites before basename checks.
	 *
	 * Only URL emission reuses results. The public handler always reads live rules.
	 *
	 * @return string|false|null
	 */
	private static function access_config( string $directory, string $name, ?string $document_root, string $root, bool $emission ) {
		static $configs = array();
		static $bytes   = 0;
		$key            = ( $document_root ?? '' ) . "\0" . $root . "\0" . $directory . DIRECTORY_SEPARATOR . $name;
		if ( $emission && array_key_exists( $key, $configs ) ) {
			return $configs[ $key ];
		}

		$contents = self::read_access_config( $directory, $name );
		if ( '.htaccess' === $name && is_string( $contents ) && '' !== $contents ) {
			$stock_base = null === $document_root ? null : self::stock_rewrite_base( $directory, $document_root );
			// Read the original server values. WordPress or a plugin may change $_SERVER
			// using a forwarding header, which cannot establish TLS at this server.
			$direct_https = null !== $stock_base
				&& function_exists( 'filter_input' )
				&& 'on' === filter_input( INPUT_SERVER, 'HTTPS' )
				&& 'https' === filter_input( INPUT_SERVER, 'REQUEST_SCHEME' );
			$contents     = HtaccessRewriteRules::verified_directives(
				$contents,
				$stock_base,
				self::stock_core_prefix( $directory, $root ),
				$direct_https
			) ?? false;
		}
		// The bound caps memory, never the answer: past it a configuration is read
		// again on its next use. Refusing instead dropped every asset past a few
		// dozen directories from Live Traffic on a heavy page, silently.
		$size = is_string( $contents ) ? strlen( $contents ) : 0;
		if ( $emission && count( $configs ) < self::ACCESS_CONFIG_CACHE_ENTRIES && $bytes + $size <= self::ACCESS_CONFIG_CACHE_BYTES ) {
			$configs[ $key ] = $contents;
			$bytes          += $size;
		}

		return $contents;
	}

	/**
	 * Read one expected configuration file, or return null for verified absence.
	 * False means that the directory or a complete, stable file cannot be read.
	 *
	 * @return string|false|null
	 */
	private static function read_access_config( string $directory, string $name ) {
		if ( ! @is_dir( $directory ) || ! @is_readable( $directory ) || ( DIRECTORY_SEPARATOR !== '\\' && ! @is_executable( $directory ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Inaccessible directories are refused.
			return false;
		}

		$path = rtrim( $directory, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR . $name;
		clearstatcache( true, $path );
		$before = self::access_config_metadata( $path );
		if ( ! is_array( $before ) ) {
			return $before;
		}

		// The mode check excludes symbolic links and all non-regular files.
		if ( 0100000 !== ( $before['mode'] & 0170000 ) || $before['size'] > self::ACCESS_CONFIG_MAX_BYTES || ! @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An unreadable file is refused.
			return false;
		}

		$handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- A local bounded snapshot is required before WordPress filesystem initialization.
		if ( false === $handle ) {
			return false;
		}

		$opened = @fstat( $handle ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed stat is refused.
		if ( ! is_array( $opened ) || ! self::same_config_snapshot( $before, $opened ) ) {
			@fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.PHP.NoSilencedErrors.Discouraged -- Close the local snapshot handle.
			return false;
		}

		$contents = @stream_get_contents( $handle, self::ACCESS_CONFIG_MAX_BYTES + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed read is refused.
		$finished = @fstat( $handle ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed stat is refused.
		@fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.PHP.NoSilencedErrors.Discouraged -- Close the local snapshot handle.
		clearstatcache( true, $path );
		$after = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A changed or missing entry is refused.

		if ( ! is_array( $finished ) || ! is_array( $after ) || ! is_string( $contents ) || strlen( $contents ) !== $before['size']
			|| ! self::same_config_snapshot( $before, $finished ) || ! self::same_config_snapshot( $before, $after ) ) {
			return false;
		}

		return $contents;
	}

	/**
	 * Read metadata for a fixed entry in a directory already verified as searchable.
	 *
	 * @return array<int|string, int>|false|null False when PHP restricts access and null for absence.
	 */
	private static function access_config_metadata( string $path ) {
		if ( empty( ini_get( 'open_basedir' ) ) ) {
			$metadata = @lstat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An absent config is expected.
			return false === $metadata ? null : $metadata;
		}

		// PHP rejects paths outside open_basedir before attempting lstat. Only the
		// warning from the filesystem lookup itself is expected for a missing entry.
		$missing = false;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Classify one access-config lookup; restore the previous handler in finally.
		set_error_handler(
			static function ( int $level, string $message ) use ( $path, &$missing ): bool {
				$missing = E_WARNING === $level && 'lstat(): Lstat failed for ' . $path === $message;
				return true;
			},
			E_WARNING
		);
		try {
			$metadata = lstat( $path );
		} finally {
			restore_error_handler();
		}

		return $missing && false === $metadata ? null : $metadata;
	}

	/**
	 * Compare the identity, type and change metadata of a configuration snapshot.
	 *
	 * @param array<int|string, int> $first File metadata from lstat() or fstat().
	 * @param array<int|string, int> $second File metadata to compare.
	 */
	private static function same_config_snapshot( array $first, array $second ): bool {
		foreach ( array( 'dev', 'ino', 'mode', 'size', 'mtime', 'ctime' ) as $field ) {
			if ( $first[ $field ] !== $second[ $field ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether configuration contents deny web access to one particular file.
	 *
	 * Resolves filename sections against the basename. Directives in a top-level
	 * matching section can replace the directory's rules for the same family. All
	 * other sections can add restrictions. Apache can skip them or apply them later,
	 * so their directives cannot prove that the effective policy grants access.
	 */
	private static function denies_access_to( string $contents, string $filename ): bool {
		$global       = '';
		$conditional  = '';
		$files        = array();
		$depth        = 0;
		$excluded     = null;
		$direct_files = false;

		// The classifier has already validated section nesting and normalized logical
		// lines. An opening tag can itself deny access, for example <RequireNone>.
		foreach ( explode( "\n", $contents ) as $line ) {
			if ( Str::starts_with( $line, '</' ) ) {
				if ( $depth === $excluded ) {
					$excluded = null;
				}
				--$depth;
				continue;
			}
			if ( Str::starts_with( $line, '<' ) ) {
				++$depth;
				if ( null !== $excluded ) {
					continue;
				}
				$section = preg_match( '/\A<Files(Match)?\b(.*)>\z/i', $line, $block );
				if ( false === $section ) {
					return true;
				}
				if ( 1 === $section ) {
					$applies = self::block_applies_to( $block[2], '' !== $block[1], $filename );
					if ( null === $applies ) {
						return true;
					}
					if ( ! $applies ) {
						$excluded = $depth;
					}
				} else {
					$conditional .= $line . "\n";
				}
				if ( 1 === $depth ) {
					$direct_files = 1 === $section && null === $excluded;
					if ( $direct_files ) {
						$files[] = '';
					}
				}
				continue;
			}
			if ( null !== $excluded ) {
				continue;
			}
			if ( 0 === $depth ) {
				$global .= $line . "\n";
			} elseif ( 1 === $depth && $direct_files ) {
				$files[ count( $files ) - 1 ] .= $line . "\n";
			} else {
				$conditional .= $line . "\n";
			}
		}

		if ( self::denies_everyone( $conditional, false ) ) {
			return true;
		}
		// Multiple matching sections can have different effective directives. Keep
		// directory restrictions unless a single section establishes the replacement.
		$relaxations = ! self::matches( self::HOST_FAMILY, $conditional, true )
			&& ! self::matches( '/^[ \t]*AuthMerging\b/mi', $conditional, true );
		if ( 1 === count( $files ) && $relaxations ) {
			$inherited = self::without_replaced_families( $global, $files[0] );
			return null === $inherited || self::denies_everyone( $inherited . $files[0] );
		}

		return self::denies_everyone( $global, empty( $files ) && $relaxations ) || self::denies_everyone( implode( '', $files ), false );
	}

	/**
	 * The parent's directives still in force under the in-scope blocks, or null when
	 * the engine fails (the caller then refuses the file).
	 */
	private static function without_replaced_families( string $inherited, string $in_scope ): ?string {
		$families = array();
		if ( self::matches( '/^[ \t]*(?:Order|Allow|Deny)\b/mi', $in_scope, false ) ) {
			$families[] = self::HOST_FAMILY;
		}
		// `AuthMerging And|Or` combines a block's requirements with the parent's
		// instead of replacing them, so the parent's stay in force.
		if ( self::matches( '/^[ \t]*Require\b/mi', $in_scope, false )
			&& ! self::matches( '/^[ \t]*AuthMerging\b/mi', $in_scope, true ) ) {
			$families[] = self::AUTHZ_FAMILY;
		}

		foreach ( $families as $family ) {
			$inherited = preg_replace( $family, '', $inherited );
			if ( null === $inherited ) {
				return null;
			}
		}

		return $inherited;
	}

	/**
	 * Whether a `<Files>` / `<FilesMatch>` block covers `$filename`, or null when
	 * its pattern cannot be evaluated (the caller then refuses the file).
	 *
	 * `<FilesMatch>` takes a regex, `<Files ~ …>` takes a regex, and a bare
	 * `<Files …>` takes a filename or a glob. A catch-all needs no special case any
	 * more: `.*` matches every basename by itself.
	 *
	 * @param string $attributes  Everything between the tag name and the closing `>`.
	 * @param bool   $is_match    Whether the tag was `<FilesMatch>`.
	 * @param string $filename    Basename of the file being requested.
	 */
	private static function block_applies_to( string $attributes, bool $is_match, string $filename ): ?bool {
		$scope    = trim( $attributes );
		$is_regex = $is_match;

		if ( Str::starts_with( $scope, '~' ) ) {
			$is_regex = true;
			$scope    = trim( (string) substr( $scope, 1 ) );
		}

		$scope = trim( $scope, "\"'" );
		if ( '' === $scope ) {
			return null;
		}

		if ( ! $is_regex ) {
			// A glob. fnmatch() is absent on a few builds; without it the block
			// cannot be judged, and an unjudged block must not silently vanish.
			if ( ! function_exists( 'fnmatch' ) ) {
				return null;
			}

			return fnmatch( $scope, $filename );
		}

		// The pattern comes from a local config file, so it is not attacker-supplied,
		// but it is still arbitrary text: escape the delimiter and treat a pattern
		// PCRE rejects as unjudgeable rather than as "does not apply".
		$pattern = '#' . preg_replace( '/(?<!\\\\)#/', '\\#', $scope ) . '#';
		$result  = @preg_match( $pattern, $filename ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An invalid pattern answers null below; the warning would fire on every request for the same file.

		return false === $result ? null : 1 === $result;
	}

	/**
	 * Whether the directives in scope shut the door on an anonymous client.
	 *
	 * Covers what the plugins this class exists to protect actually write, plus every
	 * condition that guards a directory without denying it outright — HTTP auth, a
	 * client allow or deny list, an environment variable or an expression over the
	 * request. The proxy can satisfy none of them on the visitor's behalf, so each
	 * means "not ours to serve".
	 *
	 * @param string $text         Directives in scope for the file.
	 * @param bool   $relaxations Whether the directives can prove a blanket allow.
	 */
	private static function denies_everyone( string $text, bool $relaxations = true ): bool {
		$host_grant = $relaxations && self::matches( '/^[ \t]*Allow[ \t]+from[ \t]+all(?:[ \t]|$)/mi', $text, false );
		// `Satisfy Any` makes the auth requirement optional, so a blanket allow
		// beside it really is public — unless the host check itself still refuses
		// somebody ({@see self::SATISFY_ANY_EXCEPTIONS}). Checked first: it is the one
		// combination that turns everything below into a false positive.
		if ( $host_grant && self::matches( '/^[ \t]*Satisfy[ \t]+Any[ \t]*$/mi', $text, false )
			&& ! self::matches( '/^[ \t]*Satisfy[ \t]+All\b/mi', $text, true )
			&& ! self::matches( self::SATISFY_ANY_EXCEPTIONS, $text, true ) ) {
			return false;
		}

		foreach ( self::DENY_DIRECTIVES as $pattern ) {
			if ( self::matches( $pattern, $text, true ) ) {
				return true;
			}
		}

		// Only the canonical `Order deny,allow` is known to allow by default.
		// Other order spellings require an explicit blanket host allow.
		return self::matches( '/^[ \t]*Order[ \t]+(?!deny,allow[ \t]*$)\S/mi', $text, true )
			&& ! $host_grant;
	}

	/**
	 * `preg_match()` with an explicit answer for the engine's own failure.
	 *
	 * `preg_match()` returns `false` on a backtrack or recursion limit, which is
	 * falsy — so an untested call reads "no deny found" and serves the file. Hosts
	 * do lower `pcre.backtrack_limit`, and the error does not even survive in
	 * `preg_last_error()` past the next successful call, so the failure is silent
	 * twice over. Every caller passes the answer that fails closed.
	 *
	 * @param bool $on_error What a failed match means for the caller.
	 */
	private static function matches( string $pattern, string $subject, bool $on_error ): bool {
		$result = preg_match( $pattern, $subject );

		return false === $result ? $on_error : 1 === $result;
	}

	/**
	 * Answer 404 and end the request.
	 *
	 * @return never
	 */
	private static function send_not_found(): void {
		status_header( 404 );
		// Content-Type matters even here: it is stored as `sent_mime_type` and is
		// what RequestType::resolve() falls back to when the client sends no
		// Sec-Fetch-Dest.
		header( 'Content-Type: text/plain; charset=utf-8' );
		exit;
	}

	/**
	 * Answer 405 and end the request.
	 *
	 * @return never
	 */
	private static function send_method_not_allowed(): void {
		status_header( 405 );
		// `Allow` is mandatory on a 405.
		header( 'Allow: GET, HEAD' );
		header( 'Content-Type: text/plain; charset=utf-8' );
		exit;
	}

	/** Build a validator from the bytes sent when a stylesheet is rewritten. */
	private static function asset_etag( string $file, int $mtime, int $size, ?string $body ): string {
		return '"' . ( null === $body ? md5( $file . $mtime . $size ) : hash( 'sha256', $body ) ) . '"';
	}

	private static function send_file( string $file, ?string $body = null ): void {
		$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		$mime      = self::ALLOWED_EXTENSIONS[ $extension ] ?? 'application/octet-stream';
		// A rewritten stylesheet is served from the string, not the file: its length is
		// what the client is told and what `Range` slices. Hash the actual body so
		// equal-length policy changes do not reuse a stale validator.
		$size        = null === $body ? (int) filesize( $file ) : strlen( $body );
		$mtime       = (int) filemtime( $file );
		$etag        = self::asset_etag( $file, $mtime, $size, $body );
		$dynamic_css = 'css' === $extension && ( null !== $body || $size <= CssUrlRewriter::MAX_BYTES );

		// The type is allowlist-derived and exact, so forbid re-interpretation:
		// this handler serves user-uploaded bytes (anything under uploads/), and
		// letting a browser sniff its own type back out is how an upload becomes
		// executable content.
		header( 'X-Content-Type-Options: nosniff' );
		header( 'ETag: ' . $etag );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
		header( 'Content-Type: ' . $mime );
		// Advertised on every response, as the web server did: a client only sends
		// `Range` once it has seen this, so omitting it is what made ranged requests
		// impossible rather than merely unimplemented.
		header( 'Accept-Ranges: bytes' );

		// A rewritten body revalidates on the ETag alone: its bytes depend on
		// OPTION_COMPAT_SUFFIX, which does not touch the file, so `Last-Modified` no
		// longer describes what is being served.
		if ( self::client_has_current_copy( $etag, $mtime, null !== $body || $dynamic_css ) ) {
			status_header( 304 );
			exit;
		}

		$range = self::parse_range( self::request_header( 'HTTP_RANGE' ), $size );

		// `If-Range` guards a resumed transfer: when the validator no longer matches,
		// the file changed under the client and continuing would splice new bytes
		// into an old download. RFC 9110 says ignore the range and send the whole
		// thing, which is what the client's own fallback expects.
		$if_range = self::request_header( 'HTTP_IF_RANGE' );
		if ( '' !== $if_range && ( $dynamic_css ? $if_range !== $etag : ! self::validator_matches( $if_range, $etag, $mtime ) ) ) {
			$range = null;
		}

		if ( false === $range ) {
			// Nothing of the requested span exists. The `*/size` form tells the client
			// how long the file actually is so it can retry sensibly.
			status_header( 416 );
			header( 'Content-Range: bytes */' . $size );
			exit;
		}

		if ( null === $range ) {
			status_header( 200 );
			self::send_probe_confirmation();
			self::send_body( $file, 0, $size, $body );
			exit;
		}

		[ $start, $end ] = $range;

		status_header( 206 );
		header( sprintf( 'Content-Range: bytes %d-%d/%d', $start, $end, $size ) );
		self::send_body( $file, $start, $end - $start + 1, $body );
		exit;
	}

	/** Confirm a fresh, successful response to a signed calibration request. */
	private static function send_probe_confirmation(): void {
		if ( ! LoopbackDetector::is_loopback_request() ) {
			return;
		}
		$challenge = Request::instance()->get_header( self::PROBE_HEADER );
		if ( 1 === preg_match( '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $challenge ) ) {
			header( 'Cache-Control: no-store' );
			header( self::PROBE_HEADER . ': ' . $challenge );
		}
	}

	/**
	 * The single byte range a client asked for, as `[start, end]` inclusive.
	 *
	 * Returns null for "send the whole file" — no header, an unparsable one, or a
	 * multi-range request, which RFC 9110 explicitly allows answering in full and
	 * which no player this serves actually sends. Returns false when the span lies
	 * entirely past the end of the file, the one case that owes the client a 416.
	 *
	 * Public because {@see self::send_file()} ends in `exit`, leaving this decision
	 * no other reachable entry point for a test — and it is the part with the edge
	 * cases: suffix ranges, open-ended ranges, and an end past EOF that must be
	 * clamped rather than refused.
	 *
	 * @param string $header Raw `Range` request header ('' when absent).
	 * @param int    $size   Size of the file on disk, in bytes.
	 * @return array{0: int, 1: int}|false|null
	 */
	public static function parse_range( string $header, int $size ) {
		if ( '' === $header || $size <= 0 ) {
			return null;
		}

		if ( 1 !== preg_match( '/^bytes=(\d*)-(\d*)$/', trim( $header ), $m ) ) {
			return null;
		}

		// `bytes=-` carries no numbers at all: unsatisfiable as a range, but the
		// tolerant reading is to hand over the file.
		if ( '' === $m[1] && '' === $m[2] ) {
			return null;
		}

		if ( '' === $m[1] ) {
			// Suffix form `bytes=-N`: the last N bytes, clamped to the whole file.
			$length = min( (int) $m[2], $size );

			return 0 === $length ? false : array( $size - $length, $size - 1 );
		}

		$start = (int) $m[1];
		if ( $start >= $size ) {
			return false;
		}

		// An end past EOF is clamped, not refused — a client asking for more than
		// exists still gets what exists, which is what every download manager and
		// media player expects.
		$end = '' === $m[2] ? $size - 1 : min( (int) $m[2], $size - 1 );

		return $start > $end ? false : array( $start, $end );
	}

	/**
	 * Whether an `If-Range` value still describes the file we are about to serve.
	 * Accepts either form the header may take — our strong ETag, or an HTTP date
	 * compared against the file's mtime.
	 */
	private static function validator_matches( string $if_range, string $etag, int $mtime ): bool {
		if ( Str::starts_with( $if_range, '"' ) || Str::starts_with( $if_range, 'W/' ) ) {
			return ltrim( $if_range, 'W/' ) === $etag;
		}

		$date = strtotime( $if_range );

		return false !== $date && $mtime <= $date;
	}

	/**
	 * Stream `$length` bytes from `$offset` to the client, and announce the length.
	 *
	 * Read in chunks rather than with `readfile()`, which can only send a whole
	 * file: a ranged response needs to start at an offset, and chunking also caps
	 * memory for a large file regardless of the range.
	 *
	 * Deliberately does NOT flush the output buffers: ResponseSizeCounter opened a
	 * pass-through buffer at priority -1 and clearing it would zero `bytes_out` on
	 * the log row. Its one-byte chunk threshold keeps this streaming, so nothing is
	 * held in memory beyond one chunk.
	 *
	 * WP_Filesystem is not an option here: it has no streaming read
	 * (`get_contents()` loads the whole file into memory, which a video or a large
	 * image would blow up), it is not loaded at `plugins_loaded`, and on a site
	 * whose credentials resolve to the ftpext transport it would open an FTP
	 * connection to serve a local file. This is a read of a file inside ABSPATH,
	 * already confined by {@see self::resolve_file()}.
	 */
	private static function send_body( string $file, int $offset, int $length, ?string $body = null ): void {
		header( 'Content-Length: ' . $length );

		if ( 'HEAD' === strtoupper( self::request_header( 'REQUEST_METHOD' ) ) ) {
			return;
		}

		// Already in memory, and short since only stylesheets are rewritten.
		if ( null !== $body ) {
			echo (string) substr( $body, $offset, $length ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Stylesheet bytes; Content-Type is allowlist-derived.
			return;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$handle = fopen( $file, 'rb' );
		if ( false === $handle ) {
			return;
		}

		if ( $offset > 0 ) {
			fseek( $handle, $offset );
		}

		$remaining = $length;
		while ( $remaining > 0 && ! feof( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$chunk = Stream::read( $handle, (int) min( self::CHUNK_BYTES, $remaining ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw file bytes; Content-Type is allowlist-derived.
			$remaining -= strlen( $chunk );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $handle );
	}

	/**
	 * A `$_SERVER` value, sanitized. Read directly rather than through `Http\Request`:
	 * these are compared against locally computed validators or matched by a strict
	 * regex, and their valid forms pass sanitizing unchanged.
	 */
	private static function request_header( string $key ): string {
		return isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	/**
	 * Conditional-request check. Without it every asset is transferred in full on
	 * every page view — a regression against what the web server did before the
	 * proxy took over.
	 */
	private static function client_has_current_copy( string $etag, int $mtime, bool $etag_only = false ): bool {
		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) )
			: '';

		$if_modified_since = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) )
			: '';

		if ( '' !== $if_none_match ) {
			// A proxy may merge several validators and mark them weak.
			$candidates = array_map( 'trim', explode( ',', str_replace( 'W/', '', $if_none_match ) ) );

			return in_array( $etag, $candidates, true ) || in_array( '*', $candidates, true );
		}

		if ( '' !== $if_modified_since && ! $etag_only ) {
			$since = strtotime( $if_modified_since );

			return false !== $since && $mtime <= $since;
		}

		return false;
	}
}
