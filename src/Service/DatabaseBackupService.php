<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Time;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\DatabaseTableSizes;
use Durabl\Plugin\Tools\Database\BackupDirectory;
use Durabl\Plugin\Tools\Database\BackupLogView;
use Durabl\Plugin\Tools\Database\BackupSchedule;
use Durabl\Plugin\Tools\Database\BackupStore;
use Durabl\Plugin\Tools\Database\OperationFailure;
use Durabl\Plugin\Tools\Database\RestoreRunner;
use Durabl\Plugin\Tools\Database\SqlDumpFormat;
use Durabl\Plugin\Tools\Filesystem\Stream;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Database backups on Tools → Database (TM-3009): the list, Back up now, Restore, Delete,
 * the schedule, Upload backup and the download — everything the screen asks of them. The
 * work itself runs in the background ({@see DatabaseOperationsService}); the files are
 * {@see BackupStore}'s.
 *
 * **Network-scoped throughout.** One database per installation, so one set of backups,
 * one schedule (a network option, read in the main site's time zone) and one hourly
 * check, run under {@see NetworkJobGuard::JOB_DB_BACKUP} on whichever blog ticks first.
 *
 * **What is kept.** After each scheduled backup the scheduled ones beyond the schedule's
 * count are deleted; manual and uploaded backups are never deleted on their own; safety
 * backups go after {@see self::SAFETY_RETENTION_SECONDS}.
 */
class DatabaseBackupService {

	/** The schedule: {@see BackupSchedule::normalize()}. */
	public const OPTION_SCHEDULE = DURABL_PREFIX . 'backup_schedule';

	/** The hourly check: scheduled backups, retention, lost steps. */
	public const TICK_HOOK = DURABL_PREFIX . 'db_backup_tick';

	/** The same check, booked once for the moment the next scheduled backup is due. */
	public const DUE_HOOK = DURABL_PREFIX . 'db_backup_due';

	/** Safety backups older than this are deleted. */
	public const SAFETY_RETENTION_SECONDS = 30 * DAY_IN_SECONDS;

	/** Leftover unfinished files older than this are deleted while nothing runs. */
	private const LEFTOVER_SECONDS = DAY_IN_SECONDS;

	/** How long a completed check suppresses the next one across the network. */
	private const TICK_WINDOW_SECONDS = 10 * MINUTE_IN_SECONDS;

	/** Unpacked bytes per gzip member of a repacked upload. */
	private const MEMBER_BYTES = 33554432;

	/** Bytes an uploaded file is read in while it is checked. */
	private const SCAN_PIECE_BYTES = 1048576;

	/** An uploaded gzip may unpack to 100 times its size, and always to at least this much. */
	private const MAX_UNPACKED_FLOOR = 1073741824;

	/** Largest upload chunk accepted, decoded. */
	public const MAX_CHUNK_BYTES = 8 * 1048576;

	/**
	 * The largest request body assumed to pass the web server: nginx refuses a bigger one
	 * with 413 by default (`client_max_body_size 1m`), and PHP cannot see that limit.
	 */
	private const SERVER_BODY_LIMIT = 1048576;

	/** What a chunk's request carries besides the base64 data: the form fields and the JSON around it. */
	private const UPLOAD_ENVELOPE_BYTES = 16384;

	/** Chunks are whole multiples of this. */
	private const UPLOAD_CHUNK_STEP = 65536;

	/** @var BackupStore */
	private $store;

	/** @var DatabaseOperationsService */
	private $operations;

	/** @var DatabaseStorageService */
	private $storage;

	/**
	 * Test seam: replaces {@see DatabaseTableSizes::read()}.
	 *
	 * @var (callable(): (array<int,array{name:string,engine:string,rows:int,data:int,index:int}>|null))|null
	 */
	private $tables_source;

	public function __construct( BackupStore $store, DatabaseOperationsService $operations, DatabaseStorageService $storage ) {
		$this->store      = $store;
		$this->operations = $operations;
		$this->storage    = $storage;
	}

	/**
	 * Test seam: the tables and their sizes, as {@see DatabaseTableSizes::read()} answers.
	 *
	 * @param callable(): (array<int,array{name:string,engine:string,rows:int,data:int,index:int}>|null) $source
	 */
	public function use_tables_source( callable $source ): void {
		$this->tables_source = $source;
	}

	/**
	 * Everything the backup cards show.
	 *
	 * @return array<string,mixed>
	 */
	public function view(): array {
		$operations = $this->operations->view();
		$backups    = $this->store->all();
		$schedule   = $this->stored_schedule();
		$next       = BackupSchedule::next( $schedule, time(), self::zone() );

		$last = null;
		foreach ( $backups as $backup ) {
			if ( BackupStore::TYPE_SAFETY !== $backup['type'] ) {
				$last = $backup['created_at'];
				break;
			}
		}

		return array(
			'backups'            => array_map( array( self::class, 'present' ), $backups ),
			'operation'          => $operations['operation'],
			'last_operation'     => $operations['last_operation'],
			'schedule'           => self::public_schedule( $schedule ),
			'last_backup_at'     => $last,
			'next_scheduled_at'  => null !== $next ? gmdate( 'Y-m-d H:i:s', $next ) : null,
			'database_size'      => $this->storage->total_bytes(),
			'upload_chunk_bytes' => self::upload_chunk_bytes( (string) ini_get( 'post_max_size' ) ),
		);
	}

	/**
	 * The size of an upload chunk, before base64, whose request fits both the web server's
	 * default body limit and PHP's `post_max_size`: base64 makes a chunk a third larger.
	 * `post_max_size` of 0 sets no limit.
	 */
	public static function upload_chunk_bytes( string $post_max_size ): int {
		$limit = self::SERVER_BODY_LIMIT;
		$post  = wp_convert_hr_to_bytes( $post_max_size );
		if ( $post > 0 ) {
			$limit = min( $limit, $post );
		}

		$chunk = intdiv( max( 0, $limit - self::UPLOAD_ENVELOPE_BYTES ) * 3, 4 );
		$chunk = intdiv( $chunk, self::UPLOAD_CHUNK_STEP ) * self::UPLOAD_CHUNK_STEP;

		return max( self::UPLOAD_CHUNK_STEP, $chunk );
	}

	/**
	 * Back up now.
	 *
	 * @param string|string[] $tables `all` or table names.
	 * @return true|\WP_Error
	 */
	public function create( $tables, bool $compress, bool $skip_logs ) {
		return $this->start_backup( $tables, $compress, $skip_logs, array( 'type' => BackupStore::TYPE_MANUAL ) );
	}

	/**
	 * Delete backups.
	 *
	 * @param string[] $ids
	 * @return array{deleted:int}|\WP_Error
	 */
	public function delete( array $ids ) {
		$operation = $this->operations->current();
		// The backup being restored and the safety backup the running operation takes or
		// would undo with, as in {@see self::sweep()}.
		$in_use = null !== $operation ? array( (string) ( $operation['safety_id'] ?? '' ) ) : array();
		if ( null !== $operation && DatabaseOperationsService::TYPE_RESTORE === $operation['type'] ) {
			$in_use[] = (string) $operation['target'];
		}
		$in_use = array_filter(
			$in_use,
			static function ( string $value ): bool {
				return '' !== $value && '0' !== $value;
			}
		);
		if ( array() !== array_intersect( array_map( 'strval', $ids ), $in_use ) ) {
			return ApiError::precondition( 'durabl_backup_in_use', __( 'This backup is in use by the operation running now and cannot be deleted', 'durabl' ) );
		}

		$deleted = 0;
		foreach ( array_unique( $ids ) as $id ) {
			if ( null !== $this->store->find( (string) $id ) && $this->store->delete( (string) $id ) ) {
				++$deleted;
				do_action( DatabaseOperationsService::EVENT_ACTION, 'database.backup.deleted', array( 'backup' => (string) $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
			}
		}

		return array( 'deleted' => $deleted );
	}

	/**
	 * Restore a backup: the safety backup first, then the swap — both in the background.
	 *
	 * @param string|null $replacement The Change history entry whose safety backup this is.
	 * @return true|\WP_Error 404 for a backup that is gone, 409 while another operation
	 *                        runs or where the database user may not rename tables.
	 */
	public function restore( string $id, ?string $replacement = null ) {
		$manifest = $this->store->find( $id );
		if ( null === $manifest ) {
			return self::not_found();
		}
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $this->operations->busy() ) {
			return DatabaseOperationsService::busy_error();
		}

		$refused = RestoreRunner::probe();
		if ( null !== $refused ) {
			Logger::log_warning( '[db_tools] Restore refused: tables cannot be renamed.', array( 'error' => $refused ) );

			return ApiError::precondition( 'durabl_restore_unsupported', __( 'The database user of this site may not create or rename tables, which a restore needs. Ask your host to grant the CREATE, ALTER and DROP privileges.', 'durabl' ) );
		}

		$live = $this->table_sizes();
		if ( null === $live ) {
			return self::tables_unreadable();
		}

		// A table backed up as structure only keeps its rows through the restore, so the
		// safety backup has nothing of it to keep.
		$names  = array_diff( array_column( (array) $manifest['tables'], 'name' ), (array) ( $manifest['skipped_data'] ?? array() ) );
		$safety = array_values(
			array_filter(
				$live,
				static function ( array $table ) use ( $names ): bool {
					return in_array( $table['name'], $names, true );
				}
			)
		);

		$needed = (int) ( $manifest['raw_bytes'] ?? 0 ) + (int) ( 0.5 * self::bytes_of( $safety ) );
		if ( ! self::has_room( $needed ) ) {
			return self::no_room();
		}

		return $this->operations->start_restore( $manifest, $safety, $replacement );
	}

	/**
	 * The backups the folder holds, read again.
	 *
	 * @return array{backups:array<int,array<string,mixed>>}
	 */
	public function rescan(): array {
		return array( 'backups' => array_map( array( self::class, 'present' ), $this->store->all() ) );
	}

	/**
	 * A backup's log.
	 *
	 * @return array{events:array<int,array{at:string,event:string,details:string[]}>}|\WP_Error
	 */
	public function log( string $id ) {
		if ( null === $this->store->find( $id ) ) {
			return self::not_found();
		}

		return array( 'events' => array_map( array( BackupLogView::class, 'present' ), $this->store->log( $id ) ) );
	}

	/**
	 * Save the schedule and the backup options it takes its backups with.
	 *
	 * @param array<string,mixed> $input
	 * @return array{schedule:array<string,mixed>,next_scheduled_at:?string}
	 */
	public function update_schedule( array $input ): array {
		NetworkOptions::unprime( self::OPTION_SCHEDULE );
		$before   = $this->stored_schedule();
		$schedule = BackupSchedule::normalize( $input );
		$now      = time();
		$zone     = self::zone();

		// The slot already past is not owed when the timing is new — switching a schedule
		// on at 3:05 does not take a backup for 3:00 — but an edit that leaves the timing as
		// it was (the count kept, the tables) must not drop the 3:00 backup still owed.
		$same = (bool) $before['enabled'] && (bool) $schedule['enabled'];
		foreach ( array( 'frequency', 'day', 'time' ) as $field ) {
			$same = $same && $before[ $field ] === $schedule[ $field ];
		}
		$schedule['last_run'] = $same ? (int) $before['last_run'] : BackupSchedule::slot_on_or_before( $schedule, $now, $zone );
		NetworkOptions::update( self::OPTION_SCHEDULE, $schedule, false );

		$next = BackupSchedule::next( $schedule, $now, $zone );
		self::book_due( $next );
		do_action( DatabaseOperationsService::EVENT_ACTION, 'database.backup.schedule_changed', array( 'enabled' => $schedule['enabled'] ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return array(
			'schedule'          => self::public_schedule( $schedule ),
			'next_scheduled_at' => null !== $next ? gmdate( 'Y-m-d H:i:s', $next ) : null,
		);
	}

	/**
	 * One chunk of an uploaded backup. The chunks arrive in order; the last one checks the
	 * file and lists it as an uploaded backup.
	 *
	 * @return array{received:int,backup?:array<string,mixed>}|\WP_Error
	 */
	public function upload_chunk( string $upload_id, string $name, int $offset, string $data, bool $last ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $this->operations->busy() ) {
			return DatabaseOperationsService::busy_error();
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{8,32}$/', $upload_id ) ) {
			return ApiError::validation( 'durabl_backup_upload_id', __( 'The upload could not be identified', 'durabl' ) );
		}
		if ( strlen( $data ) > self::MAX_CHUNK_BYTES ) {
			return ApiError::too_large( 'durabl_backup_upload_chunk', __( 'The upload chunk is too large', 'durabl' ) );
		}
		if ( null === $this->store->dir() ) {
			return ApiError::internal( 'durabl_backup_dir', __( 'The backup folder could not be created. Check that wp-content is writable.', 'durabl' ) );
		}

		if ( ! self::has_room( 2 * strlen( $data ) ) ) {
			return self::no_room();
		}

		$path = $this->store->path( $upload_id . '.upload' );
		if ( 0 === $offset ) {
			if ( 1 !== preg_match( '/\.sql(?:\.gz)?$/i', $name ) ) {
				return self::upload_invalid();
			}
			$handle = @fopen( $path, 'wb' );
		} else {
			clearstatcache( true, $path );
			if ( ! is_file( $path ) || (int) filesize( $path ) !== $offset ) {
				return ApiError::precondition( 'durabl_backup_upload_order', __( 'The upload was interrupted. Upload the file again.', 'durabl' ) );
			}
			$handle = @fopen( $path, 'ab' );
		}
		if ( false === $handle ) {
			return ApiError::internal( 'durabl_backup_upload_write', __( 'The upload could not be saved. Check that wp-content is writable.', 'durabl' ) );
		}
		$written = fwrite( $handle, $data );
		fclose( $handle );
		if ( strlen( $data ) !== $written ) {
			@unlink( $path );

			return ApiError::internal( 'durabl_backup_upload_write', __( 'The upload could not be saved. The disk may be full.', 'durabl' ) );
		}

		$received = $offset + (int) $written;
		if ( ! $last ) {
			return array( 'received' => $received );
		}

		$backup = $this->accept_upload( $path, $name );
		if ( $backup instanceof \WP_Error ) {
			@unlink( $path );

			return $backup;
		}

		return array(
			'received' => $received,
			'backup'   => self::present( $backup ),
		);
	}

	/**
	 * What the download serves: the file, the name the browser saves it under, its type.
	 *
	 * @return array{path:string,filename:string,type:string,bytes:int}|\WP_Error
	 */
	public function download( string $id ) {
		$manifest = $this->store->find( $id );
		if ( null === $manifest ) {
			return self::not_found();
		}
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}

		$user = wp_get_current_user();
		$this->store->append_log( $id, 'downloaded', array( 'by' => $user->exists() ? (string) $user->user_login : '' ) );
		do_action( DatabaseOperationsService::EVENT_ACTION, 'database.backup.downloaded', array( 'backup' => $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$host  = (string) wp_parse_url( is_multisite() ? network_home_url() : home_url(), PHP_URL_HOST );
		$host  = trim( (string) preg_replace( '/[^a-z0-9.-]+/', '-', strtolower( $host ) ), '-.' );
		$stamp = ( new \DateTimeImmutable( (string) $manifest['created_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( self::zone() )->format( 'Y-m-d-Hi' );
		$path  = $this->store->path( (string) $manifest['file'] );

		return array(
			'path'     => $path,
			'filename' => 'durabl-backup-' . ( '' !== $host ? $host : 'site' ) . '-' . $stamp . ( (bool) $manifest['compressed'] ? '.sql.gz' : '.sql' ),
			'type'     => (bool) $manifest['compressed'] ? 'application/gzip' : 'application/sql',
			'bytes'    => (int) filesize( $path ),
		);
	}

	/**
	 * The hourly check: take the scheduled backup that is due, keep a lost step moving,
	 * delete old safety backups and leftover files.
	 */
	public function tick(): void {
		$this->operations->keep_running();

		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_DB_BACKUP,
			self::TICK_WINDOW_SECONDS,
			function (): void {
				$this->run_schedule();
				$this->sweep();
			}
		);
	}

	/**
	 * The check booked for the moment a scheduled backup is due. Outside the hourly
	 * check's window — a tick a few minutes earlier must not push the backup an hour late —
	 * but under a lock of its own, so two blogs' due events never both start one.
	 */
	public function due(): void {
		NamedLock::with_network(
			'db_backup_due',
			0,
			function (): void {
				$this->run_schedule();
			}
		);
	}

	/** Book the hourly check on the current blog — every blog books it, see `CronRegistry`. */
	public static function schedule(): void {
		if ( false !== wp_next_scheduled( self::TICK_HOOK ) ) {
			return;
		}

		if ( false === wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::TICK_HOOK ) ) {
			Logger::log_warning( '[db_tools] Hourly backup check could not be booked.' );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::TICK_HOOK );
		Cron::unschedule_hook( self::DUE_HOOK );
	}

	/**
	 * Start a backup with the options given.
	 *
	 * @param string|string[]     $tables
	 * @param array<string,mixed> $meta
	 * @return true|\WP_Error
	 */
	private function start_backup( $tables, bool $compress, bool $skip_logs, array $meta ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $this->operations->busy() ) {
			return DatabaseOperationsService::busy_error();
		}

		$live = $this->table_sizes();
		if ( null === $live ) {
			return self::tables_unreadable();
		}

		// A restore's own work tables are never backed up; they live only while it runs.
		$live = array_values(
			array_filter(
				$live,
				static function ( array $table ): bool {
					return ! RestoreRunner::is_work_table( $table['name'] );
				}
			)
		);
		if ( 'all' === $tables ) {
			$chosen = $live;
		} else {
			// The tables a chosen one references come along: without them no restore of the
			// backup would run.
			$wanted = array_flip( RestoreRunner::with_referenced( array_map( 'strval', (array) $tables ), RestoreRunner::foreign_keys() ) );
			$chosen = array_values(
				array_filter(
					$live,
					static function ( array $table ) use ( $wanted ): bool {
						return isset( $wanted[ $table['name'] ] );
					}
				)
			);
		}
		if ( array() === $chosen ) {
			return ApiError::validation( 'durabl_backup_no_tables', __( 'Choose at least one table to back up', 'durabl' ) );
		}

		$skip = $skip_logs ? DatabaseStorageService::log_tables( array_column( $chosen, 'name' ) ) : array();
		$data = array_values(
			array_filter(
				$chosen,
				static function ( array $table ) use ( $skip ): bool {
					return ! in_array( $table['name'], $skip, true );
				}
			)
		);
		if ( ! self::has_room( (int) ( self::bytes_of( $data ) * ( $compress ? 0.5 : 1.1 ) ) ) ) {
			return self::no_room();
		}

		return $this->operations->start_backup( $chosen, $compress, $skip, $meta );
	}

	/** Take the scheduled backup whose slot has come and is not taken yet. */
	private function run_schedule(): void {
		NetworkOptions::unprime( self::OPTION_SCHEDULE );
		$schedule = $this->stored_schedule();
		if ( ! (bool) $schedule['enabled'] || BlogScope::multi_network() ) {
			return;
		}

		$now  = time();
		$zone = self::zone();
		$slot = BackupSchedule::slot_on_or_before( $schedule, $now, $zone );
		if ( $slot <= (int) $schedule['last_run'] ) {
			self::book_due( BackupSchedule::next( $schedule, $now, $zone ) );
			return;
		}

		// Another operation running postpones the backup to the next check.
		if ( $this->operations->busy() ) {
			return;
		}

		$started = $this->start_backup(
			$schedule['tables'],
			(bool) $schedule['compress'],
			(bool) $schedule['skip_logs'],
			array(
				'type' => BackupStore::TYPE_SCHEDULED,
				'keep' => (int) $schedule['keep'],
			)
		);
		if ( $started instanceof \WP_Error ) {
			Logger::log_warning( '[db_tools] Scheduled backup could not start.', array( 'error' => $started->get_error_message() ) );
			if ( 'durabl_db_busy' === $started->get_error_code() ) {
				return;
			}
			do_action( DatabaseOperationsService::BACKUP_FAILED_HOOK, $started->get_error_message(), OperationFailure::CODE_UNEXPECTED ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		$schedule['last_run'] = $slot;
		NetworkOptions::update( self::OPTION_SCHEDULE, $schedule, false );
		self::book_due( BackupSchedule::next( $schedule, $now, $zone ) );
	}

	/** Delete expired safety backups and, while nothing runs, files no backup owns. */
	private function sweep(): void {
		$now       = time();
		$operation = $this->operations->current();
		$in_use    = null !== $operation ? array( (string) $operation['target'], (string) ( $operation['safety_id'] ?? '' ) ) : array();
		foreach ( $this->store->all() as $backup ) {
			$created = strtotime( $backup['created_at'] . ' UTC' );
			if ( BackupStore::TYPE_SAFETY === $backup['type'] && false !== $created && $now - $created > self::SAFETY_RETENTION_SECONDS && ! in_array( $backup['id'], $in_use, true ) ) {
				$this->store->delete( (string) $backup['id'] );
			}
		}

		if ( null !== $operation ) {
			return;
		}
		foreach ( $this->store->leftovers() as $path => $modified ) {
			if ( $now - $modified > self::LEFTOVER_SECONDS ) {
				@unlink( $path );
			}
		}
		RestoreRunner::drop_leftovers();
	}

	/**
	 * Check an uploaded file and list it: a Durabl backup, whole, for this table prefix.
	 *
	 * @return array<string,mixed>|\WP_Error The manifest.
	 */
	private function accept_upload( string $path, string $name ) {
		global $wpdb;

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- the whole file is read once, here
		}
		$repacked = $path . '.repack';
		$scan     = self::scan_upload( $path, $repacked );
		if ( null === $scan ) {
			@unlink( $repacked );

			return self::upload_invalid();
		}

		if ( $scan['prefix'] !== (string) $wpdb->base_prefix ) {
			@unlink( $repacked );

			return ApiError::unprocessable(
				'durabl_backup_upload_prefix',
				/* translators: 1: table prefix of the backup, 2: table prefix of this site. */
				sprintf( __( 'This backup uses the table prefix %1$s, and this site uses %2$s', 'durabl' ), $scan['prefix'], $wpdb->base_prefix )
			);
		}

		// A compressed upload is kept as the repacked copy, whose members the restore seeks to.
		if ( $scan['compressed'] ) {
			@unlink( $path );
			$path = $repacked;
		}
		// The size was read before the last chunk was appended; PHP caches it.
		clearstatcache( true, $path );
		$id       = BackupStore::new_id();
		$file     = $id . ( $scan['compressed'] ? '.sql.gz' : '.sql' );
		$user     = wp_get_current_user();
		$manifest = array(
			'id'           => $id,
			'created_at'   => gmdate( 'Y-m-d H:i:s' ),
			'created_by'   => $user->exists() ? (int) $user->ID : null,
			'type'         => BackupStore::TYPE_UPLOADED,
			'reason'       => null,
			'file'         => $file,
			'compressed'   => $scan['compressed'],
			'bytes'        => (int) filesize( $path ),
			'raw_bytes'    => $scan['raw'],
			'members'      => $scan['members'],
			'sha256'       => (string) hash_file( 'sha256', $path ),
			'tables'       => $scan['tables'],
			'skipped_data' => $scan['skipped'],
			'keyless'      => array(),
			'prefix'       => $scan['prefix'],
			'source'       => array(
				'name'       => sanitize_text_field( wp_basename( $name ) ),
				'created_at' => $scan['created_at'],
				'site'       => $scan['site'],
				'versions'   => $scan['versions'],
			),
			'versions'     => DatabaseOperationsService::versions(),
			'warnings'     => array(),
			'status'       => 'complete',
		);

		if ( ! @rename( $path, $this->store->path( $file ) ) || ! $this->store->save( $manifest ) ) {
			$this->store->delete( $id );

			return ApiError::internal( 'durabl_backup_upload_write', __( 'The upload could not be saved. Check that wp-content is writable.', 'durabl' ) );
		}

		$this->store->append_log(
			$id,
			'uploaded',
			array(
				'by'   => $user->exists() ? (string) $user->user_login : '',
				'name' => $manifest['source']['name'],
			)
		);
		do_action( DatabaseOperationsService::EVENT_ACTION, 'database.backup.uploaded', array( 'backup' => $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		return $manifest;
	}

	/**
	 * Read an uploaded file through: its header, the rows of each table, its size unpacked
	 * and whether it ends with the end mark. Null when it is not a whole Durabl backup.
	 *
	 * A compressed file is written again at the same time into `$repack` as a run of gzip
	 * members of {@see self::MEMBER_BYTES} each, with where each one starts — what lets a
	 * restore resume unpacking without inflating everything before it again (one `gzip`
	 * stream from elsewhere has a single member).
	 *
	 * @return array{compressed:bool,prefix:string,created_at:string,site:string,versions:string,raw:int,members:array<int,array{0:int,1:int}>,skipped:string[],tables:array<int,array{name:string,rows:int}>}|null
	 */
	private static function scan_upload( string $path, string $repack ): ?array {
		$probe = @fopen( $path, 'rb' );
		if ( false === $probe ) {
			return null;
		}
		$magic = (string) Stream::read( $probe, 2 );
		fclose( $probe );

		$compressed = "\x1f\x8b" === $magic;
		$handle     = $compressed ? @gzopen( $path, 'rb' ) : @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return null;
		}
		$writer  = null;
		$flushed = true;
		$skipped = array();
		$members = array();
		$member  = PHP_INT_MAX;

		$head    = '';
		$raw     = 0;
		$rows    = array();
		$current = null;
		$last    = '';
		$inside  = false;
		// A gzip file that unpacks far beyond any database dump is a bomb, not a backup.
		$limit = $compressed ? max( self::MAX_UNPACKED_FLOOR, 100 * (int) filesize( $path ) ) : PHP_INT_MAX;
		try {
			while ( true ) {
				// Read in bounded pieces: one row can be many megabytes, and a whole line
				// held in memory at once is what a crafted file would aim at.
				$line = $compressed ? gzgets( $handle, self::SCAN_PIECE_BYTES ) : fgets( $handle, self::SCAN_PIECE_BYTES );
				if ( false === $line ) {
					break;
				}
				if ( $compressed ) {
					// A new member at a line boundary once the current one is full.
					if ( null === $writer || ( $member >= self::MEMBER_BYTES && ! $inside ) ) {
						if ( null !== $writer && false === gzclose( $writer ) ) {
							return null;
						}
						clearstatcache( true, $repack );
						$members[] = array( file_exists( $repack ) ? (int) filesize( $repack ) : 0, $raw );
						$writer    = @gzopen( $repack, 'ab6' );
						$member    = 0;
						if ( false === $writer ) {
							return null;
						}
					}
					if ( gzwrite( $writer, $line ) !== strlen( $line ) ) {
						return null;
					}
					$member += strlen( $line );
				}
				$raw += strlen( $line );
				if ( $raw > $limit ) {
					return null;
				}
				if ( strlen( $head ) < 8192 ) {
					$head .= $line;
				}

				// The rest of a line longer than one piece: its start has been looked at.
				$continued = $inside;
				$inside    = "\n" !== substr( $line, -1 );
				if ( $continued ) {
					continue;
				}

				$trimmed = rtrim( $line, "\r\n" );
				if ( 0 === strpos( $trimmed, '-- Table ' ) && SqlDumpFormat::STRUCTURE_ONLY === substr( $trimmed, -strlen( SqlDumpFormat::STRUCTURE_ONLY ) ) ) {
					$skipped[] = (string) substr( $trimmed, strlen( '-- Table ' ), -strlen( SqlDumpFormat::STRUCTURE_ONLY ) );
				}
				if ( '' !== $trimmed ) {
					$last = $trimmed;
				}

				if ( '(' === substr( $trimmed, 0, 1 ) && null !== $current ) {
					++$rows[ $current ];
				} else {
					$target  = SqlDumpFormat::statement_table( $trimmed );
					$current = null;
					if ( null !== $target ) {
						if ( ! isset( $rows[ $target[0] ] ) ) {
							$rows[ $target[0] ] = 0;
						}
						$current = 'insert' === $target[1] ? $target[0] : null;
					}
				}
				if ( ! $inside && ';' === substr( $trimmed, -1 ) ) {
					$current = null;
				}
			}
		} finally {
			if ( $compressed ) {
				gzclose( $handle );
				// A repacked copy whose last member was not flushed whole would not unpack.
				if ( is_resource( $writer ) && false === gzclose( $writer ) ) {
					$flushed = false;
				}
			} else {
				fclose( $handle );
			}
		}
		if ( ! $flushed ) {
			return null;
		}

		$header = SqlDumpFormat::parse_header( $head );
		if ( null === $header || SqlDumpFormat::END_MARK !== $last || array() === $rows ) {
			return null;
		}
		foreach ( array_keys( $rows ) as $table ) {
			if ( 0 !== strpos( (string) $table, $header['prefix'] ) ) {
				return null;
			}
		}

		$tables = array();
		foreach ( $rows as $table => $count ) {
			$tables[] = array(
				'name' => (string) $table,
				'rows' => $count,
			);
		}

		return array(
			'compressed' => $compressed,
			'prefix'     => $header['prefix'],
			'created_at' => $header['created_at'],
			'site'       => $header['site'],
			'versions'   => $header['versions'],
			'raw'        => $raw,
			'members'    => $members,
			'skipped'    => array_values( array_intersect( $skipped, array_keys( $rows ) ) ),
			'tables'     => $tables,
		);
	}

	/**
	 * The tables under the prefix with their sizes, as the backup engine takes them.
	 *
	 * @return array<int,array{name:string,rows:int,data:int,index:int}>|null
	 */
	private function table_sizes(): ?array {
		$tables = null !== $this->tables_source ? call_user_func( $this->tables_source ) : DatabaseTableSizes::read();
		if ( ! is_array( $tables ) ) {
			return null;
		}

		return array_map(
			static function ( array $table ): array {
				return array(
					'name'  => (string) $table['name'],
					'rows'  => (int) $table['rows'],
					'data'  => (int) $table['data'],
					'index' => (int) $table['index'],
				);
			},
			$tables
		);
	}

	/**
	 * The saved schedule, normalised.
	 *
	 * @return array<string,mixed>
	 */
	private function stored_schedule(): array {
		return BackupSchedule::normalize( NetworkOptions::get( self::OPTION_SCHEDULE, null ) );
	}

	/**
	 * A backup as the list shows it.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array<string,mixed>
	 */
	public static function present( array $manifest ): array {
		return array(
			'id'         => (string) $manifest['id'],
			'created_at' => (string) $manifest['created_at'],
			'reason'     => is_array( $manifest['reason'] ?? null ) ? $manifest['reason'] : null,
			'bytes'      => (int) $manifest['bytes'],
			'tables'     => count( (array) $manifest['tables'] ),
			'type'       => (string) $manifest['type'],
			'compressed' => (bool) $manifest['compressed'],
		);
	}

	/**
	 * The schedule as the screen edits it, without the bookkeeping.
	 *
	 * @param array<string,mixed> $schedule
	 * @return array<string,mixed>
	 */
	private static function public_schedule( array $schedule ): array {
		unset( $schedule['last_run'] );

		return $schedule;
	}

	/** Book the due check once, for the moment the next scheduled backup is due. */
	private static function book_due( ?int $at ): void {
		Cron::unschedule_hook( self::DUE_HOOK );
		if ( null !== $at ) {
			wp_schedule_single_event( $at + MINUTE_IN_SECONDS, self::DUE_HOOK );
		}
	}

	/**
	 * The main site's time zone — the schedule's, whichever blog runs the check.
	 */
	public static function zone(): \DateTimeZone {
		if ( ! is_multisite() || is_main_site() ) {
			return Time::timezone();
		}

		switch_to_blog( (int) get_current_site()->blog_id );
		try {
			return Time::timezone();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * The size of some tables, data and indexes.
	 *
	 * @param array<int,array{data:int,index:int}> $tables
	 */
	private static function bytes_of( array $tables ): int {
		$bytes = 0;
		foreach ( $tables as $table ) {
			$bytes += (int) $table['data'] + (int) $table['index'];
		}

		return $bytes;
	}

	/** Whether the backup folder's disk has `$bytes` free; true where PHP cannot tell. */
	private static function has_room( int $bytes ): bool {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return true;
		}
		$dir  = BackupDirectory::root();
		$free = @disk_free_space( is_dir( $dir ) ? $dir : WP_CONTENT_DIR );

		return false === $free || $free >= $bytes;
	}

	private static function no_room(): \WP_Error {
		return ApiError::precondition( 'durabl_backup_disk_space', __( 'There is not enough free disk space for this operation', 'durabl' ) );
	}

	/**
	 * The refusal on an installation running several networks. A backup is the whole
	 * database — every network's accounts, tokens and settings — and a restore replaces the
	 * shared tables, while each network is a tenant of its own with its own super
	 * administrators; no network's administrator may read or roll back another's.
	 */
	private static function multi_network_refusal(): ?\WP_Error {
		if ( ! BlogScope::multi_network() ) {
			return null;
		}

		return ApiError::precondition( 'durabl_backup_multi_network', __( 'Database backups are not available on an installation that runs several networks: a backup holds every network\'s data', 'durabl' ) );
	}

	private static function not_found(): \WP_Error {
		return ApiError::not_found( 'durabl_backup_not_found', __( 'This backup no longer exists', 'durabl' ) );
	}

	private static function tables_unreadable(): \WP_Error {
		return ApiError::internal( 'durabl_backup_tables', __( 'The list of database tables could not be read', 'durabl' ) );
	}

	private static function upload_invalid(): \WP_Error {
		return ApiError::unprocessable( 'durabl_backup_upload_invalid', __( 'Only complete Durabl backups (.sql or .sql.gz) can be uploaded', 'durabl' ) );
	}
}
