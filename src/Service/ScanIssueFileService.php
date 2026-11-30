<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\DeleteDecision;
use Durabl\Plugin\Scanner\DeletePolicy;
use Durabl\Plugin\Scanner\FileHash\ChecksumsFetcher;
use Durabl\Plugin\Scanner\FileHash\PluginOrigin;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Tools\Diff\SequenceMatcher;
use Durabl\Plugin\Tools\Diff\SideBySideRenderer;
use Durabl\Plugin\Tools\OriginalFileFetcher;
use Durabl\Plugin\Tools\Filesystem\PathGuard;
use Durabl\Plugin\Tools\Filesystem\WpFilesystem;
use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * View/diff/backup/repair/delete the on-disk file behind a scan issue.
 */
class ScanIssueFileService {

	/**
	 * Fired once a repair or a delete has changed the file on disk: `( string $rel_path, string $action )`,
	 * the path relative to ABSPATH and {@see self::ACTION_REPAIRED} or {@see self::ACTION_DELETED}.
	 * Not fired for a refused or failed operation. {@see CdnScannerBridge} listens.
	 */
	public const FILE_CHANGED_HOOK = DURABL_PREFIX . 'scan_file_changed';

	public const ACTION_REPAIRED = 'repaired';
	public const ACTION_DELETED  = 'deleted';

	/**
	 * Basenames that must never be deleted via the scanner, regardless of context flags.
	 */
	private const PROTECTED_BASENAMES = array(
		'wp-config.php',
		'.htaccess',
	);

	private const MAX_FILE_SIZE  = 5242880; // 5 MB
	private const MAX_DIFF_LINES = 10000;

	/** @var ScanIssuesRepository */
	private $issues;
	/** @var OriginalFileFetcher */
	private $original_file_fetcher;
	/** @var PathGuard */
	private $path_guard;
	/** @var ScanRunRecount|null */
	private $recount;
	/** @var IncrementalFindingsService|null */
	private $incremental;
	/** @var PluginOrigin|null */
	private $plugin_origin;
	/** @var ChecksumsFetcher|null */
	private $checksums;

	/** @var ScanRunsRepository|null */
	private $runs;
	/** @var ScanFileBackupService|null */
	private $backups;

	public function __construct(
		ScanIssuesRepository $issues,
		OriginalFileFetcher $original_file_fetcher,
		PathGuard $path_guard,
		?ScanRunRecount $recount = null,
		?IncrementalFindingsService $incremental = null,
		?ScanRunsRepository $runs = null,
		?ScanFileBackupService $backups = null,
		?PluginOrigin $plugin_origin = null,
		?ChecksumsFetcher $checksums = null
	) {
		$this->issues                = $issues;
		$this->original_file_fetcher = $original_file_fetcher;
		$this->path_guard            = $path_guard;
		$this->recount               = $recount;
		$this->incremental           = $incremental;
		$this->runs                  = $runs;
		$this->backups               = $backups;
		$this->plugin_origin         = $plugin_origin;
		$this->checksums             = $checksums;
	}

	/**
	 * Return the contents and metadata of the file a scan issue refers to.
	 *
	 * @return array{path: mixed, size: int, modified: int|null, content: string}|\WP_Error
	 */
	public function view_file( int $id ) {
		$issue = $this->find_subject( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		if ( ! $this->is_actionable_status( $issue->status ) ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		$ctx = $issue->context ?? array();

		if ( empty( $ctx['can_view'] ) ) {
			return ApiError::validation( 'not_viewable', __( 'This issue does not support file viewing', 'durabl' ) );
		}

		$file_data = $this->read_issue_file( $ctx );
		if ( is_wp_error( $file_data ) ) {
			return $file_data;
		}

		return array(
			'path'     => $ctx['file'] ?? ltrim( (string) substr( $file_data['resolved'], strlen( $file_data['abspath'] ) ), '/' ),
			'size'     => $file_data['size'],
			'modified' => false !== $file_data['modified'] ? $file_data['modified'] : null,
			'content'  => $file_data['content'],
		);
	}

	/**
	 * Compare the file a scan issue refers to with its official original.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function view_diff( int $id ) {
		$issue = $this->find_subject( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		if ( ! $this->is_actionable_status( $issue->status ) ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		$ctx = $issue->context ?? array();

		if ( empty( $ctx['can_diff'] ) ) {
			return ApiError::validation( 'not_diffable', __( 'This issue does not support file comparison', 'durabl' ) );
		}

		$file_data = $this->read_issue_file( $ctx );
		if ( is_wp_error( $file_data ) ) {
			return $file_data;
		}

		$local     = $file_data['content'];
		$c_type    = (string) ( $ctx['c_type'] ?? '' );
		$c_name    = (string) ( $ctx['c_name'] ?? '' );
		$c_slug    = (string) ( $ctx['c_key'] ?? $c_name );
		$c_version = (string) ( $ctx['c_version'] ?? '' );
		$file      = (string) ( $ctx['file'] ?? ltrim( (string) substr( $file_data['resolved'], strlen( $file_data['abspath'] ) ), '/' ) );

		$original = $this->fetch_original( $c_type, $c_slug, $c_version, $file, (string) ( $ctx['c_bundled'] ?? '' ) );
		if ( is_wp_error( $original ) ) {
			return $original;
		}

		$a = preg_split( '/\r\n|\n/', $original );
		$b = preg_split( '/\r\n|\n/', $local );
		if ( false === $a || false === $b ) {
			Logger::log_error( 'ScanIssueFile: could not split the file into lines for the diff.', array( 'issue_id' => $id ) );
			return ApiError::internal( 'diff_failed' );
		}

		if ( count( $a ) > self::MAX_DIFF_LINES || count( $b ) > self::MAX_DIFF_LINES ) {
			return ApiError::too_large(
				'too_many_lines',
				sprintf(
					/* translators: maximum number of lines the diff viewer supports */
					__( 'The file exceeds the %d-line diff limit', 'durabl' ),
					self::MAX_DIFF_LINES
				)
			);
		}

		$has_changes = ( $original !== $local );
		$diff_html   = '';

		if ( $has_changes ) {
			$matcher   = new SequenceMatcher( $a, $b );
			$renderer  = new SideBySideRenderer();
			$diff_html = $renderer->render( $a, $b, $matcher->get_grouped_opcodes() );
		}

		return array(
			'path'        => $file,
			'size'        => $file_data['size'],
			'modified'    => false !== $file_data['modified'] ? $file_data['modified'] : null,
			'has_changes' => $has_changes,
			'diff_html'   => $diff_html,
			'c_type'      => $c_type,
			'c_name'      => $c_name,
			'c_version'   => $c_version,
		);
	}

	/**
	 * Reads the current on-disk file so the caller can offer it as a backup download
	 * before overwriting it with the repaired version.
	 *
	 * @return array{filename:string,size:int,content:string}|\WP_Error
	 */
	public function get_backup_data( int $id ) {
		$issue = $this->find_subject( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		if ( ! $this->is_actionable_status( $issue->status ) ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		$ctx = $issue->context ?? array();

		if ( ! (bool) ( $ctx['can_fix'] ?? false ) ) {
			return ApiError::validation( 'not_repairable', __( 'This issue does not support file repair', 'durabl' ) );
		}

		$file_data = $this->read_issue_file( $ctx );
		if ( is_wp_error( $file_data ) ) {
			return $file_data;
		}

		return array(
			'filename' => basename( $file_data['resolved'] ),
			'size'     => $file_data['size'],
			'content'  => $file_data['content'],
		);
	}

	public function repair_file( int $id ): ?\WP_Error {
		$issue = $this->find_subject( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		if ( ! $this->is_actionable_status( $issue->status ) ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		$ctx = $issue->context ?? array();

		if ( ! (bool) ( $ctx['can_fix'] ?? false ) ) {
			return ApiError::validation( 'not_repairable', __( 'This issue does not support file repair', 'durabl' ) );
		}

		$dest = $this->resolve_repair_path( $ctx );
		if ( is_wp_error( $dest ) ) {
			return $dest;
		}

		if ( in_array( basename( $dest ), self::PROTECTED_BASENAMES, true ) ) {
			return ApiError::permission( 'protected_file', __( 'This file is protected and cannot be repaired via the scanner', 'durabl' ) );
		}

		$stale = $this->stale_finding_error( $ctx );
		if ( null !== $stale ) {
			return $stale;
		}

		$wp_filesystem = WpFilesystem::init();
		if ( null === $wp_filesystem ) {
			// Deliberately not an `ApiError`: 200 says the request was understood and
			// the UI must now collect FTP credentials. The taxonomy has no factory
			// for it because it is not a failure — see `Api/CLAUDE.md`.
			return new \WP_Error( 'needs_filesystem_credentials', __( 'Filesystem credentials are required to repair this file.', 'durabl' ), array( 'status' => 200 ) );
		}

		$c_type    = (string) ( $ctx['c_type'] ?? '' );
		$c_slug    = (string) ( $ctx['c_key'] ?? $ctx['c_name'] ?? '' );
		$c_version = (string) ( $ctx['c_version'] ?? '' );
		$file      = (string) ( $ctx['file'] ?? '' );

		$original = $this->fetch_original( $c_type, $c_slug, $c_version, $file, (string) ( $ctx['c_bundled'] ?? '' ) );
		if ( is_wp_error( $original ) ) {
			return $original;
		}

		// The original comes over the network; a plugin or theme update finishing
		// meanwhile must not receive the old release's file. Drop what this request
		// cached so the recheck sees the disk. The core version is the one this
		// request booted with and cannot be re-read here.
		clearstatcache( true );
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( false );
		}
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
		}
		$stale = $this->stale_finding_error( $ctx );
		if ( null !== $stale ) {
			return $stale;
		}

		$dir = dirname( $dest );
		if ( ! $wp_filesystem->is_dir( $dir ) && ! $this->fs_mkdir_p( $dir, $wp_filesystem ) ) {
			return ApiError::internal( 'mkdir_failed', __( 'Could not create the target directory', 'durabl' ) );
		}

		if ( ! $wp_filesystem->put_contents( $dest, $original, FS_CHMOD_FILE ) ) {
			Logger::log_error(
				'Failed to write repaired file.',
				array(
					'issue_id' => $id,
					'file'     => $dest,
				)
			);
			return ApiError::internal( 'write_failed', __( 'The file could not be written. Your server may require FTP credentials to modify files.', 'durabl' ) );
		}

		$this->close_findings_on_file( $issue, $id, ScanIncrementalFinding::RESOLUTION_KNOWN );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
		do_action( self::FILE_CHANGED_HOOK, $file, self::ACTION_REPAIRED );

		return null;
	}

	public function delete_file( int $id ): ?\WP_Error {
		$issue = $this->find_subject( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		if ( ! $this->is_actionable_status( $issue->status ) ) {
			return ApiError::precondition( 'issue_not_actionable', __( 'This operation is not available for this issue status', 'durabl' ) );
		}

		$ctx = $issue->context ?? array();

		if ( empty( $ctx['can_delete'] ) ) {
			return ApiError::validation( 'not_deletable', __( 'This issue does not support file deletion', 'durabl' ) );
		}

		$resolved = $this->resolve_local_file( $ctx );
		if ( null === $resolved ) {
			return ApiError::not_found( 'file_not_found', __( 'The file no longer exists on disk', 'durabl' ) );
		}

		if ( ! is_file( $resolved ) ) {
			return ApiError::validation( 'not_a_file', __( 'The path does not point to a regular file', 'durabl' ) );
		}

		$abspath = $this->path_guard->get_abspath();
		if ( is_wp_error( $abspath ) ) {
			return $abspath;
		}

		$err = $this->path_guard->assert_within_root( $resolved, $abspath );
		if ( null !== $err ) {
			return $err;
		}

		$refused = $this->delete_refusal( $ctx, $resolved );
		if ( null !== $refused ) {
			return $refused;
		}

		$stale = $this->stale_finding_error( $ctx );
		if ( null !== $stale ) {
			return $stale;
		}

		$fs = WpFilesystem::init();
		if ( null === $fs ) {
			// A 200 credential prompt, like the repair path above — not a failure.
			return new \WP_Error( 'needs_filesystem_credentials', __( 'Filesystem credentials are required to delete this file', 'durabl' ), array( 'status' => 200 ) );
		}

		// No copy, no deletion: the file stays where it is when the copy cannot be made.
		if ( null === $this->backups ) {
			return ApiError::internal( 'backup_unavailable', __( 'A backup copy could not be made, so the file was not deleted', 'durabl' ) );
		}
		$backup = $this->backups->backup( $resolved, $issue->type );
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}

		if ( ! $fs->delete( $resolved ) ) {
			$this->backups->discard( $backup );
			Logger::log_error(
				'Failed to delete scan issue file.',
				array(
					'issue_id' => $id,
					'file'     => $resolved,
				)
			);
			return ApiError::internal( 'delete_failed', __( 'The file could not be deleted. Check file permissions.', 'durabl' ) );
		}

		$this->close_findings_on_file( $issue, $id, ScanIncrementalFinding::RESOLUTION_DELETED );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
		do_action( self::FILE_CHANGED_HOOK, (string) ( $ctx['file'] ?? '' ), self::ACTION_DELETED );

		return null;
	}

	private function fs_mkdir_p( string $dir, \WP_Filesystem_Base $fs ): bool {
		if ( $fs->is_dir( $dir ) ) {
			return true;
		}
		$parent = dirname( $dir );
		if ( $parent === $dir ) {
			return false;
		}
		if ( ! $this->fs_mkdir_p( $parent, $fs ) ) {
			return false;
		}
		return (bool) $fs->mkdir( $dir );
	}

	/**
	 * The issue a file action works on: a stored `scan_issues` row, or — for a negative id
	 * ({@see ScanIncrementalFinding::file_action_id()}) — an active finding of background
	 * monitoring read as the issue it would be, so the actions, their preconditions and
	 * the stale checks are one implementation for both. A monitoring finding is judged
	 * against the SHA-256 it was raised on (`content_sha256`), not an MD5 taken at a scan.
	 */
	private function find_subject( int $id ): ?ScanIssue {
		$finding_id = ScanIncrementalFinding::finding_id_of_file_action( $id );
		if ( null === $finding_id ) {
			return $this->issues->find( $id );
		}

		$finding = null !== $this->incremental ? $this->incremental->find_active( $finding_id ) : null;
		if ( null === $finding ) {
			return null;
		}

		$context                   = $finding->context;
		$context['content_sha256'] = $finding->content_sha256;

		return new ScanIssue(
			$id,
			ScanIssue::RUN_NONE,
			$finding->type,
			$finding->severity,
			ScanIssue::STATUS_NEW,
			$finding->short_message,
			$finding->long_message,
			$context,
			null,
			null,
			$finding->rel_path_hash,
			$finding->detected_at,
			$finding->last_confirmed_at
		);
	}

	/**
	 * What a repaired or deleted file closes: every finding on it, from both sources. The
	 * findings of the retained run on the file go (a scan issue takes the rest of its run's
	 * findings with it) and the run is recounted; the background findings on the file are
	 * resolved — `known` after a repair, the file is the official one again, `deleted` after
	 * a delete — so the file does not come back as a detection the moment the scan's own
	 * finding is gone, and one acted on from the detection itself is not listed twice.
	 */
	private function close_findings_on_file( ScanIssue $issue, int $id, string $resolution ): void {
		if ( null !== $this->incremental ) {
			$this->incremental->resolve_file( $issue->rel_path_hash, $resolution, time() );
		}

		$is_finding = null !== ScanIncrementalFinding::finding_id_of_file_action( $id );
		$run_id     = $issue->scan_run_id;
		if ( $is_finding ) {
			$run    = null !== $this->runs ? $this->runs->latest_closed() : null;
			$run_id = null !== $run ? $run->id : ScanIssue::RUN_NONE;
		}
		if ( $run_id <= 0 ) {
			return;
		}

		$this->issues->delete_by_run_and_rel_path_hash( $run_id, $issue->rel_path_hash, $is_finding ? 0 : $id );
		// Every finding on the file went with it, possibly of several checks.
		if ( null !== $this->recount ) {
			$this->recount->recount_run( $run_id );
		}
	}

	private function is_actionable_status( string $status ): bool {
		return ScanIssue::STATUS_NEW === $status
			|| ScanIssue::STATUS_IGNORED === $status;
	}

	/**
	 * Re-applies DeletePolicy to the file about to be deleted, whatever the stored `can_delete` says:
	 * once on the path the finding names, with the owner and manifest fact it stored (a finding stored
	 * before those existed reads as no manifest, so a component file or core file is refused until a
	 * new scan), and once on the real path, which a symlink may point at a file the finding does not
	 * name (`uploads/x.php` -> `wp-config.php`).
	 *
	 * @param array<string,mixed> $ctx      Issue context.
	 * @param string              $resolved Real path of the file.
	 */
	private function delete_refusal( array $ctx, string $resolved ): ?\WP_Error {
		$policy = DeletePolicy::for_site();

		$owner = (string) ( $ctx['c_bundled'] ?? '' );
		if ( '' === $owner ) {
			$owner = (string) ( $ctx['c_type'] ?? '' );
		}
		$named = ! empty( $ctx['real_file'] ) ? (string) $ctx['real_file'] : ABSPATH . ( $ctx['file'] ?? '' );
		$facts = array(
			'owner'      => in_array( $owner, array( 'plugin', 'theme' ), true ) ? $owner : '',
			'in_release' => isset( $ctx['in_release'] ) && is_bool( $ctx['in_release'] ) ? $ctx['in_release'] : null,
		);

		$decisions = array( $policy->decide( DeletePolicy::relative_to_root( $named ), $facts ) );

		$real = DeletePolicy::relative_to_root( $resolved );
		if ( 0 !== strcasecmp( $real, DeletePolicy::relative_to_root( $named ) ) ) {
			$decisions[] = $policy->decide( $real );
		}

		foreach ( $decisions as $decision ) {
			if ( $decision->may_offer_delete() ) {
				continue;
			}
			if ( DeleteDecision::REPAIR_ONLY === $decision->verdict() ) {
				return ApiError::permission( 'repair_only', __( 'This file belongs to an official release and cannot be deleted. Use Repair to restore the original.', 'durabl' ) );
			}
			if ( DeletePolicy::REASON_MUST_USE_INCLUDE === $decision->reason() ) {
				return ApiError::permission( 'protected_file', __( 'A must-use plugin may load this file, and without it the whole site stops, so it cannot be deleted via the scanner', 'durabl' ) );
			}
			if ( DeletePolicy::REASON_PRELOADED === $decision->reason() ) {
				return ApiError::permission( 'protected_file', __( 'PHP runs this file before WordPress loads, so deleting it would stop the whole site, this admin and Restore included. It cannot be deleted via the scanner.', 'durabl' ) );
			}
			if ( DeletePolicy::REASON_PRELOAD_UNKNOWN === $decision->reason() ) {
				return ApiError::permission( 'protected_file', __( 'PHP may run this file before WordPress loads: a setting or wp-config.php loads a file here that could not be determined. Deleting the wrong one would stop the whole site, this admin and Restore included, so it cannot be deleted via the scanner.', 'durabl' ) );
			}
			if ( DeletePolicy::REASON_UNVERIFIABLE_COMPONENT === $decision->reason() ) {
				return ApiError::permission( 'protected_file', __( 'This file belongs to a plugin or theme that has no official checksums, so it cannot be told apart from the component\'s own files and cannot be deleted via the scanner', 'durabl' ) );
			}
			return ApiError::permission( 'protected_file', __( 'This file is protected and cannot be deleted via the scanner', 'durabl' ) );
		}

		return null;
	}

	/**
	 * The real path of the file an issue context names, or null when it does not exist.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private function resolve_local_file( array $ctx ): ?string {
		$path     = ! empty( $ctx['real_file'] ) ? $ctx['real_file'] : ABSPATH . ( $ctx['file'] ?? '' );
		$resolved = realpath( $path );
		return false !== $resolved ? $resolved : null;
	}

	/**
	 * Resolves, bounds-checks, and reads the local file for an issue context.
	 *
	 * @param array<string, mixed> $ctx
	 * @return array{content:string,size:int,resolved:string,abspath:string,modified:int|false}|\WP_Error
	 */
	private function read_issue_file( array $ctx ) {
		$resolved = $this->resolve_local_file( $ctx );
		if ( null === $resolved ) {
			return ApiError::not_found( 'file_not_found', __( 'The file no longer exists on disk', 'durabl' ) );
		}

		if ( ! is_file( $resolved ) ) {
			return ApiError::validation( 'not_a_file', __( 'The path does not point to a regular file', 'durabl' ) );
		}

		$abspath = $this->path_guard->get_abspath();
		if ( is_wp_error( $abspath ) ) {
			return $abspath;
		}

		$err = $this->path_guard->assert_within_root( $resolved, $abspath );
		if ( null !== $err ) {
			return $err;
		}

		$size = filesize( $resolved );
		if ( false === $size ) {
			return ApiError::internal( 'unreadable', __( 'The file could not be read', 'durabl' ) );
		}

		if ( $size > self::MAX_FILE_SIZE ) {
			return ApiError::too_large(
				'too_large',
				sprintf(
					/* translators: file size limit in megabytes */
					__( 'The file exceeds the %d MB size limit', 'durabl' ),
					self::MAX_FILE_SIZE / 1024 / 1024
				)
			);
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$content = file_get_contents( $resolved );
		if ( false === $content ) {
			return ApiError::internal( 'unreadable', __( 'The file could not be read', 'durabl' ) );
		}

		return array(
			'content'  => $content,
			'size'     => $size,
			'resolved' => $resolved,
			'abspath'  => $abspath,
			'modified' => filemtime( $resolved ),
		);
	}

	/**
	 * Resolves the destination path for a file repair.
	 *
	 * Unlike resolve_local_file(), works even when the file does not yet exist on
	 * disk (e.g. a missing core file that was deleted by malware).
	 *
	 * @param array<string, mixed> $ctx
	 * @return string|\WP_Error Absolute destination path.
	 */
	private function resolve_repair_path( array $ctx ) {
		$abspath = $this->path_guard->get_abspath();
		if ( is_wp_error( $abspath ) ) {
			return $abspath;
		}

		// If the file exists on disk, the standard resolver handles it.
		$resolved = $this->resolve_local_file( $ctx );
		if ( null !== $resolved ) {
			$err = $this->path_guard->assert_within_root( $resolved, $abspath );
			return null !== $err ? $err : $resolved;
		}

		// File is missing — construct target from ctx['file'] relative to ABSPATH.
		$rel = ltrim( (string) ( $ctx['file'] ?? '' ), '/' );
		if ( '' === $rel ) {
			return ApiError::validation( 'no_file_path', __( 'No file path is associated with this issue', 'durabl' ) );
		}

		foreach ( explode( '/', $rel ) as $seg ) {
			if ( '..' === $seg || '' === $seg ) {
				return ApiError::validation( 'invalid_path', __( 'The specified file path is not valid for this scan', 'durabl' ) );
			}
		}

		// Prefer to resolve via the parent directory (it must exist for us to write).
		$candidate   = $abspath . $rel;
		$real_parent = realpath( dirname( $candidate ) );
		if ( false !== $real_parent ) {
			$dest = $real_parent . DIRECTORY_SEPARATOR . basename( $candidate );
			$err  = $this->path_guard->assert_within_root( $dest, $abspath );
			return null !== $err ? $err : $dest;
		}

		// Parent does not exist yet — wp_mkdir_p() will create it.
		// $abspath is a realpath()-resolved canonical path; $rel has no '..' segments.
		$err = $this->path_guard->assert_within_root( $candidate, $abspath );
		return null !== $err ? $err : $candidate;
	}

	/**
	 * Fetches the released file content from WordPress.org SVN.
	 *
	 * @param string $c_bundled The finding's c_bundled, when it names a core-bundled component.
	 * @return string|\WP_Error
	 */
	private function fetch_original( string $c_type, string $c_slug, string $c_version, string $file, string $c_bundled = '' ) {
		if ( '' === $c_version ) {
			return ApiError::validation( 'missing_version', __( 'Component version is unavailable', 'durabl' ) );
		}

		$original = null;
		if ( 'core' === $c_type ) {
			$original = $this->original_file_fetcher->core( $c_version, $file );
		} elseif ( 'plugin' === $c_type ) {
			// wordpress.org's file of the same name belongs to another package. Decided here
			// and not only by the finding's flags, which describe the scan that stored it.
			if ( null !== $this->plugin_origin && $this->plugin_origin->vendor_release( $c_slug, $c_version, PluginOrigin::plugin_dir( $c_slug ), true ) ) {
				return ApiError::validation( 'vendor_release', __( 'This plugin is updated from outside WordPress.org, so the original of its files cannot be fetched. Reinstall it from its vendor instead.', 'durabl' ) );
			}
			$refused = $this->restore_unavailable_refusal( $c_slug, $c_version, $c_bundled, $file );
			if ( null !== $refused ) {
				return $refused;
			}
			$rel      = $this->component_relative_path( $this->plugins_root(), $c_slug, $file );
			$original = $this->original_file_fetcher->plugin( $c_slug, $c_version, $rel );
		} elseif ( 'theme' === $c_type ) {
			$rel      = $this->component_relative_path( $this->themes_root( $c_slug ), $c_slug, $file );
			$original = $this->original_file_fetcher->theme( $c_slug, $c_version, $rel );
		} else {
			return ApiError::validation( 'invalid_component', __( 'The selected WordPress component type is not supported', 'durabl' ) );
		}

		// Core-bundled plugins/themes (Hello Dolly, bundled Akismet, default themes)
		// live in core.svn under the canonical wp-content/ layout, so map a relocated
		// content path back to canonical before the fallback fetch.
		if ( null === $original && ( 'plugin' === $c_type || 'theme' === $c_type ) ) {
			$canonical = $this->canonical_content_path( $file );
			if ( null !== $canonical ) {
				$original = $this->original_file_fetcher->core( get_bloginfo( 'version' ), $canonical );
			}
		}

		if ( null === $original ) {
			return ApiError::external_unavailable( 'original_unavailable', __( 'The original file could not be fetched from WordPress.org', 'durabl' ) );
		}

		return $original;
	}

	/**
	 * Refuses Diff/Repair when the plugin release the finding belongs to is now marked as not
	 * restorable from WordPress.org: the finding may predate the mark, so its stored
	 * flags still offer the actions ({@see ChecksumsFetcher::restore_unavailable()}).
	 * Cache-only — the checksums cache a scan filled, never a request at action time.
	 * A core-bundled finding restores from core.svn (its c_bundled names the component),
	 * and a file the core build ships keeps the core fallback below, so neither is
	 * refused on the standalone map's mark.
	 */
	private function restore_unavailable_refusal( string $c_slug, string $c_version, string $c_bundled, string $file ): ?\WP_Error {
		if ( null === $this->checksums || '' !== $c_bundled || $this->core_bundled_file( $file ) ) {
			return null;
		}
		if ( ! $this->checksums->restore_unavailable( $c_slug, $c_version ) ) {
			return null;
		}
		return ApiError::validation( 'restore_unavailable', __( 'This release is not available from WordPress.org, so the original of its files cannot be fetched. Reinstall the plugin from its source instead.', 'durabl' ) );
	}

	/**
	 * Whether the installed WordPress build ships the file the finding names (a bundled
	 * plugin or theme file, whose original core.svn serves even when the standalone
	 * package is unrestorable). Cache-only: the core feed a scan read.
	 */
	private function core_bundled_file( string $file ): bool {
		$canonical = $this->canonical_content_path( $file );
		if ( null === $canonical || null === $this->checksums ) {
			return false;
		}
		$core = $this->checksums->cached_core( (string) get_bloginfo( 'version' ) );
		return null !== $core && isset( $core[ $canonical ] );
	}

	/**
	 * Path of $file relative to a component root, following the live (possibly
	 * relocated) WP_PLUGIN_DIR / theme root instead of a hardcoded "wp-content/…".
	 * A security plugin (WP Ghost) can move plugins to e.g. "assets/plugins/", so
	 * the finding's data['file'] is "assets/plugins/foo/bar.php" and the SVN fetch
	 * needs the component-relative "bar.php". Returns $file unchanged when it is not
	 * under the component root (nothing to strip).
	 */
	private function component_relative_path( string $root_abs, string $slug, string $file ): string {
		$root_rel = $this->abspath_relative( $root_abs );
		if ( '' === $root_rel ) {
			return $file;
		}
		$prefix = $root_rel . '/' . $slug . '/';
		return Str::starts_with( $file, $prefix ) ? (string) substr( $file, strlen( $prefix ) ) : $file;
	}

	/**
	 * Maps an ABSPATH-relative path under the (possibly relocated) content dir to
	 * its canonical "wp-content/…" path — core.svn always ships the canonical
	 * layout regardless of a local rename. Returns null when $file is not under the
	 * content dir (e.g. a content dir outside ABSPATH) so the core fallback is
	 * skipped rather than fetching a nonexistent path.
	 */
	private function canonical_content_path( string $file ): ?string {
		$content_rel = $this->abspath_relative( $this->content_root() );
		if ( '' === $content_rel ) {
			return null;
		}
		$content_rel .= '/';
		return Str::starts_with( $file, $content_rel )
			? 'wp-content/' . substr( $file, strlen( $content_rel ) )
			: null;
	}

	/**
	 * Strips ABSPATH from an absolute path, returning a forward-slash relative path
	 * with no leading or trailing slash. '' when $abs is not under ABSPATH.
	 */
	private function abspath_relative( string $abs ): string {
		$abs     = rtrim( str_replace( '\\', '/', $abs ), '/' );
		$abspath = rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
		if ( '' === $abs || ! Str::starts_with( $abs . '/', $abspath ) ) {
			return '';
		}
		return trim( (string) substr( $abs . '/', strlen( $abspath ) ), '/' );
	}

	/**
	 * Refuses to act on a finding the site has moved past: the component was
	 * updated since the scan, or the file no longer matches its scan-time hash.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private function stale_finding_error( array $ctx ): ?\WP_Error {
		if ( $this->component_is_current( $ctx ) && $this->file_is_current( $ctx ) ) {
			return null;
		}

		return ApiError::precondition( 'scan_stale', __( 'The file or its component changed since the scan. Run a new scan before repairing or deleting this file.', 'durabl' ) );
	}

	/**
	 * A finding without a component has no version to compare. A core-bundled plugin
	 * or theme carries the core release in c_version, which a core upgrade moves
	 * without touching the component, so its own version is compared instead.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private function component_is_current( array $ctx ): bool {
		$c_type = (string) ( $ctx['c_type'] ?? '' );
		if ( '' === $c_type ) {
			return true;
		}

		$c_slug  = (string) ( $ctx['c_key'] ?? $ctx['c_name'] ?? '' );
		$bundled = (string) ( $ctx['c_bundled'] ?? '' );
		if ( 'core' === $c_type && '' !== $bundled ) {
			return $this->installed_version( $bundled, $c_slug ) === (string) ( $ctx['c_component_version'] ?? '' );
		}

		return $this->installed_version( $c_type, $c_slug ) === (string) ( $ctx['c_version'] ?? '' );
	}

	/**
	 * Compares the file with the `file_md5` recorded when the finding was stored
	 * (CheckFinding::with_file_md5()), or with its size and mtime when it was too
	 * large or unreadable to hash. A finding stored without one predates the check
	 * and is refused, since nothing proves the file is the one scanned.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private function file_is_current( array $ctx ): bool {
		// A background finding records the SHA-256 of the bytes it analysed.
		$sha256 = (string) ( $ctx['content_sha256'] ?? '' );
		if ( '' !== $sha256 ) {
			$resolved = $this->resolve_local_file( $ctx );

			return null !== $resolved && hash_file( 'sha256', $resolved ) === $sha256;
		}

		if ( ! array_key_exists( 'file_md5', $ctx ) ) {
			return false;
		}

		$recorded = $ctx['file_md5'];
		$resolved = $this->resolve_local_file( $ctx );

		if ( null === $recorded ) {
			return null === $resolved;
		}
		if ( '' === $recorded ) {
			$stat = (string) ( $ctx['file_stat'] ?? '' );
			return '' !== $stat && null !== $resolved && CheckFinding::file_stat( $resolved ) === $stat;
		}

		return null !== $resolved && md5_file( $resolved ) === $recorded;
	}

	/**
	 * Version of the component as installed now, or null when it is not installed.
	 * Plugin slugs follow ScanFileClassifier: the directory name, or for a
	 * single-file plugin its TextDomain, else the file name.
	 */
	protected function installed_version( string $c_type, string $c_slug ): ?string {
		if ( 'core' === $c_type ) {
			return (string) get_bloginfo( 'version' );
		}

		if ( 'theme' === $c_type ) {
			$theme = wp_get_theme( $c_slug );
			return $theme->exists() ? (string) $theme->get( 'Version' ) : null;
		}

		if ( 'plugin' === $c_type ) {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( get_plugins() as $plugin_file => $data ) {
				$parts = explode( '/', (string) $plugin_file );
				if ( count( $parts ) > 1 ) {
					$slug = $parts[0];
				} else {
					$text_domain = trim( (string) ( $data['TextDomain'] ?? '' ) );
					$slug        = '' !== $text_domain ? $text_domain : basename( (string) $plugin_file, '.php' );
				}
				if ( $slug === $c_slug ) {
					return (string) ( $data['Version'] ?? '' );
				}
			}
		}

		return null;
	}

	/**
	 * Absolute plugins root (WP_PLUGIN_DIR). Extracted as a seam so tests can supply
	 * a fixture layout without redefining the WP_* constants.
	 */
	protected function plugins_root(): string {
		return defined( 'WP_PLUGIN_DIR' )
			? WP_PLUGIN_DIR
			: rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/wp-content/plugins';
	}

	/**
	 * Absolute themes root for a stylesheet (get_theme_root). Seam for tests.
	 */
	protected function themes_root( string $stylesheet ): string {
		return function_exists( 'get_theme_root' )
			? (string) get_theme_root( $stylesheet )
			: rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/wp-content/themes';
	}

	/**
	 * Absolute content root (WP_CONTENT_DIR). Seam for tests.
	 */
	protected function content_root(): string {
		return defined( 'WP_CONTENT_DIR' )
			? WP_CONTENT_DIR
			: rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/wp-content';
	}
}
