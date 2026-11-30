<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\VisitorLockout\PageCachePurger;

defined( 'ABSPATH' ) || exit;

/**
 * Local persistence for the CDN Control toggles and the CDN → Settings tab.
 *
 * Unlike {@see CdnService} (a thin platform proxy for statistics), these
 * flags are stored locally as WP options because they drive on-site behaviour:
 * whether CDN delivery is on, whether media URLs are rewritten to the CDN host
 * ({@see self::OPTION_ENABLED} / {@see self::OPTION_REPLACE_LINKS}), and the
 * Settings-tab configuration blob ({@see self::OPTION_CONFIG}: auto-sync cadence,
 * file-type / folder scope, and the "replace links in admin" toggle).
 *
 * **Every key here is network-scoped** ({@see NetworkOptions}) — one storage per
 * installation, one scan filling it, one screen managing it. Same shape as
 * {@see DomainSettingsService::OPTION_CACHE_ENABLED} next door.
 */
class CdnSettingsService {

	/**
	 * Whether the installation delivers assets from the CDN, and whether it rewrites
	 * asset URLs to the CDN host.
	 *
	 * **Network-scoped** ({@see NetworkOptions}), like everything else about this
	 * feature: one storage per installation, filled by one scan and one push, managed
	 * from one screen in the network admin ({@see \Durabl\Plugin\Admin\Admin::pages()}
	 * declares the CDN page `NETWORK`). Per blog they had no reachable control left —
	 * a network administrator writing `get_option()` only ever touches the main site's
	 * row — so a subsite could never have been switched on again.
	 *
	 * Autoloaded on single-site, where they stay the plain autoloaded options they
	 * always were: both are read on every front-end request by
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter}.
	 */
	public const OPTION_ENABLED       = DURABL_PREFIX . 'cdn_enabled';
	public const OPTION_REPLACE_LINKS = DURABL_PREFIX . 'cdn_replace_links';

	/** Shortest auto-upload interval, in seconds: a full scan every minute is not a cadence a site can afford. */
	public const MIN_AUTO_UPLOAD_INTERVAL = 900;

	/** One-time marker: {@see self::seed_auto_sync()} has run. */
	private const OPTION_AUTO_SYNC_SEEDED = DURABL_PREFIX . 'cdn_auto_sync_seeded';

	/**
	 * Fires whenever a change that can alter the auto-sync cadence lands: the
	 * Settings config blob is saved ({@see self::save_config()}) or CDN delivery is
	 * toggled ({@see self::set_enabled()}). {@see \Durabl\Plugin\Cron\CdnAutoSync}
	 * listens and re-books (or clears) its interval tick so the schedule always
	 * reflects the current `auto_sync_enabled` / `auto_upload_interval` and delivery
	 * state without the controller reaching into the cron layer.
	 */
	public const CONFIG_CHANGED_HOOK = DURABL_PREFIX . 'cdn_config_changed';

	/**
	 * The CDN → Settings tab configuration blob (auto-sync cadence plus the
	 * file-type and folder-scope selection). Stored as one option so the whole tab
	 * persists with a single save; autoloaded on single-site so the rewriter can read
	 * its gates on every front-end request without an extra query.
	 *
	 * **Network-scoped**, like the toggles above and for a stronger reason than they
	 * have: this blob does not describe a preference, it parameterises network-wide
	 * work. `file_types` / `folder_scope` are the filter the one scan walks the whole
	 * install through ({@see CdnAssetPolicyService::is_configured_static_path()}), and
	 * the deletion sweep that follows it spans the table with no owner predicate
	 * ({@see CdnFilesRepository::mark_missing_as_deleted()}) — so a scan reading a
	 * *different* blog's scope than the one the operator configured retires every row
	 * outside it, and the next push deletes those live objects off the storage. The
	 * cadence keys (`auto_sync_enabled`, `auto_upload_interval`) have the same
	 * property: {@see \Durabl\Plugin\Cron\CdnAutoSync} books a tick per blog, and
	 * each tick arms work for the whole installation.
	 *
	 * Editing it is the network admin's alone ({@see \Durabl\Plugin\Admin\Admin::pages()}
	 * declares the CDN page `NETWORK`), so per blog the `update_option()` behind
	 * `PUT /cdn/config` only ever reached the main site's row anyway.
	 */
	public const OPTION_CONFIG = DURABL_PREFIX . 'cdn_config';

	/**
	 * The local copy of the installation's CDN storage, written when delivery is
	 * enabled: `storage_id`, the SFTP login the sync uploads with (`username`, and
	 * the SFTP server as `host` / `port`; the password is apart, in
	 * {@see self::OPTION_SFTP_PASSWORD}) and the
	 * **delivery host** the storage is served from (`cdn_host`, the panel's `host`, e.g.
	 * `sabcdefghijklmn2.cdn.access.cloud`). The storage belongs to the installation,
	 * not to a zone, so nothing here names one. It also mirrors the storage's
	 * custom host (`custom_host`, `custom_host_status`, {@see self::save_custom_host()}),
	 * so every path that drops the descriptor drops the custom host with it. It is in
	 * the request-path prime on multisite, because
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter} reads `cdn_host`.
	 * Cleared when the storage is deleted and when the account is disconnected.
	 */
	public const OPTION_STORAGE = DURABL_PREFIX . 'cdn_storage';

	/**
	 * The SFTP password of the storage. Kept apart from {@see self::OPTION_STORAGE},
	 * which every front-end request loads on a network, so the secret is read only by
	 * the sync and by an explicit request to show it ({@see self::sftp_password()}).
	 * Autoload off and outside the request-path prime; in `NetworkOptionsMigrator::keys()`
	 * beside the descriptor, since a single site that becomes a network keeps it in the
	 * main site's options until the copy-up. Dropped with the descriptor.
	 */
	public const OPTION_SFTP_PASSWORD = DURABL_PREFIX . 'cdn_sftp_password';

	/**
	 * The id of the storage whose contents the file table's sync state describes
	 * ({@see self::bind_file_table()}). Kept apart from {@see self::OPTION_STORAGE}
	 * because it outlives it: a storage deletion and a disconnect drop the descriptor but keep
	 * the table, which still describes the soft-deleted storage a restore brings
	 * back. Network-scoped like the table; born network-scoped, so outside
	 * `NetworkOptionsMigrator::keys()`.
	 */
	public const OPTION_FILES_STORAGE = DURABL_PREFIX . 'cdn_files_storage';

	/**
	 * The SSH host-key pin of the SFTP server (`{host, fingerprint}`), read by
	 * {@see \Durabl\Plugin\Client\SFTPConnection::verify_host_key()}. Kept apart from
	 * {@see self::OPTION_STORAGE} because it describes the SFTP server, not a
	 * storage or an account: dropping it with the descriptor reopened trust on first
	 * use against an unchanged server after every deletion, new storage and
	 * disconnect. A different server host re-pins by itself. Born network-scoped, so
	 * outside `NetworkOptionsMigrator::keys()`.
	 */
	public const OPTION_HOST_KEY = DURABL_PREFIX . 'cdn_sftp_host_key';

	/**
	 * When the storage first held every tracked file, confirmed by the edge
	 * ({@see self::links_ready()}): a Unix timestamp. Link replacement can be switched on
	 * from then on, and files added later do not take that back — the rewriter keeps each
	 * of them on the origin until it is confirmed itself. Dropped with the file table's
	 * sync state ({@see self::reset_sync_state()}), since a new storage holds nothing.
	 * Born network-scoped, so outside `NetworkOptionsMigrator::keys()`.
	 */
	public const OPTION_LINKS_READY = DURABL_PREFIX . 'cdn_links_ready';

	/**
	 * A restore after a renewal wanted link replacement on, but the first sync had not
	 * reached the edge yet: {@see self::links_ready()} switches it on when it does. Dropped
	 * by any manual change and when delivery goes off. **Network-scoped**, autoload `no`.
	 */
	public const OPTION_LINKS_PENDING = DURABL_PREFIX . 'cdn_restore_links_pending';

	/**
	 * The statuses of the storage's custom host, as the panel reports them in the
	 * `custom_host` resource. Only {@see self::CUSTOM_HOST_ACTIVE} — the CNAME record
	 * is in place and the certificate is on the edge — makes it the delivery host
	 * ({@see self::storage_host()}).
	 */
	public const CUSTOM_HOST_PENDING_DNS = 'pending_dns';
	public const CUSTOM_HOST_ISSUING     = 'issuing';
	public const CUSTOM_HOST_ACTIVE      = 'active';
	public const CUSTOM_HOST_FAILED      = 'failed';

	/** Every status {@see self::save_custom_host()} keeps; anything else is stored as none. */
	private const CUSTOM_HOST_STATUSES = array(
		self::CUSTOM_HOST_PENDING_DNS,
		self::CUSTOM_HOST_ISSUING,
		self::CUSTOM_HOST_ACTIVE,
		self::CUSTOM_HOST_FAILED,
	);

	/**
	 * The domain every storage's system host sits under, one label below it. Read
	 * from this environment variable or constant first, so a stand or a staging
	 * panel with its own CDN domain can name it; {@see self::DEFAULT_CDN_DOMAIN}
	 * otherwise.
	 */
	public const OVERRIDE_CDN_DOMAIN = 'DURABL_TM_CDN_DOMAIN';

	/** The production CDN domain. */
	public const DEFAULT_CDN_DOMAIN = 'cdn.access.cloud';

	/** @var CdnFilesRepository */
	private $files;

	/** @var PublicSuffixListService|null */
	private $suffixes;

	/**
	 * How many {@see self::guard_page_caches()} calls are running. The writes a guarded
	 * write nests leave the page cache purge to the outermost one, so a change made in
	 * more than one step is purged once.
	 *
	 * @var int
	 */
	private static $page_cache_guards = 0;

	public function __construct( CdnFilesRepository $files, ?PublicSuffixListService $suffixes = null ) {
		$this->files    = $files;
		$this->suffixes = $suffixes;
	}

	public static function create_defaults(): void {
		// Seeded through claim() rather than add(): this runs on every blog's
		// activation and `wp_sitemeta` has no unique index to make a bare insert safe.
		NetworkOptions::claim( self::OPTION_ENABLED, 0, true );
		NetworkOptions::claim( self::OPTION_REPLACE_LINKS, 0, true );
		NetworkOptions::claim( self::OPTION_CONFIG, self::default_config(), true );
	}

	/**
	 * Default CDN → Settings tab configuration. Mirrors the front-end `DEFAULT_FORM`
	 * scaffold: every static file-type category and every folder but the rest of
	 * wp-content eligible ({@see self::seed_content_scope()} keeps that one on for an
	 * installation that had it before it was a switch), the platform's auto-sync cadence, and auto-sync on, and
	 * admin link replacement off — nothing syncs or rewrites inside wp-admin
	 * until the operator opts in.
	 *
	 * @return array{
	 *     auto_sync_enabled:bool,
	 *     auto_upload_interval:int,
	 *     retransfer_cycle_interval:int,
	 *     retransfer_cycle_limit:int,
	 *     file_types:array<string,bool>,
	 *     folder_scope:array<string,bool>
	 * }
	 */
	public static function default_config(): array {
		return array(
			'auto_sync_enabled'         => true,
			'auto_upload_interval'      => 3600,
			'retransfer_cycle_interval' => 900,
			'retransfer_cycle_limit'    => 25,
			'file_types'                => array(
				'css'       => true,
				'js'        => true,
				'fonts'     => true,
				'images'    => true,
				'documents' => true,
			),
			'folder_scope'              => array(
				'plugin'  => true,
				'core'    => true,
				'theme'   => true,
				'uploads' => true,
				'content' => false,
			),
		);
	}

	/**
	 * Keep `content` on for an installation that used the CDN before it was a switch.
	 *
	 * Until this key existed the rest of wp-content was always uploaded, so a blob
	 * written by an older build, or a storage created without one, gets `content` on;
	 * a new installation keeps the default, off. Called on every release by
	 * {@see \Durabl\Plugin\Lifecycle\Upgrader}, and a no-op once the key is stored,
	 * which every save writes.
	 */
	public static function seed_content_scope(): void {
		NetworkOptions::unprime( self::OPTION_CONFIG );
		$stored = NetworkOptions::get( self::OPTION_CONFIG, null );

		if ( is_array( $stored ) ) {
			if ( is_array( $stored['folder_scope'] ?? null ) && array_key_exists( CdnFile::SOURCE_CONTENT, $stored['folder_scope'] ) ) {
				return;
			}
		} elseif ( empty( NetworkOptions::get( self::OPTION_STORAGE, array() ) ) && '' === (string) NetworkOptions::get( self::OPTION_FILES_STORAGE, '' ) ) {
			return;
		} else {
			$stored = self::default_config();
		}

		$stored['folder_scope']                            = is_array( $stored['folder_scope'] ?? null ) ? $stored['folder_scope'] : array();
		$stored['folder_scope'][ CdnFile::SOURCE_CONTENT ] = true;

		NetworkOptions::update( self::OPTION_CONFIG, $stored, true );
	}

	/**
	 * Turn auto-sync on, once, for a site that has not used the CDN yet (the default
	 * changed from off to on). A site with the CDN on or a storage bound keeps its
	 * stored value. Called on every release by {@see \Durabl\Plugin\Lifecycle\Upgrader};
	 * the marker keeps it from overriding a later choice on the following releases.
	 */
	public static function seed_auto_sync(): void {
		if ( ! NetworkOptions::add( self::OPTION_AUTO_SYNC_SEEDED, 1, false ) ) {
			return;
		}

		NetworkOptions::unprime( self::OPTION_CONFIG );
		$stored = NetworkOptions::get( self::OPTION_CONFIG, null );
		if ( ! is_array( $stored ) || ! empty( $stored['auto_sync_enabled'] ) ) {
			return; // Nothing stored reads the new default; an "on" needs no change.
		}

		$used = ! empty( NetworkOptions::get( self::OPTION_ENABLED, 0 ) )
			|| ! empty( NetworkOptions::get( self::OPTION_STORAGE, array() ) )
			|| '' !== (string) NetworkOptions::get( self::OPTION_FILES_STORAGE, '' );
		if ( $used ) {
			return;
		}

		$stored['auto_sync_enabled'] = true;
		NetworkOptions::update( self::OPTION_CONFIG, $stored, true );
	}

	/**
	 * Current CDN toggle state for the Control tab, plus the system host of the
	 * provisioned storage ('' when there is none; {@see self::system_host()}, never
	 * the custom host, which the Control tab shows on its own card) and whether a
	 * storage was created before and is released now ({@see self::storage_released()}),
	 * and whether this site may be a copy of the connected site, which the Control tab
	 * explains beside the actions it does not run there
	 * ({@see InstallationTokenState::may_be_copy()}).
	 *
	 * `links_ready` is {@see self::links_ready()}: whether link replacement may be switched on.
	 *
	 * @return array{enabled: bool, replace_links: bool, links_ready: bool, host: string, storage_released: bool, copy_of_site: bool}
	 */
	public function get(): array {
		return array(
			'enabled'          => $this->is_enabled(),
			'replace_links'    => $this->is_link_replacement_enabled(),
			'links_ready'      => $this->links_ready(),
			'host'             => $this->system_host(),
			'storage_released' => $this->storage_released(),
			'copy_of_site'     => InstallationTokenState::may_be_copy(),
		);
	}

	/**
	 * Whether the site had a storage that is released now: the storage was deleted,
	 * or the account disconnected, after a storage was created. The
	 * descriptor is gone, but the file table still names the storage
	 * ({@see self::OPTION_FILES_STORAGE}). The Control tab tells "deleted" from
	 * "never created" by it.
	 */
	public function storage_released(): bool {
		return '' === (string) ( $this->get_storage()['storage_id'] ?? '' )
			&& '' !== (string) NetworkOptions::get( self::OPTION_FILES_STORAGE, '' );
	}

	public function is_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_ENABLED, false );
	}

	public function is_link_replacement_enabled(): bool {
		return (bool) NetworkOptions::get( self::OPTION_REPLACE_LINKS, false );
	}

	/**
	 * Toggle CDN delivery. Turning delivery **off** also forces link replacement
	 * off: the rewriter is gated on both flags together
	 * ({@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter::is_rewrite_enabled()}), so a
	 * lingering `OPTION_REPLACE_LINKS` while delivery is disabled is a meaningless,
	 * inconsistent state. Keeping the two flags in lock-step here mirrors
	 * {@see self::reset_sync_state()} and {@see self::forget_storage()}, so
	 * re-enabling delivery always starts with replacement off until the user turns
	 * it back on.
	 */
	public function set_enabled( bool $enabled ): bool {
		self::guard_page_caches(
			static function () use ( $enabled ): void {
				NetworkOptions::update( self::OPTION_ENABLED, $enabled ? 1 : 0, true );
				if ( ! $enabled ) {
					NetworkOptions::update( self::OPTION_REPLACE_LINKS, 0, true );
				}
			}
		);
		if ( ! $enabled ) {
			NetworkOptions::delete( self::OPTION_LINKS_PENDING );
		}

		// Delivery gates auto-sync: disabling must stop the interval tick, and
		// re-enabling must re-book it when auto-sync is configured on.
		do_action( self::CONFIG_CHANGED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return $enabled;
	}

	/**
	 * Persist the storage from a successful create, restore or read. Accepts both
	 * shapes the panel answers with: the credential resource of a create or a
	 * restore (`storage_id`, `username`, `password`, `sftp_host`, `sftp_port`,
	 * `host`) and the storage descriptor of `GET /cdn/storage` (`id`, the
	 * credentials nested under `cdn_user`, `host`). Only the known fields are kept
	 * (whitelisted, typed); autoload is off. The SFTP password is kept apart in
	 * its own option ({@see self::OPTION_SFTP_PASSWORD}).
	 *
	 * Re-saving the **same** storage keeps what the answer does not carry: a
	 * descriptor read without a plaintext password leaves the stored credentials in
	 * place, and an answer without `custom_host` leaves the stored custom host in
	 * place. A different storage starts from nothing. The SSH host-key pin is not
	 * part of the descriptor ({@see self::OPTION_HOST_KEY}).
	 *
	 * The page caches are emptied once when the whole save moved the delivery host
	 * ({@see self::guard_page_caches()}).
	 *
	 * @param array<string, mixed> $storage The unwrapped panel resource.
	 * @return string The stored storage id ('' when the answer named none).
	 */
	public function save_storage( array $storage ): string {
		return self::guard_page_caches(
			function () use ( $storage ): string {
				return $this->write_storage( $storage );
			}
		);
	}

	/**
	 * The writes of {@see self::save_storage()}.
	 *
	 * @param array<string, mixed> $storage The unwrapped panel resource.
	 */
	private function write_storage( array $storage ): string {
		$user       = is_array( $storage['cdn_user'] ?? null ) ? $storage['cdn_user'] : $storage;
		$storage_id = (string) ( $storage['storage_id'] ?? $storage['id'] ?? $user['storage_id'] ?? '' );
		$previous   = $this->get_storage();
		$same       = '' !== $storage_id && (string) ( $previous['storage_id'] ?? '' ) === $storage_id;

		$saved = array(
			'storage_id' => $storage_id,
			'username'   => '',
			'host'       => '',
			'port'       => 0,
			'cdn_host'   => self::system_host_or_none( $storage['host'] ?? '' ),
		);

		if ( $same ) {
			foreach ( array( 'username', 'host', 'port' ) as $key ) {
				if ( isset( $previous[ $key ] ) ) {
					$saved[ $key ] = $previous[ $key ];
				}
			}
			if ( '' === $saved['cdn_host'] ) {
				$saved['cdn_host'] = (string) ( $previous['cdn_host'] ?? '' );
			}
			foreach ( array( 'custom_host', 'custom_host_status' ) as $key ) {
				if ( isset( $previous[ $key ] ) ) {
					$saved[ $key ] = $previous[ $key ];
				}
			}
		}

		if ( ! $same ) {
			NetworkOptions::delete( self::OPTION_SFTP_PASSWORD );
		}
		NetworkOptions::update( self::OPTION_STORAGE, $saved, false );
		$this->save_credentials( $user );
		if ( array_key_exists( 'custom_host', $storage ) ) {
			$this->save_custom_host( is_array( $storage['custom_host'] ) ? $storage['custom_host'] : null );
		}

		return $storage_id;
	}

	/**
	 * Merge the SFTP credential fields from a credential resource into the stored
	 * storage descriptor, leaving `storage_id` untouched. Accepts both the resource
	 * shape returned by the generate/refresh calls and the storage descriptor's
	 * nested `cdn_user` — both carry `username` / `password` / `sftp_host` /
	 * `sftp_port`, which are normalised to the option's `username` / `password` /
	 * `host` / `port` keys. A resource that also names the delivery `host` updates
	 * `cdn_host`.
	 *
	 * A credential set with no `username` *or* no `password` is ignored: nothing
	 * usable to store, and merging it would clobber the live SFTP password the
	 * background sync relies on with a blank one. Returns true when the stored
	 * credentials actually changed (a write happened), false otherwise — so the
	 * caller can tell "kept in sync" apart from "already current".
	 *
	 * @param array<string, mixed> $credentials
	 */
	public function save_credentials( array $credentials ): bool {
		$username = (string) ( $credentials['username'] ?? '' );
		$password = (string) ( $credentials['password'] ?? '' );
		if ( '' === $username || '' === $password ) {
			return false;
		}

		$host     = (string) ( $credentials['sftp_host'] ?? '' );
		$port     = (int) ( $credentials['sftp_port'] ?? 0 );
		$storage  = $this->get_storage();
		$cdn_host = self::system_host_or_none( $credentials['host'] ?? '' );
		if ( '' === $cdn_host ) {
			$cdn_host = (string) ( $storage['cdn_host'] ?? '' );
		}

		if (
			(string) ( $storage['username'] ?? '' ) === $username
			&& $this->sftp_password() === $password
			&& (string) ( $storage['host'] ?? '' ) === $host
			&& (int) ( $storage['port'] ?? 0 ) === $port
			&& (string) ( $storage['cdn_host'] ?? '' ) === $cdn_host
		) {
			return false;
		}

		$storage['username'] = $username;
		$storage['host']     = $host;
		$storage['port']     = $port;
		$storage['cdn_host'] = $cdn_host;
		self::guard_page_caches(
			static function () use ( $password, $storage ): void {
				NetworkOptions::update( self::OPTION_SFTP_PASSWORD, $password, false );
				NetworkOptions::update( self::OPTION_STORAGE, $storage, false );
			}
		);

		return true;
	}

	/** The SFTP password of the stored storage, '' when none is stored. */
	public function sftp_password(): string {
		return (string) NetworkOptions::get( self::OPTION_SFTP_PASSWORD, '' );
	}

	/**
	 * The stored storage descriptor, or an empty array when delivery is off.
	 *
	 * @return array<string, mixed>
	 */
	public function get_storage(): array {
		$storage = NetworkOptions::get( self::OPTION_STORAGE, array() );
		if ( ! is_array( $storage ) ) {
			return array();
		}

		return $storage;
	}

	/**
	 * The host the provisioned storage delivers assets from, or '' when no storage
	 * is provisioned. This is what {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter}
	 * points asset URLs at; it is never the zone's caching host.
	 *
	 * The storage's custom host (e.g. `cdn.example.com`) while its status is
	 * {@see self::CUSTOM_HOST_ACTIVE}, and the system host ({@see self::system_host()})
	 * in every other case. This is the one switch: a custom host waiting for its
	 * DNS record, waiting for its certificate or whose issuance failed never
	 * reaches a rewritten URL, since the edge could not serve it over HTTPS.
	 */
	public function storage_host(): string {
		return self::delivery_host();
	}

	/** {@see self::storage_host()}, readable without an instance. */
	private static function delivery_host(): string {
		$storage = NetworkOptions::get( self::OPTION_STORAGE, array() );
		if ( ! is_array( $storage ) ) {
			return '';
		}

		$custom = (string) ( $storage['custom_host'] ?? '' );
		if ( '' !== $custom && self::CUSTOM_HOST_ACTIVE === ( $storage['custom_host_status'] ?? '' ) ) {
			return $custom;
		}

		return (string) ( $storage['cdn_host'] ?? '' );
	}

	/**
	 * The storage's own system host (the panel's `host`, e.g.
	 * `sabcdefghijklmn2.cdn.access.cloud`), or '' when no storage is provisioned.
	 * Also the target of the custom host's CNAME record.
	 */
	public function system_host(): string {
		return (string) ( $this->get_storage()['cdn_host'] ?? '' );
	}

	/**
	 * Mirror the panel's `custom_host` resource into the stored descriptor:
	 * `custom_host` (the host) and `custom_host_status` (one of the
	 * `CUSTOM_HOST_*` statuses). Null, a resource without a usable host or with an
	 * unknown status, removes both keys, so the delivery host falls back to the
	 * system host. A no-op while no storage is stored locally, and no write when
	 * nothing changed. Called after every `GET /cdn/storage` and every custom host
	 * mutation ({@see CdnService}).
	 *
	 * @param array<string, mixed>|null $custom_host
	 */
	public function save_custom_host( ?array $custom_host ): void {
		$storage = $this->get_storage();
		if ( '' === (string) ( $storage['storage_id'] ?? '' ) ) {
			return;
		}

		$host   = self::normalize_host( $custom_host['host'] ?? '' );
		$status = (string) ( $custom_host['status'] ?? '' );
		if ( '' === $host || ! in_array( $status, self::CUSTOM_HOST_STATUSES, true ) || ! $this->is_site_domain_host( $host ) ) {
			$host   = '';
			$status = '';
		}

		if (
			(string) ( $storage['custom_host'] ?? '' ) === $host
			&& (string) ( $storage['custom_host_status'] ?? '' ) === $status
		) {
			return;
		}

		unset( $storage['custom_host'], $storage['custom_host_status'] );
		if ( '' !== $host ) {
			$storage['custom_host']        = $host;
			$storage['custom_host_status'] = $status;
		}
		self::guard_page_caches(
			static function () use ( $storage ): void {
				NetworkOptions::update( self::OPTION_STORAGE, $storage, false );
			}
		);
	}

	/** The stored custom host ('' when none is registered). */
	public function custom_host(): string {
		return (string) ( $this->get_storage()['custom_host'] ?? '' );
	}

	/**
	 * The subdomain label of a custom host as an operator typed it, checked before
	 * it is sent to the panel: trimmed, lowercase, one DNS label of at most 63
	 * characters. '' for anything else, a dotted name included. The panel puts it
	 * in front of the site's domain, which the operator does not choose, and
	 * applies the full rule to the host.
	 *
	 * @param mixed $label
	 */
	public static function normalize_custom_host_label( $label ): string {
		if ( ! is_string( $label ) ) {
			return '';
		}

		$label = strtolower( trim( $label ) );

		return 1 === preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label ) ? $label : '';
	}

	/**
	 * A panel `host` as the rewriter can use it: a bare hostname, lowercase, without
	 * a trailing dot. Anything else — a scheme, a path, a port, a character outside
	 * a hostname — reads as no host, since the value is placed verbatim into every
	 * rewritten asset URL.
	 *
	 * @param mixed $host
	 */
	private static function normalize_host( $host ): string {
		if ( ! is_string( $host ) ) {
			return '';
		}

		$host = rtrim( strtolower( trim( $host ) ), '.' );

		return 1 === preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host ) ? $host : '';
	}

	/**
	 * A panel `host` that names a storage's system host — one DNS label under the CDN
	 * domain ({@see self::cdn_domain()}) — normalised, or '' for any other host. The
	 * value goes into every rewritten asset URL, so a host outside our CDN, from a
	 * forged or corrupted answer, must never be stored.
	 *
	 * @param mixed $host
	 */
	private static function system_host_or_none( $host ): string {
		$host   = self::normalize_host( $host );
		$domain = self::cdn_domain();

		return '' !== $domain && 1 === preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.' . preg_quote( $domain, '/' ) . '$/', $host ) ? $host : '';
	}

	/** The CDN domain: the environment variable, then the constant, then the production default. */
	private static function cdn_domain(): string {
		$domain = getenv( self::OVERRIDE_CDN_DOMAIN );
		if ( ! is_string( $domain ) || '' === $domain ) {
			$domain = defined( self::OVERRIDE_CDN_DOMAIN ) ? (string) constant( self::OVERRIDE_CDN_DOMAIN ) : '';
		}

		return self::normalize_host( '' !== $domain ? $domain : self::DEFAULT_CDN_DOMAIN );
	}

	/**
	 * Whether a custom host belongs to the site: its registrable domain is the one of
	 * the network's home or site address, or of the connected zone. The panel builds the
	 * custom host from the operator's label and the site's domain, so any other domain
	 * comes from a forged or corrupted answer and must not receive the site's assets.
	 */
	private function is_site_domain_host( string $host ): bool {
		$suffixes = $this->suffixes ?? new PublicSuffixListService();
		$list     = $suffixes->active();
		$domain   = $list->registrable_domain( $host );
		if ( '' === $domain ) {
			return false;
		}

		$site_hosts = array(
			(string) wp_parse_url( network_home_url(), PHP_URL_HOST ),
			(string) wp_parse_url( network_site_url(), PHP_URL_HOST ),
			(string) NetworkOptions::get( DomainSettingsService::OPTION_SITE_HOST, '' ),
		);
		foreach ( $site_hosts as $site_host ) {
			$site_host = self::normalize_host( $site_host );
			if ( '' !== $site_host && $list->registrable_domain( $site_host ) === $domain ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Pin the SFTP server's host-key fingerprint for a given host (trust-on-first-
	 * use) in {@see self::OPTION_HOST_KEY}. The host it was captured for is stored
	 * alongside so a later host change (failover / re-provision) re-pins rather than
	 * failing verification forever.
	 * Read back by {@see \Durabl\Plugin\Client\SFTPConnection::verify_host_key()}.
	 */
	public function save_host_key( string $host, string $fingerprint ): void {
		NetworkOptions::update(
			self::OPTION_HOST_KEY,
			array(
				'host'        => $host,
				'fingerprint' => $fingerprint,
			),
			false
		);
	}

	/** The pinned SFTP host-key fingerprint (empty until the first connect pins it). */
	public function host_key(): string {
		return (string) ( $this->host_key_pin()['fingerprint'] ?? '' );
	}

	/** The host the pinned fingerprint was captured for (empty when none). */
	public function host_key_host(): string {
		return (string) ( $this->host_key_pin()['host'] ?? '' );
	}

	/**
	 * The stored SSH host-key pin (`{host, fingerprint}`), or an empty array.
	 *
	 * @return array<string, mixed>
	 */
	private function host_key_pin(): array {
		$pin = NetworkOptions::get( self::OPTION_HOST_KEY, array() );
		return is_array( $pin ) ? $pin : array();
	}

	/**
	 * Record that the file table describes `$storage_id`, resetting its sync state
	 * first when it described another storage. Called for every storage an enable
	 * stores ({@see CdnService::enable_storage()}): a fresh create, a restore of an
	 * older storage, and a live storage the table never saw — the case where an
	 * earlier create reached the panel but its answer was lost — all start from an
	 * empty table, so link replacement cannot point assets at objects the storage
	 * does not hold. The same storage keeps its table, so a restore pushes only the
	 * delta.
	 */
	public function bind_file_table( string $storage_id ): void {
		if ( '' === $storage_id ) {
			return;
		}
		// A copy of the site shares the original's storage, and its table — cloned with
		// the database — is the original's record of it. Resetting it here would have
		// this copy upload the whole inventory into the original's storage.
		if ( InstallationTokenState::may_be_copy() ) {
			if ( (string) NetworkOptions::get( self::OPTION_FILES_STORAGE, '' ) !== $storage_id ) {
				Logger::log_warning( 'Durabl CDN: the file table was not reset, since this site may be a copy of the connected site.' );
			}
			return;
		}
		if ( (string) NetworkOptions::get( self::OPTION_FILES_STORAGE, '' ) !== $storage_id ) {
			$this->reset_sync_state();
		}
		NetworkOptions::update( self::OPTION_FILES_STORAGE, $storage_id, false );
	}

	/**
	 * Drop the storage descriptor — called once the platform-side storage has been
	 * deleted ({@see CdnService::delete_storage()}). The file table is kept: the panel
	 * keeps the files for its purge window, and a restore brings them back.
	 */
	public function clear_storage(): void {
		self::guard_page_caches(
			static function (): void {
				NetworkOptions::delete( self::OPTION_STORAGE );
				NetworkOptions::delete( self::OPTION_SFTP_PASSWORD );
			}
		);
	}

	/**
	 * Drop the storage descriptor and switch delivery and link replacement off
	 * because the account was disconnected
	 * ({@see TrafficmindService::revoke()}). The panel releases the installation's
	 * storage itself on a disconnect, so the local credentials and the delivery host
	 * point at a storage this installation can no longer use. The file table is
	 * kept, as for a storage deletion.
	 *
	 * Static and container-less, beside the other disconnect teardowns.
	 * {@see NetworkOptions::purge()} rather than `delete()`: a disconnect is a user
	 * action that clears these while the plugin stays installed, so the main site's
	 * copy-up source rows have to go too.
	 */
	public static function forget_storage(): void {
		self::guard_page_caches(
			static function (): void {
				NetworkOptions::purge( self::OPTION_STORAGE );
				NetworkOptions::purge( self::OPTION_SFTP_PASSWORD );
				NetworkOptions::purge( self::OPTION_ENABLED );
				NetworkOptions::purge( self::OPTION_REPLACE_LINKS );
			}
		);

		// Delivery gates auto-sync, so its tick must go too.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
		do_action( self::CONFIG_CHANGED_HOOK );
	}

	/** Whether the site currently points its assets at a storage: both flags on and a storage stored. */
	private static function is_linking(): bool {
		$storage = NetworkOptions::get( self::OPTION_STORAGE, array() );

		return (bool) NetworkOptions::get( self::OPTION_ENABLED, false )
			&& (bool) NetworkOptions::get( self::OPTION_REPLACE_LINKS, false )
			&& is_array( $storage )
			&& '' !== (string) ( $storage['cdn_host'] ?? '' );
	}

	/**
	 * Run a write and empty the page caches once when, while the site pointed its assets
	 * at the storage, the write stopped that or moved the delivery host
	 * ({@see self::storage_host()}). A cached page keeps the storage URLs it was rendered
	 * with: they stop working when the storage is disabled at the end of a subscription
	 * or deleted, and the edge may no longer serve a host that was replaced (a custom
	 * host that was removed or is no longer `active`), so the page would load without
	 * its styles, scripts and images until the cache expired.
	 *
	 * A guard nested in another runs its write alone: the outermost one compares the
	 * state before and after all of them, so a change made in more than one step is
	 * purged once.
	 *
	 * @template T
	 * @param callable(): T $write
	 * @return T What the write returned.
	 */
	private static function guard_page_caches( callable $write ) {
		if ( self::$page_cache_guards > 0 ) {
			return $write();
		}

		$was_linking   = self::is_linking();
		$delivery_host = self::delivery_host();
		++self::$page_cache_guards;
		try {
			$result = $write();
		} finally {
			--self::$page_cache_guards;
		}
		if ( $was_linking && ( ! self::is_linking() || self::delivery_host() !== $delivery_host ) ) {
			self::empty_page_caches();
		}

		return $result;
	}

	/**
	 * Empty the page caches of every blog of the network. The CDN flags are the
	 * network's, so every blog rendered its pages with the storage URLs, while a page
	 * cache keeps one store per blog. Past a large network only the current blog is
	 * emptied ({@see NetworkSites::each_blog()} refuses the walk).
	 */
	private static function empty_page_caches(): void {
		$visited = NetworkSites::each_blog(
			static function (): void {
				PageCachePurger::purge();
			},
			'cdn_purge_page_caches'
		);
		if ( null === $visited ) {
			PageCachePurger::purge();
		}
	}

	/**
	 * Reset the local CDN sync state when the stored storage is not the one the file
	 * table describes ({@see self::bind_file_table()}). Turns link replacement off — the flag must not point
	 * the rewriter at a storage that carries nothing yet, which would 404 the front
	 * end — and resets the file table so the next sync re-uploads the full
	 * inventory ({@see CdnFilesRepository::reset_sync_state()}).
	 */
	public function reset_sync_state(): void {
		self::guard_page_caches(
			static function (): void {
				NetworkOptions::update( self::OPTION_REPLACE_LINKS, 0, true );
			}
		);
		NetworkOptions::delete( self::OPTION_LINKS_READY );
		$this->files->reset_sync_state();
	}

	/**
	 * Toggle media-URL rewriting to the storage host. Turning it on requires three
	 * things, checked in order:
	 *   0. the CDN entitlement — the route itself is
	 *      role-only so a lapsed subscription can always switch rewriting *off*
	 *      (see the note on {@see DomainSettingsService::set_cache_enabled()}), and
	 *      this is what keeps the enable direction closed, including against a
	 *      re-enable after {@see FeatureTransitionService} switched it off;
	 *   1. an enabled storage with a delivery host ({@see self::storage_host()}) —
	 *      otherwise the rewriter would have nothing to rewrite to and the toggle
	 *      would be a silent no-op;
	 *   2. the first complete push, confirmed by the edge ({@see self::links_ready()}) —
	 *      enabling before it would rewrite part of the site to a host still filling.
	 * Turning it off is always allowed.
	 *
	 * @return bool|\WP_Error
	 */
	public function set_link_replacement( bool $enabled ) {
		if ( $enabled ) {
			$gate = FeaturesState::require_feature_current( FeaturesState::CDN );
			if ( null !== $gate ) {
				return $gate;
			}
		}

		if ( $enabled && ( ! $this->is_enabled() || '' === $this->storage_host() ) ) {
			return ApiError::precondition(
				'cdn_storage_missing',
				__( 'Enable CDN delivery before enabling link replacement', 'durabl' )
			);
		}

		if ( $enabled && ! $this->links_ready() ) {
			return ApiError::precondition(
				'cdn_no_synced_files',
				__( 'Wait until the first refresh of your files has finished and reached every data center before enabling link replacement', 'durabl' )
			);
		}

		self::guard_page_caches(
			static function () use ( $enabled ): void {
				NetworkOptions::update( self::OPTION_REPLACE_LINKS, $enabled ? 1 : 0, true );
			}
		);

		// The actual URL rewriting is done by {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter}
		// (registered in Plugin.php), which reads this flag on every front-end
		// request: when it (and `OPTION_ENABLED`) is on and a storage host is
		// stored, it swaps origin asset URLs for the storage host;
		// when off, it short-circuits and URLs fall back to the origin host.
		return $enabled;
	}

	/**
	 * The full CDN → Settings tab configuration, merged over the defaults so a blob
	 * written by an older build (missing a key added later) still reads complete.
	 *
	 * @return array{
	 *     auto_sync_enabled:bool,
	 *     auto_upload_interval:int,
	 *     retransfer_cycle_interval:int,
	 *     retransfer_cycle_limit:int,
	 *     file_types:array<string,bool>,
	 *     folder_scope:array<string,bool>
	 * }
	 */
	public function get_config(): array {
		$stored = NetworkOptions::get( self::OPTION_CONFIG, array() );
		return $this->normalize_config( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Persist the CDN → Settings tab configuration. The input is normalised
	 * (whitelisted keys, typed, numbers clamped to sane bounds) before storage, so
	 * a partial or malformed payload can never corrupt the blob. Returns the stored
	 * (normalised) config so the caller echoes back exactly what took effect.
	 *
	 * @param array<string,mixed> $config
	 * @return array<string,mixed>
	 */
	public function save_config( array $config ): array {
		$normalized = $this->normalize_config( $config );
		NetworkOptions::update( self::OPTION_CONFIG, $normalized, true );

		// The auto-sync toggle / interval may have changed — let the cron layer
		// re-book its tick to match.
		do_action( self::CONFIG_CHANGED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return $normalized;
	}

	/**
	 * The file-type categories eligible for the CDN, `category => bool`, read by the
	 * scan and the rewriter alike ({@see CdnAssetPolicyService::extensions_for_types()}).
	 *
	 * @return array<string,bool>
	 */
	public function file_types(): array {
		return $this->get_config()['file_types'];
	}

	/**
	 * The folders the scan and the rewriter cover, `folder => bool`, keyed by the
	 * {@see CdnFile}`::SOURCE_*` category a path is classified into: `plugin` (every
	 * installed plugin), `core` (wp-includes), `theme` (every installed theme, not only
	 * the active one), `uploads` (every site's media) and `content` (the rest of
	 * wp-content). The walk does not enter a folder that is off
	 * ({@see CdnAssetPolicyService::is_walkable_directory()}), and the always-excluded
	 * directories stay out whatever is on.
	 *
	 * @return array<string,bool>
	 */
	public function folder_scope(): array {
		return $this->get_config()['folder_scope'];
	}

	/**
	 * Coerce a raw config payload into the canonical shape: every key present,
	 * typed, and numbers clamped to a positive, non-absurd range. Unknown keys are
	 * dropped; missing keys fall back to the default.
	 *
	 * @param array<string,mixed> $raw
	 * @return array{
	 *     auto_sync_enabled:bool,
	 *     auto_upload_interval:int,
	 *     retransfer_cycle_interval:int,
	 *     retransfer_cycle_limit:int,
	 *     file_types:array<string,bool>,
	 *     folder_scope:array<string,bool>
	 * }
	 */
	private function normalize_config( array $raw ): array {
		$defaults = self::default_config();

		$file_types = array();
		foreach ( $defaults['file_types'] as $key => $default ) {
			$file_types[ $key ] = isset( $raw['file_types'][ $key ] )
				? (bool) $raw['file_types'][ $key ]
				: $default;
		}

		$folder_scope = array();
		foreach ( $defaults['folder_scope'] as $key => $default ) {
			$folder_scope[ $key ] = isset( $raw['folder_scope'][ $key ] )
				? (bool) $raw['folder_scope'][ $key ]
				: $default;
		}

		return array(
			'auto_sync_enabled'         => isset( $raw['auto_sync_enabled'] )
				? (bool) $raw['auto_sync_enabled']
				: $defaults['auto_sync_enabled'],
			'auto_upload_interval'      => $this->clamp_seconds( $raw['auto_upload_interval'] ?? null, $defaults['auto_upload_interval'], self::MIN_AUTO_UPLOAD_INTERVAL ),
			'retransfer_cycle_interval' => $this->clamp_seconds( $raw['retransfer_cycle_interval'] ?? null, $defaults['retransfer_cycle_interval'] ),
			'retransfer_cycle_limit'    => $this->clamp_count( $raw['retransfer_cycle_limit'] ?? null, $defaults['retransfer_cycle_limit'] ),
			'file_types'                => $file_types,
			'folder_scope'              => $folder_scope,
		);
	}

	/**
	 * Clamp an interval-in-seconds value: an integer in `[$min, 86400]`. Non-numeric
	 * input falls back to the default; a smaller stored value reads as `$min`.
	 *
	 * @param mixed $value
	 */
	private function clamp_seconds( $value, int $fallback, int $min = 60 ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return (int) max( $min, min( 86400, (int) $value ) );
	}

	/**
	 * Clamp a per-cycle file count: an integer in `[1, 1000]`. Non-numeric /
	 * out-of-range input falls back to the default.
	 *
	 * @param mixed $value
	 */
	private function clamp_count( $value, int $fallback ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return (int) max( 1, min( 1000, (int) $value ) );
	}

	/**
	 * Whether the first complete push has reached the edge: nothing `pending`,
	 * `modified` or `uploaded` is left and at least one file is `synced`. A `failed` file
	 * does not hold it back — the push tried it, the rewriter keeps it on the origin, and
	 * the Control tab shows how many there are.
	 *
	 * Sticky once true ({@see self::OPTION_LINKS_READY}): files added later go through
	 * `pending` → `uploaded` → `synced` on their own while the rest of the site is served
	 * from the edge, so they must not lock the toggle again. Worked out on read rather
	 * than by the push alone, so a storage filled before this marker existed qualifies
	 * on its first check.
	 */
	public function links_ready(): bool {
		if ( (int) NetworkOptions::get( self::OPTION_LINKS_READY, 0 ) > 0 ) {
			return true;
		}

		$counts = $this->files->count_by_status();
		$open   = ( $counts[ CdnFile::STATUS_PENDING ] ?? 0 )
			+ ( $counts[ CdnFile::STATUS_MODIFIED ] ?? 0 )
			+ ( $counts[ CdnFile::STATUS_UPLOADED ] ?? 0 );

		if ( 0 !== $open || ( $counts[ CdnFile::STATUS_SYNCED ] ?? 0 ) <= 0 ) {
			return false;
		}

		NetworkOptions::update( self::OPTION_LINKS_READY, time(), false );

		if ( false !== NetworkOptions::get( self::OPTION_LINKS_PENDING, false ) ) {
			NetworkOptions::delete( self::OPTION_LINKS_PENDING );
			$this->set_link_replacement( true );
		}

		return true;
	}
}
