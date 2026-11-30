<?php
namespace Durabl\Plugin\Tools\UrlRewriting;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\CdnStorageLapseState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Compat\WpVersion;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Service\CdnAssetPolicyService;
use Durabl\Plugin\Service\CdnCssOrigins;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Tools\Cdn\CdnObjectKey;

defined( 'ABSPATH' ) || exit;

/**
 * CDN's public-side static-asset URL rewriter — the "Replace links" feature.
 * Active when the account still carries the CDN entitlement, both CDN toggles are
 * on (`CdnSettingsService::is_enabled()` and `is_link_replacement_enabled()`) and
 * the storage has a delivery host ({@see CdnSettingsService::storage_host()}, the
 * installation's own system host, e.g. `sabcdefghijklmn2.cdn.access.cloud`, or its
 * custom host, e.g. `cdn.example.com`, once that host is active),
 * rewriting origin asset URLs to `https://{storage host}/{object key}`. The object
 * key is exactly the path the push uploaded the file under
 * ({@see CdnObjectKey::for()} over the ABSPATH-relative path), so the URL path is
 * the object's path in the storage: no path prefix, and never the zone's caching
 * host. Turning either toggle off, or a storage without a host, short-circuits
 * registration, so asset URLs fall back to the origin host on the very next
 * request.
 *
 * Scoped to the files the scan tracks: a URL is rewritten only when its path is
 * a CDN asset candidate — a tracked static extension under a CDN target dir,
 * further narrowed to the Settings-tab file-type and folder scope
 * ({@see CdnAssetPolicyService::is_configured_cdn_asset()}) — **and** the file is
 * actually on the CDN right now ({@see CdnFilesRepository::filter_synced_rel_paths()}).
 * Pages, `.php` and out-of-scope paths keep their origin URL.
 *
 * The URL-matching mechanics live in {@see AbstractUrlRewriter}; this class adds
 * the CDN-specific gate, target (the storage host), the asset scope check,
 * and the **versioned object key** it emits ({@see self::emit_url()}) — the plugin's
 * cache busting: a changed file gets a new URL, so no browser or edge node can keep
 * serving the old bytes and no purge call is needed.
 *
 * **Not active on REST, AJAX, JSON or feed responses**, by way of
 * {@see AbstractUrlRewriter::rewrites_stored_values()} — that gate is shared and
 * this class is meant to inherit it. A storage URL saved into `post_content` (the
 * media modal and `/wp/v2/media` both hand one to the editor) survives turning
 * "Replace links" off and keeps pointing at a bucket path that need not stay
 * populated. The cost is that an image inside an AJAX-delivered HTML fragment
 * comes from the origin rather than the CDN; pages keep full CDN delivery,
 * because their content is rewritten at render time.
 *
 * Reads the host from the locally stored storage descriptor, never from the panel:
 * this runs on every front-end request.
 */
class CdnUrlRewriter extends AbstractUrlRewriter {

	/** @var CdnSettingsService */
	private $settings;
	/** @var CdnAssetPolicyService */
	private $asset_policy;
	/** @var CdnFilesRepository */
	private $files;
	/** @var CdnCssOrigins */
	private $origins;
	/** Site base path (`home_url` path, e.g. `/blog`), resolved once per request.
	 *
	 * @var string|null */
	private $base_path;

	/** Durabl's own plugin directory (trailing slash), resolved once per request.
	 *
	 * @var string|null */
	private $own_plugin_dir;

	/**
	 * Sync verdicts resolved so far this request, keyed by ABSPATH-relative path: the
	 * file's `content_hash` when it is on the CDN, null when it is not. Where a batch
	 * leaves its result for the gate calls that follow — and the hash is what
	 * {@see self::emit_url()} versions the object key by, so gate and URL come from one
	 * lookup. Not a cache: the rewriter is built per request, so this spans one render.
	 *
	 * @var array<string,string|null>
	 */
	private $versions = array();

	/**
	 * Core paths a render must ask about before the whole map is worth reading. It costs
	 * the same whether it answers one path or thirty, so the first few go to the batch
	 * and a beacon or a 404 never pays for the full set to answer a single path.
	 */
	private const CORE_MAP_THRESHOLD = 4;

	/**
	 * Hashes of every `synced` core file, or null while the batch is still handling
	 * them. Lazy rather than eager so a site with the core folder scope off never
	 * reads it: those paths fail {@see self::is_asset_candidate()} before reaching
	 * {@see self::resolve()}.
	 *
	 * @var array<string,string>|null
	 */
	private $core_hashes;

	/** Core paths seen this request, which is what {@see self::CORE_MAP_THRESHOLD} counts.
	 *
	 * @var int */
	private $core_seen = 0;

	/**
	 * Whether a block theme's template is being rendered: from the moment WordPress settles
	 * on its template canvas until `wp_head`. See {@see self::content_tags_follow()}.
	 *
	 * @var bool
	 */
	private $in_block_template = false;

	/**
	 * Set while {@see self::origin_image()} and {@see self::origin_attachment_url()} read an
	 * attachment's origin URL: `wp_get_attachment_url` is left as WordPress built it, and
	 * {@see self::rewrite_image_downsize()} stands down.
	 *
	 * @var bool
	 */
	private $reading_origin = false;

	/**
	 * Both collaborators are required rather than defaulted: `Container` resolves a
	 * class-typed parameter through `make()` whether or not it is nullable, so a
	 * `?? new` fallback was unreachable in production and only hid that the instance
	 * comes from the container.
	 */
	public function __construct(
		CdnSettingsService $settings,
		CdnAssetPolicyService $asset_policy,
		CdnFilesRepository $files,
		CdnCssOrigins $origins
	) {
		$this->settings     = $settings;
		$this->asset_policy = $asset_policy;
		$this->files        = $files;
		$this->origins      = $origins;
	}

	/**
	 * Run ahead of {@see CacheUrlRewriter} (default priority 20). When both CDN
	 * link-replacement and caching are enabled, CDN wins: it rewrites origin
	 * asset URLs to the CDN storage host first, and the cache rewriter then sees
	 * a non-origin host and no-ops. Turning CDN off restores the cache host.
	 */
	protected function hook_priority(): int {
		return 10;
	}

	/**
	 * The entitlement is part of the gate, not just the two local toggles. They
	 * are the operator's intent; the feature key is whether the account may still
	 * act on it. On a downgrade {@see \Durabl\Plugin\Service\FeatureTransitionService}
	 * switches both toggles off and persists that, but this check is what stops
	 * the public site serving assets from CDN storage the account no longer pays
	 * for on the *very next request* — before that has run, and even if it never
	 * does. It is the same capability the whole `/cdn/*` REST surface gates on.
	 *
	 * The stored lapse state is part of it too ({@see CdnStorageLapseState}): `cdn.storage_state_changed`
	 * can arrive before the capability revoke, or the revoke can be lost, and the storage is
	 * then going away while the capability still reads on. `active` and none rewrite as before, so
	 * a renewal restores the links. Read once, when the rewriter registers its filters.
	 *
	 * Last, the panel must have answered recently ({@see CdnStorageLapseState::panel_silent()}):
	 * a site that hears neither channel would otherwise keep linking to a storage host the
	 * panel has already switched off. Such a request asks, on `shutdown`, for the one page
	 * cache purge ({@see CdnStorageLapseState::SILENT_HOOK}), so cached pages drop the links too.
	 */
	protected function is_rewrite_enabled(): bool {
		if ( ! AccessGate::feature( FeaturesState::CDN ) || ! $this->settings->is_enabled() || ! $this->settings->is_link_replacement_enabled() ) {
			return false;
		}

		// Last: the state is a non-autoloaded option, one query the cheap gates above spare.
		$lapse = CdnStorageLapseState::state();
		if ( CdnStorageLapseState::GRACE === $lapse || CdnStorageLapseState::DELETED === $lapse ) {
			return false;
		}

		if ( CdnStorageLapseState::panel_silent() ) {
			add_action( 'shutdown', array( self::class, 'announce_panel_silence' ) );

			return false;
		}

		return true;
	}

	/**
	 * Fire {@see CdnStorageLapseState::SILENT_HOOK}. Deferred to `shutdown`: the rewriter
	 * registers before the plugin attaches the handler, and the purge must not delay the page.
	 */
	public static function announce_panel_silence(): void {
		do_action( CdnStorageLapseState::SILENT_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * The storage's delivery host, bare, so the base class serves it over HTTPS
	 * (`https://{host}`). '' — no storage — skips registration.
	 */
	protected function rewrite_target(): string {
		return $this->settings->storage_host();
	}

	/**
	 * Rewrite only files that are on the CDN: resolve the URL path to the on-disk
	 * file, check the scan's scope, then confirm against the tracking table that
	 * the file has actually been uploaded.
	 *
	 * The last step is the one that matters under the push model — scope alone
	 * gates on *disk presence*, so every freshly installed plugin, new theme and
	 * just-uploaded image was `pending`, got pointed at the CDN host and 404'd
	 * until an admin happened to run scan + refresh. Only `synced` qualifies;
	 * a `modified` file's remote copy is stale, so it goes to the origin too.
	 *
	 * **Consequence:** before the first successful sync nothing is rewritten at all.
	 *
	 * Order is deliberate — the in-memory checks run first, so page links, `.php`,
	 * third-party hosts and out-of-scope folders never reach the DB. An already resolved
	 * path is answered from {@see self::$versions}; the rest go to {@see self::resolve()}.
	 */
	protected function should_rewrite_path( string $path ): bool {
		$rel = $this->to_rel_path( $path );
		if ( '' === $rel || ! $this->is_asset_candidate( $rel ) ) {
			return false;
		}

		if ( ! array_key_exists( $rel, $this->versions ) ) {
			$this->resolve( array( $rel ) );
		}

		// `resolve()` records every path it is given, misses included; the `?? null` only
		// keeps that implicit contract from becoming a warning on a public page.
		return null !== ( $this->versions[ $rel ] ?? null );
	}

	/**
	 * The CDN URL for an asset: the storage host, then the object's **versioned key**
	 * ({@see CdnObjectKey}) — where cache busting happens. The key folds
	 * the content fingerprint into the name, so a changed file is a different URL: cold in
	 * every browser and at every edge node, no invalidation call needed. The version comes
	 * from the lookup the gate just did, so this costs no extra query; a stylesheet's also
	 * folds in the origin its references were rewritten against
	 * ({@see CdnCssOrigins::key_version()}), the one rule the push builds its keys by.
	 *
	 * The emitted path is built from the **base-path-stripped** path rather than the URL
	 * path the pattern matched, so a subdirectory install emits `/wp-content/…` for an
	 * object stored at `wp-content/…`, not `/blog/wp-content/…`.
	 *
	 * Falls back to the inherited behaviour if the version is missing — the gate has
	 * already passed, so that would mean the resolved map lost an entry, and the
	 * un-versioned URL is the legacy layout an object may still occupy.
	 */
	protected function emit_url( string $matched_prefix, string $path ): string {
		$rel     = $this->to_rel_path( $path );
		$version = '' === $rel ? null : ( $this->versions[ $rel ] ?? null );

		if ( null === $version ) {
			return parent::emit_url( $matched_prefix, $path );
		}

		// The **still-encoded** path, not `$rel`: `to_rel_path()` percent-decodes to match
		// what the table stores, and that value in a URL would emit a raw space for a file
		// named `my file.png`. The key builder only touches what follows the last dot,
		// which no percent-escape contains, so it works on either spelling.
		$encoded = $this->strip_base_path( $path );

		return $this->replacement_for( $matched_prefix ) . '/' . CdnObjectKey::for( $encoded, $this->origins->key_version( $rel, $version ) );
	}

	/**
	 * The shared filter set, plus the filter that rewrites the images of the media library
	 * once WordPress sized them ({@see self::rewrite_stored_content()}): `wp_content_img_tag`
	 * from 6.0, the block widget's content filter before it. And the two hooks bounding a
	 * block template's render ({@see self::content_tags_follow()}), which exists from 5.8.
	 */
	protected function register_filters( int $priority ): void {
		parent::register_filters( $priority );

		// Image sizes: their URLs are derived from the attachment URL, see rewrite_image_downsize().
		add_filter( 'image_downsize', array( $this, 'rewrite_image_downsize' ), $priority, 3 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'origin_image_src' ), $priority, 3 );
		add_filter( 'wp_get_attachment_image_attributes', array( $this, 'rewrite_image_attributes' ), $priority );
		add_filter( 'image_get_intermediate_size', array( $this, 'rewrite_intermediate_size' ), $priority, 2 );

		if ( self::defers_attachment_images() ) {
			add_filter( 'wp_content_img_tag', array( $this, 'rewrite_attachment_image' ), $priority );
		} else {
			// `the_content` already has the shared filter; block widgets (5.8 and 5.9) get it here.
			add_filter( 'widget_block_content', array( $this, 'rewrite_stored_content' ), $priority );
		}

		if ( WpVersion::at_least( '5.8' ) ) {
			// Last, so it sees the template every other callback agreed on.
			add_filter( 'template_include', array( $this, 'note_template' ), PHP_INT_MAX );
			add_action( 'wp_head', array( $this, 'end_block_template' ), PHP_INT_MIN );
		}
	}

	/**
	 * Content and block output, with the media library's images (`<img>` carrying a
	 * `wp-image-<id>` class) left for {@see self::rewrite_attachment_image()}.
	 *
	 * WordPress adds `srcset`, `sizes`, `width` and `height` to such an image later
	 * (`wp_filter_content_tags()`, before 5.5 `wp_make_content_images_responsive()`, after
	 * this filter) and only when the `src` file name is one of the attachment's sizes. The
	 * CDN key folds a version into the name, so an image rewritten here lost every one of
	 * those attributes: no responsive sizes and layout shift on every page. Held back, the
	 * image is rewritten once the attributes are in place: from 6.0 by the per-image filter
	 * of that same pass, before 6.0 by this filter of the content it is part of
	 * ({@see self::content_tags_follow()}).
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public function rewrite_stored_content( $content ) {
		if ( ! is_string( $content ) || false === strpos( $content, 'wp-image-' ) || ! $this->content_tags_follow() ) {
			return parent::rewrite_stored_content( $content );
		}

		$held    = array();
		$content = (string) preg_replace_callback(
			'#<img\s[^>]*\bwp-image-\d+[^>]*>#',
			static function ( array $image ) use ( &$held ): string {
				$token          = "\0durabl-cdn-img-" . count( $held ) . "\0";
				$held[ $token ] = $image[0];
				return $token;
			},
			$content
		);

		return strtr( (string) parent::rewrite_stored_content( $content ), $held );
	}

	/**
	 * `wp_content_img_tag`: one image of the content, after WordPress added its
	 * responsive and size attributes, rewritten like the rest of the content.
	 *
	 * @param mixed $image
	 * @return mixed
	 */
	public function rewrite_attachment_image( $image ) {
		return parent::rewrite_stored_content( $image );
	}

	/**
	 * `wp_get_attachment_url`, except while this class reads an attachment's origin URL.
	 *
	 * @param mixed $url
	 * @return mixed
	 */
	public function rewrite_stored_url( $url ) {
		return $this->reading_origin ? $url : parent::rewrite_stored_url( $url );
	}

	/**
	 * `image_downsize`: an image size read from the origin attachment URL, then moved to the
	 * storage host by the same gate as every other URL.
	 *
	 * WordPress builds the URL of a size by putting the size's file name in place of the
	 * last segment of `wp_get_attachment_url()`. That URL is already the versioned object
	 * key of the original file, so the result was the size's plain file name on the storage
	 * host, an object that does not exist (404). Here WordPress builds the size from the
	 * origin URL instead ({@see self::$reading_origin} makes this filter stand down for that
	 * inner call), and the result is rewritten to the size's own versioned key. A size that
	 * is not on the CDN keeps its origin URL.
	 *
	 * A value another filter already answered is left alone, and so is a request whose
	 * output is data ({@see AbstractUrlRewriter::rewrites_stored_values()}).
	 *
	 * @param mixed $downsize
	 * @param mixed $attachment_id
	 * @param mixed $size
	 * @return mixed
	 */
	public function rewrite_image_downsize( $downsize, $attachment_id = 0, $size = 'medium' ) {
		if ( ! empty( $downsize ) || $this->reading_origin || ! $this->rewrites_stored_values() ) {
			return $downsize;
		}

		$image = $this->origin_image( (int) $attachment_id, $size );
		if ( ! is_array( $image ) || ! isset( $image[0] ) || ! is_string( $image[0] ) ) {
			return $downsize;
		}

		$image[0] = $this->rewrite_stored_url( $image[0] );

		return $image;
	}

	/**
	 * `wp_get_attachment_image_src`, inside `wp_get_attachment_image()` only: the origin URL
	 * of the image size instead of its storage URL.
	 *
	 * `wp_get_attachment_image()` adds `srcset` only when the `src` file name is one of the
	 * attachment's sizes, and the versioned key is not. So that one caller gets the origin
	 * URL, and {@see self::rewrite_image_attributes()} moves the `src` to the storage host
	 * once `srcset` and `sizes` are built. Every other caller (`get_the_post_thumbnail_url()`,
	 * a theme reading an image for a background or `og:image`) keeps the storage URL.
	 *
	 * @param mixed $image
	 * @param mixed $attachment_id
	 * @param mixed $size
	 * @return mixed
	 */
	public function origin_image_src( $image, $attachment_id = 0, $size = 'thumbnail' ) {
		if ( ! is_array( $image ) || ! isset( $image[0] ) || ! is_string( $image[0] ) || ! $this->is_storage_url( $image[0] ) || ! self::in_attachment_image() ) {
			return $image;
		}

		$origin = $this->origin_image( (int) $attachment_id, $size );
		if ( is_array( $origin ) && isset( $origin[0] ) && is_string( $origin[0] ) ) {
			$image[0] = $origin[0];
		}

		return $image;
	}

	/**
	 * The image size as WordPress builds it from the origin attachment URL.
	 *
	 * @param mixed $size
	 * @return mixed
	 */
	private function origin_image( int $attachment_id, $size ) {
		$this->reading_origin = true;
		try {
			return image_downsize( $attachment_id, $size );
		} finally {
			$this->reading_origin = false;
		}
	}

	/**
	 * Whether `wp_get_attachment_image_src()` was called by `wp_get_attachment_image()`: the
	 * nearest frame of the former, and the frame right below it is the latter. Core offers
	 * no hook ahead of that call, so the call stack is the only place that says who asked.
	 */
	private static function in_attachment_image(): bool {
		$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
		foreach ( $frames as $i => $frame ) {
			if ( 'wp_get_attachment_image_src' === $frame['function'] && ! isset( $frame['class'] ) ) {
				$caller = $frames[ $i + 1 ] ?? null;

				return null !== $caller && 'wp_get_attachment_image' === $caller['function'] && ! isset( $caller['class'] );
			}
		}

		return false;
	}

	/**
	 * `wp_get_attachment_image_attributes`: the `src` of `wp_get_attachment_image()` moved to
	 * the storage host once WordPress has built `srcset` and `sizes` from the origin URL.
	 *
	 * @param mixed $attr
	 * @return mixed
	 */
	public function rewrite_image_attributes( $attr ) {
		if ( is_array( $attr ) && isset( $attr['src'] ) && is_string( $attr['src'] ) ) {
			$attr['src'] = $this->rewrite_stored_url( $attr['src'] );
		}

		return $attr;
	}

	/**
	 * `image_get_intermediate_size`: the size's URL built from the origin attachment URL,
	 * for the same reason as {@see self::rewrite_image_downsize()}.
	 *
	 * @param mixed $data
	 * @param mixed $attachment_id
	 * @return mixed
	 */
	public function rewrite_intermediate_size( $data, $attachment_id = 0 ) {
		if ( ! is_array( $data ) || ! isset( $data['url'], $data['file'] ) || ! is_string( $data['url'] ) || ! is_string( $data['file'] ) || ! $this->is_storage_url( $data['url'] ) ) {
			return $data;
		}

		$origin = $this->origin_attachment_url( (int) $attachment_id );
		if ( '' !== $origin ) {
			$data['url'] = $this->rewrite_stored_url( path_join( dirname( $origin ), $data['file'] ) );
		}

		return $data;
	}

	/** The attachment URL as WordPress builds it, '' when there is none. */
	private function origin_attachment_url( int $attachment_id ): string {
		$this->reading_origin = true;
		try {
			$url = wp_get_attachment_url( $attachment_id );
		} finally {
			$this->reading_origin = false;
		}

		return is_string( $url ) ? $url : '';
	}

	/** Whether a URL is on the storage host, that is, this class has rewritten it. */
	private function is_storage_url( string $url ): bool {
		$target = $this->rewrite_target();
		$host   = (string) wp_parse_url( false === strpos( $target, '//' ) ? 'https://' . $target : $target, PHP_URL_HOST );

		return '' !== $host && 0 === strcasecmp( (string) wp_parse_url( $url, PHP_URL_HOST ), $host );
	}

	/**
	 * `template_include`, last: the template canvas is where a block theme renders its
	 * template, so its blocks are rendered from here until `wp_head`.
	 *
	 * @param mixed $template
	 * @return mixed
	 */
	public function note_template( $template ) {
		$this->in_block_template = ABSPATH . WPINC . '/template-canvas.php' === $template;

		return $template;
	}

	/** `wp_head`, first: the block template is rendered; blocks printed from here on are not part of it. */
	public function end_block_template(): void {
		$this->in_block_template = false;
	}

	/**
	 * Whether this output is on its way to `wp_filter_content_tags()`, the pass that runs
	 * the per-image filter: inside a content filter that still has it hooked, or inside a
	 * block theme's template, which `get_the_block_template_html()` renders and then passes
	 * through `wp_filter_content_tags()` whole — its template parts included. Block output
	 * rendered anywhere else (a classic theme's `block_template_part()`, a theme's own
	 * `do_blocks()`, a block printed in the footer) never reaches that pass, so its images
	 * are rewritten at once.
	 *
	 * Before 6.0 there is no per-image filter, see {@see self::legacy_content_tags_follow()}.
	 */
	private function content_tags_follow(): bool {
		if ( ! self::defers_attachment_images() ) {
			return $this->legacy_content_tags_follow();
		}

		if ( $this->in_block_template ) {
			return true;
		}

		foreach ( array( 'the_content', 'widget_block_content' ) as $filter ) {
			if ( doing_filter( $filter ) && false !== has_filter( $filter, 'wp_filter_content_tags' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * {@see self::content_tags_follow()} before 6.0, where nothing rewrites a single image
	 * after WordPress sized it. Only a block's output is held, and only on its way to a
	 * content filter that runs the sizing pass: that content filter then calls
	 * {@see self::rewrite_stored_content()} itself, at the same priority as the pass and
	 * registered after it, so the held image is rewritten with its attributes in place.
	 * The content filter's own call holds nothing, since the pass has run by then.
	 *
	 * A block theme's template (5.8 and 5.9) is sized as a whole and no filter follows, so
	 * a media-library image of the template outside the post content keeps its origin `src`
	 * and with it `srcset`, whose candidates `wp_calculate_image_srcset` moves to the storage.
	 */
	private function legacy_content_tags_follow(): bool {
		if ( 'render_block' !== current_filter() ) {
			return false;
		}

		if ( $this->in_block_template ) {
			return true;
		}

		foreach ( array( 'the_content', 'widget_block_content' ) as $filter ) {
			if ( doing_filter( $filter ) && ( false !== has_filter( $filter, 'wp_filter_content_tags' ) || false !== has_filter( $filter, 'wp_make_content_images_responsive' ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether WordPress has the per-image content filter (6.0 and later). */
	private static function defers_attachment_images(): bool {
		return WpVersion::at_least( '6.0' );
	}

	/** The gate ends in a query, so a page's paths are worth resolving in one go. */
	protected function wants_path_prefetch(): bool {
		return true;
	}

	/**
	 * Resolve every asset candidate the caller is about to test in one query.
	 * Filters through {@see self::is_asset_candidate()} first so out-of-scope paths
	 * never widen the `IN (…)` list, and de-dupes — a `srcset` and the surrounding
	 * markup often name the same file.
	 *
	 * @param string[] $paths Raw URL paths, third-party and out-of-scope included.
	 */
	protected function prefetch_paths( array $paths ): void {
		$candidates = array();

		foreach ( $paths as $path ) {
			$rel = $this->to_rel_path( (string) $path );
			if ( '' === $rel || array_key_exists( $rel, $this->versions ) || isset( $candidates[ $rel ] ) ) {
				continue;
			}

			if ( $this->is_asset_candidate( $rel ) ) {
				$candidates[ $rel ] = true;
			}
		}

		if ( ! empty( $candidates ) ) {
			$this->resolve( array_keys( $candidates ) );
		}
	}

	/**
	 * Answer a group of paths, then record **every** one of them — misses included, or the
	 * gate would re-query each of them right after.
	 *
	 * The two sources arrive differently: core one path at a time during bootstrap (hence
	 * {@see self::core_hashes()}, one read per render), uploads and theme assets in groups
	 * (hence the batch). The first {@see self::CORE_MAP_THRESHOLD} core paths go to the
	 * batch too, so a render touching a couple of them never reads the map.
	 *
	 * @param string[] $rel_paths
	 */
	private function resolve( array $rel_paths ): void {
		$batch = array();

		foreach ( $rel_paths as $rel ) {
			$rel = (string) $rel;

			if ( ! $this->is_core_path( $rel ) ) {
				$batch[] = $rel;
				continue;
			}

			++$this->core_seen;

			// Below the threshold one path is cheaper to ask about than the whole set.
			if ( null === $this->core_hashes && $this->core_seen < self::CORE_MAP_THRESHOLD ) {
				$batch[] = $rel;
				continue;
			}

			$this->versions[ $rel ] = $this->core_hashes()[ md5( $rel ) ] ?? null;
		}

		if ( empty( $batch ) ) {
			return;
		}

		$on_cdn = $this->files->filter_synced_rel_paths( $batch );

		foreach ( $batch as $rel ) {
			$this->versions[ $rel ] = $on_cdn[ $rel ] ?? null;
		}
	}

	/**
	 * The core hash map, read at most once per request.
	 *
	 * @return array<string,string>
	 */
	private function core_hashes(): array {
		$this->core_hashes = $this->core_hashes ?? $this->files->synced_core_hashes();

		return $this->core_hashes;
	}

	/**
	 * Classified by the same method the scan writes the `source` column with: if the
	 * two disagreed, a file filed as core would be looked up in a map never holding it.
	 */
	private function is_core_path( string $rel ): bool {
		return CdnFile::SOURCE_CORE === $this->asset_policy->source_of( wp_normalize_path( ABSPATH . $rel ) );
	}

	/**
	 * The in-memory half of the gate: would the CDN carry this file at all? Shared
	 * by the per-URL gate and the batch pre-pass so the two cannot disagree about
	 * what is worth a lookup.
	 */
	private function is_asset_candidate( string $rel ): bool {
		$abs = wp_normalize_path( ABSPATH . $rel );

		// Never rewrite Durabl's own bundle. The plugin lives under
		// WP_PLUGIN_DIR (a tracked target dir), so its front-end assets would
		// otherwise be treated as CDN assets — but the target host doesn't carry
		// them, so rewriting their URLs would break the plugin's own UI.
		if ( $this->is_own_plugin_asset( $abs ) ) {
			return false;
		}

		// Narrow to the Settings-tab file-type and folder scope so the rewriter
		// points a URL at the CDN only for the categories and folder roots the scan
		// is allowed to upload.
		return $this->asset_policy->is_configured_cdn_asset( $abs );
	}

	/**
	 * Whether an absolute path sits inside Durabl's own plugin directory.
	 * Resolved from {@see DURABL_PLUGIN_DIR} (defined in the plugin bootstrap) once per
	 * request; a defensive fallback to `false` when the constant is somehow absent.
	 */
	private function is_own_plugin_asset( string $abs ): bool {
		if ( null === $this->own_plugin_dir ) {
			$this->own_plugin_dir = defined( 'DURABL_PLUGIN_DIR' )
				? wp_normalize_path( DURABL_PLUGIN_DIR )
				: '';
		}

		return '' !== $this->own_plugin_dir && Str::starts_with( $abs, $this->own_plugin_dir );
	}

	/**
	 * Map a URL path (`/blog/wp-content/x.css`) to the ABSPATH-relative on-disk
	 * key (`wp-content/x.css`): drop the site's base path and the leading slash,
	 * and url-decode so it matches the raw on-disk path.
	 *
	 * `rawurldecode()`, not `urldecode()`: the latter also turns `+` into a space,
	 * which is form-encoding, not path-encoding. A file named `my+file.png` would
	 * decode to `my file.png`, miss its `rel_path_hash` and never be rewritten.
	 *
	 * A decoded `..` segment is refused outright (''). {@see CdnAssetPolicyService} compares
	 * path *strings* with no `realpath()`, so `wp-content/uploads/../../../x.css` satisfies
	 * target containment on its literal prefix and would reach the gate as a candidate.
	 * The sync lookup stops it only by accident (no row hashes to that spelling), and this
	 * is the layer that knows the string came out of a URL.
	 */
	private function to_rel_path( string $path ): string {
		$rel = ltrim( rawurldecode( $this->strip_base_path( $path ) ), '/' );

		return in_array( '..', explode( '/', $rel ), true ) ? '' : $rel;
	}

	/**
	 * The URL path with the site's base path (`/blog`) taken off, leaving the shape the
	 * storage keys its objects by — **without decoding it**. Split out of
	 * {@see self::to_rel_path()} because the consumers need different halves: the table
	 * lookup wants the decoded path (that is how `rel_path` is stored),
	 * {@see self::emit_url()} the encoded one (that is what goes back into a URL).
	 */
	private function strip_base_path( string $path ): string {
		if ( null === $this->base_path ) {
			$this->base_path = rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		}

		return '' !== $this->base_path && Str::starts_with( $path, $this->base_path )
			? (string) substr( $path, strlen( $this->base_path ) )
			: $path;
	}
}
