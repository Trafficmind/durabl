<?php
namespace Durabl\Plugin\Tools\UrlRewriting;

use Durabl\Plugin\Compat\RequestFormat;
use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Public-side static-asset URL rewriter. When {@see self::is_rewrite_enabled()}
 * is true and {@see self::rewrite_target()} yields a host (optionally with a
 * path prefix), this swaps the origin host on every URL that flows through the
 * standard WP URL-builder filters:
 *
 *   ── URL-builder filters (fire at construction time, before the URL is
 *      emitted anywhere — catches everything built via the helpers):
 *   - includes_url            — `/wp-includes/*` (script modules,
 *                               importmap entries, polyfills)
 *   - content_url             — `/wp-content/*` (themes, plugins, uploads
 *                               outside the attachment API)
 *   - plugins_url             — `/wp-content/plugins/*`
 *   - theme_file_uri          — theme assets resolved via
 *                               `get_theme_file_uri()`, including
 *                               theme.json `file:./...` font face srcs
 *
 *   ── Late-stage filters (belt-and-braces for hand-built URLs and for
 *      callers that bypass the URL helpers):
 *   - script_loader_src       — enqueued <script> sources
 *   - style_loader_src        — enqueued <link rel="stylesheet"> hrefs
 *   - wp_get_attachment_url   — media-library file URLs
 *   - wp_calculate_image_srcset — responsive srcset entries
 *   - the_content             — origin URLs hardcoded into post HTML
 *                               (the URL-builder filters can't catch
 *                               literal strings stored in post_content)
 *   - render_block            — assembled block HTML, incl. blocks in FSE
 *                               templates / template parts that never flow
 *                               through the_content; catches theme-asset
 *                               URLs a pattern builds by concatenating the
 *                               filename onto get_template_directory_uri()
 *
 * That list is what {@see self::register_filters()} attaches, and a subclass may
 * replace it wholesale: {@see StaticProxyUrlRewriter} overrides it with one pass
 * over the finished HTML, because a rewriter whose target is the origin must not
 * hand its URLs to PHP code that maps a URL back onto a file path.
 *
 * Admin pages are untouched unless a subclass opts in via
 * {@see self::should_rewrite_in_admin()} (the dashboard / scanner / etc. would
 * break trying to load admin JS from a host that doesn't carry it) — and the last
 * three filters in that list run on rendered pages only, never on REST, AJAX or
 * JSON responses, because those hand URLs to something that may store them; see
 * {@see self::rewrites_stored_values()}. Any URL
 * not pointing at the site's own host is left alone — third-party assets
 * (Google Fonts, etc.) must not be rewritten. `rewrite_url` is idempotent
 * (already-rewritten URLs fail the origin-host check), so URLs that flow
 * through multiple of these hooks get rewritten exactly once. The one exception
 * is a target on the origin host itself (a path-prefix-only rewrite, as in
 * {@see StaticProxyUrlRewriter}): the host check cannot detect an
 * already-rewritten URL there, so such a subclass MUST reject already-prefixed
 * paths from {@see self::should_rewrite_path()} to stay idempotent.
 *
 * Disabling the feature short-circuits `register()` before any filter is added,
 * so static URLs fall back to the origin on the very next request.
 *
 * Subclasses supply only the two feature-specific bits: whether rewriting is on
 * ({@see self::is_rewrite_enabled()}) and the substitution target
 * ({@see self::rewrite_target()}) — a bare host (`cdn.example.com`) or a host
 * with a path prefix (`cdn.example.com/assets`). All the URL-matching, regex
 * escaping and idempotency guarantees live here so both the cache and CDN
 * rewriters share one battle-tested implementation.
 */
abstract class AbstractUrlRewriter {

	/**
	 * Refuses a match beginning right after `value="` or `value='`: a URL there is what
	 * the form posts back, so rewriting it means the next save stores it — the same rule
	 * {@see self::rewrites_stored_values()} applies to the filters.
	 *
	 * Two fixed-width lookbehinds rather than one alternation, because PCRE requires each
	 * branch of a lookbehind to have a fixed length.
	 */
	private const NOT_A_FORM_VALUE = '(?<!value=")(?<!value=\')';

	/** @var string */
	private $origin_host;

	/**
	 * Full `scheme://host[:port][/path]` prefix the rewriter substitutes in
	 * place of the origin's `scheme://host`. Normalised by
	 * {@see self::normalize_target_prefix()} from {@see self::rewrite_target()}.
	 *
	 * @var string
	 */
	private $target_prefix;

	/**
	 * Memoised preg alternation of the URL path prefixes that scope
	 * {@see self::rewrite_content()} to static assets. Built once per instance by
	 * {@see self::content_path_alternation()}.
	 *
	 * @var string|null
	 */
	private $content_path_alternation;

	/** Memoised home-URL base path (`/blog` for a subdirectory install, '' otherwise).
	 *
	 * @var string|null */
	private $asset_base_path;

	/**
	 * Whether rewriting is currently enabled (the feature's on/off gate).
	 */
	abstract protected function is_rewrite_enabled(): bool;

	/**
	 * Raw substitution target — a bare host (`cdn.example.com`), a host with a
	 * path prefix (`cdn.example.com/assets`), or a full URL. Return '' to skip
	 * registration (nothing configured yet).
	 */
	abstract protected function rewrite_target(): string;

	/**
	 * Priority the rewriter hooks its filters at. Both rewriters share the same
	 * filter set and each rewrite is idempotent (an already-rewritten URL no
	 * longer matches the origin host, so the second rewriter is a no-op), so the
	 * one that runs *first* wins. CDN overrides this with a lower number so that
	 * when both CDN link-replacement and caching are enabled, assets are served
	 * from the CDN storage host — CDN takes precedence over the cache host.
	 */
	protected function hook_priority(): int {
		return 20;
	}

	/**
	 * Per-URL gate: given the URL's path (leading-slash, host- and query-free,
	 * e.g. `/wp-content/themes/x/style.css`), whether it should be rewritten. The
	 * cache edge is a pull proxy that resolves any origin path, so the base
	 * rewrites everything; the CDN subclass narrows this to the files it serves.
	 */
	protected function should_rewrite_path( string $path ): bool {
		unset( $path );
		return true;
	}

	/**
	 * Whether {@see self::should_rewrite_path()} is expensive enough to be worth
	 * resolving in bulk first. Default false: the cache and static-proxy rewriters
	 * decide from in-memory state, so a pre-pass would only cost an extra regex
	 * sweep. {@see CdnUrlRewriter} overrides it — its gate ends in a DB lookup.
	 */
	protected function wants_path_prefetch(): bool {
		return false;
	}

	/**
	 * Batch pre-pass: every URL path {@see self::rewrite_content()} or
	 * {@see self::rewrite_srcset()} is about to test, so a subclass can warm what
	 * its gate reads. Paths are raw — third-party and out-of-scope ones included —
	 * so an implementation must apply its own filters first. Advisory only, and
	 * called only when {@see self::wants_path_prefetch()} is true.
	 *
	 * @param string[] $paths
	 */
	protected function prefetch_paths( array $paths ): void {
		unset( $paths );
	}

	/**
	 * Hosts this rewriter may act on. Anything else is a third-party resource and
	 * is left alone.
	 *
	 * Just the origin by default — that is what makes {@see self::rewrite_url()}
	 * idempotent for the cache and CDN rewriters: their own output points at a
	 * foreign host, so a second pass no longer matches.
	 *
	 * A subclass that widens this **gives up that guarantee** and must supply its
	 * own idempotency guard in {@see self::should_rewrite_path()}. It also changes
	 * which rewriter effectively wins: accepting another rewriter's target host
	 * means this one can rewrite a URL the other already produced, rather than
	 * standing down when it sees a foreign host.
	 *
	 * @return string[]
	 */
	protected function rewritable_hosts(): array {
		return array( $this->origin_host );
	}

	/**
	 * Which of {@see self::rewritable_hosts()} a URL's host is, or null when it is
	 * none of them (a third-party resource).
	 *
	 * Returns the host rather than a bool because the caller needs it twice: once
	 * to decide, once to anchor the substitution pattern on. Comparison is
	 * case-insensitive, as hostnames are; the value handed back is the accepted
	 * candidate, so the anchor is built from a host this class vouches for and not
	 * from whatever casing arrived in the URL.
	 */
	private function rewritable_host( string $host ): ?string {
		if ( '' === $host ) {
			return null;
		}

		foreach ( $this->rewritable_hosts() as $candidate ) {
			$candidate = (string) $candidate;

			if ( '' !== $candidate && 0 === strcasecmp( $host, $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * What replaces the matched `scheme://host[:port]` of a rewritten URL.
	 *
	 * The default swaps it for {@see self::rewrite_target()} — the URL moves to
	 * another host, which is what the cache and CDN rewriters do.
	 *
	 * A subclass overrides this when its rewrite must **compose** with another
	 * rewriter's rather than undo it. {@see StaticProxyUrlRewriter} keeps the
	 * matched prefix and appends only its path segment, so an asset the cache
	 * rewriter already moved to the edge keeps that host and merely gains the proxy
	 * prefix. Replacing the host there would drag the asset back to the origin and
	 * silently switch edge caching off for every file it touches.
	 *
	 * @param string $matched_prefix The URL's own `scheme://host[:port]`, verbatim.
	 */
	protected function replacement_for( string $matched_prefix ): string {
		unset( $matched_prefix );

		return $this->target_prefix;
	}

	/**
	 * The finished URL for one match — the last word both entry points go through, so a
	 * subclass cannot shape one and not the other.
	 *
	 * Unlike {@see self::replacement_for()}, which only sees the `scheme://host[:port]` it
	 * is replacing, this is handed the asset's **path** too, so a subclass can put the
	 * asset somewhere other than the same path on another host — {@see CdnUrlRewriter}
	 * needs exactly that, its object keys carrying a content fingerprint.
	 *
	 * `$path` is always query- and fragment-free (the callers split those off and
	 * re-append them), and this runs only after {@see self::should_rewrite_path()} passed.
	 */
	protected function emit_url( string $matched_prefix, string $path ): string {
		return $this->replacement_for( $matched_prefix ) . $path;
	}

	/**
	 * Preg alternation of {@see self::rewritable_hosts()}, for the two patterns
	 * that have to anchor on "one of the hosts we accept".
	 */
	private function host_alternation(): string {
		$quoted = array();
		foreach ( $this->rewritable_hosts() as $candidate ) {
			if ( '' !== $candidate ) {
				$quoted[] = preg_quote( (string) $candidate, '#' );
			}
		}

		return implode( '|', $quoted );
	}

	/**
	 * Whether the rewriter is allowed to run inside wp-admin. Default false: admin
	 * pages must keep loading their assets from the origin — otherwise the React
	 * admin UI breaks the moment the feature turns on (the target host doesn't
	 * carry the admin build). Only {@see StaticProxyUrlRewriter} overrides it, and
	 * only because its target *is* the origin.
	 *
	 * Saying yes buys the asset-emitting filters. It never buys the four that emit
	 * storable values — {@see self::rewrites_stored_values()} refuses those in admin
	 * whatever a subclass returns here.
	 */
	protected function should_rewrite_in_admin(): bool {
		return false;
	}

	/**
	 * Whether a URL rewritten on **this** request can only be displayed and never
	 * stored. Consulted per call, not at registration.
	 *
	 * The rewrite is a routing detail of one request: `/tm-assets/…` resolves only
	 * while the feature is on, so a rewritten URL that reaches the database is a
	 * dead link the moment the switch flips — and no cache purge can reach it. That
	 * makes the whole question "is this response going to be *rendered*, or handed
	 * to a program that may write it down?".
	 *
	 * **This is a base-class rule and applies to all three rewriters, deliberately.**
	 * The cache and CDN rewriters have the same exposure and worse consequences: the
	 * URL they emit points at a *foreign* host, so one saved into `post_content`
	 * dies the day the account stops paying for that edge. What it costs them is
	 * delivery rather than logging — an image inside a `admin-ajax` HTML fragment
	 * (WooCommerce cart fragments, "load more" feeds) now comes from the origin
	 * instead of the edge. Pages are unaffected: content is rewritten at render, so
	 * a canonical URL in the database is still delivered from the edge.
	 *
	 * Five contexts answer "written down":
	 *  - **REST** (`REST_REQUEST`). `WP_REST_Attachments_Controller` builds
	 *    `source_url` from `wp_get_attachment_url()`, so uploading an image in the
	 *    block editor hands the editor a prefixed URL that is then saved into
	 *    `post_content`. Note this happens on an ordinary front-end-flagged site:
	 *    `is_admin()` is false for REST, so nothing else here would catch it.
	 *  - **AJAX** (`wp_doing_ajax()`). The media modal (`wp.media` →
	 *    `query-attachments` → `wp_prepare_attachment_for_js()`) is the same story
	 *    for "select an existing image", and `wp_ajax_nopriv_*` handlers serve
	 *    anonymous front-end visitors from what is technically an admin request.
	 *  - **Any JSON response** (`wp_is_json_request()`), which catches the same
	 *    shape reached through a route this class does not know about.
	 *  - **wp-admin**, where the attachment screen's "File URL" field exists to be
	 *    copied by hand into content.
	 *  - **Feeds**. An aggregator, a mail digest or another site republishing the
	 *    feed keeps the item HTML it fetched, so a prefixed URL there outlives the
	 *    switch in a copy no `search-replace` of this database can reach. Checked
	 *    behind `did_action( 'wp' )`, because a plugin applying `the_content` before
	 *    the main query exists would otherwise make `is_feed()` notice.
	 *
	 * The failure is silent: a plain image block hides it, because
	 * `wp_filter_content_tags()` rebuilds `srcset` from the attachment ID and the
	 * browser prefers a clean candidate over the dead `src`. Video, "link to media
	 * file" hrefs, cover backgrounds, images with no extra sizes, feeds, exports and
	 * domain migrations all carry it as-is.
	 *
	 * The cost is coverage, never correctness: assets delivered through data
	 * responses go unlogged. Enqueued assets — the bulk of what this feature exists
	 * for — flow through the URL builders and `*_loader_src`, which stay registered
	 * unconditionally.
	 */
	protected function rewrites_stored_values(): bool {
		if ( is_admin() || $this->is_data_response() ) {
			return false;
		}

		return ! ( 0 !== did_action( 'wp' ) && is_feed() );
	}

	/**
	 * Whether this request's body is data handed to a program rather than a page
	 * handed to a browser — the part of {@see self::rewrites_stored_values()} that
	 * {@see self::rewrites_admin_page_images()} needs on its own.
	 */
	private function is_data_response(): bool {
		return wp_doing_ajax() || $this->is_rest_request() || RequestFormat::is_json_request();
	}

	/**
	 * Whether this request is being served by the REST API.
	 *
	 * A seam, unlike the three sibling checks: `REST_REQUEST` is a constant defined
	 * at `parse_request`, and PHP cannot undefine one, so a test that set it would
	 * pin the whole process into a REST context and silently take the other half of
	 * {@see self::rewrites_stored_values()} with it.
	 */
	protected function is_rest_request(): bool {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * `wp_get_attachment_url` behind {@see self::rewrites_stored_values()}.
	 *
	 * @param mixed $url
	 * @return mixed
	 */
	public function rewrite_stored_url( $url ) {
		return $this->rewrites_stored_values() ? $this->rewrite_url( $url ) : $url;
	}

	/**
	 * `wp_calculate_image_srcset` behind {@see self::rewrites_stored_values()} —
	 * the classic editor inserts `wp_get_attachment_image()` markup, srcset
	 * included, straight into post content.
	 *
	 * @param mixed $sources
	 * @return mixed
	 */
	public function rewrite_stored_srcset( $sources ) {
		return $this->rewrites_stored_values() ? $this->rewrite_srcset( $sources ) : $sources;
	}

	/**
	 * `the_content` / `render_block` behind {@see self::rewrites_stored_values()}.
	 * Rendered content is not stored by WordPress itself, but it is by every plugin
	 * that caches a rendered post into its own table.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function rewrite_stored_content( $content ) {
		return $this->rewrites_stored_values() ? $this->rewrite_content( $content ) : $content;
	}

	public function register(): void {
		if ( is_admin() && ! $this->should_rewrite_in_admin() ) {
			return;
		}

		if ( ! $this->is_rewrite_enabled() ) {
			return;
		}

		$target_prefix = self::normalize_target_prefix( $this->rewrite_target() );
		if ( '' === $target_prefix ) {
			return;
		}

		$origin_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $origin_host ) {
			return;
		}

		// Bail out when the configured target host matches the origin AND carries
		// no path prefix — that rewrite really is a no-op and would just churn
		// regex on every URL. A same-host target *with* a path prefix is not:
		// StaticProxyUrlRewriter uses exactly that shape to route assets through
		// a virtual prefix on the site's own host. Such a subclass must supply its
		// own idempotency guard in should_rewrite_path(), because the origin-host
		// test in rewrite_url() can no longer provide one.
		$target_host = (string) wp_parse_url( $target_prefix, PHP_URL_HOST );
		$target_path = (string) wp_parse_url( $target_prefix, PHP_URL_PATH );
		if ( '' !== $target_host && strcasecmp( $origin_host, $target_host ) === 0 && '' === $target_path ) {
			return;
		}

		// The target host is dropped verbatim into rewritten URLs that end up in
		// front-end HTML. Refuse to rewrite anything unless it looks like a bare
		// host[:port] — this blocks both regex backreference chars ($, \)
		// interpreted by the preg_replace replacement string and HTML-breaking
		// chars (", <, >, space) that would otherwise be injected across every
		// public page. (The path segment is validated in normalize.)
		if ( 1 !== preg_match( '/^[A-Za-z0-9.:_-]+$/', $target_host ) ) {
			return;
		}

		$this->origin_host   = $origin_host;
		$this->target_prefix = $target_prefix;

		$this->register_filters( $this->hook_priority() );
	}

	/**
	 * Where this rewriter attaches, once {@see self::register()} has cleared every gate.
	 * Its own method so a subclass can replace the whole set: {@see StaticProxyUrlRewriter}
	 * substitutes a single pass over the finished HTML, because its URLs must never reach
	 * PHP code that maps a URL back onto a file path.
	 */
	protected function register_filters( int $priority ): void {
		// URL-builder filters — fire at the moment WP constructs the URL,
		// before it ends up in any tag attribute or inline block. Catches
		// emissions that the late-stage filters miss: <script type="module"
		// src> from WP_Script_Modules (built via includes_url), inline
		// @font-face URLs from theme.json (built via theme_file_uri /
		// content_url), plugin assets emitted with hand-rolled echo
		// statements that still use plugins_url(), etc.
		add_filter( 'includes_url', array( $this, 'rewrite_url' ), $priority );
		add_filter( 'content_url', array( $this, 'rewrite_url' ), $priority );
		add_filter( 'plugins_url', array( $this, 'rewrite_url' ), $priority );
		add_filter( 'theme_file_uri', array( $this, 'rewrite_url' ), $priority );

		// Late-stage filters — kept as defense in depth. URLs that already
		// passed through a builder filter no longer match the origin host,
		// so `rewrite_url` is a no-op the second time; cheap insurance for
		// the cases that bypass the builders.
		add_filter( 'script_loader_src', array( $this, 'rewrite_url' ), $priority );
		add_filter( 'style_loader_src', array( $this, 'rewrite_url' ), $priority );

		// The four filters below emit values WordPress can **store**, so they go
		// through the `rewrite_stored_*` wrappers, which stand down on any request
		// whose output is data rather than a rendered page — see
		// {@see self::rewrites_stored_values()}.
		//
		// A wrapper rather than an `if` around these `add_filter()` calls, because
		// the flag that decides it (`REST_REQUEST`) is defined at `parse_request`,
		// long after the `plugins_loaded` that registers them.
		add_filter( 'wp_get_attachment_url', array( $this, 'rewrite_stored_url' ), $priority );
		add_filter( 'wp_calculate_image_srcset', array( $this, 'rewrite_stored_srcset' ), $priority );
		add_filter( 'the_content', array( $this, 'rewrite_stored_content' ), $priority );

		// Block output. In a block theme (FSE) the page — including the header,
		// footer and any template parts — is assembled from block templates that
		// render outside `the_content`, so a theme-asset URL emitted by a block
		// there is caught by none of the filters above. `render_block` fires for
		// every rendered block with its final HTML (full, resolved URLs), which
		// is exactly what `rewrite_content` needs: e.g. twentytwentyfour's
		// banner-hero pattern hard-codes an <img> whose src is
		// get_template_directory_uri() concatenated with
		// "/assets/images/building-exterior.webp" — the theme root is joined
		// with the filename *outside* the `template_directory_uri` filter, so
		// only the assembled tag exposes the full path the CDN asset gate needs.
		// Idempotent, so a post-content block that also passes through
		// `the_content` is rewritten exactly once.
		add_filter( 'render_block', array( $this, 'rewrite_stored_content' ), $priority );

		// theme.json font faces. `theme_file_uri` only fires for srcs given
		// as `file:./…` relative paths; absolute origin URLs declared in
		// `fontFace.src` never pass through it. `wp_theme_json_data_theme`
		// is the canonical extension point: it hands us the parsed theme.json
		// (as a `WP_Theme_JSON_Data`) before it is cached in
		// `WP_Theme_JSON_Resolver::$theme` and fed to the global-styles
		// renderer, so rewriting srcs here flows into the emitted
		// `@font-face` CSS. Registered at `plugins_loaded` (before any
		// realistic `get_theme_data()` call) so the cache is populated with
		// already-rewritten URLs.
		add_filter( 'wp_theme_json_data_theme', array( $this, 'filter_theme_json_fonts' ), $priority );
	}

	/**
	 * Filter callback for single-URL hooks. Returns the URL unchanged when
	 * it's not a string or its host doesn't match the origin (third-party
	 * resources stay put).
	 *
	 * The substitution replaces the URL's `scheme://origin_host` prefix
	 * with the target's full `scheme://host[:port][/path]` prefix — so a target
	 * configured as `https://cdn.example.com` always serves over HTTPS even
	 * if the origin URL was generated on an `http://` page (and vice versa).
	 *
	 * @param mixed $url
	 * @return mixed
	 */
	public function rewrite_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$host = $this->rewritable_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( null === $host ) {
			return $url;
		}

		if ( ! $this->should_rewrite_path( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
			return $url;
		}

		// Host-anchored pattern keeps an identical substring inside path or
		// query string from being rewritten. `(?::\d+)?` swallows an optional
		// origin port (`http://my-site.com:8080/…`).
		//
		// Anchored on the host {@see self::rewritable_host()} accepted, not on the
		// origin: a subclass that accepts more than one host would otherwise pass
		// the gate and then fail this pattern, leaving the URL silently untouched.
		// For the default single-host case the two are the same string.
		//
		// Assembled rather than run through preg_replace_callback: the callback form can
		// only replace the matched prefix and appends the rest verbatim, while
		// {@see self::emit_url()} may shape the path too. Splitting the query/fragment off
		// here is what lets it be handed a bare path, as the content pass does — and what
		// lets {@see self::finish_url()} see the whole URL afterwards, query included.
		if ( 1 !== preg_match( '#^https?://' . preg_quote( $host, '#' ) . '(?::\d+)?#i', $url, $matched ) ) {
			return $url;
		}

		$rest = (string) substr( $url, strlen( $matched[0] ) );
		$cut  = strcspn( $rest, '?#' );

		return $this->finish_url(
			$this->emit_url( $matched[0], (string) substr( $rest, 0, $cut ) ) . substr( $rest, $cut )
		);
	}

	/**
	 * Last word on a URL this class has just rewritten, applied in every entry point so a
	 * subclass cannot shape one and not the others. Unlike {@see self::emit_url()}, which
	 * sees the matched prefix and the bare path, this sees the finished URL — the only
	 * place a subclass can act on its *end*, `?query` and `#fragment` included.
	 */
	protected function finish_url( string $url ): string {
		return $url;
	}

	/**
	 * Post-content rewriter. Finds every `https?://origin_host/<static-path>/…`
	 * occurrence inside the rendered HTML and swaps both scheme and host
	 * for the option-supplied prefix. The path whitelist (the live content dir
	 * plus `wp-includes`, via {@see self::content_path_alternation()}) scopes
	 * this to static assets: links to actual pages (`https://origin/about`) are
	 * left alone because the target doesn't serve HTML. `srcset` candidates
	 * inside `<img>` are matched too — each URL in the comma-separated list is
	 * its own regex hit.
	 *
	 * Handles inline `<img src>`, `<a href>` pointing at uploads, `<source>`
	 * media, raw `url(...)` references in inline `<style>` blocks, and any
	 * other plain origin URL embedded by the editor. Third-party hosts and
	 * page links don't satisfy the host-prefix + path-prefix anchor so they
	 * pass through unchanged.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function rewrite_content( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}

		// The whole asset path is captured (up to the first HTML/CSS/URL
		// delimiter or a `?`/`#`) so the per-path gate can inspect it; the
		// callback swaps the `scheme://origin[:port]` prefix for the target
		// (dropping the origin port) or leaves the match untouched when the gate
		// declines. A callback is used (not a replacement string) so the
		// concatenation is literal — no backreference escaping needed.
		//
		// The capture keeps the asset base path (`/blog`) inside it, matching what
		// `rewrite_url()` produces: that filter only swaps `scheme://host`, so the
		// full origin path — base path included — survives into the target URL, and
		// `should_rewrite_path()` receives the same shape from both entry points.
		$pattern = '#' . self::NOT_A_FORM_VALUE . 'https?://(?:' . $this->host_alternation() . ')(?::\d+)?('
			. preg_quote( $this->asset_base_path(), '#' )
			. '/(?:' . $this->content_path_alternation() . ')/[^\s"\'<>)?\#]*)#i';

		// One extra sweep buys the gate every path in *this string* up front, so a
		// subclass whose decision needs I/O resolves them in one batch.
		//
		// Per call, not per page. This method is also filtered onto `render_block`,
		// which fires once per rendered block, so a block-built page costs one batch
		// per block that names an asset the gate has not answered yet — and a nested
		// block's URLs are swept a second time inside its parent's HTML. Only the
		// batches are duplicated, not the lookups: a subclass records what it
		// resolved, so the repeats are answered from memory.
		if ( $this->wants_path_prefetch() && 0 < (int) preg_match_all( $pattern, $content, $found ) ) {
			$this->prefetch_paths( $found[1] );
		}

		$content = preg_replace_callback(
			$pattern,
			function ( array $m ): string {
				if ( ! $this->should_rewrite_path( $m[1] ) ) {
					return $m[0];
				}

				// $m[0] is `scheme://host[:port]` + $m[1], so trimming the captured
				// path off the end leaves exactly the prefix replacement_for() is
				// defined over — the same value rewrite_url() passes it, so both
				// entry points compose (or replace) identically.
				$matched_prefix = (string) substr( $m[0], 0, strlen( $m[0] ) - strlen( $m[1] ) );

				return $this->finish_url( $this->emit_url( $matched_prefix, $m[1] ) );
			},
			$content
		) ?? $content;

		return $this->rewrites_root_relative_urls()
			? $this->rewrite_root_relative_urls( $content )
			: $content;
	}

	/**
	 * Whether {@see self::rewrite_content()} also claims `src="/wp-content/…"`, i.e. a URL
	 * written without a host. Off for the rewriters whose target is a **foreign** host:
	 * their pattern is host-anchored because an origin URL is the only thing they may
	 * touch. {@see StaticProxyUrlRewriter} substitutes a path prefix on the same host, so
	 * a hostless asset URL is as proxyable as an absolute one.
	 */
	protected function rewrites_root_relative_urls(): bool {
		return false;
	}

	/**
	 * The hostless half: `href="/wp-content/themes/x/a.css"`, which the host-anchored
	 * pattern above cannot see — hand-written `<link>` tags, `wp_make_link_relative()`,
	 * and the "use relative URLs" option several cache plugins ship.
	 *
	 * The lookbehind keeps it safe: a match must start right after an attribute quote, a
	 * `(`, an `=` or whitespace, so the `/wp-content/…` tail of a third-party URL cannot be
	 * claimed. Paths already carrying the prefix are refused by
	 * {@see self::should_rewrite_path()}, so a second pass changes nothing.
	 *
	 * JSON escapes its slashes, so payloads built with `wp_json_encode()` do not match —
	 * deliberately, since an editor can save those back into `post_content`.
	 * Hand-assembled inline JS carries plain slashes and is excluded by the caller
	 * instead: {@see StaticProxyUrlRewriter::rewrite_outside_verbatim_bodies()}.
	 *
	 * No prefetch sweep here: the only subclass asking for one ({@see CdnUrlRewriter})
	 * does not enable this pass.
	 */
	private function rewrite_root_relative_urls( string $content ): string {
		return preg_replace_callback(
			'#(?<=["\'(=\s])' . self::NOT_A_FORM_VALUE . '(' . preg_quote( $this->asset_base_path(), '#' )
				. '/(?:' . $this->content_path_alternation() . ')/[^\s"\'<>)?\#]*)#i',
			function ( array $m ): string {
				return $this->should_rewrite_path( $m[1] )
					// Both hooks here as well: this is a third entry point, and the contract
					// is that a subclass shapes every one of them or none.
					? $this->finish_url( $this->emit_url( '', $m[1] ) )
					: $m[0];
			},
			$content
		) ?? $content;
	}

	/**
	 * Whether a URL path lies under one of the content roots — the same test
	 * {@see self::rewrite_content()} and {@see self::rewrite_root_relative_urls()} apply
	 * through their patterns, exposed so the single-URL entry point can apply it too.
	 *
	 * {@see self::rewrite_url()} is filter-driven (`script_loader_src`,
	 * `style_loader_src`, …) and used to gate on nothing but the host, which is wider
	 * than the content passes and — for {@see StaticProxyUrlRewriter}, whose serving half
	 * refuses anything outside those roots
	 * ({@see \Durabl\Plugin\RequestLog\StaticAssetProxy::is_servable_location()}) —
	 * wider than what can actually be answered: an asset enqueued from a docroot-level
	 * directory got a `/tm-assets/…` URL that then 404s. The two halves have to name the
	 * same set, so every entry point asks the same question.
	 *
	 * @param string $path Leading-slash, host- and query-free URL path.
	 */
	protected function is_content_path( string $path ): bool {
		return 1 === preg_match(
			'#^' . preg_quote( $this->asset_base_path(), '#' )
				. '/(?:' . $this->content_path_alternation() . ')/#i',
			$path
		);
	}

	/**
	 * Preg alternation of the URL path prefixes {@see self::rewrite_content()}
	 * accepts, e.g. `wp\-content|wp\-includes` on a stock install.
	 *
	 * Derived from the **filesystem** roots relative to ABSPATH — not from
	 * `content_url()`/`plugins_url()`. Those builders are filtered by this very
	 * class (and `CacheUrlRewriter` rewrites every path it is handed), so asking
	 * them here would feed the rewriter its own output — and a target carrying a
	 * path prefix would leak that prefix into the pattern. Going through the disk
	 * layout also matches how {@see CdnUrlRewriter} maps a URL path back to a file
	 * (base path stripped, remainder is ABSPATH-relative), so both sides agree.
	 *
	 * Following the live roots is what makes a renamed/relocated content dir work:
	 * a security plugin (WP Ghost) redefines `WP_CONTENT_DIR`/`WP_PLUGIN_DIR` to
	 * e.g. `assets/`, and a hardcoded `wp-content` would then match nothing, so
	 * asset URLs embedded in post content silently kept pointing at the origin.
	 *
	 * A root **outside** ABSPATH is skipped: its public URL cannot be derived from
	 * the install layout (it is served through an alias only the webserver knows),
	 * so there is no path prefix to match on.
	 */
	private function content_path_alternation(): string {
		if ( null !== $this->content_path_alternation ) {
			return $this->content_path_alternation;
		}

		$segments = self::prune_nested( $this->content_path_prefixes() );
		if ( empty( $segments ) ) {
			// Defensive: `wp-includes` is derived from the install root itself, so at
			// least one prefix always resolves on a real site. Fall back to the
			// canonical layout rather than build an empty alternation — `(?:)` would
			// match every path and put page URLs in scope.
			$segments = array( 'wp-content', 'wp-includes' );
		}

		$this->content_path_alternation = implode(
			'|',
			array_map(
				static function ( string $s ): string {
					return preg_quote( $s, '#' );
				},
				$segments
			)
		);
		return $this->content_path_alternation;
	}

	/**
	 * The absolute roots {@see self::content_path_prefixes()} maps to URL path
	 * prefixes: `wp-includes` plus every content root a site can relocate
	 * independently (content dir, plugins, mu-plugins, theme root, uploads).
	 * Extracted as a seam so tests can supply a fixture layout without redefining
	 * the WP_* constants.
	 *
	 * @return string[]
	 */
	protected function content_roots(): array {
		$roots = array( $this->install_root() . WPINC );

		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots[] = WP_PLUGIN_DIR;
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots[] = WPMU_PLUGIN_DIR;
		}
		$roots[] = (string) get_theme_root();

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$roots[] = (string) $uploads['basedir'];
		}

		return $roots;
	}

	/**
	 * Roots a **subclass** adds to {@see self::content_roots()}. Kept apart because that
	 * method is the test seam for a fixture layout, which would replace the addition.
	 *
	 * @return string[]
	 */
	protected function extra_content_roots(): array {
		return array();
	}

	/** WordPress install root with a trailing slash. Seam for tests. */
	protected function install_root(): string {
		return trailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * {@see self::content_roots()} reduced to install-root-relative paths — the
	 * shape a URL path carries after its asset base path is stripped.
	 *
	 * @return string[]
	 */
	private function content_path_prefixes(): array {
		$abspath = $this->install_root();
		$out     = array();

		foreach ( array_merge( $this->content_roots(), $this->extra_content_roots() ) as $root ) {
			$root = trailingslashit( wp_normalize_path( $root ) );
			if ( ! Str::starts_with( $root, $abspath ) ) {
				continue;
			}
			$rel = trim( (string) substr( $root, strlen( $abspath ) ), '/' );
			// '' means the root *is* the install root: no prefix to anchor on, and
			// matching on it would put every page URL in scope.
			if ( '' !== $rel && ! Str::contains( $rel, '..' ) ) {
				$out[ $rel ] = true;
			}
		}

		return array_keys( $out );
	}

	/**
	 * Drops paths contained by another path in the list: `wp-content/plugins` is
	 * already covered by `wp-content`, and one alternative is cheaper to match
	 * than three overlapping ones.
	 *
	 * @param string[] $paths
	 * @return string[]
	 */
	private static function prune_nested( array $paths ): array {
		$kept = array();
		foreach ( $paths as $path ) {
			$nested = false;
			foreach ( $paths as $other ) {
				if ( $other !== $path && Str::starts_with( $path . '/', $other . '/' ) ) {
					$nested = true;
					break;
				}
			}
			if ( ! $nested ) {
				$kept[] = $path;
			}
		}

		return $kept;
	}

	/** Base URL used to locate asset paths within the install. */
	protected function asset_base_url(): string {
		return home_url();
	}

	/** The URL path prefix before the install-relative asset path, with no trailing slash. */
	private function asset_base_path(): string {
		if ( null === $this->asset_base_path ) {
			$this->asset_base_path = rtrim( (string) wp_parse_url( $this->asset_base_url(), PHP_URL_PATH ), '/' );
		}

		return $this->asset_base_path;
	}

	/**
	 * Normalise the raw target into a clean `scheme://host[:port][/path]`
	 * prefix.
	 *
	 * Accepts every shape the target may carry:
	 *  - full URL (`https://cdn.example.com[:port][/path]`) — scheme/host/port/
	 *    path are kept, any query/fragment trimmed away.
	 *  - bare host (`cdn.example.com`) — wrapped with the default `https://`.
	 *  - host with path prefix (`cdn.example.com/assets`) — the CDN case.
	 *
	 * Returns '' when the input has no host (e.g. blank option) or the path
	 * carries anything other than clean `[A-Za-z0-9._-]` segments, so the
	 * caller can short-circuit registration (fail closed).
	 */
	private static function normalize_target_prefix( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}

		// A bare host has no `://` — wrap it so `wp_parse_url` returns a
		// PHP_URL_HOST consistently and any PHP_URL_PORT handling works the
		// same on both shapes.
		$normalized = ( false === strpos( $raw, '://' ) ) ? 'https://' . $raw : $raw;

		$parts = wp_parse_url( $normalized );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		// Clamp the scheme to http/https — the rewriter only ever produces
		// asset URLs that end up in <script src>, <link href>, <img src>,
		// CSS url(...) etc. A scheme like `ftp` / `ws` / `data` surviving
		// parsing would silently switch every front-end asset to that
		// protocol. Fail closed to https.
		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			$scheme = 'https';
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';

		$path = '';
		if ( isset( $parts['path'] ) && is_string( $parts['path'] ) ) {
			$trimmed = trim( $parts['path'], '/' );
			if ( '' !== $trimmed ) {
				foreach ( explode( '/', $trimmed ) as $segment ) {
					if ( 1 !== preg_match( '/^[A-Za-z0-9._-]+$/', $segment ) ) {
						return '';
					}
				}
				$path = '/' . $trimmed;
			}
		}

		return $scheme . '://' . $parts['host'] . $port . $path;
	}

	/**
	 * `wp_theme_json_data_theme` callback. Rewrites every
	 * `settings.typography.fontFamilies[].fontFace[].src` origin URL to the
	 * target prefix before the theme.json is cached and rendered into the
	 * inline `@font-face` CSS.
	 *
	 * The filter passes (and expects back) a `WP_Theme_JSON_Data` — the only
	 * class exposing `update_with()` (which deep-merges the supplied data over
	 * the parsed theme.json). `get_theme_data()` itself returns a
	 * `WP_Theme_JSON`, which has no such method, so this work must live on the
	 * filter, not on a post-cache rewalk.
	 *
	 * Returns the input untouched (so the chain is preserved) when it isn't a
	 * `WP_Theme_JSON_Data`, the theme declares no font faces, or no src needed
	 * rewriting — the last case skips `update_with()` to avoid a needless merge.
	 *
	 * @param mixed $theme_json
	 * @return mixed
	 */
	public function filter_theme_json_fonts( $theme_json ) {
		if ( ! ( $theme_json instanceof \WP_Theme_JSON_Data ) ) {
			return $theme_json;
		}

		$data     = $theme_json->get_data();
		$families = $data['settings']['typography']['fontFamilies'] ?? null;
		if ( ! is_array( $families ) ) {
			return $theme_json;
		}

		$touched = false;
		foreach ( $families as &$family ) {
			if ( ! is_array( $family ) || empty( $family['fontFace'] ) || ! is_array( $family['fontFace'] ) ) {
				continue;
			}
			foreach ( $family['fontFace'] as &$face ) {
				if ( ! is_array( $face ) || ! isset( $face['src'] ) ) {
					continue;
				}
				$srcs = (array) $face['src'];
				foreach ( $srcs as $key => $src ) {
					$rewritten = $this->rewrite_url( $src );
					if ( $rewritten !== $src ) {
						$srcs[ $key ] = $rewritten;
						$touched      = true;
					}
				}
				$face['src'] = $srcs;
			}
			unset( $face );
		}
		unset( $family );

		if ( ! $touched ) {
			return $theme_json;
		}

		$data['settings']['typography']['fontFamilies'] = $families;
		return $theme_json->update_with( $data );
	}

	/**
	 * `wp_calculate_image_srcset` passes a map of `{ width => { url, ... } }`.
	 * Rewrite each entry's `url` in place; non-array inputs pass through.
	 *
	 * @param mixed $sources
	 * @return mixed
	 */
	public function rewrite_srcset( $sources ) {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}

		// One candidate per registered size, all arriving together — resolve the
		// whole set before the first rewrite_url() asks about any of it.
		//
		// Host-filtered first, unlike the `rewrite_content()` pre-pass whose pattern
		// already anchors on a rewritable host. A plugin that offloads media rewrites
		// these URLs onto a foreign host, and such a path can still look local
		// (`/wp-content/uploads/…`), so without the check it would widen the lookup
		// with paths `rewrite_url()` is about to reject on the host test anyway.
		if ( $this->wants_path_prefetch() ) {
			$paths = array();
			foreach ( $sources as $source ) {
				if ( ! is_array( $source ) || ! isset( $source['url'] ) || ! is_string( $source['url'] ) ) {
					continue;
				}

				if ( null === $this->rewritable_host( (string) wp_parse_url( $source['url'], PHP_URL_HOST ) ) ) {
					continue;
				}

				$paths[] = (string) wp_parse_url( $source['url'], PHP_URL_PATH );
			}

			if ( ! empty( $paths ) ) {
				$this->prefetch_paths( $paths );
			}
		}

		foreach ( $sources as $key => $source ) {
			if ( is_array( $source ) && isset( $source['url'] ) ) {
				$sources[ $key ]['url'] = $this->rewrite_url( $source['url'] );
			}
		}
		return $sources;
	}
}
