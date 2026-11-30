<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Cron\CdnAutoSync;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\CdnFilesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Carries a scanner action on a file over to the CDN
 * ({@see ScanIssueFileService::FILE_CHANGED_HOOK}).
 *
 * A deleted file's row becomes `deleted`, a repaired one `modified` (its CDN links stop at once),
 * and the objects it left on the storage go to the server-side deletion queue
 * ({@see CdnPurgeTaskService}) without waiting for the 7-day retention. That works for any state
 * of the CDN, a lapsed subscription included; only a missing storage or a copy of the site
 * queues nothing. While delivery is on, a push is requested so a repaired file goes up under a
 * new key.
 *
 * The other way round, a file with an open malware finding ({@see CdnFilesRepository::has_open_malware()})
 * is never uploaded; one already on the storage is taken back out the same way when a full
 * scan completes or a monitoring finding turns active: `modified`, its objects queued for
 * deletion, a push requested. A closed finding needs nothing: the row is `modified` and the
 * next push uploads it again. An `ignored` one never counted.
 *
 * **Never changes the scanner's answer.** The disk operation already succeeded, so a failure
 * here is logged and swallowed.
 */
class CdnScannerBridge {

	/** Files read per page of a scan-complete check. */
	private const PAGE_SIZE = 500;

	/** @var CdnFilesRepository */
	private $files;
	/** @var CdnPurgeTaskService */
	private $purge;
	/** @var CdnAutoSync */
	private $auto_sync;

	public function __construct( CdnFilesRepository $files, CdnPurgeTaskService $purge, CdnAutoSync $auto_sync ) {
		$this->files     = $files;
		$this->purge     = $purge;
		$this->auto_sync = $auto_sync;
	}

	/**
	 * Quarantine the file's CDN row and queue its objects for deletion.
	 *
	 * @param mixed $rel_path Path of the file relative to ABSPATH (the finding's `context.file`).
	 * @param mixed $action   `repaired` or `deleted`.
	 */
	public function handle_file_changed( $rel_path = '', $action = '' ): void {
		$rel_path = ltrim( (string) $rel_path, '/' );
		if ( '' === $rel_path || ! in_array( $action, array( ScanIssueFileService::ACTION_REPAIRED, ScanIssueFileService::ACTION_DELETED ), true ) ) {
			return;
		}

		try {
			// The same identity the scanner gives a finding (`md5( context.file )`).
			$hash = md5( $rel_path );
			$key  = $this->files->quarantine_by_rel_path_hash(
				$hash,
				ScanIssueFileService::ACTION_DELETED === $action ? CdnFile::STATUS_DELETED : CdnFile::STATUS_MODIFIED,
				ScanIssueFileService::ACTION_REPAIRED === $action ? function () use ( $rel_path ): ?string {
					return $this->hash_on_disk( $rel_path );
				} : null
			);

			if ( $this->purge->enqueue_path( $hash, $key ) ) {
				$this->purge->dispatch();
			}
			$this->auto_sync->request_push_now();
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'The CDN could not be updated after a scanner file action.',
				array(
					'action'  => $action,
					'message' => $e->getMessage(),
				)
			);
		}
	}

	/**
	 * MD5 of the repaired file as it is now, how the inventory hashes it. It moves the row's
	 * `content_hash`, so an upload that read the row before the repair cannot commit its old
	 * bytes ({@see CdnFilesRepository::quarantine_by_rel_path_hash()}).
	 *
	 * @return string|null Null when the file cannot be read; the next scan then records it.
	 */
	private function hash_on_disk( string $rel_path ): ?string {
		$abs = ABSPATH . $rel_path; // The finding's path is relative to ABSPATH.
		// The inventory skips files above its size cap, so no row holds a hash for one.
		if ( ! is_file( $abs ) || ! is_readable( $abs ) || filesize( $abs ) > CdnFileInventoryService::MAX_UPLOAD_SIZE ) {
			return null;
		}
		$hash = md5_file( $abs );

		return false === $hash ? null : $hash;
	}

	/**
	 * `durabl_scan_complete`: take back out of the CDN every delivered file the finished scan
	 * left an open malware finding on.
	 *
	 * @param mixed $run_id Unused.
	 * @param mixed $status The run's final status; only a complete run is a verdict.
	 */
	public function handle_scan_complete( $run_id = 0, $status = '' ): void {
		if ( ScanRun::STATUS_COMPLETE !== $status ) {
			return;
		}

		try {
			$after = 0;
			$full  = true;
			while ( $full ) {
				$page = $this->files->page_delivered( $after, self::PAGE_SIZE );
				if ( array() === $page ) {
					break;
				}
				$after = (int) end( $page )->id;
				$full  = count( $page ) === self::PAGE_SIZE;
				$this->quarantine_open(
					array_map(
						static function ( CdnFile $file ): string {
							return $file->rel_path;
						},
						$page
					)
				);
			}
		} catch ( \Throwable $e ) {
			Logger::log_error( 'The CDN could not be checked for malware after a scan.', array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * A monitoring finding turned active: the same for its file.
	 *
	 * @param mixed $rel_path Path of the file relative to ABSPATH.
	 */
	public function handle_finding_activated( $rel_path = '' ): void {
		$rel_path = ltrim( (string) $rel_path, '/' );
		if ( '' === $rel_path ) {
			return;
		}

		try {
			$this->quarantine_open( $this->files->delivered_rel_paths( array( $rel_path ) ) );
		} catch ( \Throwable $e ) {
			Logger::log_error( 'The CDN could not be checked for malware after a finding.', array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * Quarantine the delivered files among these paths that have an open finding.
	 *
	 * @param string[] $rel_paths
	 */
	private function quarantine_open( array $rel_paths ): void {
		$by_hash = array();
		foreach ( $rel_paths as $rel_path ) {
			$by_hash[ md5( $rel_path ) ] = $rel_path;
		}
		if ( array() === $by_hash ) {
			return;
		}

		$queued = false;
		$found  = false;
		foreach ( $this->files->has_open_malware( array_keys( $by_hash ) ) as $hash ) {
			$found  = true;
			$key    = $this->files->quarantine_by_rel_path_hash( $hash, CdnFile::STATUS_MODIFIED );
			$queued = $this->purge->enqueue_path( $hash, $key ) || $queued;
		}

		if ( $queued ) {
			$this->purge->dispatch();
		}
		if ( $found ) {
			$this->auto_sync->request_push_now();
		}
	}
}
