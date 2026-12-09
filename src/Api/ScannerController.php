<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Admin\ScannerCredentialsHandler;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanLog;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Service\ScanBlockAccessService;
use Durabl\Plugin\Service\ScanFileBackupService;
use Durabl\Plugin\Service\ScanFindingsIgnoreService;
use Durabl\Plugin\Service\ScanHistoryService;
use Durabl\Plugin\Service\ScanIgnoreRuleService;
use Durabl\Plugin\Service\ScanInventoryService;
use Durabl\Plugin\Service\ScanIssueFileService;
use Durabl\Plugin\Service\ScanResultsService;
use Durabl\Plugin\Service\ScanRunService;
use Durabl\Plugin\Service\ScanSettingsService;
use Durabl\Plugin\Service\ScanUpdateService;
use Durabl\Plugin\Service\ScanUserRenameService;
use Durabl\Plugin\Service\UploadValidationService;

defined( 'ABSPATH' ) || exit;

class ScannerController extends RestController {

	private const VALID_STATUSES = array(
		ScanRun::STATUS_PENDING,
		ScanRun::STATUS_RUNNING,
		ScanRun::STATUS_COMPLETE,
		ScanRun::STATUS_FAILED,
		ScanRun::STATUS_TIMED_OUT,
		ScanRun::STATUS_STOPPED,
	);

	private const VALID_SEVERITIES = ScanIssue::SEVERITIES;

	private const VALID_ISSUE_STATUSES = array(
		ScanIssue::STATUS_NEW,
		ScanIssue::STATUS_IGNORED,
		ScanIssue::STATUS_IGNORED_UNTIL,
	);

	private const VALID_LOG_LEVELS = array(
		ScanLog::LEVEL_INFO,
		ScanLog::LEVEL_ERROR,
		ScanLog::LEVEL_SUMMARY,
	);

	/** @var ScanRunService */
	private $run_service;
	/** @var ScanResultsService */
	private $results;
	/** @var ScanIssueFileService */
	private $files;
	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var ScanSettingsService */
	private $settings;
	/** @var IncrementalFindingsService|null */
	private $incremental;
	/** @var UploadValidationService|null */
	private $upload_validation;
	/** @var ScanInventoryService|null */
	private $inventory;
	/** @var ScanUpdateService|null */
	private $updates;
	/** @var ScanBlockAccessService|null */
	private $block_access;
	/** @var ScanUserRenameService|null */
	private $user_rename;
	/** @var ScanFileBackupService|null */
	private $backups;
	/** @var ScanFindingsIgnoreService|null */
	private $findings_ignore;
	/** @var ScanHistoryService|null */
	private $history;

	public function __construct(
		ScanRunService $run_service,
		ScanResultsService $results,
		ScanIssueFileService $files,
		ScanIgnoreRuleService $ignore_rules,
		ScanSettingsService $settings,
		?IncrementalFindingsService $incremental = null,
		?UploadValidationService $upload_validation = null,
		?ScanInventoryService $inventory = null,
		?ScanUpdateService $updates = null,
		?ScanBlockAccessService $block_access = null,
		?ScanUserRenameService $user_rename = null,
		?ScanFileBackupService $backups = null,
		?ScanFindingsIgnoreService $findings_ignore = null,
		?ScanHistoryService $history = null
	) {
		$this->run_service       = $run_service;
		$this->results           = $results;
		$this->files             = $files;
		$this->ignore_rules      = $ignore_rules;
		$this->settings          = $settings;
		$this->incremental       = $incremental;
		$this->upload_validation = $upload_validation;
		$this->inventory         = $inventory;
		$this->updates           = $updates;
		$this->block_access      = $block_access;
		$this->user_rename       = $user_rename;
		$this->backups           = $backups;
		$this->findings_ignore   = $findings_ignore;
		$this->history           = $history;
		parent::__construct();
		$this->rest_base = 'scanner';
	}

	public function register_routes(): void {
		// The scan walks the whole WordPress install — core, every plugin and
		// theme — and repair/delete act on those shared files, so the surface is
		// network-scoped down to its reads: a finding names a file no single site
		// owns, and the admin-user check reports accounts from every other site.
		$network    = $this->require_all( Scope::requires( Scope::NETWORK ) );
		$id_pattern = '(?P<id>\d+)';
		// The file actions also address a background finding, by a negative id.
		$file_id_pattern = '(?P<id>-?\d+)';

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_settings' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/runs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_runs' ),
					'permission_callback' => $network,
					'args'                => $this->runs_list_args(),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start_scan' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/status',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => $network,
				),
			)
		);

		// What each complete run scanned over the last thirty days, for the Malware scan card.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/history',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_history' ),
					'permission_callback' => $network,
				),
			)
		);

		// The synchronous upload check's switch, shown on Scan settings → Advanced Scan Options.
		// It decides which uploads the whole network refuses, so it is network-scoped
		// like the rest of the scanner configuration, its read included.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/upload-validation',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_upload_validation' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_upload_validation' ),
					'permission_callback' => $network,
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
			'/' . $this->rest_base . '/inventory',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_inventory' ),
					'permission_callback' => $network,
					'args'                => array(
						'run_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/updates',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'install_updates' ),
					'permission_callback' => $network,
					'args'                => array(
						'type'  => array(
							'type'     => 'string',
							'enum'     => ScanUpdateService::TYPES,
							'required' => true,
						),
						'items' => array(
							'type'     => 'array',
							'items'    => array( 'type' => 'string' ),
							'maxItems' => 100,
							'default'  => array(),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/reputation',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_reputation' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/runs/' . $id_pattern,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_run' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/runs/' . $id_pattern . '/stop',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'stop_scan' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/runs/' . $id_pattern . '/advance',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'advance_scan' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/runs/' . $id_pattern . '/logs',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_logs' ),
					'permission_callback' => $network,
					'args'                => $this->logs_list_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/runs/' . $id_pattern . '/issues',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_issues' ),
					'permission_callback' => $network,
					'args'                => $this->issues_list_args(),
				),
			)
		);

		// Scan Results: a run's issues and the background-monitoring findings in one
		// list. Without `run_id` (no scan has run yet) it lists the monitoring findings.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/results',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_results' ),
					'permission_callback' => $network,
					'args'                => $this->results_list_args(),
				),
			)
		);

		// Ignore a background-monitoring row of Scan Results, addressed by the id it is
		// listed under (`monitoring-<id>`), never by a `scan_issues` id.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/results/' . ScanIncrementalFinding::RESULT_SOURCE . '-' . $id_pattern,
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_result' ),
					'permission_callback' => $network,
					'args'                => array(
						'status' => array(
							'type'     => 'string',
							'enum'     => array( ScanIssue::STATUS_IGNORED, ScanIssue::STATUS_IGNORED_UNTIL ),
							'required' => true,
						),
					),
				),
			)
		);

		// Ignore several findings of Scan Results in one request (a plugin or theme
		// row's "Don't show again"): scan issues and background-monitoring findings,
		// by the ids they are listed under. One request per user action, so the edge's
		// rate limit, which counts each route apart, never sees a burst per finding.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/results/ignore',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'ignore_results' ),
					'permission_callback' => $network,
					'args'                => array(
						'ids'    => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'string',
								'pattern' => ScanFindingsIgnoreService::ID_PATTERN,
							),
							'minItems' => 1,
							'required' => true,
						),
						'status' => array(
							'type'     => 'string',
							'enum'     => array( ScanIssue::STATUS_IGNORED, ScanIssue::STATUS_IGNORED_UNTIL ),
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/ignored',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_ignored_issues' ),
					'permission_callback' => $network,
					'args'                => $this->ignored_issues_list_args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/' . $id_pattern,
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_issue' ),
					'permission_callback' => $network,
					'args'                => array(
						'status' => array(
							'type'     => 'string',
							'enum'     => self::VALID_ISSUE_STATUSES,
							'required' => true,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_issue' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/' . $file_id_pattern . '/delete-file',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'delete_issue_file' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/deleted-files',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'list_deleted_files' ),
					'permission_callback' => $network,
					'args'                => array(
						'page'     => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
						'per_page' => array(
							'type'    => 'integer',
							'default' => ScanFileBackupService::DEFAULT_PER_PAGE,
							'minimum' => 1,
							'maximum' => ScanFileBackupService::MAX_PER_PAGE,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/deleted-files/' . $id_pattern . '/restore',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore_deleted_file' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/' . $file_id_pattern . '/backup',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_issue_backup' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/' . $file_id_pattern . '/repair',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'repair_issue_file' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/' . $id_pattern . '/block',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'block_issue_access' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/issues/' . $id_pattern . '/rename-user',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rename_issue_user' ),
					'permission_callback' => $network,
					'args'                => array(
						'user_login' => array(
							'type'      => 'string',
							'required'  => true,
							'minLength' => 1,
							'maxLength' => 60,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/settings/defaults',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore_defaults' ),
					'permission_callback' => $network,
				),
			)
		);
	}

	public function get_settings( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->settings->get_settings(), 200 );
	}

	/**
	 * Save the submitted scan settings sections and return the stored settings.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_settings( \WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			$body = $request->get_params();
		}

		$payload = array();
		foreach ( array( 'general', 'intent', 'preset', 'schedule', 'performance', 'advanced' ) as $key ) {
			if ( isset( $body[ $key ] ) ) {
				$payload[ $key ] = $body[ $key ];
			}
		}

		$updated = $this->settings->update_settings( $payload );
		return is_wp_error( $updated ) ? $updated : new \WP_REST_Response( $updated, 200 );
	}

	/**
	 * Start a new scan run.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_scan( \WP_REST_Request $request ) {
		$run = $this->run_service->start_scan();
		return is_wp_error( $run ) ? $run : new \WP_REST_Response( $run, 202 );
	}

	/**
	 * Stop a running scan run.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function stop_scan( \WP_REST_Request $request ) {
		$run = $this->run_service->stop_scan( (int) $request->get_param( 'id' ) );
		return is_wp_error( $run ) ? $run : new \WP_REST_Response( $run, 200 );
	}

	/**
	 * Browser-driven scan step: runs one chunk in this authenticated request (no self-fired
	 * loopback) and returns the fresh live status. The open admin tab calls this in a loop to
	 * drive a scan whose background loopback/cron transport is blocked (edge WAF, single-worker).
	 */
	public function advance_scan( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->run_service->advance_step( (int) $request->get_param( 'id' ) ), 200 );
	}

	/**
	 * The files the last complete run of each day scanned, over the chart's thirty days.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_history( \WP_REST_Request $request ) {
		if ( null === $this->history ) {
			return ApiError::internal( 'scan_history_unavailable' );
		}

		return new \WP_REST_Response( $this->history->days(), 200 );
	}

	public function get_status( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->run_service->get_status(), 200 );
	}

	/**
	 * `{ enabled, catalogue_ready, covers_uploads, covers_non_code }` — the switch
	 * plus the facts that decide how much of it does what it says
	 * (UploadValidationService::status()).
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_upload_validation( \WP_REST_Request $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( null === $this->upload_validation ) {
			return ApiError::internal( 'upload_validation_unavailable' );
		}
		return new \WP_REST_Response( $this->upload_validation->status(), 200 );
	}

	/**
	 * Switch the upload check on or off and return its status.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_upload_validation( \WP_REST_Request $request ) {
		if ( null === $this->upload_validation ) {
			return ApiError::internal( 'upload_validation_unavailable' );
		}
		return new \WP_REST_Response( $this->upload_validation->update( (bool) $request->get_param( 'enabled' ) ), 200 );
	}

	/**
	 * What is installed — WordPress, PHP, plugins and themes with their pending updates —
	 * and, given a run, the open findings each plugin and theme carries.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_inventory( \WP_REST_Request $request ) {
		if ( null === $this->inventory ) {
			return ApiError::internal( 'inventory_unavailable' );
		}

		$run_id = $request->get_param( 'run_id' );
		if ( null !== $run_id ) {
			$run = $this->results->get_run( (int) $run_id );
			if ( is_wp_error( $run ) ) {
				return $run;
			}
		}

		return new \WP_REST_Response( $this->inventory->inventory( null !== $run_id ? (int) $run_id : null ), 200 );
	}

	/**
	 * Install the pending updates of the given plugins or themes, or of core, or ask for
	 * filesystem credentials first.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function install_updates( \WP_REST_Request $request ) {
		if ( null === $this->updates ) {
			return ApiError::internal( 'updates_unavailable' );
		}

		$result = $this->updates->update( (string) $request->get_param( 'type' ), (array) $request->get_param( 'items' ) );
		if ( is_wp_error( $result ) ) {
			if ( 'needs_filesystem_credentials' === $result->get_error_code() ) {
				// Core's Updates screen asks for the credentials and installs from there.
				return new \WP_REST_Response(
					array(
						'needs_credentials' => true,
						'redirect'          => Scope::admin_url( Scope::NETWORK, 'update-core.php' ),
					),
					200
				);
			}
			return $result;
		}

		return new \WP_REST_Response( $result, 200 );
	}

	public function get_reputation( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->results->get_reputation(), 200 );
	}

	public function get_runs( \WP_REST_Request $request ): \WP_REST_Response {
		$filters = array_filter(
			array( 'status' => $request->get_param( 'status' ) ),
			function ( $v ) {
				return null !== $v;
			}
		);

		return new \WP_REST_Response(
			$this->results->list_runs(
				$filters,
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' )
			),
			200
		);
	}

	/**
	 * Read one scan run by its ID.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_run( \WP_REST_Request $request ) {
		$run = $this->results->get_run( (int) $request->get_param( 'id' ) );
		return is_wp_error( $run ) ? $run : new \WP_REST_Response( $run, 200 );
	}

	/**
	 * List one page of a scan run's issues, filtered by severity, status and type.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_issues( \WP_REST_Request $request ) {
		$run_id = (int) $request->get_param( 'id' );
		$run    = $this->results->get_run( $run_id );
		if ( is_wp_error( $run ) ) {
			return $run;
		}

		$filters = array_filter(
			array(
				'severity'  => $request->get_param( 'severity' ),
				'status'    => $request->get_param( 'status' ),
				'type'      => $request->get_param( 'type' ),
				'component' => $request->get_param( 'component' ),
			),
			function ( $v ) {
				return null !== $v;
			}
		);

		return new \WP_REST_Response(
			$this->results->get_issues(
				$run_id,
				$filters,
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' ),
				(bool) $request->get_param( 'with_counts' )
			),
			200
		);
	}

	/**
	 * List one page of Scan Results — a run's issues and the background-monitoring
	 * findings — filtered by severity, status and area.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_results( \WP_REST_Request $request ) {
		$run_id = $request->get_param( 'run_id' );
		if ( null !== $run_id ) {
			$run = $this->results->get_run( (int) $run_id );
			if ( is_wp_error( $run ) ) {
				return $run;
			}
		}

		$filters = array_filter(
			array(
				'severity'  => $request->get_param( 'severity' ),
				'status'    => $request->get_param( 'status' ),
				'component' => $request->get_param( 'component' ),
			),
			function ( $v ) {
				return null !== $v;
			}
		);

		return new \WP_REST_Response(
			$this->results->get_results(
				null !== $run_id ? (int) $run_id : null,
				$filters,
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' ),
				(bool) $request->get_param( 'with_counts' )
			),
			200
		);
	}

	/**
	 * Ignore a background-monitoring finding listed in Scan Results.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_result( \WP_REST_Request $request ) {
		if ( null === $this->incremental ) {
			return ApiError::internal( 'incremental_unavailable' );
		}
		$issue = $this->incremental->ignore( (int) $request->get_param( 'id' ), (string) $request->get_param( 'status' ) );
		return is_wp_error( $issue ) ? $issue : new \WP_REST_Response( $issue, 200 );
	}

	/**
	 * Ignore several findings of Scan Results at once. The bound is checked here rather
	 * than by `maxItems`, so a request over it gets its own `too_large` answer.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ignore_results( \WP_REST_Request $request ) {
		if ( null === $this->findings_ignore ) {
			return ApiError::internal( 'findings_ignore_unavailable' );
		}
		$ids = (array) $request->get_param( 'ids' );
		if ( count( $ids ) > ScanFindingsIgnoreService::MAX_IDS ) {
			return ApiError::too_large(
				'too_many_findings',
				/* translators: %d: the most findings one request may ignore. */
				sprintf( __( 'Ignore at most %d findings per request', 'durabl' ), ScanFindingsIgnoreService::MAX_IDS ),
				array( 'max' => ScanFindingsIgnoreService::MAX_IDS )
			);
		}
		$result = $this->findings_ignore->ignore_many( $ids, (string) $request->get_param( 'status' ) );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Read a scan run's activity log, filtered and paged after a log entry ID.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_logs( \WP_REST_Request $request ) {
		$after_id = $request->get_param( 'after_id' );

		$filters = array_filter(
			array(
				'level'    => $request->get_param( 'level' ),
				'check_id' => $request->get_param( 'check_id' ),
				'event'    => $request->get_param( 'event' ),
			),
			function ( $v ) {
				return null !== $v;
			}
		);

		$result = $this->results->get_logs(
			(int) $request->get_param( 'id' ),
			$filters,
			(int) $request->get_param( 'limit' ),
			null !== $after_id ? (int) $after_id : null
		);

		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	public function get_ignored_issues( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->results->get_ignored_issues(
				(int) $request->get_param( 'page' ),
				(int) $request->get_param( 'per_page' ),
				$request->get_param( 'severity' )
			),
			200
		);
	}

	/**
	 * Set the status of a scan issue, recording an ignore rule when it is ignored.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_issue( \WP_REST_Request $request ) {
		$issue = $this->ignore_rules->update_issue_status(
			(int) $request->get_param( 'id' ),
			$request->get_param( 'status' )
		);
		return is_wp_error( $issue ) ? $issue : new \WP_REST_Response( $issue, 200 );
	}

	/**
	 * Delete a scan issue.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_issue( \WP_REST_Request $request ) {
		$result = $this->results->delete_issue( (int) $request->get_param( 'id' ) );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( array(), 200 );
	}

	/**
	 * Return the current on-disk file of a scan issue as a base64 backup.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_issue_backup( \WP_REST_Request $request ) {
		$result = $this->files->get_backup_data( (int) $request->get_param( 'id' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response(
			array(
				'filename' => $result['filename'],
				'content'  => base64_encode( $result['content'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			),
			200
		);
	}

	/**
	 * Delete the file a scan issue names, or request filesystem credentials.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_issue_file( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->files->delete_file( $id );
		if ( is_wp_error( $result ) ) {
			if ( 'needs_filesystem_credentials' === $result->get_error_code() ) {
				return new \WP_REST_Response(
					array(
						'needs_credentials' => true,
						'redirect'          => $this->credentials_url( 'delete', $id ),
					),
					200
				);
			}
			return $result;
		}
		return new \WP_REST_Response( array(), 200 );
	}

	/**
	 * One page of the files the scanner deleted whose copy can still be restored, with the
	 * total over every page.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list_deleted_files( \WP_REST_Request $request ) {
		if ( null === $this->backups ) {
			return ApiError::internal( 'backups_unavailable' );
		}

		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = max( 1, (int) $request->get_param( 'per_page' ) );
		$listed   = $this->backups->list( $page, $per_page );

		return new \WP_REST_Response(
			array(
				'files'          => array_map(
					static function ( $backup ) {
						return $backup->jsonSerialize();
					},
					$listed['files']
				),
				'total'          => $listed['total'],
				'page'           => $page,
				'per_page'       => min( ScanFileBackupService::MAX_PER_PAGE, $per_page ),
				'retention_days' => ScanFileBackupService::RETENTION_DAYS,
			),
			200
		);
	}

	/**
	 * Put a deleted file back, or request filesystem credentials.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_deleted_file( \WP_REST_Request $request ) {
		if ( null === $this->backups ) {
			return ApiError::internal( 'backups_unavailable' );
		}

		$id     = (int) $request->get_param( 'id' );
		$result = $this->backups->restore( $id );
		if ( is_wp_error( $result ) ) {
			if ( 'needs_filesystem_credentials' === $result->get_error_code() ) {
				return new \WP_REST_Response(
					array(
						'needs_credentials' => true,
						'redirect'          => $this->credentials_url( 'restore', $id ),
					),
					200
				);
			}
			return $result;
		}
		return new \WP_REST_Response( array(), 200 );
	}

	/**
	 * Deny public access to the file a public-file finding names.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function block_issue_access( \WP_REST_Request $request ) {
		if ( null === $this->block_access ) {
			return ApiError::internal( 'block_access_unavailable' );
		}

		$result = $this->block_access->block( (int) $request->get_param( 'id' ) );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Rename the administrator a risky-username finding names.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rename_issue_user( \WP_REST_Request $request ) {
		if ( null === $this->user_rename ) {
			return ApiError::internal( 'user_rename_unavailable' );
		}

		$result = $this->user_rename->rename( (int) $request->get_param( 'id' ), (string) $request->get_param( 'user_login' ) );
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Repair the file a scan issue names, or request filesystem credentials.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function repair_issue_file( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->files->repair_file( $id );
		if ( is_wp_error( $result ) ) {
			if ( 'needs_filesystem_credentials' === $result->get_error_code() ) {
				return new \WP_REST_Response(
					array(
						'needs_credentials' => true,
						'redirect'          => $this->credentials_url( 'repair', $id ),
					),
					200
				);
			}
			return $result;
		}
		return new \WP_REST_Response( array(), 200 );
	}

	private function credentials_url( string $file_action, int $issue_id ): string {
		// The prompt is registered in the network admin only, and this URL is built
		// from an admin-ajax.php request where no admin context exists — a site-admin
		// URL is a slug WordPress resolves as a plugin file path and wp_die()s on.
		return Scope::admin_url(
			Scope::NETWORK,
			'admin.php?' . http_build_query(
				array(
					'page'        => ScannerCredentialsHandler::PAGE,
					'file_action' => $file_action,
					'issue_id'    => $issue_id,
					'_wpnonce'    => wp_create_nonce( ScannerCredentialsHandler::nonce_action( $file_action, $issue_id ) ),
				)
			)
		);
	}

	/**
	 * Restore the default scan settings unless a scan is in progress.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_defaults( \WP_REST_Request $request ) {
		$result = $this->settings->restore_defaults();
		return is_wp_error( $result ) ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * The run list's filter and paging arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function runs_list_args(): array {
		return array(
			'status'   => array(
				'type' => 'string',
				'enum' => self::VALID_STATUSES,
			),
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 10,
			),
		);
	}

	/**
	 * The issue list's filter and paging arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function issues_list_args(): array {
		return array(
			'severity'    => array(
				'type' => 'string',
				'enum' => self::VALID_SEVERITIES,
			),
			'status'      => array(
				'type' => 'string',
				'enum' => self::VALID_ISSUE_STATUSES,
			),
			'type'        => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'component'   => array(
				'type' => 'string',
				'enum' => ScanIssue::COMPONENTS,
			),
			// The per-area counts cost a GROUP BY over the run; only the area tiles ask.
			'with_counts' => array(
				'type'    => 'boolean',
				'default' => false,
			),
			'page'        => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page'    => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);
	}

	/**
	 * The issue list's arguments with an optional run and no `type`: the background
	 * findings carry no check type a caller could filter on.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function results_list_args(): array {
		$args = $this->issues_list_args();
		unset( $args['type'] );

		return array(
			'run_id' => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		) + $args;
	}

	/**
	 * The run log's cursor, limit and filter arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function logs_list_args(): array {
		return array(
			'after_id' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'limit'    => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 500,
				'default' => 100,
			),
			'level'    => array(
				'type' => 'string',
				'enum' => self::VALID_LOG_LEVELS,
			),
			'check_id' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'event'    => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}

	/**
	 * The ignored issue list's paging arguments.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function ignored_issues_list_args(): array {
		return array(
			'severity' => array(
				'type' => 'string',
				'enum' => self::VALID_SEVERITIES,
			),
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
				'default' => 20,
			),
		);
	}
}
