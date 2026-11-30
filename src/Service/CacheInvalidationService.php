<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\PanelScope;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Post;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Automatic edge-cache invalidation on content changes.
 *
 * Without this, the only way to drop a stale page from the edge is the manual
 * "Purge" button (`POST /cache-configuration/purge`), so every edit stayed
 * invisible to visitors until an admin remembered to purge. This listener wires
 * the same {@see CachingService::purge()} call to the WordPress events that
 * change what a visitor sees.
 *
 * **Selective vs. full.** A content change purges only the URLs it can affect
 * (`type=custom`, `content_type=url` — see {@see self::urls_for_post()}). A
 * change with site-wide reach (theme switch, menu update, Customizer save,
 * plugin activate/deactivate) can alter every rendered page, so there is no URL
 * set to compute and it purges everything.
 *
 * **Whose "everything", though — the blog's or the zone's.** `type=all` is the
 * *zone's* upstream: the panel expands it to every A/AAAA/CNAME name the zone holds
 * and the edge drops each host's cache. On a network that is almost never what
 * happened. Four of the five site-wide events above are ordinary per-blog actions
 * within a subsite administrator's own rights, so sending `type=all` for them let a
 * menu edit on one subsite flush every other blog of the network — and nothing on
 * the wire could narrow it afterwards, because this flush runs on `shutdown` of a
 * plain admin request where the `X-TM-Scope` header the React app sends does not
 * exist and {@see \Durabl\Plugin\Client\PanelScope} therefore labels the call
 * `network` by default — which is why {@see self::purge()} states the label itself
 * ({@see \Durabl\Plugin\Client\PanelScope::acting_as()}) instead of waiting for
 * a request to carry one.
 *
 * So the batch **records its own reach** ({@see self::SCOPE_BLOG} /
 * {@see self::SCOPE_NETWORK}) at the moment the event fires, when WordPress still
 * knows what it was: the three theme/menu/Customizer hooks and the
 * {@see self::MAX_URLS} collapse are one blog's, while a plugin activated or
 * deactivated *network-wide* really does change every blog and keeps the zone-wide
 * purge ({@see self::on_plugin_activation_changed()}). {@see self::purge()} then
 * translates a blog-wide batch into the narrowest address that still covers the blog
 * ({@see self::blog_target()}): its hostname when the blog has one to itself, its
 * path prefix under the network's shared host otherwise. Single-site keeps
 * `type=all` throughout — one site, one zone, nothing to narrow.
 *
 * Recording the reach rather than inferring it at flush time is what makes the retry
 * tick send the same purge as the request that queued it: a cron tick has no admin
 * screen and no user to ask.
 *
 * **Batching.** Handlers never purge inline; they accumulate into a persistent
 * queue ({@see self::OPTION_QUEUE}) and one flush runs on `shutdown`. A WXR
 * import or a bulk edit therefore costs a single upstream request instead of one
 * per post, and duplicate URLs (the home page appears in every post's set)
 * collapse. Past {@see self::MAX_URLS} the batch degrades to a full purge —
 * cheaper upstream than a huge URL list, and equivalent in effect.
 *
 * **Why `shutdown` and not a cron tick.** A delayed tick would batch across
 * requests too, but WP-Cron only fires on the next inbound request (or not at
 * all with `DISABLE_WP_CRON`), so on a low-traffic site the stale page could
 * outlive the edit by minutes — exactly the bug this fixes. Flushing at
 * `shutdown` keeps invalidation tied to the request that caused it. Cron is
 * used as the retry path when the upstream call fails
 * ({@see self::RETRY_HOOK}), bounded by {@see self::MAX_ATTEMPTS} so a
 * permanently failing purge cannot loop forever.
 *
 * **A visitor never waits for the panel.** Waiting is acceptable for an editor
 * saving a post, who caused the change; it is not for the two events a visitor's
 * own request raises — a comment published straight away and a WooCommerce stock
 * change (an order) — where a slow or unreachable panel would hold the comment
 * form or the checkout for up to the client's timeout. A request whose batch came
 * from those events alone books {@see self::DEFERRED_HOOK} for now and spawns
 * WP-Cron without blocking ({@see self::finish_request()}), so the purge leaves
 * seconds later from a request of its own. Anything else queued in the same
 * request flushes on `shutdown` as before, and the batch goes with it; a request
 * already running from cron or WP-CLI has nobody waiting and flushes in place.
 *
 * **Gating.** {@see self::is_active()} is checked in `Plugin::init()` *before*
 * the service is resolved, so a site with no edge cache in front of it never builds
 * the caching graph on an ordinary request. {@see self::flush()} re-checks the zone
 * binding and drops the batch if it went away mid-request.
 *
 * **Known gaps** — deliberate today, but read them before assuming a purge
 * happened:
 * - Renaming a slug leaves the *old* URL cached until it expires.
 *   `transition_post_status` / `save_post` only see the new permalink, and the
 *   origin answers the old one with a redirect anyway.
 * - Batching is per *request*, not per user action. The media uploader posts one
 *   request per file, so a 30-file upload is 30 batches — the queue cannot
 *   collapse what it never sees together.
 * - Media purges cover the attachment's own file URL, not the sizes WordPress
 *   generates from it, so a re-edited or deleted thumbnail stays at the edge until
 *   it expires.
 * - {@see self::flush()} clears the whole queue after a successful send rather
 *   than the batch it sent, so a URL queued *during* the upstream call (a save
 *   overlapping the retry tick) is dropped unpurged.
 * - The flush is a blocking panel call (`ApiClient` 30s timeout) inside
 *   `shutdown` of the request that changed the content — a front-end write path
 *   through `save_post` (a form plugin creating a post) pays it too; only the
 *   visitor events above are deferred.
 * - A deferred purge waits for WP-Cron: with `DISABLE_WP_CRON` or
 *   `ALTERNATE_WP_CRON` nothing is spawned, and it leaves on the next cron run.
 * - A blog whose host the zone holds no record for is refused upstream (the panel
 *   validates every `content_type` against the zone's own A/AAAA/CNAME names), so its
 *   blog-wide purge is logged and dropped by {@see self::handle_failure()}. Nothing of
 *   that blog reaches the edge either, so there was nothing to invalidate — but the
 *   log line is the only trace, and it is the same one a real payload bug leaves.
 */
class CacheInvalidationService {

	/** Retry tick for a queue whose upstream purge failed. Booked only on failure. */
	public const RETRY_HOOK = DURABL_PREFIX . 'cache_purge_retry';

	/** One-off flush of a batch only visitor events queued, run from a request of its own. */
	public const DEFERRED_HOOK = DURABL_PREFIX . 'cache_purge_deferred';

	/**
	 * Pending purge queue: `array{scope: string, urls: string[], attempts: int}`,
	 * where `scope` is `''` for a URL batch and one of the two scope constants for a
	 * full purge. Autoload off — only touched around a content change.
	 */
	private const OPTION_QUEUE = DURABL_PREFIX . 'cache_purge_queue';

	/**
	 * A full purge covering one blog of a network: everything that blog serves, and
	 * nothing its neighbours do. Resolved to an address by {@see self::blog_target()},
	 * and equal to the whole zone on single-site.
	 */
	public const SCOPE_BLOG = 'blog';

	/**
	 * A full purge covering the zone. Only an event whose reach really is every blog
	 * may claim it — today that is a network-wide plugin activate/deactivate.
	 */
	public const SCOPE_NETWORK = 'network';

	/** Above this many queued URLs the batch collapses into one full purge. */
	public const MAX_URLS = 30;

	/** Term-archive cap per flush, so one heavily-tagged post cannot fill the batch alone. */
	private const MAX_TERM_URLS = 10;

	/** Upstream attempts (initial + retries) before a queue is dropped. */
	private const MAX_ATTEMPTS = 3;

	private const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	/** Serialises the upstream purge across the blogs of a network. */
	private const PURGE_LOCK_NAME = 'cache_purge_flush';

	/**
	 * Seconds a flush waits for that lock. Short because this runs on `shutdown` of the
	 * request that saved the content: a wait past this is better spent letting the retry
	 * tick carry the batch than holding a page render open.
	 */
	private const PURGE_LOCK_TIMEOUT_SECONDS = 5;

	/**
	 * The `content_type`s this service emits, all of them under `type=custom`: `url`
	 * for a content change, the other two for a blog-wide purge on a network
	 * ({@see self::blog_target()}).
	 */
	private const CONTENT_TYPE_URL      = 'url';
	private const CONTENT_TYPE_HOSTNAME = 'hostname';
	private const CONTENT_TYPE_PREFIX   = 'prefix';

	/** @var CachingService */
	private $caching;
	/** @var RemoteZoneService */
	private $zones;

	/** True once `shutdown` carries a flush, so repeated queueing hooks it once.
	 *
	 * @var bool */
	private $flush_hooked = false;

	/** True once anything but a visitor event queued in this request, so `shutdown` flushes in place.
	 *
	 * @var bool */
	private $flush_now = false;

	/** True while a visitor event queues, see {@see self::as_visitor_event()}.
	 *
	 * @var bool */
	private $visitor_event = false;

	public function __construct(
		CachingService $caching,
		RemoteZoneService $zones
	) {
		$this->caching = $caching;
		$this->zones   = $zones;
	}

	/**
	 * Whether automatic invalidation should run at all: a bound zone (so an edge cache
	 * exists) plus the caching feature. Local option reads only, so the caller can gate
	 * before resolving the service.
	 *
	 * Not gated on `OPTION_CACHE_ENABLED` — that toggles the static-asset rewrite
	 * ({@see \Durabl\Plugin\Tools\UrlRewriting\CacheUrlRewriter}), not edge page
	 * caching, and defaults to false, so gating on it shipped this off everywhere.
	 */
	public static function is_active(): bool {
		return FeaturesState::has_feature_current( FeaturesState::CACHING )
			&& AccessGate::domain_linked();
	}

	public function register(): void {
		// Content. Both post hooks can fire for one save; the queue dedupes.
		add_action( 'save_post', array( $this, 'on_save_post' ), 10, 2 );
		add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'on_before_delete_post' ), 10, 2 );

		// Media. `delete_attachment` fires before the row goes, so the URL is
		// still resolvable at queue time.
		add_action( 'add_attachment', array( $this, 'on_attachment_changed' ) );
		add_action( 'edit_attachment', array( $this, 'on_attachment_changed' ) );
		add_action( 'delete_attachment', array( $this, 'on_attachment_changed' ) );

		// Comments and WooCommerce stock. Neither reaches `save_post`: a comment status
		// change only rewrites the post's comment count, and a stock change writes the
		// product's meta directly. Both are visible on the page of the post itself.
		add_action( 'transition_comment_status', array( $this, 'on_transition_comment_status' ), 10, 3 );
		add_action( 'comment_post', array( $this, 'on_comment_post' ), 10, 2 );
		add_action( 'edit_comment', array( $this, 'on_edit_comment' ) );
		add_action( 'woocommerce_product_set_stock', array( $this, 'on_stock_changed' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'on_stock_changed' ) );
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'on_stock_status_changed' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( $this, 'on_stock_status_changed' ), 10, 3 );

		// Site-wide reach — no URL set to compute, so purge everything this blog
		// serves. All three are per-blog events: a theme, a menu and the Customizer
		// belong to the blog they were saved on.
		add_action( 'switch_theme', array( $this, 'queue_full_purge' ) );
		add_action( 'wp_update_nav_menu', array( $this, 'queue_full_purge' ) );
		add_action( 'customize_save_after', array( $this, 'queue_full_purge' ) );

		// The two events that can be either — WordPress says which in the second
		// argument, which is why these take two.
		add_action( 'activated_plugin', array( $this, 'on_plugin_activation_changed' ), 10, 2 );
		add_action( 'deactivated_plugin', array( $this, 'on_plugin_activation_changed' ), 10, 2 );

		add_action( self::RETRY_HOOK, array( $this, 'flush' ) );
		add_action( self::DEFERRED_HOOK, array( $this, 'flush' ) );
	}

	/**
	 * Content edited without a status change. Only a post that is publicly
	 * viewable right now can have a cached copy to invalidate; a transition
	 * *out* of public is handled by {@see self::on_transition_post_status()}.
	 *
	 * @param int           $post_id Unused — the post object carries everything needed.
	 * @param \WP_Post|null $post
	 */
	public function on_save_post( $post_id, $post = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( (bool) wp_is_post_revision( $post ) || (bool) wp_is_post_autosave( $post ) ) {
			return;
		}

		if ( ! Post::is_publicly_viewable( $post ) ) {
			return;
		}

		$this->queue_post( $post );
	}

	/**
	 * Publish, unpublish, trash, or restore. A transition between two
	 * non-viewable statuses (draft → pending) never changed what a visitor saw,
	 * so it has nothing to invalidate.
	 *
	 * @param mixed         $new_status
	 * @param mixed         $old_status
	 * @param \WP_Post|null $post
	 */
	public function on_transition_post_status( $new_status, $old_status = '', $post = null ): void {
		if ( ! $post instanceof \WP_Post || ! is_scalar( $new_status ) || ! is_scalar( $old_status ) ) {
			return;
		}

		$new_status = (string) $new_status;
		$old_status = (string) $old_status;
		if ( $new_status === $old_status ) {
			return;
		}

		if ( ! $this->is_viewable_status( $new_status ) && ! $this->is_viewable_status( $old_status ) ) {
			return;
		}

		$this->queue_post( $post );
	}

	/**
	 * Permanent deletion. Runs before the row is removed, so the permalink is
	 * still resolvable.
	 *
	 * Gated on status as well as type: this hook is also WordPress' daily auto-draft
	 * sweep, and an auto-draft has no `post_name` to build a URL from. `trash → delete`
	 * loses nothing — `publish → trash` already purged; what's left for this hook is a
	 * force-delete straight from `publish`, which never transitions.
	 *
	 * @param int           $post_id Read back when no post object comes with it.
	 * @param \WP_Post|null $post    Absent below WordPress 5.5, which passes the ID alone.
	 */
	public function on_before_delete_post( $post_id, $post = null ): void {
		// WordPress < 5.5 passes the ID alone; the row is still in the table here.
		if ( ! $post instanceof \WP_Post ) {
			$post = get_post( (int) $post_id );
		}

		if ( ! $post instanceof \WP_Post || (bool) wp_is_post_revision( $post ) ) {
			return;
		}

		if ( ! $this->is_viewable_status( $post->post_status ) ) {
			return;
		}

		$this->queue_post( $post );
	}

	/**
	 * Upload, edit, or delete of a media item: the file URL itself plus the post
	 * it hangs off, whose gallery/featured image may now render differently.
	 *
	 * @param int $attachment_id
	 */
	public function on_attachment_changed( $attachment_id ): void {
		$attachment = get_post( (int) $attachment_id );
		if ( ! $attachment instanceof \WP_Post ) {
			return;
		}

		$urls = array();
		$file = wp_get_attachment_url( $attachment->ID );
		if ( is_string( $file ) && '' !== $file ) {
			$urls[] = $file;
		}

		$parent = (int) $attachment->post_parent > 0 ? get_post( (int) $attachment->post_parent ) : null;
		if ( $parent instanceof \WP_Post && Post::is_publicly_viewable( $parent ) ) {
			$urls = array_merge( $urls, $this->urls_for_post( $parent ) );
		}

		$this->queue_urls( $urls );
	}

	/**
	 * A comment approved, or an approved one unapproved, spammed or trashed: the post
	 * now shows a different comment list. A transition that never touches `approved`
	 * (spam → trash) changed nothing a visitor saw.
	 *
	 * @param mixed $new_status
	 * @param mixed $old_status
	 * @param mixed $comment
	 */
	public function on_transition_comment_status( $new_status, $old_status = '', $comment = null ): void {
		if ( 'approved' !== $new_status && 'approved' !== $old_status ) {
			return;
		}

		$this->queue_comment_post( $comment );
	}

	/**
	 * A comment published straight away (a returning commenter, moderation off).
	 *
	 * @param int             $comment_id
	 * @param int|string|null $approved `1`, `0`, `'spam'` or `'trash'`.
	 */
	public function on_comment_post( $comment_id, $approved = null ): void {
		if ( ! is_scalar( $approved ) || '1' !== (string) $approved ) {
			return;
		}

		$comment = get_comment( (int) $comment_id );
		$this->as_visitor_event(
			function () use ( $comment ): void {
				$this->queue_comment_post( $comment );
			}
		);
	}

	/**
	 * An approved comment edited in place.
	 *
	 * @param int $comment_id
	 */
	public function on_edit_comment( $comment_id ): void {
		$comment = get_comment( (int) $comment_id );

		if ( $comment instanceof \WP_Comment && '1' === (string) $comment->comment_approved ) {
			$this->queue_comment_post( $comment );
		}
	}

	/**
	 * The quantity in stock changed (an order, a refund, an edit through the REST API):
	 * the product page shows it. A variation's page is its parent's.
	 *
	 * @param mixed $product A `WC_Product`.
	 */
	public function on_stock_changed( $product ): void {
		$post = $this->product_post( $product );

		if ( null !== $post ) {
			$this->as_visitor_event(
				function () use ( $post ): void {
					$this->queue_urls( array( $this->public_permalink( $post ) ) );
				}
			);
		}
	}

	/**
	 * A product came into or went out of stock: besides its own page, the listings
	 * that show a stock badge or hide what is out of stock.
	 *
	 * @param int   $product_id
	 * @param mixed $stock_status
	 * @param mixed $product A `WC_Product`; read back from the id when absent.
	 */
	public function on_stock_status_changed( $product_id, $stock_status = '', $product = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		$post = $this->product_post( null !== $product ? $product : (int) $product_id );

		if ( null !== $post ) {
			$this->as_visitor_event(
				function () use ( $post ): void {
					$this->queue_post( $post );
				}
			);
		}
	}

	/**
	 * Mark the pending batch as a full purge of everything **this blog** serves; any
	 * queued URLs become redundant. The handler for the per-blog site-wide events,
	 * and on single-site the only full purge there is.
	 */
	public function queue_full_purge(): void {
		$this->queue_scope( self::SCOPE_BLOG );
	}

	/**
	 * A plugin was activated or deactivated. WordPress passes its own network-wide
	 * flag as the second argument (`$network_wide` / `$network_deactivating`), and it
	 * is the whole reason these two hooks are not {@see self::queue_full_purge()}: a
	 * plugin switched on for the network changes every blog's output and earns the
	 * zone-wide purge, while one switched on for a single blog is that blog's own
	 * change — the flag is the only thing that can tell the two apart, and it is gone
	 * by `shutdown`.
	 *
	 * Both parameters are optional and untyped so the callback survives a caller that
	 * fires the hook with fewer arguments than core does.
	 *
	 * @param string $plugin       Unused — the batch records reach, not what caused it.
	 * @param bool   $network_wide Whether the change applies to the whole network.
	 */
	public function on_plugin_activation_changed( $plugin = '', $network_wide = false ): void {
		$this->queue_scope( (bool) $network_wide ? self::SCOPE_NETWORK : self::SCOPE_BLOG );
	}

	/**
	 * Collapse the pending batch into a full purge at the given reach.
	 *
	 * A reach already claimed is never narrowed: two events in one request purge at
	 * the wider of the two, since the batch that goes out has to cover both.
	 */
	private function queue_scope( string $scope ): void {
		$queue = $this->read_queue();

		$queue['scope']    = ( self::SCOPE_NETWORK === $scope || self::SCOPE_NETWORK === $queue['scope'] )
			? self::SCOPE_NETWORK
			: self::SCOPE_BLOG;
		$queue['urls']     = array();
		$queue['attempts'] = 0;

		$this->write_queue( $queue );
		$this->hook_flush();
	}

	/**
	 * Send the pending batch upstream as a single purge. Runs on `shutdown` (through
	 * {@see self::finish_request()}) and as the {@see self::RETRY_HOOK} and
	 * {@see self::DEFERRED_HOOK} handler. A successful (or undeliverable)
	 * batch clears the queue; an upstream failure re-queues for a bounded retry.
	 */
	public function flush(): void {
		$queue = $this->read_queue();
		if ( '' === $queue['scope'] && array() === $queue['urls'] ) {
			$this->clear_queue();
			return;
		}

		if ( null === $this->zones->zone_id() ) {
			// No bound zone means nothing is being cached — the batch can never
			// be delivered, so drop it rather than retry it forever.
			$this->clear_queue();
			return;
		}

		// One purge at a time per network. Every blog flushes its own queue on its own
		// `shutdown` and the URL sets are disjoint, but the zone they all address is a
		// single one — so a bulk edit touching several blogs at once would otherwise fan
		// out into concurrent purges of the same edge. This serialises them and **never
		// skips one**, which is why it is a plain {@see NamedLock} rather than the
		// {@see \Durabl\Plugin\Cron\NetworkJobGuard} run-once window the shared cron
		// jobs use: that guard drops a body inside its window by design, and a dropped
		// purge is a page left stale with nothing to say so.
		//
		// The answer is wrapped in an array so a refused lock (`null` from
		// `with_network()`) stays distinguishable from an upstream failure (`null` from
		// {@see CachingService::purge()}).
		$sent = NamedLock::with_network(
			self::PURGE_LOCK_NAME,
			self::PURGE_LOCK_TIMEOUT_SECONDS,
			function () use ( $queue ): array {
				return array( 'result' => $this->purge( $queue ) );
			}
		);

		if ( null === $sent ) {
			// Another blog is purging the zone right now. The batch is untouched and
			// nothing upstream failed, so this costs no attempt — leave it to the tick.
			$this->schedule_retry();
			return;
		}

		if ( is_array( $sent['result'] ) ) {
			$this->clear_queue();
			return;
		}

		$this->handle_failure( $queue, $sent['result'] );
	}

	/**
	 * Send one batch upstream, under the network lock {@see self::flush()} holds.
	 *
	 * The batch's own `scope` decides the shape: a URL list goes as it always did, a
	 * network-wide batch as `type=all`, and a blog-wide one as the narrowest address
	 * covering that blog — except on single-site, where the blog *is* the zone and
	 * `type=all` is both cheaper upstream and exactly equivalent.
	 *
	 * @param  array{scope: string, urls: string[], attempts: int} $queue
	 * @return array<string, mixed>|\WP_Error|null Whatever {@see CachingService::purge()} answers.
	 */
	private function purge( array $queue ) {
		if ( '' === $queue['scope'] ) {
			return $this->caching->purge( CachingService::PURGE_TYPE_CUSTOM, self::CONTENT_TYPE_URL, $queue['urls'] );
		}

		if ( ! is_multisite() || self::SCOPE_NETWORK === $queue['scope'] ) {
			return $this->caching->purge( CachingService::PURGE_TYPE_ALL, '', array() );
		}

		$target = self::blog_target();
		if ( null === $target ) {
			// A blog whose own home URL carries no host cannot be addressed, and the
			// only alternative — falling back to `type=all` — is the network-wide purge
			// a blog-wide batch exists to avoid. A `WP_Error` drops it with a log line,
			// the way any payload upstream would reject is dropped.
			return ApiError::unprocessable(
				'purge_blog_unresolved',
				__( 'This site has no resolvable host to purge.', 'durabl' )
			);
		}

		// The flush has no incoming request to be labelled by — it runs on `shutdown` or
		// from the retry tick — so it states the blog it acts for itself, and the panel
		// resolves that one host instead of widening the flush to the zone.
		return PanelScope::acting_as(
			Scope::SITE,
			function () use ( $target ) {
				return $this->caching->purge(
					CachingService::PURGE_TYPE_CUSTOM,
					$target['content_type'],
					array( $target['content'] )
				);
			}
		);
	}

	/**
	 * The narrowest address covering everything this blog serves: its hostname when
	 * the blog has one to itself, its path prefix under the network's shared host
	 * otherwise. `null` when the blog's own home URL carries no host at all.
	 *
	 * Read off `home_url()` rather than `get_site()` because what the edge cached is
	 * the URL a visitor asked for, and that one is filtered — per-site domain mapping
	 * and multilingual plugins rewrite it, and inside the blog's own request their
	 * filters are loaded. The *path* decides the shape rather than
	 * `is_subdomain_install()`: a mapped domain and a subdomain blog both serve from
	 * `/`, and the question is only whether anything else of the network lives under
	 * the same host.
	 *
	 * The prefix keeps its trailing slash — a bare `/s1` also matches a sibling blog
	 * at `/s1foo/`, which the edge's prefix glob would purge right along with it.
	 *
	 * **The main site of a subdirectory network is the one blog this cannot narrow:**
	 * its path *is* `/`, so its own everything is the whole shared hostname and the
	 * subdirectory blogs under it go with it. There is no "everything except `/s1/`"
	 * to send, and the alternative — leaving the main site's own pages stale — is
	 * worse than the collateral.
	 *
	 * @return array{content_type: string, content: string}|null
	 */
	private static function blog_target(): ?array {
		$home = home_url( '/' );
		$host = wp_parse_url( $home, PHP_URL_HOST );

		if ( ! is_string( $host ) || '' === $host ) {
			return null;
		}

		$path = wp_parse_url( $home, PHP_URL_PATH );
		$path = is_string( $path ) ? $path : '';

		if ( '' === $path || '/' === $path ) {
			return array(
				'content_type' => self::CONTENT_TYPE_HOSTNAME,
				'content'      => strtolower( $host ),
			);
		}

		return array(
			'content_type' => self::CONTENT_TYPE_PREFIX,
			'content'      => strtolower( $host ) . trailingslashit( $path ),
		);
	}

	/**
	 * A rejected batch (`WP_Error`) is our own payload bug — retrying sends the
	 * same thing, so log and drop. `null` is an upstream/transport failure
	 * (already logged by {@see CachingService}), which a retry can clear.
	 *
	 * @param array{scope: string, urls: string[], attempts: int} $queue
	 * @param \WP_Error|null                                      $result
	 */
	private function handle_failure( array $queue, $result ): void {
		$context = array(
			'purge_scope' => $queue['scope'],
			'urls'        => count( $queue['urls'] ),
		);

		if ( is_wp_error( $result ) ) {
			$context['code'] = $result->get_error_code();
			Logger::log_error( 'CacheInvalidation: purge rejected, dropping batch.', $context );
			$this->clear_queue();
			return;
		}

		++$queue['attempts'];
		if ( $queue['attempts'] >= self::MAX_ATTEMPTS ) {
			$context['attempts'] = $queue['attempts'];
			Logger::log_warning( 'CacheInvalidation: giving up on purge after repeated upstream failures.', $context );
			$this->clear_queue();
			return;
		}

		$this->write_queue( $queue );
		$this->schedule_retry();
	}

	/** Book the retry tick unless one is already queued for this blog. */
	private function schedule_retry(): void {
		if ( ! (bool) wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_schedule_single_event( time() + self::RETRY_DELAY, self::RETRY_HOOK );
		}
	}

	/**
	 * The page of the post a comment belongs to, when it is public.
	 *
	 * @param mixed $comment
	 */
	private function queue_comment_post( $comment ): void {
		if ( ! $comment instanceof \WP_Comment ) {
			return;
		}

		$post = get_post( (int) $comment->comment_post_ID );
		if ( $post instanceof \WP_Post && Post::is_publicly_viewable( $post ) ) {
			$this->queue_urls( array( $this->public_permalink( $post ) ) );
		}
	}

	/**
	 * The public post behind a WooCommerce product or product id — a variation's
	 * parent — or null.
	 *
	 * @param mixed $product A `WC_Product` or a post id.
	 */
	private function product_post( $product ): ?\WP_Post {
		$id = 0;
		if ( is_object( $product ) && method_exists( $product, 'get_id' ) ) {
			$parent = method_exists( $product, 'get_parent_id' ) ? (int) $product->get_parent_id() : 0;
			$id     = $parent > 0 ? $parent : (int) $product->get_id();
		} elseif ( is_int( $product ) ) {
			$post = get_post( $product );
			$id   = $post instanceof \WP_Post && (int) $post->post_parent > 0 && 'product_variation' === $post->post_type
				? (int) $post->post_parent
				: $product;
		}

		$post = $id > 0 ? get_post( $id ) : null;

		return $post instanceof \WP_Post && Post::is_publicly_viewable( $post ) ? $post : null;
	}

	/** Every URL a change to this post can stale, when the post type is public. */
	private function queue_post( \WP_Post $post ): void {
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}

		$this->queue_urls( $this->urls_for_post( $post ) );
	}

	/**
	 * The post's own URL plus the listings that embed it: front page, blog page,
	 * post-type archive, main feed, and its term archives. A link WordPress
	 * could not build is `false`; {@see self::queue_urls()} drops it.
	 *
	 * @return array<int, string|false>
	 */
	private function urls_for_post( \WP_Post $post ): array {
		$urls = array(
			$this->public_permalink( $post ),
			home_url( '/' ),
			get_feed_link(),
		);

		$posts_page = (int) get_option( 'page_for_posts' );
		if ( 'page' === get_option( 'show_on_front' ) && $posts_page > 0 && $posts_page !== (int) $post->ID ) {
			$urls[] = get_permalink( $posts_page );
		}

		$urls[] = get_post_type_archive_link( $post->post_type );

		return array_merge( $urls, $this->term_urls( $post ) );
	}

	/**
	 * Term-archive URLs for the post's public taxonomies, capped at
	 * {@see self::MAX_TERM_URLS}.
	 *
	 * @return string[]
	 */
	private function term_urls( \WP_Post $post ): array {
		$urls = array();

		foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
			if ( empty( $taxonomy->public ) ) {
				continue;
			}

			$terms = get_the_terms( $post, $taxonomy->name );
			if ( ! is_array( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( count( $urls ) >= self::MAX_TERM_URLS ) {
					return $urls;
				}

				$link = get_term_link( $term );
				if ( is_string( $link ) ) {
					$urls[] = $link;
				}
			}
		}

		return $urls;
	}

	/**
	 * The permalink as a visitor saw it. `get_permalink()` returns the ugly
	 * `?p=ID` form for a draft or trashed post, which is never what the edge
	 * cached — so resolve against a publish-status copy with the `__trashed`
	 * slug suffix (added by `wp_trash_post()`) stripped back off.
	 */
	private function public_permalink( \WP_Post $post ): string {
		$snapshot              = clone $post;
		$snapshot->post_status = 'publish';
		$snapshot->post_name   = (string) preg_replace( '/__trashed$/', '', (string) $snapshot->post_name );

		$link = get_permalink( $snapshot );

		return is_string( $link ) ? $link : '';
	}

	/**
	 * Whether a status name renders something a visitor (and therefore the edge)
	 * could have cached.
	 */
	private function is_viewable_status( string $status ): bool {
		$object = get_post_status_object( $status );

		return null !== $object && Post::is_status_viewable( $object );
	}

	/**
	 * Merge URLs into the pending batch, deduped. Collapses to a full purge once
	 * the list outgrows {@see self::MAX_URLS}.
	 *
	 * @param array<int, mixed> $urls
	 */
	private function queue_urls( array $urls ): void {
		$urls = array_filter(
			array_map( 'strval', array_filter( $urls, 'is_string' ) ),
			static function ( string $url ): bool {
				return '' !== $url;
			}
		);

		if ( array() === $urls ) {
			return;
		}

		$queue = $this->read_queue();
		if ( '' !== $queue['scope'] ) {
			// Already collapsed — URLs add nothing, but the change still renews the
			// attempt budget (see below).
			if ( 0 !== $queue['attempts'] ) {
				$queue['attempts'] = 0;
				$this->write_queue( $queue );
			}

			$this->hook_flush();
			return;
		}

		$queue['urls'] = $this->dedupe( array_merge( $queue['urls'], $urls ) );
		if ( count( $queue['urls'] ) > self::MAX_URLS ) {
			// Blog-wide, never zone-wide: every URL in the batch came from content
			// saved on this blog, however many of them there are.
			$queue['scope'] = self::SCOPE_BLOG;
			$queue['urls']  = array();
		}

		// New content is a new batch, so it gets a fresh budget: MAX_ATTEMPTS bounds
		// one batch, but the queue outlives it, and a change inheriting `attempts = 2`
		// would be dropped on its own first attempt.
		$queue['attempts'] = 0;

		$this->write_queue( $queue );
		$this->hook_flush();
	}

	/**
	 * Drop repeats, matching on the slash-insensitive form: on a site that shows
	 * posts on the front page `get_post_type_archive_link( 'post' )` resolves to
	 * the home URL *without* the trailing slash `home_url( '/' )` carries, and the
	 * two would otherwise both be sent (and both count toward
	 * {@see self::MAX_URLS}). The first spelling wins, so the canonical form the
	 * generator emitted first is the one purged.
	 *
	 * @param string[] $urls
	 * @return string[]
	 */
	private function dedupe( array $urls ): array {
		$seen = array();

		foreach ( $urls as $url ) {
			$key = untrailingslashit( $url );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = $url;
			}
		}

		return array_values( $seen );
	}

	private function hook_flush(): void {
		if ( ! $this->visitor_event ) {
			$this->flush_now = true;
		}

		if ( $this->flush_hooked ) {
			return;
		}

		$this->flush_hooked = true;
		add_action( 'shutdown', array( $this, 'finish_request' ), 100 );
	}

	/**
	 * Queue from an event a visitor's own request raises (a comment, an order), whose
	 * request must not wait for the panel — see the class docblock.
	 *
	 * @param callable(): void $queue
	 */
	private function as_visitor_event( callable $queue ): void {
		$this->visitor_event = true;

		try {
			$queue();
		} finally {
			$this->visitor_event = false;
		}
	}

	/**
	 * `shutdown`: flush in place, unless only visitor events queued in this request —
	 * then hand the batch to {@see self::DEFERRED_HOOK} and spawn WP-Cron without
	 * blocking. A request already running from cron or WP-CLI has nobody waiting.
	 */
	public function finish_request(): void {
		if ( $this->flush_now || Cron::doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			$this->flush();
			return;
		}

		if ( ! (bool) wp_next_scheduled( self::DEFERRED_HOOK ) ) {
			wp_schedule_single_event( time(), self::DEFERRED_HOOK );
		}

		// `_wp_cron()` stands down under `DISABLE_WP_CRON`; the alternate mode runs the
		// jobs inline in this request, which is the wait this exists to avoid.
		if ( ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			Cron::spawn_due_events();
		}
	}

	/**
	 * The pending batch, normalised so a hand-edited or truncated option can never
	 * reach the purge call as anything but strings.
	 *
	 * @return array{scope: string, urls: string[], attempts: int}
	 */
	private function read_queue(): array {
		$stored = get_option( self::OPTION_QUEUE, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$urls = isset( $stored['urls'] ) && is_array( $stored['urls'] ) ? $stored['urls'] : array();

		return array(
			'scope'    => self::stored_scope( $stored ),
			'urls'     => array_values(
				array_filter(
					array_map( 'strval', array_filter( $urls, 'is_string' ) ),
					static function ( string $value ): bool {
						return '' !== $value && '0' !== $value;
					}
				)
			),
			'attempts' => isset( $stored['attempts'] ) ? (int) $stored['attempts'] : 0,
		);
	}

	/**
	 * The reach a stored batch claims: one of the two scope constants, or `''` for a
	 * URL batch.
	 *
	 * Two shapes read as {@see self::SCOPE_BLOG} rather than as the zone: the
	 * `all => true` a build before this scope existed wrote (an update must not turn
	 * one pending subsite batch into a network-wide flush), and a value we do not
	 * recognise, which is a hand-edited or truncated option and gets the narrower of
	 * the two readings for the same reason.
	 *
	 * @param array<string, mixed> $stored
	 */
	private static function stored_scope( array $stored ): string {
		$scope = isset( $stored['scope'] ) && is_string( $stored['scope'] ) ? $stored['scope'] : '';

		if ( self::SCOPE_NETWORK === $scope || self::SCOPE_BLOG === $scope ) {
			return $scope;
		}

		return ( '' !== $scope || ! empty( $stored['all'] ) ) ? self::SCOPE_BLOG : '';
	}

	/**
	 * Persist the pending batch. Autoload off — it only exists between a content
	 * change and the flush at the end of that request.
	 *
	 * @param array{scope: string, urls: string[], attempts: int} $queue
	 */
	private function write_queue( array $queue ): void {
		update_option( self::OPTION_QUEUE, $queue, false );
	}

	private function clear_queue(): void {
		delete_option( self::OPTION_QUEUE );

		if ( (bool) wp_next_scheduled( self::RETRY_HOOK ) ) {
			wp_clear_scheduled_hook( self::RETRY_HOOK );
		}
	}
}
