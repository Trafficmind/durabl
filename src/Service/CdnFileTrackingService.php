<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Repository\CdnFilesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Backward-compatible facade for local CDN file tracking.
 *
 * Tracks static files in the CDN target directories —
 * the whole `wp-content` tree (themes, plugins, uploads, mu-plugins, …) plus
 * `wp-includes`. The set is kept aligned with what
 * {@see \Durabl\Plugin\Tools\UrlRewriting\AbstractUrlRewriter} can rewrite to the CDN:
 * a file is only worth uploading if its URL is ever pointed at the CDN host, and
 * (under the push/SFTP delivery model) a rewritten URL whose file was never
 * uploaded 404s — so the two sets must match.
 *
 * The single source of truth for CDN sync state lives in the
 * `durabl_cdn_files` table ({@see CdnFilesRepository}). This service keeps
 * its existing public API while delegating filesystem inventory to
 * {@see CdnFileInventoryService} and background orchestration to
 * {@see CdnBackgroundScanService}. The table is kept in step with disk three ways:
 *   - {@see self::start_scan()} — the button-triggered full reconcile. It runs in
 *     WP-Cron steps (enumerate → hash → reconcile) so a large media library never
 *     blows the request's `max_execution_time`; progress is polled via
 *     {@see self::scan_status()}.
 *   - {@see self::scan()} — the same reconcile done synchronously in one pass,
 *     for programmatic/test callers; the background path shares its file walk.
 *   - real-time hooks ({@see self::register_hooks()}) — media add/update/delete update
 *     the affected rows immediately, and an install or update landing
 *     ({@see self::handle_upgrade_complete()}) invalidates the subtree it replaced.
 *     Between them they cover both ways a file changes under a live site.
 */
class CdnFileTrackingService {

	/** @var CdnFilesRepository */
	private $repository;
	/** @var CdnSettingsService */
	private $settings;
	/** @var CdnFileInventoryService */
	private $inventory;
	/** @var CdnBackgroundScanService */
	private $background_scan;

	/**
	 * Wire the table gateway and (in production) the Settings-tab file-type and folder
	 * scope. Everything past `$repository` is nullable only so existing direct
	 * constructor calls keep working; the container injects all of it.
	 *
	 * @param CdnFilesRepository            $repository      The CDN files table gateway.
	 * @param CdnSettingsService|null       $settings        Also the delivery flag
	 *                                                       {@see self::handle_upgrade_complete()} gates on.
	 * @param CdnAssetPolicyService|null    $asset_policy    Shared CDN path policy.
	 * @param CdnFileInventoryService|null  $inventory       Shared filesystem inventory.
	 * @param CdnBackgroundScanService|null $background_scan Background scan coordinator.
	 */
	public function __construct(
		CdnFilesRepository $repository,
		?CdnSettingsService $settings = null,
		?CdnAssetPolicyService $asset_policy = null,
		?CdnFileInventoryService $inventory = null,
		?CdnBackgroundScanService $background_scan = null
	) {
		$this->repository      = $repository;
		$this->settings        = $settings ?? new CdnSettingsService( $repository );
		$asset_policy          = $asset_policy ?? new CdnAssetPolicyService( $settings );
		$this->inventory       = $inventory ?? new CdnFileInventoryService( $repository, $asset_policy );
		$this->background_scan = $background_scan ?? new CdnBackgroundScanService( $repository, $this->inventory );
	}

	/**
	 * Register the real-time media hooks. Called once from {@see \Durabl\Plugin\Plugin}.
	 */
	public function register_hooks(): void {
		add_action( 'add_attachment', array( $this, 'handle_attachment_saved' ) );
		add_action( 'edit_attachment', array( $this, 'handle_attachment_saved' ) );
		add_action( 'delete_attachment', array( $this, 'handle_attachment_deleted' ) );
		// Fires when the generated sizes (thumbnails) are (re)written — picks up
		// the derivative files alongside the original.
		add_filter( 'wp_update_attachment_metadata', array( $this, 'handle_attachment_metadata' ), 10, 2 );
		// The other way files change under a live site: a plugin, theme or core update
		// replaces assets the media hooks never see. See handle_upgrade_complete().
		add_action( 'upgrader_process_complete', array( $this, 'handle_upgrade_complete' ), 10, 2 );
	}

	/**
	 * Full reconcile walk of every target directory. Upserts each current file
	 * and, once **every** directory has been walked in full, marks anything
	 * missing as deleted/pruned.
	 *
	 * Deletion reconciliation runs only when the walk was complete: if any target
	 * dir could not be fully read (missing, or a permission error mid-walk),
	 * pruning is skipped so a transient read failure never flips live files to
	 * `deleted` (which would tell the CDN to remove real files). Callers see this
	 * via the `complete` flag.
	 *
	 * @return array{scanned:int,complete:bool,counts:array<string,int>}
	 */
	public function scan(): array {
		$result = $this->inventory->scan();

		return array(
			'scanned'  => $result['scanned'],
			'complete' => $result['complete'],
			'counts'   => $this->repository->count_by_status(),
		);
	}

	// ── Background scan (WP-Cron stepped) ─────────────────────────────────────
	//
	// A full scan of a large media library would blow `max_execution_time` inside the
	// REST request, so it runs in resumable cron steps. The phases and their invariants
	// live in {@see CdnBackgroundScanService}; the states and hooks below are re-exported
	// for callers of this facade, and progress is polled via {@see self::scan_status()}.

	public const SCAN_STATE_IDLE     = CdnBackgroundScanService::SCAN_STATE_IDLE;
	public const SCAN_STATE_RUNNING  = CdnBackgroundScanService::SCAN_STATE_RUNNING;
	public const SCAN_STATE_COMPLETE = CdnBackgroundScanService::SCAN_STATE_COMPLETE;
	/** Drained, but a dir could not be read — deletions were not reconciled. */
	public const SCAN_STATE_PARTIAL = CdnBackgroundScanService::SCAN_STATE_PARTIAL;
	public const SCAN_STATE_ERROR   = CdnBackgroundScanService::SCAN_STATE_ERROR;

	/**
	 * Fires once a background scan drains (complete or completed-with-errors),
	 * after the status/checkpoint are finalised. Lets a decoupled listener chain
	 * work off a finished scan — {@see \Durabl\Plugin\Cron\CdnAutoSync} arms
	 * the CDN push here when it was the scan's trigger. Not fired on a failed scan.
	 */
	public const SCAN_COMPLETE_HOOK = CdnBackgroundScanService::SCAN_COMPLETE_HOOK;

	/**
	 * Fires when a background scan aborts with an error, after the status/checkpoint are
	 * finalised. The complement of {@see self::SCAN_COMPLETE_HOOK}, which a failed scan
	 * never reaches: a listener that armed work off a scan
	 * ({@see \Durabl\Plugin\Cron\CdnAutoSync}) hooks this to unwind it, or the push
	 * it armed would leak onto the next unrelated scan.
	 */
	public const SCAN_FAILED_HOOK = CdnBackgroundScanService::SCAN_FAILED_HOOK;

	/**
	 * Fires when something outside this service's bookkeeping changed files on disk and
	 * rows were invalidated for it — today, an install/update landing
	 * ({@see self::handle_upgrade_complete()}).
	 *
	 * The invalidation is already persisted by the time this fires, so the public side is
	 * correct with or without a listener; the hook only brings the *push* forward instead
	 * of waiting out the auto-sync interval ({@see \Durabl\Plugin\Cron\CdnAutoSync::arm_now()},
	 * wired in {@see \Durabl\Plugin\Plugin}). Decoupled because `CdnAutoSync` is built
	 * *on* this service and so cannot be a dependency of it.
	 */
	public const FILES_INVALIDATED_HOOK = DURABL_PREFIX . 'cdn_files_invalidated';

	/**
	 * Arm a background scan (the "Scan files" button). Idempotent while one is
	 * running (returns the live status without re-arming).
	 *
	 * @return array<string,mixed> the current status
	 */
	public function start_scan(): array {
		return $this->background_scan->start_scan();
	}

	/**
	 * Current scan progress for the CDN screen (idle when none has run).
	 *
	 * @return array<string,mixed>
	 */
	public function scan_status(): array {
		return $this->background_scan->scan_status();
	}

	/**
	 * One background step (WP-Cron handler): run the current phase, or bail if no
	 * scan is armed / it finished between steps.
	 */
	public function run_scan_step(): void {
		$this->background_scan->run_scan_step();
	}

	/**
	 * Delegate the WP-Cron watchdog while preserving the registered facade callback.
	 */
	public function handle_watchdog(): void {
		$this->background_scan->handle_watchdog();
	}

	/**
	 * Keep a scan in progress moving: re-send a lost step, abandon a stalled run
	 * ({@see CdnBackgroundScanService::supervise()}).
	 */
	public function supervise_scan(): void {
		$this->background_scan->supervise();
	}

	/**
	 * The Settings-tab file-type category keys from {@see CdnAssetPolicyService},
	 * exposed so the REST layer can enum the `type` filter without duplicating the
	 * list — the single source of the category vocabulary.
	 *
	 * @return string[]
	 */
	public static function file_type_keys(): array {
		return CdnAssetPolicyService::file_type_keys();
	}

	/**
	 * A page of tracked files for the Control-tab table. Clamps pagination to safe
	 * bounds, resolves the `type` category to its concrete extensions, and
	 * delegates filtering/search/sort/whitelisting to the repository.
	 *
	 * @param array{page?:int,per_page?:int,status?:string,source?:string,type?:string,search?:string,order_by?:string,order?:string} $params
	 * @return array{items:array<int,array<string,mixed>>,total:int,page:int,per_page:int,by_source:array<int,array{source:string,files:int,bytes:int}>}
	 */
	public function files_page( array $params ): array {
		$page     = max( 1, (int) ( $params['page'] ?? 1 ) );
		$per_page = min( 100, max( 1, (int) ( $params['per_page'] ?? 25 ) ) );

		// Map the file-type category (css/js/fonts/images/documents) to the
		// extensions the repository filters `rel_path` by; an empty/unknown type
		// yields no extensions (no narrowing).
		$type       = (string) ( $params['type'] ?? '' );
		$extensions = '' === $type
			? array()
			: array_keys( self::extensions_for_types( array( $type => true ) ) );

		$result = $this->repository->paginate(
			array(
				'page'       => $page,
				'per_page'   => $per_page,
				'status'     => (string) ( $params['status'] ?? '' ),
				'source'     => (string) ( $params['source'] ?? '' ),
				'extensions' => $extensions,
				'search'     => (string) ( $params['search'] ?? '' ),
				'order_by'   => (string) ( $params['order_by'] ?? '' ),
				'order'      => (string) ( $params['order'] ?? 'asc' ),
			)
		);

		return array(
			'items'     => $result['items'],
			'total'     => $result['total'],
			'page'      => $page,
			'per_page'  => $per_page,
			'by_source' => $result['by_source'],
		);
	}

	/**
	 * Aggregate file-state summary for the Control-tab header cards (counts +
	 * total bytes). Background scan/sync progress is polled separately via
	 * {@see self::scan_status()} / {@see CdnSyncService::status()}; the `state`
	 * here is a legacy always-`idle` field kept for the wire contract.
	 *
	 * Network-wide, like every figure on this screen: there is one CDN storage for the
	 * installation, the screen that shows it is the network admin's
	 * ({@see \Durabl\Plugin\Admin\Admin::pages()} declares CDN `NETWORK`), and its
	 * only reader therefore administers all of it.
	 *
	 * `total_files` ("Tracked") excludes `deleted` rows: those files are already gone from
	 * the site and are reported separately, so Tracked plus Deleted never double counts.
	 * `failed` is read explicitly from its own bucket.
	 *
	 * `uploaded` counts the files on the storage that the edge has not confirmed yet
	 * ({@see CdnEdgeConfirmation}); they are served from the origin until it does.
	 *
	 * `origin` counts the scripts kept on the origin on purpose ({@see CdnFile::STATUS_ORIGIN}).
	 * They are tracked files, so `total_files` includes them.
	 *
	 * @return array{state:string,total_files:int,pending:int,uploaded:int,synced:int,modified:int,failed:int,deleted:int,origin:int,total_bytes:int}
	 */
	public function summary(): array {
		$counts = $this->repository->count_by_status();
		$failed = $counts[ CdnFile::STATUS_FAILED ];

		return array(
			'state'       => 'idle',
			'total_files' => array_sum( $counts ) - $counts[ CdnFile::STATUS_DELETED ],
			'pending'     => $counts[ CdnFile::STATUS_PENDING ],
			'uploaded'    => $counts[ CdnFile::STATUS_UPLOADED ],
			'synced'      => $counts[ CdnFile::STATUS_SYNCED ],
			'modified'    => $counts[ CdnFile::STATUS_MODIFIED ],
			'failed'      => $failed,
			'deleted'     => $counts[ CdnFile::STATUS_DELETED ],
			'origin'      => $counts[ CdnFile::STATUS_ORIGIN ],
			'total_bytes' => $this->repository->total_bytes(),
		);
	}

	/**
	 * Real-time: an attachment was added or edited — (re)track its files.
	 */
	public function handle_attachment_saved( int $post_id ): void {
		foreach ( $this->attachment_files( $post_id ) as $abs ) {
			$row = $this->inventory->build_row( $abs );
			if ( null !== $row ) {
				$this->repository->upsert_one( $row );
			}
		}
	}

	/**
	 * Real-time: an attachment is being deleted — mark its files removed. Runs on
	 * `delete_attachment`, which fires before the files leave disk, so the paths
	 * are still resolvable.
	 */
	public function handle_attachment_deleted( int $post_id ): void {
		$rel_paths = array();
		foreach ( $this->attachment_files( $post_id ) as $abs ) {
			if ( $this->inventory->is_configured_static_path( $abs ) ) {
				$rel_paths[] = $this->inventory->to_rel( $abs );
			}
		}

		if ( ! empty( $rel_paths ) ) {
			$this->repository->mark_deleted_by_rel_paths( $rel_paths );
		}
	}

	/**
	 * Filter bridge for `wp_update_attachment_metadata`: track the file set, then
	 * return the metadata unchanged.
	 *
	 * @param mixed $data          Attachment metadata (passed through untouched).
	 * @param int   $attachment_id
	 * @return mixed
	 */
	public function handle_attachment_metadata( $data, $attachment_id = 0 ) {
		if ( ! is_numeric( $attachment_id ) ) {
			return $data;
		}

		$this->handle_attachment_saved( (int) $attachment_id );
		return $data;
	}

	/**
	 * Real-time: WordPress finished installing or updating something
	 * (`upgrader_process_complete`) — the other way files change under a live site.
	 *
	 * A plugin, theme or core update rewrites `.css`/`.js` wholesale while the media hooks
	 * see nothing, so those rows kept saying `synced` with the previous hash and the
	 * rewriter kept pointing public URLs at the CDN copy of the *old* file — until the
	 * next scan, i.e. never with auto-sync off. Marking the touched subtree `modified` is
	 * one cheap `UPDATE` and makes the public behaviour correct on the next request;
	 * getting the new bytes up there is the scan/push's half, brought forward via
	 * {@see self::FILES_INVALIDATED_HOOK}. Nothing is re-uploaded needlessly — a file the
	 * update did not change returns to `synced` when the scan re-hashes it
	 * ({@see CdnFilesRepository::upsert_batch()}).
	 *
	 * Hashing the subtree inline is not an option: this runs inside the update request,
	 * and a bulk update of a dozen plugins would add thousands of `md5_file()` calls to a
	 * screen already close to its time limit.
	 *
	 * **None of it applies while CDN delivery is off**, hence the first check: nothing
	 * points a public URL at the CDN then. Such a site pays one autoloaded option read per
	 * update and nothing else. Delivery is the right line rather than link replacement —
	 * replacement can be switched on at any moment without a scan in between (its gate
	 * only asks for *some* synced file), so rows have to be true before then.
	 *
	 * @param mixed $upgrader   The `WP_Upgrader` instance (unused).
	 * @param mixed $hook_extra `{action, type, plugin(s)|theme(s)}` — see {@see self::upgraded_prefixes()}.
	 */
	public function handle_upgrade_complete( $upgrader = null, $hook_extra = null ): void {
		unset( $upgrader );

		if ( ! $this->settings->is_enabled() ) {
			return;
		}

		$prefixes = $this->upgraded_prefixes( is_array( $hook_extra ) ? $hook_extra : array() );
		if ( empty( $prefixes ) ) {
			return;
		}

		$this->repository->mark_synced_as_modified_under( $prefixes );

		do_action( self::FILES_INVALIDATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * The ABSPATH-relative directories an upgrader event touched, or an empty list when it
	 * names nothing this table tracks.
	 *
	 * The payload shape is core's: a bulk run passes `plugins`/`themes` (WordPress' own
	 * auto-updates go through it), a single run passes `plugin`/`theme`, a core update
	 * passes only `type => 'core'`. **A fresh install names nothing** —
	 * `Plugin_Upgrader::install()` fires with just `type`/`action` — which is the right
	 * outcome anyway: a new component has no `synced` rows to invalidate.
	 *
	 * Only roots this table holds are resolved. `core` maps to `wp-includes` alone
	 * (`wp-admin` and the root files are not tracked, {@see CdnAssetPolicyService}); a
	 * translation update names `wp-content/languages`, which holds no static-asset
	 * extension; a single-file plugin has no directory and therefore no assets.
	 *
	 * @param array<string,mixed> $hook_extra
	 * @return string[]
	 */
	private function upgraded_prefixes( array $hook_extra ): array {
		$type  = (string) ( $hook_extra['type'] ?? '' );
		$roots = array();

		if ( 'core' === $type ) {
			$roots[] = ABSPATH . WPINC;
		}

		if ( 'plugin' === $type ) {
			foreach ( self::upgraded_slugs( $hook_extra, 'plugins', 'plugin' ) as $plugin_file ) {
				$slug = dirname( $plugin_file );
				// '.' is a single-file plugin: no directory, so no tracked assets.
				if ( '.' !== $slug && '' !== $slug ) {
					$roots[] = WP_PLUGIN_DIR . '/' . $slug;
				}
			}
		}

		if ( 'theme' === $type ) {
			foreach ( self::upgraded_slugs( $hook_extra, 'themes', 'theme' ) as $stylesheet ) {
				// Resolved per theme: a multi-root install does not keep them together.
				$roots[] = get_theme_root( $stylesheet ) . '/' . $stylesheet;
			}
		}

		$prefixes = array();
		foreach ( $roots as $root ) {
			$prefixes[] = $this->inventory->to_rel( wp_normalize_path( $root ) );
		}

		return array_values(
			array_unique(
				array_filter(
					$prefixes,
					static function ( string $value ): bool {
						return '' !== $value && '0' !== $value;
					}
				)
			)
		);
	}

	/**
	 * The identifiers in an upgrader payload, from the bulk key or the single one.
	 *
	 * @param array<string,mixed> $hook_extra
	 * @return string[]
	 */
	private static function upgraded_slugs( array $hook_extra, string $bulk_key, string $single_key ): array {
		$values = $hook_extra[ $bulk_key ] ?? ( $hook_extra[ $single_key ] ?? array() );

		$slugs = array();
		foreach ( is_array( $values ) ? $values : array( $values ) as $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$slugs[] = $value;
			}
		}

		return $slugs;
	}

	/**
	 * Compatibility wrapper for the CDN asset path policy.
	 *
	 * Keep this public static entry point for existing callers; new instance code
	 * should depend on {@see CdnAssetPolicyService} directly so its path caches are reused.
	 *
	 * @param array<string,bool>|null $allowed_ext
	 * @param array<string,bool>|null $allowed_sources
	 */
	public static function is_cdn_asset( string $abs, ?array $allowed_ext = null, ?array $allowed_sources = null ): bool {
		return ( new CdnAssetPolicyService() )->is_cdn_asset( $abs, $allowed_ext, $allowed_sources );
	}

	/**
	 * The subset of CDN sources enabled by the given Settings-tab folder
	 * scope ({@see CdnSettingsService::folder_scope()}) — a source => true lookup.
	 * Every source rides on its folder_scope flag, `content` — the rest of
	 * wp-content outside the other roots — included; a disabled or absent flag
	 * drops its source. This is the one place the folder scope
	 * is turned into a source allowlist, so the scan and the rewriter narrow through
	 * the identical set.
	 *
	 * @param array<string,bool> $folder_scope Folder root => enabled flag.
	 * @return array<string,bool>
	 */
	public static function sources_for_scope( array $folder_scope ): array {
		return CdnAssetPolicyService::sources_for_scope( $folder_scope );
	}

	/**
	 * The subset of CDN extensions enabled by the given Settings-tab
	 * file-type categories ({@see CdnSettingsService::file_types()}) — an
	 * extension => true lookup. Disabled categories drop their extensions;
	 * unknown keys are ignored; an all-off (or empty) selection yields an empty
	 * set, meaning nothing is eligible. This is the one place the category scope
	 * is turned into concrete extensions, so the scan and the rewriter narrow
	 * through the identical set.
	 *
	 * @param array<string,bool> $file_types Category => enabled flag.
	 * @return array<string,bool>
	 */
	public static function extensions_for_types( array $file_types ): array {
		return CdnAssetPolicyService::extensions_for_types( $file_types );
	}

	/**
	 * Whether `$path`'s extension is a tracked static-asset type. With `$allowed`
	 * omitted it tests the full policy allowlist; pass a narrowed
	 * set ({@see self::extensions_for_types()}) to also honour the Settings-tab
	 * file-type scope.
	 *
	 * @param array<string,bool>|null $allowed Extension => true lookup, or null for the full set.
	 */
	public static function has_static_extension( string $path, ?array $allowed = null ): bool {
		return CdnAssetPolicyService::has_static_extension( $path, $allowed );
	}

	/**
	 * The `source` category a path classifies as (`CdnFile::SOURCE_*`) —
	 * retained as a public static compatibility wrapper around the policy.
	 */
	public static function source_of( string $abs ): string {
		return ( new CdnAssetPolicyService() )->source_of( $abs );
	}

	/**
	 * Absolute path of every file that makes up an attachment: the original plus
	 * every generated size, all in the original's directory.
	 *
	 * @return string[]
	 */
	private function attachment_files( int $post_id ): array {
		$original = get_attached_file( $post_id );
		if ( empty( $original ) ) {
			return array();
		}

		$original = wp_normalize_path( $original );
		$files    = array( $original );
		$dir      = dirname( $original );
		$meta     = wp_get_attachment_metadata( $post_id );

		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			foreach ( $meta['sizes'] as $size ) {
				if ( ! empty( $size['file'] ) ) {
					$files[] = $dir . '/' . wp_normalize_path( (string) $size['file'] );
				}
			}
		}

		return array_values( array_unique( $files ) );
	}
}
