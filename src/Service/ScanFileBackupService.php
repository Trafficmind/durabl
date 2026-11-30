<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanFileBackup;
use Durabl\Plugin\Repository\ScanFileBackupsRepository;
use Durabl\Plugin\Tools\Filesystem\PathGuard;
use Durabl\Plugin\Tools\Filesystem\PrivateStorage;
use Durabl\Plugin\Tools\Filesystem\WpFilesystem;

defined( 'ABSPATH' ) || exit;

/**
 * The restorable copy the scanner takes before it deletes a file.
 *
 * A copy of a possibly infected file is itself a hazard, so it is never kept as code: the
 * bytes are compressed (base64 where zlib is missing) and stored in the plugin's private
 * tree under a random 128-bit name with no extension, the file's own path living only in
 * the database row. A deletion without a copy does not happen — {@see self::backup()}
 * answers an error and the caller leaves the file where it is.
 */
class ScanFileBackupService {

	/** Cron hook of the hourly expiry purge. */
	public const PURGE_HOOK = DURABL_PREFIX . 'purge_scan_file_backups';

	/** How long a copy can be restored. */
	public const RETENTION_DAYS = 30;

	/** Largest file that is copied; a bigger one is not deleted from the scanner. */
	public const MAX_FILE_BYTES = 52428800;

	/** Bytes all stored copies may hold together. */
	public const MAX_TOTAL_BYTES = 209715200;

	/** Directory of the copies under the plugin's private tree. */
	public const DIRECTORY = 'scan-backups';

	/** Copies one page of the Deleted Files list holds unless the caller asks for another size. */
	public const DEFAULT_PER_PAGE = 25;

	/** Most copies one page of the Deleted Files list may hold. */
	public const MAX_PER_PAGE = 100;

	/** Records one purge pass removes at most. */
	private const PURGE_BATCH = 100;

	/**
	 * Peak memory a copy or a restore costs, in file sizes: measured at 4.0 for incompressible
	 * data (the file, its compressed form, the blob and its prefixed copy are alive together).
	 */
	private const MEMORY_FACTOR = 4;

	/** First byte of a stored blob: gzip, or base64 when zlib is missing. */
	private const FORMAT_GZIP   = 'g';
	private const FORMAT_BASE64 = 'b';

	/** @var ScanFileBackupsRepository */
	private $backups;

	/** @var PathGuard */
	private $path_guard;

	public function __construct( ScanFileBackupsRepository $backups, PathGuard $path_guard ) {
		$this->backups    = $backups;
		$this->path_guard = $path_guard;
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::PURGE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::PURGE_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::PURGE_HOOK );
	}

	/**
	 * Copy a file before it is deleted.
	 *
	 * @param string $path         Real path of the file.
	 * @param string $finding_type Type of the finding that led to the deletion.
	 * @return ScanFileBackup|\WP_Error The record, or an error that means: do not delete.
	 */
	public function backup( string $path, string $finding_type ) {
		$size = is_file( $path ) ? filesize( $path ) : false;
		if ( false === $size ) {
			return ApiError::internal( 'backup_unreadable', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}
		if ( $size > self::MAX_FILE_BYTES ) {
			return ApiError::too_large( 'backup_too_large', __( 'The file is too large to back up, so it was not deleted. Remove it manually if you are sure.', 'durabl' ) );
		}

		if ( $this->backups->stored_bytes() + $size > self::MAX_TOTAL_BYTES ) {
			$this->purge_now();
			if ( $this->backups->stored_bytes() + $size > self::MAX_TOTAL_BYTES ) {
				return ApiError::too_large( 'backup_quota_exceeded', __( 'There is no room left for another backup copy, so the file was not deleted. Backups expire after 30 days.', 'durabl' ) );
			}
		}

		if ( ! $this->memory_allows( $size ) ) {
			return ApiError::too_large( 'backup_memory_limit', __( 'The file is too large to back up within this server\'s PHP memory limit, so it was not deleted. Remove it manually if you are sure.', 'durabl' ) );
		}

		$directory = PrivateStorage::ensure_dir( self::DIRECTORY );
		$this->write_listing_guard( $directory );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- the plugin's own folder, written by PHP.
		if ( ! is_writable( $directory ) ) {
			Logger::log_error( 'The scanner backup folder is not writable.' );
			return ApiError::internal( 'backup_not_writable', __( 'The backup folder is not writable by the web server, so the file was not deleted. Check the ownership of wp-content/durabl.', 'durabl' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$content = file_get_contents( $path );
		if ( false === $content ) {
			return ApiError::internal( 'backup_unreadable', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}

		try {
			$token = bin2hex( random_bytes( 16 ) );
		} catch ( \Exception $e ) {
			return ApiError::internal( 'backup_failed', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}

		$blob = $this->encode( $content );
		$file = $this->blob_path( $token );
		// No LOCK_EX: the name is unique to this copy, so nothing else writes it, and some network filesystems refuse the lock and fail the write.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's private tree, written by PHP itself.
		$written = @file_put_contents( $file, $blob );
		if ( strlen( $blob ) !== $written ) {
			$this->remove_blob( $token );
			Logger::log_error( 'A scanner backup copy could not be written.', array( 'file' => $path ) );
			return ApiError::internal( 'backup_failed', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- owner-only, best effort.
		@chmod( $file, 0600 );

		$perms = fileperms( $path );
		$id    = $this->backups->insert(
			array(
				'token'        => $token,
				'file_path'    => $path,
				'size'         => strlen( $content ),
				'sha256'       => hash( 'sha256', $content ),
				'file_mode'    => false === $perms ? 0 : ( $perms & 0777 ),
				'finding_type' => $finding_type,
				'deleted_by'   => get_current_user_id(),
				'expires_at'   => gmdate( 'Y-m-d H:i:s', time() + self::RETENTION_DAYS * DAY_IN_SECONDS ),
				'created_at'   => current_time( 'mysql', true ),
			)
		);
		if ( null === $id ) {
			$this->remove_blob( $token );
			return ApiError::internal( 'backup_failed', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}

		$record = $this->backups->find( $id );
		if ( null === $record ) {
			$this->remove_blob( $token );
			return ApiError::internal( 'backup_failed', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}

		return $record;
	}

	/** Drop a copy whose file was not deleted after all. */
	public function discard( ScanFileBackup $backup ): void {
		$this->backups->delete( $backup->id );
		$this->remove_blob( $backup->token );
	}

	/**
	 * One page of the copies that can still be restored, newest first, and how many there are
	 * in all: every copy is reachable by paging, none is hidden behind a cap.
	 *
	 * @param int $page     1-based page; below 1 reads as 1.
	 * @param int $per_page Copies per page, kept within 1 and MAX_PER_PAGE.
	 * @return array{files:ScanFileBackup[],total:int}
	 */
	public function list( int $page = 1, int $per_page = self::DEFAULT_PER_PAGE ): array {
		$page     = max( 1, $page );
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$now      = current_time( 'mysql', true );

		return array(
			'files' => $this->backups->list_stored( $now, $per_page, ( $page - 1 ) * $per_page ),
			'total' => $this->backups->count_stored( $now ),
		);
	}

	/**
	 * Put a deleted file back where it was.
	 *
	 * Never over an existing file, never into a folder that is gone, and only from a copy
	 * whose bytes still match the digest taken when it was made.
	 *
	 * @return \WP_Error|null Null when restored; `needs_filesystem_credentials` (status 200) asks the caller for them.
	 */
	public function restore( int $id ): ?\WP_Error {
		$backup = $this->backups->find( $id );
		if ( null === $backup ) {
			return ApiError::not_found( 'not_found', __( 'The selected file backup could not be found', 'durabl' ) );
		}

		if ( ScanFileBackup::STATE_STORED !== $backup->state ) {
			return ApiError::precondition( 'backup_not_restorable', __( 'This file was already restored', 'durabl' ) );
		}
		if ( $backup->expires_at <= current_time( 'mysql', true ) ) {
			return ApiError::precondition( 'backup_expired', __( 'This backup has expired', 'durabl' ) );
		}

		$target = $this->restore_target( $backup );
		if ( is_wp_error( $target ) ) {
			return $target;
		}

		if ( ! $this->memory_allows( $backup->size ) ) {
			return ApiError::too_large( 'restore_memory_limit', __( 'The file is too large to restore within this server\'s PHP memory limit', 'durabl' ) );
		}

		$content = $this->read_blob( $backup );
		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$fs = WpFilesystem::init();
		if ( null === $fs ) {
			return new \WP_Error( 'needs_filesystem_credentials', __( 'Filesystem credentials are required to restore this file.', 'durabl' ), array( 'status' => 200 ) );
		}

		// Claim the copy before writing, so two concurrent restores cannot both write.
		if ( ! $this->backups->mark_restored( $backup->id, current_time( 'mysql', true ) ) ) {
			return ApiError::precondition( 'backup_not_restorable', __( 'This file was already restored', 'durabl' ) );
		}

		if ( ! $fs->put_contents( $target, $content, FS_CHMOD_FILE ) ) {
			$this->backups->reopen( $backup->id );
			Logger::log_error( 'A scanner backup copy could not be restored.', array( 'file' => $target ) );
			return ApiError::internal( 'restore_failed', __( 'The file could not be written. Check file permissions.', 'durabl' ) );
		}
		if ( $backup->file_mode > 0 ) {
			$fs->chmod( $target, $backup->file_mode );
		}

		$this->remove_blob( $backup->token );

		return null;
	}

	/** Remove the copies past their retention period; runs hourly, once per network. */
	public function purge_expired(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_SCAN_FILE_BACKUPS_PURGE,
			HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS,
			function (): void {
				$this->purge_now();
			}
		);
	}

	private function purge_now(): void {
		foreach ( $this->backups->find_expired( current_time( 'mysql', true ), self::PURGE_BATCH ) as $backup ) {
			// A copy whose bytes cannot be removed keeps its row, so the next pass tries again instead of leaving bytes nothing refers to.
			if ( ! $this->remove_blob( $backup->token ) ) {
				Logger::log_error( 'An expired scanner backup copy could not be removed.', array( 'id' => $backup->id ) );
				continue;
			}
			$this->backups->delete( $backup->id );
		}
	}

	/**
	 * The path the file goes back to: its own, inside the install, in a folder that exists.
	 *
	 * @return string|\WP_Error
	 */
	private function restore_target( ScanFileBackup $backup ) {
		$dir = realpath( dirname( $backup->file_path ) );
		if ( false === $dir || ! is_dir( $dir ) ) {
			return ApiError::precondition( 'restore_directory_missing', __( 'The folder this file was in no longer exists, so it was not restored', 'durabl' ) );
		}

		$abspath = $this->path_guard->get_abspath();
		if ( is_wp_error( $abspath ) ) {
			return $abspath;
		}
		$err = $this->path_guard->assert_within_root( $dir, $abspath );
		if ( null !== $err ) {
			return $err;
		}

		$target = $dir . '/' . basename( $backup->file_path );
		if ( file_exists( $target ) || is_link( $target ) ) {
			return ApiError::precondition( 'restore_target_exists', __( 'A file already exists at this path, so nothing was restored', 'durabl' ) );
		}

		return $target;
	}

	/**
	 * The stored bytes, checked against the digest taken when the copy was made.
	 *
	 * @return string|\WP_Error
	 */
	private function read_blob( ScanFileBackup $backup ) {
		$file = $this->blob_path( $backup->token );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's private tree.
		$blob = is_file( $file ) ? @file_get_contents( $file ) : false;
		if ( false === $blob ) {
			return ApiError::not_found( 'backup_missing', __( 'The backup copy is no longer on disk', 'durabl' ) );
		}

		$content = $this->decode( $blob );
		if ( null === $content || hash( 'sha256', $content ) !== $backup->sha256 ) {
			return ApiError::internal( 'backup_corrupt', __( 'The backup copy is damaged and was not restored', 'durabl' ) );
		}

		return $content;
	}

	private function encode( string $content ): string {
		if ( function_exists( 'gzencode' ) ) {
			$packed = gzencode( $content, 6 );
			if ( false !== $packed ) {
				return self::FORMAT_GZIP . $packed;
			}
		}
		return self::FORMAT_BASE64 . base64_encode( $content ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the copy from being readable code, not obfuscation.
	}

	private function decode( string $blob ): ?string {
		$format = substr( $blob, 0, 1 );
		$body   = (string) substr( $blob, 1 );

		if ( self::FORMAT_GZIP === $format && function_exists( 'gzdecode' ) ) {
			$content = gzdecode( $body );
			return false === $content ? null : $content;
		}
		if ( self::FORMAT_BASE64 === $format ) {
			$content = base64_decode( $body, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads the format written above.
			return false === $content ? null : $content;
		}

		return null;
	}

	private function blob_path( string $token ): string {
		return PrivateStorage::ensure_dir( self::DIRECTORY ) . '/' . $token;
	}

	/** Whether the bytes are gone afterwards (already absent counts). */
	private function remove_blob( string $token ): bool {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $token ) ) {
			return true;
		}
		$file = PrivateStorage::root() . '/' . self::DIRECTORY . '/' . $token;
		if ( ! is_file( $file ) ) {
			return true;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink -- the plugin's private tree.
		return @unlink( $file );
	}

	/**
	 * An `index.html` in the folder of the copies: the tree's guard is an `.htaccess` that nginx
	 * never reads, and a server that lists directories would otherwise show every token.
	 */
	private function write_listing_guard( string $directory ): void {
		$index = $directory . '/' . PrivateStorage::GUARD_INDEX;
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's private tree.
			@file_put_contents( $index, '<!-- silence is golden -->' );
		}
	}

	/**
	 * Whether a copy or restore of `$bytes` fits in what is left of the PHP memory limit. A fatal
	 * error cannot be caught, and it would end the request mid-operation. Core's own admin
	 * ceiling is asked for first, where the host lets a script raise it.
	 */
	private function memory_allows( int $bytes ): bool {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return true;
		}

		return memory_get_usage( true ) + $bytes * self::MEMORY_FACTOR <= $limit;
	}
}
