<?php

namespace Durabl\Plugin\Api;

use Durabl\Plugin\Access\Scope;
use Durabl\Plugin\Service\DatabaseBackupService;
use Durabl\Plugin\Service\DatabaseReplaceService;
use Durabl\Plugin\Service\DatabaseStorageService;
use Durabl\Plugin\Service\DiskUsageService;
use Durabl\Plugin\Service\SteppedStorageJob;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Database (TM-3009): the storage overview, the database backups and Find and
 * replace of the installation.
 *
 * Network-scoped on every route, reads included: the figures describe the one
 * filesystem and the one database the whole network shares, a backup is that whole
 * database, and the tab is rendered in the network admin only. Nothing here measures,
 * backs up or restores inside the request — the work is booked and answered with 202,
 * and its steps run in the background ({@see SteppedStorageJob},
 * {@see \Durabl\Plugin\Service\DatabaseOperationsService}). The backup download and the
 * preview's CSV are not routes here: REST cannot stream a file
 * ({@see \Durabl\Plugin\Admin\BackupDownloadHandler}, {@see \Durabl\Plugin\Admin\ReplacePreviewCsvHandler}).
 */
class DatabaseController extends RestController {

	/** @var DiskUsageService */
	private $disk_usage;

	/** @var DatabaseStorageService */
	private $db_storage;

	/** @var DatabaseBackupService */
	private $backups;

	/** @var DatabaseReplaceService */
	private $replace;

	/** A backup id in a route. */
	private const BACKUP_ID = '(?P<id>\\d{8}-\\d{6}-[0-9a-f]{16})';

	public function __construct( DiskUsageService $disk_usage, DatabaseStorageService $db_storage, DatabaseBackupService $backups, DatabaseReplaceService $replace ) {
		parent::__construct();
		$this->rest_base  = 'database';
		$this->disk_usage = $disk_usage;
		$this->db_storage = $db_storage;
		$this->backups    = $backups;
		$this->replace    = $replace;
	}

	public function register_routes(): void {
		$network = $this->require_all( Scope::requires( Scope::NETWORK ) );

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/storage',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_storage' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/storage/refresh',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'refresh_storage' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/disk-usage',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'recalculate_disk_usage' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/backups',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_backups' ),
					'permission_callback' => $network,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_backup' ),
					'permission_callback' => $network,
					'args'                => array(
						'tables'    => array(
							'required'          => true,
							'validate_callback' => array( self::class, 'valid_tables' ),
						),
						'compress'  => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'skip_logs' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_backups' ),
					'permission_callback' => $network,
					'args'                => array(
						'ids' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/backups/rescan',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rescan_backups' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/backups/upload',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'upload_backup_chunk' ),
					'permission_callback' => $network,
					'args'                => array(
						'upload_id' => array(
							'required' => true,
							'type'     => 'string',
							'pattern'  => '^[0-9a-f]{8,32}$',
						),
						'name'      => array(
							'type'              => 'string',
							'default'           => '',
							// Not sanitize_file_name(), which rewrites `x.sql.gz` to `x.sql_.gz`.
							'sanitize_callback' => 'sanitize_text_field',
						),
						'offset'    => array(
							'required' => true,
							'type'     => 'integer',
							'minimum'  => 0,
						),
						'last'      => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'data'      => array(
							'required' => true,
							'type'     => 'string',
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/backups/' . self::BACKUP_ID . '/restore',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'restore_backup' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/backups/' . self::BACKUP_ID . '/log',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_backup_log' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/backup-schedule',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_backup_schedule' ),
					'permission_callback' => $network,
					'args'                => array(
						'enabled'   => array(
							'required' => true,
							'type'     => 'boolean',
						),
						'frequency' => array(
							'required' => true,
							'type'     => 'string',
							'enum'     => array( 'daily', 'weekly', 'monthly' ),
						),
						'day'       => array(
							'type' => array( 'integer', 'null' ),
						),
						'time'      => array(
							'required' => true,
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => 23,
						),
						'keep'      => array(
							'required' => true,
							'type'     => 'integer',
							'enum'     => array( 3, 5, 10, 20 ),
						),
						'tables'    => array(
							'default'           => 'all',
							'validate_callback' => array( self::class, 'valid_tables' ),
						),
						'compress'  => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'skip_logs' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
			)
		);

		$this->register_replace_routes( $network );
	}

	/**
	 * Find and replace: the columns, the preview, the replacement, the Change history with
	 * its Undo, Restore backup and log.
	 *
	 * @param callable(): (bool|\WP_Error) $network The network-scoped permission callback.
	 */
	private function register_replace_routes( callable $network ): void {
		$base = '/' . $this->rest_base . '/replace';

		register_rest_route(
			$this->namespace,
			$base . '/columns',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_replace_columns' ),
					'permission_callback' => $network,
					'args'                => array(
						'tables' => array(
							'default'           => 'all',
							'validate_callback' => array( self::class, 'valid_tables' ),
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/job',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_replace_job' ),
					'permission_callback' => $network,
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/preview',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'start_replace_preview' ),
					'permission_callback' => $network,
					'args'                => array(
						// The text exactly as typed: sanitising it would search for something else.
						'find'         => array(
							'required' => true,
							'type'     => 'string',
						),
						'replace'      => array(
							'type'    => 'string',
							'default' => '',
						),
						'matchCase'    => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'wholeWords'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'regex'        => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'serialized'   => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'tables'       => array(
							'default'           => 'all',
							'validate_callback' => array( self::class, 'valid_tables' ),
						),
						'columns'      => array(
							'default'           => 'all',
							'validate_callback' => array( self::class, 'valid_columns' ),
						),
						'rowsPerBatch' => array(
							'type'    => 'integer',
							'default' => 5000,
							'minimum' => DatabaseReplaceService::BATCH_MIN,
							'maximum' => DatabaseReplaceService::BATCH_MAX,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/preview/matches',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_replace_matches' ),
					'permission_callback' => $network,
					'args'                => array(
						'page' => array(
							'type'    => 'integer',
							'default' => 1,
							'minimum' => 1,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/apply',
			array(
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'apply_replace' ),
					'permission_callback' => $network,
					'args'                => array(
						'previewId' => array(
							'required' => true,
							'type'     => 'string',
							'pattern'  => '^[0-9a-f]{16}$',
						),
						'backup'    => array(
							'type'    => 'boolean',
							'default' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			$base . '/history',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_replace_history' ),
					'permission_callback' => $network,
				),
			)
		);

		foreach (
			array(
				'undo'    => array( \WP_REST_Server::CREATABLE, 'undo_replace' ),
				'restore' => array( \WP_REST_Server::CREATABLE, 'restore_replace_backup' ),
				'log'     => array( \WP_REST_Server::READABLE, 'get_replace_log' ),
			) as $action => $route
		) {
			register_rest_route(
				$this->namespace,
				$base . '/' . self::BACKUP_ID . '/' . $action,
				array(
					array(
						'methods'             => $route[0],
						'callback'            => array( $this, $route[1] ),
						'permission_callback' => $network,
					),
				)
			);
		}
	}

	/**
	 * `columns`: `all`, or a list of `table.column` names. Only compared with the columns
	 * the database reports, never written into a statement.
	 *
	 * @param mixed $value
	 */
	public static function valid_columns( $value ): bool {
		if ( 'all' === $value ) {
			return true;
		}
		if ( ! is_array( $value ) || array() === $value ) {
			return false;
		}
		foreach ( $value as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[A-Za-z0-9_$]{1,64}\.[^.]{1,64}$/', $name ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The text columns of the tables.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_replace_columns( $request ) {
		return self::answer( $this->replace->columns( $request->get_param( 'tables' ) ) );
	}

	/**
	 * The operation in progress and the last preview. Polled while an operation runs.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_replace_job( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->replace->job(), 200 );
	}

	/**
	 * Preview changes: 202 once the dry run is booked, 400 for a Find the form must fix,
	 * 409 while another operation runs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function start_replace_preview( $request ) {
		$input = array();
		foreach ( array( 'find', 'replace', 'matchCase', 'wholeWords', 'regex', 'serialized', 'tables', 'columns', 'rowsPerBatch' ) as $field ) {
			$input[ $field ] = $request->get_param( $field );
		}

		return $this->operation_started( $this->replace->preview( $input ) );
	}

	/**
	 * One page of the preview's matches.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_replace_matches( $request ) {
		return self::answer( $this->replace->matches( (int) $request->get_param( 'page' ) ) );
	}

	/**
	 * Replace: 202, or 409 for a preview that is not the last one or while another
	 * operation runs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply_replace( $request ) {
		return $this->operation_started( $this->replace->apply( (string) $request->get_param( 'previewId' ), (bool) $request->get_param( 'backup' ) ) );
	}

	/**
	 * The Change history, newest first.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_replace_history( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->replace->history(), 200 );
	}

	/**
	 * Undo a replacement: 202, 404 for one that is gone, 409.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo_replace( $request ) {
		return $this->operation_started( $this->replace->undo( (string) $request->get_param( 'id' ) ) );
	}

	/**
	 * Restore a replacement's safety backup: 202, 404 once the backup is gone, 409.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_replace_backup( $request ) {
		return $this->operation_started( $this->replace->restore( (string) $request->get_param( 'id' ) ) );
	}

	/**
	 * A replacement's log, oldest event first.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_replace_log( $request ) {
		return self::answer( $this->replace->log( (string) $request->get_param( 'id' ) ) );
	}

	/**
	 * A read's answer: 200 with the data, or the refusal.
	 *
	 * @param array<string,mixed>|\WP_Error $result
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function answer( $result ) {
		return $result instanceof \WP_Error ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * `tables`: `all`, or a list of table names.
	 *
	 * @param mixed $value
	 */
	public static function valid_tables( $value ): bool {
		if ( 'all' === $value ) {
			return true;
		}
		if ( ! is_array( $value ) || array() === $value ) {
			return false;
		}
		foreach ( $value as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/^[A-Za-z0-9_$]{1,64}$/', $name ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The backups, the operation in progress, the schedule and the figures beside them.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_backups( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->backups->view(), 200 );
	}

	/**
	 * Back up now: 202 once the backup is booked, 409 while another operation runs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_backup( $request ) {
		$started = $this->backups->create(
			$request->get_param( 'tables' ),
			(bool) $request->get_param( 'compress' ),
			(bool) $request->get_param( 'skip_logs' )
		);

		return $this->operation_started( $started );
	}

	/**
	 * Delete one backup or several: `ids` comma-separated.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_backups( $request ) {
		$non_empty = static function ( string $id ): bool {
			return '' !== $id;
		};
		$ids       = array_values( array_filter( array_map( 'trim', explode( ',', (string) $request->get_param( 'ids' ) ) ), $non_empty ) );
		$deleted   = $this->backups->delete( $ids );
		if ( $deleted instanceof \WP_Error ) {
			return $deleted;
		}

		return new \WP_REST_Response( $deleted, 200 );
	}

	/**
	 * Restore a backup: 202, 404 for a backup that is gone, 409 while another operation runs.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function restore_backup( $request ) {
		return $this->operation_started( $this->backups->restore( (string) $request->get_param( 'id' ) ) );
	}

	/**
	 * Read the backup folder again.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function rescan_backups( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response( $this->backups->rescan(), 200 );
	}

	/**
	 * A backup's log, oldest event first.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_backup_log( $request ) {
		$log = $this->backups->log( (string) $request->get_param( 'id' ) );

		return $log instanceof \WP_Error ? $log : new \WP_REST_Response( $log, 200 );
	}

	/**
	 * Save the schedule with the backup options it takes its backups with.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function update_backup_schedule( $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			$this->backups->update_schedule(
				array(
					'enabled'   => $request->get_param( 'enabled' ),
					'frequency' => $request->get_param( 'frequency' ),
					'day'       => $request->get_param( 'day' ),
					'time'      => $request->get_param( 'time' ),
					'keep'      => $request->get_param( 'keep' ),
					'tables'    => $request->get_param( 'tables' ),
					'compress'  => $request->get_param( 'compress' ),
					'skip_logs' => $request->get_param( 'skip_logs' ),
				)
			),
			200
		);
	}

	/**
	 * One chunk of an uploaded backup, base64 in `data`; the last one checks the file.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function upload_backup_chunk( $request ) {
		$data = base64_decode( (string) $request->get_param( 'data' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary file chunk carried in JSON
		if ( false === $data ) {
			return ApiError::validation( 'durabl_backup_upload_chunk', __( 'The upload chunk could not be read', 'durabl' ) );
		}

		$result = $this->backups->upload_chunk(
			(string) $request->get_param( 'upload_id' ),
			(string) $request->get_param( 'name' ),
			(int) $request->get_param( 'offset' ),
			$data,
			(bool) $request->get_param( 'last' )
		);

		return $result instanceof \WP_Error ? $result : new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Answer a started operation with 202 and how it stands.
	 *
	 * @param true|\WP_Error $started
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function operation_started( $started ) {
		if ( $started instanceof \WP_Error ) {
			return $started;
		}

		return new \WP_REST_Response( array( 'operation' => $this->backups->view()['operation'] ), 202 );
	}

	/**
	 * Files on disk and Database storage, each with its job status. Polled every second
	 * while either job runs.
	 *
	 * @param \WP_REST_Request $request
	 */
	public function get_storage( $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return new \WP_REST_Response(
			array(
				'disk'    => $this->disk_usage->view(),
				'storage' => $this->db_storage->view(),
			),
			200
		);
	}

	/**
	 * Database storage's Refresh: 202 once the measurement is booked, 409 while one is
	 * already running.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function refresh_storage( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return self::booked( $this->db_storage );
	}

	/**
	 * Files on disk's Recalculate: 202 once the walk is booked, 409 while one is already
	 * running.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recalculate_disk_usage( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return self::booked( $this->disk_usage );
	}

	/**
	 * Start a job and answer for it.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function booked( SteppedStorageJob $job ) {
		$started = $job->request();
		if ( $started instanceof \WP_Error ) {
			return $started;
		}

		return new \WP_REST_Response( array( 'status' => SteppedStorageJob::STATUS_RUNNING ), 202 );
	}
}
