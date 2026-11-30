<?php
namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Cron\CdnAutoSync;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Repository\CdnPurgeTasksRepository;
use Durabl\Plugin\Service\CdnFileTrackingService;
use Durabl\Plugin\Service\CdnLapseService;
use Durabl\Plugin\Service\CdnService;
use Durabl\Plugin\Service\CdnSettingsService;
use Durabl\Plugin\Service\CdnSyncService;
use Durabl\Plugin\Tools\Analytics\AnalyticsPeriod;

defined( 'ABSPATH' ) || exit;

/**
 * REST controller for the CDN screens.
 *
 * The CDN storage belongs to the installation, not to a zone, so no route here
 * needs a connected domain: the remote routes answer while the installation is
 * connected and holds the `cdn` capability ({@see CdnService::available()}).
 *
 * Three concerns share the `/cdn` base:
 *
 *   - Local settings — the Control-tab toggles persist locally as WP options
 *     via {@see CdnSettingsService}. Link-replacement stores the flag; the
 *     actual front-end URL rewriting is done by {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter}:
 *       GET  /cdn/settings                  → current CDN settings
 *       PUT  /cdn/settings/enabled          → toggle CDN delivery
 *       PUT  /cdn/settings/link-replacement → toggle media-URL rewriting
 *
 *   - Local file state — driven by {@see CdnFileTrackingService} over the
 *     `durabl_cdn_files` table; never calls the panel:
 *       GET  /cdn/files          → a page of tracked files (filter/search/sort)
 *       GET  /cdn/files/summary  → sync-state counts + total bytes + auto-sync schedule
 *       POST /cdn/files/scan     → reconcile the table against disk
 *       POST /cdn/files/refresh  → prepare the pending changeset (no send)
 *
 *   - Remote statistics, events and storage — thin pass-throughs to
 *     {@see CdnService} (null → 409/502 via {@see self::respond()}). The panel
 *     resolves the storage from the installation token, so no zone id or
 *     storage id is sent:
 *       GET  /cdn/statistics?period=…  → platform GET  cdn/statistics
 *       GET  /cdn/events/logs?period=… → platform GET  cdn/events/logs
 *       GET  /cdn/storage              → platform GET  cdn/storage
 *                                        (SFTP cdn_user + synced_dc + host)
 *       POST /cdn/credentials          → platform POST cdn/user
 *       PUT  /cdn/credentials/refresh  → platform PUT  cdn/user/revoke/:username
 *       PUT    /cdn/storage/custom-host        → platform PUT    cdn/storage/custom-host
 *       POST   /cdn/storage/custom-host/verify → platform POST   cdn/storage/custom-host/verify
 *       DELETE /cdn/storage/custom-host        → platform DELETE cdn/storage/custom-host
 *       DELETE /cdn/storage            → platform DELETE cdn/storage
 *     Enabling delivery (`PUT /cdn/settings/enabled`) creates or restores the
 *     storage ({@see CdnService::enable_storage()}); disabling keeps it, and only
 *     `DELETE /cdn/storage` releases it ({@see CdnService::delete_storage()}).
 */
class CdnController extends RestController {

	use MapsRemoteResult;

	/** @var CdnService */
	private $service;

	/** @var CdnSettingsService */
	private $settings;

	/** @var CdnFileTrackingService */
	private $files;

	/** @var CdnSyncService */
	private $sync;

	/** @var CdnAutoSync */
	private $auto_sync;

	public function __construct( CdnService $service, CdnSettingsService $settings, CdnFileTrackingService $files, CdnSyncService $sync, CdnAutoSync $auto_sync ) {
		parent::__construct();
		$this->rest_base = 'cdn';
		$this->service   = $service;
		$this->settings  = $settings;
		$this->files     = $files;
		$this->sync      = $sync;
		$this->auto_sync = $auto_sync;
	}

	public function register_routes(): void {
		// The CDN is its own capability (Trafficmind CDN, also part of Edge
		// Protection) and stored once for the network, so the whole surface — reads
		// included — carries both, and the page is registered in the network admin only.
		$network = $this->require_all( Scope::requires( Scope::NETWORK ), AccessGate::require_feature( FeaturesState::CDN ) );

		// Two exceptions, and only to the **entitlement**: the toggles that switch CDN
		// delivery and link replacement *off*. Gating those on the feature made a
		// downgrade unrecoverable — the site kept serving assets from a CDN the account
		// no longer paid for, and the only endpoints that could stop it answered 402.
		// The entitlement is enforced on the *enable* direction instead, below the
		// route (`set_enabled()` here, `CdnSettingsService::set_link_replacement()`),
		// exactly like `PUT /domain-settings/cache`. A request-shaped rule cannot be a
		// `require_all()` condition: those are 0-arg and cannot see the payload that
		// says which direction this is. The reach condition stays on: a lapsed
		// subscription is a reason to drop the feature gate, never the network one.
		$off_switch_gate = $this->require_all( Scope::requires( Scope::NETWORK ) );

		// The two deletes release what the token resolves to upstream, so on a site that
		// cannot prove it owns the connection (a copy) they would act on the original's
		// storage. Same reach as the off switches, no entitlement, plus the ownership
		// condition ({@see InstallationTokenState::require_connection_owner()}).
		$storage_delete_gate     = $this->require_all(
			Scope::requires( Scope::NETWORK ),
			InstallationTokenState::require_connection_owner( 'cdn_storage_delete_from_copy' )
		);
		$custom_host_delete_gate = $this->require_all(
			Scope::requires( Scope::NETWORK ),
			InstallationTokenState::require_connection_owner( 'cdn_custom_host_delete_from_copy' )
		);

		// ── Local control: settings ────────────────────────────────────────
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings/enabled',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_enabled' ),
					'permission_callback' => $off_switch_gate,
					'args'                => array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings/link-replacement',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_link_replacement' ),
					'permission_callback' => $off_switch_gate,
					'args'                => array(
						'enabled' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		// ── CDN → Settings tab configuration ───────────────────────────────
		// One blob: auto-sync cadence, file-type / folder scope, and the
		// "replace links in admin" toggle. PUT replaces the whole config (the FE
		// tab always sends the full form); the service normalises + clamps it.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/config',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_config' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_config' ),
					'permission_callback' => $network,
					'args'                => array(
						'auto_sync_enabled'         => array( 'type' => 'boolean' ),
						'auto_upload_interval'      => array( 'type' => 'integer' ),
						'retransfer_cycle_interval' => array( 'type' => 'integer' ),
						'retransfer_cycle_limit'    => array( 'type' => 'integer' ),
						'file_types'                => array( 'type' => 'object' ),
						'folder_scope'              => array( 'type' => 'object' ),
					),
				),
			)
		);

		// ── Local file state ───────────────────────────────────────────────
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_files' ),
					'permission_callback' => $network,
					'args'                => array(
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 25,
							'minimum'           => 1,
							'maximum'           => 100,
							'sanitize_callback' => 'absint',
						),
						'status'   => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array( '', CdnFile::STATUS_PENDING, CdnFile::STATUS_UPLOADED, CdnFile::STATUS_SYNCED, CdnFile::STATUS_MODIFIED, CdnFile::STATUS_DELETED, CdnFile::STATUS_ORIGIN ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'source'   => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array( '', CdnFile::SOURCE_UPLOADS, CdnFile::SOURCE_THEME, CdnFile::SOURCE_PLUGIN, CdnFile::SOURCE_CORE, CdnFile::SOURCE_CONTENT ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'type'     => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array_merge( array( '' ), CdnFileTrackingService::file_type_keys() ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'search'   => array(
							'type'    => 'string',
							'default' => '',
						),
						'order_by' => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array( '', 'rel_path', 'file_size', 'sync_status', 'last_synced_at' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
						'order'    => array(
							'type'              => 'string',
							'default'           => 'asc',
							'enum'              => array( 'asc', 'desc' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files/summary',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_files_summary' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files/scan',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'scan_files' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files/scan-status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_scan_status' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files/refresh',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refresh_files' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/files/sync-status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_sync_status' ),
					'permission_callback' => $network,
				),
			)
		);

		// ── Remote statistics ──────────────────────────────────────────────
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/statistics',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_statistics' ),
					'permission_callback' => $network,
					'args'                => array(
						'period' => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// ── Remote events (audit log) ──────────────────────────────────────
		// Mirrors the platform `cdn/events/logs` request: the same filter +
		// react-admin pagination query keys, forwarded verbatim through the
		// adapter to the panel WP-api router. `period` is the same enum and
		// default as `/cdn/statistics`.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/events/logs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_events' ),
					'permission_callback' => $network,
					'args'                => array(
						'action_type' => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'filename'    => array(
							'type'    => 'string',
							'default' => '',
						),
						'period'      => array(
							'type'              => 'string',
							'enum'              => AnalyticsPeriod::ANALYTICS_PERIODS,
							'default'           => AnalyticsPeriod::DEFAULT_PERIOD,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'_start'      => array(
							'type'              => 'integer',
							'default'           => 0,
							'minimum'           => 0,
							'sanitize_callback' => 'absint',
						),
						'_end'        => array(
							'type'              => 'integer',
							'default'           => 15,
							'minimum'           => 1,
							'sanitize_callback' => 'absint',
						),
						'_sort'       => array(
							'type'              => 'string',
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'_order'      => array(
							'type'              => 'string',
							'default'           => '',
							'enum'              => array( '', 'asc', 'desc' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		// ── Remote storage descriptor + SFTP credentials ───────────────────
		// The Control-tab SFTP-credentials + data-center sync-status blocks are
		// fed by this site's storage descriptor (SFTP `cdn_user` + `synced_dc`).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/storage',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_storage' ),
					'permission_callback' => $network,
				),
				// Deleting the storage is an off switch too: a lapsed subscription
				// can still release what it no longer pays for.
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_storage' ),
					'permission_callback' => $storage_delete_gate,
				),
			)
		);

		// ── Custom host of the storage ─────────────────────────────────────
		// Registering and checking it need the CDN entitlement; removing it is an
		// off switch, so a lapsed subscription can still send links back to the
		// system host (the panel does not gate its DELETE on the capability either).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/storage/custom-host',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'set_custom_host' ),
					'permission_callback' => $network,
					'args'                => array(
						'label' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_custom_host' ),
					'permission_callback' => $custom_host_delete_gate,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/storage/custom-host/verify',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'verify_custom_host' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/credentials',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'generate_credentials' ),
					'permission_callback' => $network,
				),
			)
		);

		// The SFTP password, only on an explicit request to show or copy it: the
		// storage read and the credential mutations answer `has_password` instead.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/credentials/password',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_credentials_password' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/credentials/refresh',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'refresh_credentials' ),
					'permission_callback' => $network,
					'args'                => array(
						'username' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);
	}

	/**
	 * Return the current CDN settings, read from local WP options.
	 */
	public function get_settings(): \WP_REST_Response {
		return new \WP_REST_Response( $this->settings->get(), 200 );
	}

	/**
	 * Toggle CDN delivery. Enabling reuses, restores or creates the installation's
	 * storage on the platform ({@see CdnService::enable_storage()}); disabling only
	 * switches delivery and link replacement off locally. The storage and the file
	 * table stay, so the next enable reuses the same storage and pushes only what
	 * changed; deleting the storage is its own action ({@see self::delete_storage()}).
	 *
	 * **Enabling** requires the CDN entitlement — the route is role-only (see
	 * `register_routes()`), so the check lives here, and it has to run before the
	 * provisioning call rather than in `CdnSettingsService::set_enabled()`, which
	 * the handler only reaches afterwards. The local flag is then persisted only
	 * once the upstream call succeeds, so it never drifts from the panel: a closed
	 * gate or an unreachable panel surfaces as 409 or 502, a panel refusal as its
	 * own 4xx, and the toggle stays as it was.
	 *
	 * **Disabling is local and cannot fail.** The flag is what the public request
	 * path reads, so switching it off is the operator's whole intent; no upstream
	 * call may hold it hostage — that was the downgrade trap, where the panel refused
	 * the CDN route without the entitlement and the site kept rewriting asset URLs.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_enabled( \WP_REST_Request $request ) {
		$enabled = (bool) $request->get_param( 'enabled' );

		if ( $enabled ) {
			$gate = FeaturesState::require_feature_current( FeaturesState::CDN );
			if ( null !== $gate ) {
				return $gate;
			}

			// Enabling provisions the installation's storage, so the network reach
			// the route already demands is checked again on the direction that
			// creates it.
			$denied = Scope::denied( Scope::NETWORK );
			if ( null !== $denied ) {
				return $denied;
			}
		}

		if ( $enabled === $this->settings->is_enabled() ) {
			CdnLapseService::forget_restore_point();

			return new \WP_REST_Response(
				array( 'enabled' => $enabled ),
				200
			);
		}

		if ( ! $enabled ) {
			$this->settings->set_enabled( false );
			CdnLapseService::forget_restore_point();

			return new \WP_REST_Response( array( 'enabled' => false ), 200 );
		}

		$storage = $this->service->enable_storage();
		if ( ! is_array( $storage ) ) {
			return $this->respond( $storage, 'enable_cdn' );
		}

		$this->settings->set_enabled( true );
		CdnLapseService::forget_restore_point();

		// The first scan and upload start now, with or without auto-sync. A failure to
		// start them must not turn a successful Enable into an error.
		try {
			$this->auto_sync->start_initial_sync();
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The first CDN synchronisation could not be started.', array( 'error' => $e->getMessage() ) );
		}

		return new \WP_REST_Response( array( 'enabled' => true ), 200 );
	}

	/**
	 * Toggle media-URL rewriting to the storage host. Persisted locally via
	 * {@see CdnSettingsService}; the flag is read on every front-end request by
	 * {@see \Durabl\Plugin\Tools\UrlRewriting\CdnUrlRewriter}, which does the rewriting.
	 * Enabling without an enabled storage that has a delivery host returns a 409
	 * straight from the service.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_link_replacement( \WP_REST_Request $request ) {
		$result = $this->settings->set_link_replacement( (bool) $request->get_param( 'enabled' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		CdnLapseService::forget_restore_point();

		return new \WP_REST_Response( array( 'replace_links' => $result ), 200 );
	}

	/**
	 * Return the CDN → Settings tab configuration, read from local WP options.
	 */
	public function get_config(): \WP_REST_Response {
		return new \WP_REST_Response( $this->settings->get_config(), 200 );
	}

	/**
	 * Replace the CDN → Settings tab configuration. The service normalises and
	 * clamps the payload before storing, so a partial / out-of-range body can't
	 * corrupt the blob; the stored (normalised) config is echoed back. The save
	 * fires {@see \Durabl\Plugin\Service\CdnSettingsService::CONFIG_CHANGED_HOOK},
	 * which re-books the interval auto-sync tick ({@see \Durabl\Plugin\Cron\CdnAutoSync})
	 * so a changed `auto_sync_enabled` / `auto_upload_interval` takes effect at once.
	 * `file_types` / `folder_scope` scope the scan + link replacement.
	 */
	public function set_config( \WP_REST_Request $request ): \WP_REST_Response {
		$saved = $this->settings->save_config(
			array(
				'auto_sync_enabled'         => (bool) $request->get_param( 'auto_sync_enabled' ),
				'auto_upload_interval'      => $request->get_param( 'auto_upload_interval' ),
				'retransfer_cycle_interval' => $request->get_param( 'retransfer_cycle_interval' ),
				'retransfer_cycle_limit'    => $request->get_param( 'retransfer_cycle_limit' ),
				'file_types'                => (array) $request->get_param( 'file_types' ),
				'folder_scope'              => (array) $request->get_param( 'folder_scope' ),
			)
		);

		return new \WP_REST_Response( $saved, 200 );
	}

	/**
	 * A page of tracked files for the Control-tab table (filter/search/sort).
	 */
	public function get_files( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->files->files_page(
				array(
					'page'     => (int) $request->get_param( 'page' ),
					'per_page' => (int) $request->get_param( 'per_page' ),
					'status'   => (string) $request->get_param( 'status' ),
					'source'   => (string) $request->get_param( 'source' ),
					'type'     => (string) $request->get_param( 'type' ),
					'search'   => (string) $request->get_param( 'search' ),
					'order_by' => (string) $request->get_param( 'order_by' ),
					'order'    => (string) $request->get_param( 'order' ),
				)
			),
			200
		);
	}

	/**
	 * Aggregate sync-state summary (counts + total bytes) for the header cards,
	 * plus the interval auto-sync schedule (`auto_sync.enabled` + the next-run UTC
	 * timestamp) so the Control tab can show when the next automatic run is due.
	 */
	public function get_files_summary( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			array_merge(
				$this->files->summary(),
				array( 'auto_sync' => $this->auto_sync->schedule_info() )
			),
			200
		);
	}

	/**
	 * Reconcile the local file table against disk (the "Scan" button).
	 */
	public function scan_files( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->files->start_scan(), 202 );
	}

	/**
	 * Live progress of the background scan, for the CDN screen to poll. Not a pure read:
	 * the open tab is one of the scan's supervisors, re-sending a step that was lost.
	 */
	public function get_scan_status( \WP_REST_Request $request ): \WP_REST_Response {
		$this->files->supervise_scan();

		return new \WP_REST_Response( $this->files->scan_status(), 200 );
	}

	/**
	 * Start the background SFTP sync of the pending changeset (the "Refresh"
	 * button). Returns 202 with the live status; the actual transfer runs in
	 * WP-Cron steps ({@see CdnSyncService}). Idempotent while a sync is running.
	 */
	public function refresh_files( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->sync->start(), 202 );
	}

	/**
	 * Live progress of the background sync, for the CDN screen to poll. Not a pure read:
	 * the open tab is one of the push's supervisors, re-sending a step that was lost.
	 */
	public function get_sync_status( \WP_REST_Request $request ): \WP_REST_Response {
		$this->sync->supervise();

		// Objects the panel could not delete count as sync errors too (the scanner's quarantine).
		$status                 = $this->sync->status();
		$status['purge_errors'] = ( new CdnPurgeTasksRepository() )->count_errors();

		return new \WP_REST_Response( $status, 200 );
	}

	/**
	 * Return the CDN statistics for the requested period. No storage provisioned
	 * yet is `200 null` (nothing to report, rendered as empty cards and charts)
	 * without calling the panel, which would refuse it with a 404.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_statistics( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return new \WP_REST_Response( null, 200 );
		}

		$result = $this->service->statistics( (string) $request->get_param( 'period' ) );

		return $this->respond( $result, 'statistics' );
	}

	/**
	 * A page of CDN event-log rows for the Events tab. Forwards the filter +
	 * pagination query to the platform (mirrors the panel's own
	 * `cdn/events/logs` request); the panel scopes it to the installation's own
	 * storage. No storage provisioned yet is an empty page (`data: []`,
	 * `totalCount: 0`) without calling the panel, which would refuse it with a
	 * 404; otherwise null → 409/502 via {@see self::respond()}.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_events( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return new \WP_REST_Response(
				array(
					'data'       => array(),
					'totalCount' => 0,
				),
				200
			);
		}

		$result = $this->service->events(
			array(
				'action_type' => (string) $request->get_param( 'action_type' ),
				'filename'    => (string) $request->get_param( 'filename' ),
				'period'      => (string) $request->get_param( 'period' ),
				'_start'      => (int) $request->get_param( '_start' ),
				'_end'        => (int) $request->get_param( '_end' ),
				'_sort'       => (string) $request->get_param( '_sort' ),
				'_order'      => (string) $request->get_param( '_order' ),
			)
		);

		return $this->respond( $result, 'events' );
	}

	/**
	 * The installation's storage descriptor (SFTP `cdn_user`, `synced_dc` sync
	 * status, the delivery `host`, the `custom_host` resource and the
	 * `custom_host_domain` a custom host is built under) for the Control-tab
	 * credentials, data-center and custom host blocks. No storage provisioned yet is `200 null`; otherwise
	 * null → 409/502 via {@see self::respond()}.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_storage( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return new \WP_REST_Response( null, 200 );
		}

		$storage = $this->service->storage();
		if ( is_array( $storage ) && is_array( $storage['cdn_user'] ?? null ) ) {
			$storage['cdn_user'] = self::without_password( $storage['cdn_user'] );
		}

		return $this->respond( $storage, 'storage' );
	}

	/**
	 * The stored SFTP password, for the Control tab's show and copy controls. The
	 * storage read keeps it out of every answer, since the card polls that read, and a
	 * password the browser was never sent cannot end up in its cache or a log.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_credentials_password( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return $this->storage_not_provisioned();
		}

		return new \WP_REST_Response( array( 'password' => $this->settings->sftp_password() ), 200 );
	}

	/**
	 * A credential resource without its password: `has_password` says whether one
	 * exists, {@see self::get_credentials_password()} returns it.
	 *
	 * @param array<string, mixed> $credentials
	 * @return array<string, mixed>
	 */
	private static function without_password( array $credentials ): array {
		$credentials['has_password'] = '' !== (string) ( $credentials['password'] ?? '' );
		unset( $credentials['password'] );

		return $credentials;
	}

	/**
	 * Delete the installation's storage (the Control-tab "Delete storage" action):
	 * `DELETE /cdn/storage`, then the local descriptor goes and delivery is switched
	 * off, since nothing is left to deliver from. The file table stays — the panel
	 * keeps the files for its purge window, and an enable within it restores them.
	 * Sent whether or not a descriptor is stored, like the uninstall's release: the
	 * delete is idempotent upstream. A copy of the site is refused with a 409
	 * ({@see CdnService::copy_refusal()}); a null result is the 409 only while
	 * disconnected, the 502 otherwise, never `cdn_not_available` for a lapsed
	 * entitlement. A failure changes nothing locally.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_storage( \WP_REST_Request $request ) {
		$result = $this->service->delete_storage();
		if ( is_array( $result ) ) {
			$this->settings->set_enabled( false );
			CdnLapseService::forget_restore_point();
		}

		return $this->response_or_closed_gate(
			is_array( $result ) ? array( 'deleted' => true ) : $result,
			'storage-delete',
			static function (): ?\WP_Error {
				return AccessGate::connected() ? null : CdnService::unavailable_error();
			}
		);
	}

	/**
	 * Register the storage's custom host (the Control-tab "Custom CDN domain"
	 * card) from its subdomain label; the panel puts it in front of the site's
	 * domain. The label is normalised and checked for one DNS label here, so plain
	 * garbage is a 400 without a panel call; the panel applies the full rule to
	 * the host and answers its own 400 or 409. Returns the `custom_host` resource;
	 * null → 409/502.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function set_custom_host( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return $this->storage_not_provisioned();
		}

		$label = CdnSettingsService::normalize_custom_host_label( (string) $request->get_param( 'label' ) );
		if ( '' === $label ) {
			return ApiError::validation(
				'cdn_custom_host_invalid',
				__( 'Enter a subdomain made of letters, digits and hyphens, such as cdn', 'durabl' )
			);
		}

		return $this->respond( $this->service->set_custom_host( $label ), 'custom-host' );
	}

	/**
	 * Check the custom host's CNAME record now, or retry a failed certificate
	 * issuance (the card's "Check DNS" button). Returns the `custom_host`
	 * resource; null → 409/502.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function verify_custom_host( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return $this->storage_not_provisioned();
		}

		return $this->respond( $this->service->verify_custom_host(), 'custom-host-verify' );
	}

	/**
	 * Remove the storage's custom host, so asset links go back to the system host.
	 * Behind the reach gate only (see `register_routes()`). Without a local storage
	 * there is nothing to remove and the answer is `200 null`. A null result is the
	 * 409 while the installation is not connected, and the 502 outage otherwise —
	 * never the missing entitlement, which this route does not need.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_custom_host( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return new \WP_REST_Response( null, 200 );
		}

		return $this->response_or_closed_gate(
			$this->service->delete_custom_host(),
			'custom-host-delete',
			static function (): ?\WP_Error {
				return AccessGate::connected() ? null : CdnService::unavailable_error();
			}
		);
	}

	/**
	 * Generate SFTP credentials for this site's storage (the Control-tab
	 * "Generate" action). Returns the new credential resource; null → 409/502.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function generate_credentials( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return $this->storage_not_provisioned();
		}

		$result = $this->service->generate_credentials();

		return $this->respond( is_array( $result ) ? self::without_password( $result ) : $result, 'credentials', 201 );
	}

	/**
	 * Regenerate the SFTP credentials for the given username (the Control-tab
	 * "Refresh" action). Returns the refreshed credential resource; null → 409/502.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_credentials( \WP_REST_Request $request ) {
		if ( ! $this->service->has_storage() ) {
			return $this->storage_not_provisioned();
		}

		$result = $this->service->refresh_credentials( (string) $request->get_param( 'username' ) );

		return $this->respond( is_array( $result ) ? self::without_password( $result ) : $result, 'credentials-refresh' );
	}

	/**
	 * {@see MapsRemoteResult::response_or_closed_gate()} with the CDN's own gate: a
	 * null result is the 409 while the installation is not connected or not
	 * entitled to the CDN ({@see CdnService::unavailable_error()}), and the 502
	 * outage otherwise. Never the domain gate — the CDN does not need a zone.
	 *
	 * @param array<string, mixed>|\WP_Error|null $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function respond( $result, string $action, int $success_status = 200 ) {
		return $this->response_or_closed_gate(
			$result,
			$action,
			static function (): ?\WP_Error {
				return CdnService::unavailable_error();
			},
			$success_status
		);
	}

	/** No storage yet is the site's own state, not the 502 outage. */
	private function storage_not_provisioned(): \WP_Error {
		return ApiError::precondition(
			'cdn_storage_not_provisioned',
			__( 'Enable CDN delivery first', 'durabl' )
		);
	}
}
