<?php
namespace Durabl\Plugin\Tools\UrlRewriting;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\RequestFormat;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\RequestLog\StaticAssetProxy;
use Durabl\Plugin\Service\DomainSettingsService;
use Durabl\Plugin\Tools\ResponseBuffer;

defined( 'ABSPATH' ) || exit;

/**
 * Routes static-asset URLs through {@see StaticAssetProxy::PREFIX} on the site's own
 * host, so those requests reach PHP and {@see \Durabl\Plugin\RequestLog\RequestRecorder}
 * can log them. Two independent switches, one per surface: front end and wp-admin.
 *
 * Unlike its siblings it does not attach to the URL builders at all — it rewrites the
 * finished response body ({@see self::register_filters()}), so no theme or plugin is ever
 * handed a URL that names no real file. That is the invariant to preserve here.
 *
 * It is also the only rewriter whose target is the origin host, so the base class's
 * host-based idempotency cannot apply: {@see self::should_rewrite_path()} supplies it by
 * refusing a path that already carries the prefix.
 *
 * Lowest precedence of the three: composes with edge caching — see
 * {@see self::rewritable_hosts()}.
 */
class StaticProxyUrlRewriter extends AbstractUrlRewriter {

	/**
	 * Largest response this class runs its regex over. Doubles as the buffer's chunk
	 * size, so a response that never ends costs this much memory rather than all of it.
	 */
	private const MAX_OUTPUT_BYTES = 8388608;

	/**
	 * Admin entry points that must never be buffered: all reach `admin_init` and all are
	 * where something streams a file out, which buffering would hold in memory.
	 *
	 * Editor screens are deliberately absent: the danger is the *position* of a URL, not
	 * the screen, and excluding them took every asset on the heaviest admin pages out of
	 * the feature. Storage positions are guarded where they are — a `<textarea>` or
	 * `<script>` body by {@see self::rewrite_outside_verbatim_bodies()}, a `value`
	 * attribute by {@see AbstractUrlRewriter}'s own pattern guard.
	 */
	private const UNBUFFERED_ADMIN_PAGES = array(
		'admin-post.php',
		'admin-ajax.php',
		// Core's exporter: reaches `admin_init`, then streams the whole site as XML.
		'export.php',
	);

	/**
	 * Shape for a URL this plugin's admin app assembles **in the browser**.
	 *
	 * The output pass cannot reach those: `Flag.jsx` builds `${assetsUrl}flags/tr.svg`
	 * and the `<img>` only exists once React has rendered. The base, though, is emitted
	 * by PHP, so shaping it here puts the whole family behind the proxy.
	 *
	 * A filter rather than a call into this class, because {@see \Durabl\Plugin\Admin\Admin}
	 * is a hand-rolled singleton with no container behind it — and because the gate then
	 * has one home: the filter is only attached from {@see self::register_filters()},
	 * i.e. once every switch and surface test has passed. An unanswered page keeps the
	 * plain base.
	 *
	 * Payload: `array{base:string,suffix:string}` — the suffix is applied by the caller
	 * *after* the filename, since the base is a directory.
	 */
	public const RUNTIME_ASSET_SHAPE_FILTER = DURABL_PREFIX . 'runtime_asset_shape';

	/** Set once {@see self::start_output_pass()} has installed the buffer.
	 *
	 * @var bool */
	private $output_pass_started = false;

	/** The buffer {@see self::start_output_pass()} opened; {@see self::end_output_pass()} closes it.
	 *
	 * @var ResponseBuffer|null */
	private $output_buffer;

	/** Set once PHP has flushed a chunk, which takes the whole response out of scope.
	 *
	 * @var bool */
	private $output_pass_overflowed = false;

	/**
	 * After CdnUrlRewriter (10) and CacheUrlRewriter (20): serving assets from PHP is
	 * strictly more expensive than serving them from an edge that already logs them.
	 */
	protected function hook_priority(): int {
		return 30;
	}

	/**
	 * **This rewriter runs on the finished HTML, not on the URL builders.**
	 *
	 * The prefix points at no real directory, and a great deal of third-party code turns
	 * an asset URL back into a file path by string surgery: SVG inliners, image
	 * optimisers calling `getimagesize()`, every CSS/JS minifier reading the enqueued
	 * `src` off disk. Fed a prefixed URL the inliner fatals and the minifier silently
	 * drops the asset, so that URL must not reach their PHP.
	 *
	 * Rewriting the response body keeps the prefix in the bytes the browser gets while
	 * `wp_get_attachment_url()` and friends go back to returning real URLs — and it
	 * covers `srcset` candidates and inline `url()` the builder filters never did.
	 *
	 * The buffer opens at `template_redirect` priority 0 (`admin_init` in wp-admin) so it
	 * is the **outermost** one: a minifier that buffers later runs first, still reading
	 * real URLs, and this class prefixes its output afterwards. AJAX is deliberately left
	 * out — a fragment is data a client may keep, the same reason
	 * {@see AbstractUrlRewriter::rewrites_stored_values()} stands down there.
	 */
	protected function register_filters( int $priority ): void {
		// The base class's priority orders three rewriters against each other on shared
		// filters; this one shares none and needs its buffer outermost.
		unset( $priority );

		add_action(
			is_admin() ? 'admin_init' : 'template_redirect',
			array( $this, 'start_output_pass' ),
			0
		);

		// The half the buffer cannot reach — see the filter's docblock.
		add_filter( self::RUNTIME_ASSET_SHAPE_FILTER, array( $this, 'filter_runtime_asset_shape' ) );
	}

	/**
	 * Prefixes the asset base the admin bootstrap hands to the React app, and tells it
	 * which suffix to put after the filename.
	 *
	 * Built the way {@see self::replacement_for()} builds every other prefixed URL, so a
	 * base and an `<img src>` on the same page cannot disagree about the shape. The
	 * payload comes through a public filter, so anything that is not an absolute URL on
	 * this origin is handed back as it arrived — `wp_parse_url()` reads a bare `nonsense`
	 * as a path, and prefixing that would mint `…/tm-assetsnonsense`.
	 *
	 * @param mixed $shape
	 * @return mixed
	 */
	public function filter_runtime_asset_shape( $shape ) {
		if ( ! is_array( $shape ) || ! is_string( $shape['base'] ?? null ) ) {
			return $shape;
		}

		$origin = StaticAssetProxy::site_origin();
		if ( 0 !== stripos( $shape['base'], $origin . '/' ) || ! $this->runtime_asset_base_is_known( $shape['base'] ) ) {
			return $shape;
		}
		$path = (string) wp_parse_url( $shape['base'], PHP_URL_PATH );
		if ( ! $this->runtime_asset_path_is_eligible( $path ) ) {
			$shape['suffix'] = '';
			return $shape;
		}

		$shape['base']   = $origin . $this->replacement_for( '' ) . $path;
		$shape['suffix'] = StaticAssetProxy::is_compat_suffix_enabled() ? StaticAssetProxy::COMPAT_SUFFIX : '';

		return $shape;
	}

	/** Recognize only the plugin's own runtime asset base. */
	protected function runtime_asset_base_is_known( string $base ): bool {
		return defined( 'DURABL_PLUGIN_URL' ) && DURABL_PLUGIN_URL . 'assets/' === $base;
	}

	/** Check the fixed runtime asset families against local delivery policy. */
	protected function runtime_asset_path_is_eligible( string $path ): bool {
		return StaticAssetProxy::is_runtime_asset_path_proxyable( $path );
	}

	/**
	 * Installs the output buffer, once per request. Late enough for `is_feed()` and
	 * `is_robots()` to be answerable; anything that is not a page is left unbuffered
	 * rather than buffered-and-skipped, because buffering is itself what would hold a
	 * streamed download in memory.
	 *
	 * {@see self::end_output_pass()} closes the buffer on `shutdown`, before the response
	 * size counter's, which it sits inside ({@see ResponseBuffer::CLOSE_INNER}), and before
	 * core's `wp_ob_end_flush_all()`; that is when {@see self::filter_output()} rewrites
	 * the page.
	 */
	public function start_output_pass(): void {
		if ( $this->output_pass_started || ! $this->output_is_a_page() ) {
			return;
		}

		$this->output_pass_started = true;
		$this->output_buffer       = new ResponseBuffer();

		// The chunk size is a memory bound, not an invitation to rewrite in pieces — the
		// callback gives up on a document that gets chunked at all.
		if ( $this->output_buffer->open( array( $this, 'filter_output' ), self::MAX_OUTPUT_BYTES ) ) {
			add_action( 'shutdown', array( $this, 'end_output_pass' ), ResponseBuffer::CLOSE_INNER );
		}
	}

	/**
	 * Flush and close the output pass's buffer, rewriting the page; the `shutdown`
	 * callback {@see self::start_output_pass()} books. See {@see ResponseBuffer::close()}.
	 */
	public function end_output_pass(): void {
		if ( null !== $this->output_buffer ) {
			$this->output_buffer->close();
		}
	}

	/**
	 * Whether this request can produce a page worth rewriting. Data responses are out on
	 * the storable-output rule ({@see AbstractUrlRewriter::rewrites_stored_values()}),
	 * feeds because an aggregator keeps the HTML it fetched;
	 * {@see self::response_is_html()} is the backstop for the rest.
	 */
	protected function output_is_a_page(): bool {
		if ( wp_doing_ajax() || RequestFormat::is_json_request() || RequestFormat::is_xml_request() ) {
			return false;
		}

		if ( is_admin() ) {
			return ! in_array( (string) ( $GLOBALS['pagenow'] ?? '' ), self::UNBUFFERED_ADMIN_PAGES, true );
		}

		return ! is_feed() && ! is_robots();
	}

	/**
	 * The `ob_start()` callback. Everything here is a reason to hand the buffer back
	 * untouched, because this runs on the way out of every page and a mistake is the
	 * whole response.
	 *
	 * Without `PHP_OUTPUT_HANDLER_FINAL` this is not the response but a chunk PHP is
	 * flushing, cut wherever the byte count landed — mid-URL as easily as anywhere else.
	 * So it is returned verbatim and takes the rest of the response with it: the document
	 * has passed {@see self::MAX_OUTPUT_BYTES} anyway, and rewriting the final chunk alone
	 * would rewrite a document's tail but not its head.
	 *
	 * The default is for a direct call; PHP always passes both arguments.
	 *
	 * @param mixed $buffer
	 * @param int   $phase
	 * @return mixed
	 */
	public function filter_output( $buffer, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		if ( 0 === ( (int) $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			$this->output_pass_overflowed = true;

			return $buffer;
		}

		if ( $this->output_pass_overflowed || ! is_string( $buffer ) || '' === $buffer ) {
			return $buffer;
		}

		if ( strlen( $buffer ) > self::MAX_OUTPUT_BYTES || ! $this->response_is_html() ) {
			return $buffer;
		}

		return $this->rewrite_outside_verbatim_bodies( $buffer );
	}

	/**
	 * Rewrites the document, leaving the body of every `<textarea>` and `<script>` as it
	 * was. In both a URL is **data**, not something the browser fetches: a textarea's
	 * contents are what the form posts back, and a script body can be a page builder's
	 * string, a `text/template` fragment or an `ld+json` value. The asymmetry is what
	 * earns the split — a prefixed URL that reaches the database is a permanent 404 once
	 * the feature goes off, while an unprefixed asset is merely unlogged.
	 *
	 * Opening tags stay in scope: `<script src="/wp-content/…">` is one of the most
	 * common asset URLs on a page, so only what follows the first `>` is handed back
	 * untouched. A URL in `value="…"` is bounded by {@see AbstractUrlRewriter}'s own
	 * pattern guard instead.
	 */
	private function rewrite_outside_verbatim_bodies( string $html ): string {
		// An unclosed `<script>` takes the rest of the document with it, which is how a
		// browser reads it too.
		$parts = preg_split(
			'#(<textarea\b[^>]*>.*?</textarea>|<script\b[^>]*>.*?(?:</script>|$))#is',
			$html,
			-1,
			PREG_SPLIT_DELIM_CAPTURE
		);

		if ( false === $parts ) {
			// A pathological document against the backtracking limit: guessing which half
			// is a script body is not something to do on the way out of a page.
			return $html;
		}

		foreach ( $parts as $index => $part ) {
			// Odd indices are the captured delimiters, i.e. the guarded elements.
			$parts[ $index ] = 0 === $index % 2
				? (string) $this->rewrite_content( $part )
				: $this->rewrite_opening_tag( $part );
		}

		return implode( '', $parts );
	}

	/**
	 * A guarded element's own attributes, with its body left alone. The element always
	 * starts with a tag the split's `[^>]*>` matched, so the first `>` ends it.
	 */
	private function rewrite_opening_tag( string $element ): string {
		$body_at = strpos( $element, '>' );

		if ( false === $body_at ) {
			return $element;
		}

		return (string) $this->rewrite_content( substr( $element, 0, $body_at + 1 ) )
			. substr( $element, $body_at + 1 );
	}

	/**
	 * Whether the response declares itself as HTML — the one check that does not depend
	 * on this class having foreseen the request. An export, a sitemap, a CSV or a file
	 * download declare their own type, and rewriting URLs inside a file the user is about
	 * to import elsewhere would be a data change. A response with no declared type is
	 * left alone too.
	 *
	 * Seam for tests: `headers_list()` answers from the SAPI and is empty under CLI.
	 */
	protected function response_is_html(): bool {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				return false !== stripos( $header, 'text/html' );
			}
		}

		return false;
	}

	/**
	 * Off unless explicitly enabled: every rewritten asset becomes a full WordPress
	 * bootstrap plus one INSERT.
	 *
	 * The two surface switches are read here, never OR-ed: the admin flag must not log
	 * the front end, and the front-end flag must not drag the dashboard in.
	 * {@see StaticAssetProxy::is_enabled_anywhere()} is the OR, for the *serving* half
	 * only.
	 *
	 * Also off while the domain is served through the Trafficmind edge, which logs static
	 * traffic itself. {@see \Durabl\Plugin\Waf\WafKernel::register()} drops
	 * {@see StaticAssetProxy} on the same condition, so both halves switch off together;
	 * HTML cached from before keeps its prefixed URLs and 404s until the cache is purged.
	 */
	protected function is_rewrite_enabled(): bool {
		return $this->surface_enabled() && ! $this->is_domain_proxied();
	}

	/** The switch belonging to this request's surface. */
	private function surface_enabled(): bool {
		return $this->renders_admin_page()
			? StaticAssetProxy::is_admin_enabled()
			: StaticAssetProxy::is_enabled();
	}

	/**
	 * Which of the two surfaces this request belongs to.
	 *
	 * **`is_admin()` alone is the wrong test**: it is true for `admin-ajax.php`, which is
	 * where the front end goes for its own AJAX, so reading it as wp-admin crossed the
	 * two switches in both directions — the admin flag prefixed URLs inside fragments
	 * anonymous visitors receive, and the front-end flag left those same fragments alone.
	 *
	 * AJAX therefore counts as the front end. Kept apart from the storable-output
	 * question {@see AbstractUrlRewriter::rewrites_stored_values()} answers: AJAX is
	 * front-end *and* a data response.
	 */
	private function renders_admin_page(): bool {
		return is_admin() && ! wp_doing_ajax();
	}

	/**
	 * Whether the site is served through the Trafficmind edge. Seam for tests:
	 * {@see AccessGate::domain_proxied()} resolves persisted state through static calls.
	 */
	protected function is_domain_proxied(): bool {
		return AccessGate::domain_proxied();
	}

	/** Use the WordPress installation path for asset matching. */
	protected function asset_base_url(): string {
		return site_url();
	}

	/**
	 * The site's own host plus the proxy prefix. `home_url()` carries the scheme and any
	 * non-standard port, both of which the base class preserves.
	 */
	protected function rewrite_target(): string {
		return StaticAssetProxy::site_origin() . rtrim( StaticAssetProxy::url_prefix(), '/' );
	}

	/**
	 * Two gates, and the second one is not optional.
	 *
	 * **Idempotency**, standing in for the base class's origin-host check. `$path` is the
	 * URL's full path, site base path included, so the prefix is searched for anywhere in
	 * it rather than at offset 0: the base class substitutes `scheme://host` only, which
	 * leaves an already-rewritten subdirectory URL as `/tm-assets/blog/wp-content/…` —
	 * the shape {@see StaticAssetProxy::match()} undoes on the way back in.
	 *
	 * **Servability.** Without it the prefix lands on URLs {@see StaticAssetProxy} then
	 * refuses — `uploads/` is full of them — and each turns from a working download into
	 * a 404. The answer comes from the proxy so both classes agree on one list.
	 *
	 * **Location**, for the same reason and against the other half of the same set:
	 * {@see StaticAssetProxy::is_servable_location()} serves out of the content roots
	 * only, so a path outside them — an asset enqueued from a docroot-level directory —
	 * would be prefixed here and 404 there. The content passes already carry this test in
	 * their patterns; this is what brings the filter-driven entry point
	 * ({@see AbstractUrlRewriter::rewrite_url()}, `script_loader_src` and friends, which
	 * gates on the host alone) in line with them.
	 */
	protected function should_rewrite_path( string $path ): bool {
		return ! StaticAssetProxy::has_proxy_prefix( $path )
			&& StaticAssetProxy::is_servable_extension( $path )
			&& $this->is_content_path( $path )
			&& $this->is_proxyable_path( $path );
	}

	/** Check the same local policy as the serving path. */
	protected function is_proxyable_path( string $path ): bool {
		return StaticAssetProxy::is_proxyable_url_path( $path, false );
	}

	/**
	 * The origin **plus the cache host**, so an asset `CacheUrlRewriter` already pointed
	 * at the edge is taken back and routed through the proxy. Without this the feature
	 * silently produced nothing on any site with caching enabled.
	 *
	 * A URL {@see CdnUrlRewriter} produced is never among them: the CDN storage is
	 * served from a host of its own, not from the cache domain.
	 *
	 * Widening the host set forfeits host-based idempotency, which
	 * {@see self::should_rewrite_path()} already supplies on its own.
	 *
	 * @return string[]
	 */
	protected function rewritable_hosts(): array {
		$hosts = parent::rewritable_hosts();
		$cache = (string) NetworkOptions::get( DomainSettingsService::OPTION_CACHE_DOMAIN, '' );

		if ( '' !== $cache ) {
			$hosts[] = $cache;
		}

		return $hosts;
	}

	/**
	 * Keeps the URL's own `scheme://host[:port]` and appends only the proxy prefix, which
	 * is what makes this and `CacheUrlRewriter` **add up instead of cancelling out**: the
	 * asset stays on the cache host, the edge's origin fetch goes through
	 * {@see StaticAssetProxy}, and the request is logged. The inherited behaviour would
	 * substitute the host too, taking every servable file off the edge.
	 *
	 * With caching off the matched prefix simply is the origin. A CDN-rewritten URL never
	 * reaches here: its host is the storage's, which is not rewritable.
	 */
	protected function replacement_for( string $matched_prefix ): string {
		return $matched_prefix . rtrim( StaticAssetProxy::url_prefix(), '/' );
	}

	/**
	 * `wp-admin` — the one content root the base class leaves out and this rewriter
	 * needs. For the siblings it would be meaningless (they never register in wp-admin,
	 * and admin CSS on a foreign host would break the dashboard); this one is the only
	 * rewriter with an admin surface, and leaving core's assets out meant the admin switch
	 * logged the plugins' admin assets and none of WordPress's own — most of the page.
	 *
	 * {@see self::should_rewrite_path()} still requires a servable extension, so
	 * `admin-ajax.php` and `load-styles.php` stay out of scope.
	 *
	 * @return string[]
	 */
	protected function extra_content_roots(): array {
		return array( $this->install_root() . 'wp-admin' );
	}

	/**
	 * Yes — this rewriter keeps the host and only adds a path prefix, so a hostless
	 * `src="/wp-content/…"` is exactly as proxyable as an absolute one, and those were the
	 * largest remaining hole in the feature's coverage. The siblings must keep declining:
	 * their target is a foreign host, where `replacement_for( '' )` would build a URL out
	 * of a path only this site can interpret.
	 */
	protected function rewrites_root_relative_urls(): bool {
		return true;
	}

	/**
	 * Appends {@see StaticAssetProxy::COMPAT_SUFFIX} while
	 * {@see StaticAssetProxy::OPTION_COMPAT_SUFFIX} is on — see that constant for why a
	 * suffix and not a trailing slash.
	 *
	 * It goes at the end of the **path**, not of the string: a URL still carries its
	 * `?ver=…` here, and `a.jpg?ver=2.tmproxy` would ask for a different file. A path
	 * already ending in the suffix is left alone.
	 */
	protected function finish_url( string $url ): string {
		if ( ! StaticAssetProxy::is_compat_suffix_enabled() ) {
			return $url;
		}

		$path_length = strcspn( $url, '?#' );
		$path        = (string) substr( $url, 0, $path_length );

		if ( '' === $path || Str::ends_with( $path, StaticAssetProxy::COMPAT_SUFFIX ) ) {
			return $url;
		}

		return $path . StaticAssetProxy::COMPAT_SUFFIX . substr( $url, $path_length );
	}

	/**
	 * The only rewriter that may run inside wp-admin, on its own switch. The base class
	 * refuses admin because its other subclasses substitute a foreign host that does not
	 * carry the admin build; this one keeps the origin, so an admin asset is still served
	 * by this site. Safe but not free — wp-admin enqueues far more assets per page — hence
	 * a separate flag.
	 *
	 * It never buys the filters whose output WordPress can write back to the database
	 * ({@see AbstractUrlRewriter::rewrites_stored_values()}), so the media library *grid*
	 * stays unlogged: it draws itself from the same JSON the editor stores.
	 */
	protected function should_rewrite_in_admin(): bool {
		// Consulted only when is_admin() is true, so this is where an admin-ajax request
		// is handed back to the front-end switch — see {@see self::renders_admin_page()}.
		return $this->surface_enabled();
	}
}
