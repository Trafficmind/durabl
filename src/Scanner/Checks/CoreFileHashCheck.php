<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Hardening\FolderProtection;
use Durabl\Plugin\Hardening\HardeningSettings;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

class CoreFileHashCheck extends AbstractFileHashCheck {

	/**
	 * Core files excluded from both hash-check (phase 1) and unknown-file detection (phase 2).
	 *
	 * The wp-includes/version.php file ships with locale-specific content in non-en_US release packages.
	 * Checksums differ between locales, causing false positives when the site language is changed
	 * after installation.  The file is still covered by FileContentMalwareCheck.
	 */
	private const LOCALE_VARIANT_FILES = array( 'wp-includes/version.php' );

	/**
	 * Root files that belong to the site rather than to a release, so their absence from
	 * the checksums says nothing: the configuration, and the `.htaccess` WordPress writes
	 * its own permalink rules into (`save_mod_rewrite_rules()`). Never reported as unknown
	 * and therefore never offered for deletion, and never verified either: a feed entry
	 * for one of them is ignored, so no checksum can mark it `known` and take it out of
	 * FileContentMalwareCheck (`.htaccess` is in FileIndexCheck::SCANNED_FILENAMES).
	 */
	private const SITE_ROOT_FILES = array( 'wp-config.php', 'wp-config-local.php', '.htaccess' );

	public function id(): string {
		return ScanSettings::CHECK_CORE_FILE_HASH;
	}

	public function label(): string {
		return __( 'Verifying WordPress core file integrity', 'durabl' );
	}

	protected function emit_findings(): bool {
		return ScanGeneral::is_enabled( ScanGeneral::OPTION_CORE_FILE_HASH );
	}

	/**
	 * Two-phase execution with per-file timeout support.
	 *
	 * Phase 1 — compare all checksums against disk (modified, deleted, oversized).
	 *   Supports mid-scan resumption via file_offset.
	 *
	 * Phase 2 — query the file index for unknown files (known_file = 0) in the
	 *   WordPress root, wp-admin/, and wp-includes/ directories.  Runs immediately
	 *   after phase 1 when the timer allows; deferred to the next loopback otherwise.
	 *
	 * State shapes:
	 *   Phase 1 in progress: array{phase: 1, version: string, file_offset: int,
	 *                              modified: string[], deleted: string[], oversized: string[]}
	 *   Phase 2 pending:     array{phase: 2, version: string,
	 *                              modified: string[], deleted: string[], oversized: string[]}
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		// Use the version recorded in state so both phases use identical checksums,
		// even if WordPress is updated between requests.
		$version = is_array( $state )
			? (string) ( $state['version'] ?? get_bloginfo( 'version' ) )
			: get_bloginfo( 'version' );

		$checksums = $this->fetcher->core( $version );
		if ( null === $checksums ) {
			Logger::log_warning(
				'Core file integrity check skipped: checksums unavailable from WP.org.',
				array( 'version' => $version )
			);
			return $this->complete_unverified( array() );
		}

		// Without a complete file-index walk, every un-walked file would appear
		// deleted.  scan_known_files() returns empty while the index is incomplete,
		// so the check would finish with zero findings and read as "all clean".
		if ( ! $this->is_index_complete() ) {
			return $this->complete_unverified( array() );
		}

		// The WP.org core checksums API includes bundled plugins (Akismet, Hello Dolly)
		// and default themes (Twenty Twenty-Five, etc.) because they ship with WordPress.
		// Those component directories are owned by PluginFileHashCheck / ThemeFileHashCheck,
		// which verify them against the (version-matched) core feed too — so exclude them
		// here to avoid double findings.  What is left under wp-content/ with no plugin or
		// theme owner are the "Silence is golden" directory guards (wp-content/index.php,
		// wp-content/plugins/index.php, wp-content/themes/index.php): those have no other
		// owner, so the core check verifies them via verify_guards().
		//
		// wp-includes/version.php is excluded because non-en_US release packages ship a
		// locale-specific variant of this file.  When the site language differs from the
		// installation locale the checksums API returns a hash for the wrong variant,
		// causing a false-positive "modified" finding.  The file is still covered by
		// FileContentMalwareCheck (malware signature scan).
		$core_checksums  = array();
		$guard_checksums = array();
		foreach ( $checksums as $path => $hash ) {
			if ( in_array( $path, self::LOCALE_VARIANT_FILES, true ) || in_array( $path, self::SITE_ROOT_FILES, true ) ) {
				continue;
			}
			if ( Str::starts_with( $path, 'wp-content/' ) ) {
				if ( $this->is_core_guard( $path ) ) {
					$guard_checksums[ $path ] = $hash;
				}
				continue;
			}
			$core_checksums[ $path ] = $hash;
		}

		$phase = is_array( $state ) ? (int) ( $state['phase'] ?? 1 ) : 1;

		if ( 2 === $phase ) {
			return $this->run_phase2( $state, $version );
		}

		return $this->run_phase1( $state, $core_checksums, $guard_checksums, $version );
	}

	/**
	 * Also skips two files: a missing root `readme.html`, which WordPress does not need
	 * and Site Hardening may have removed, so its absence is never a missing core file
	 * (a copy on disk is hash-checked like any other); and the `wp-includes/.htaccess`
	 * "Protect system folders" writes, while it holds those rules and nothing else, so it
	 * is not an unknown core file.
	 */
	protected function is_excluded( string $relative_path, string $absolute_path ): bool {
		if ( 'readme.html' === $relative_path && ! file_exists( $absolute_path ) ) {
			return true;
		}

		if ( WPINC . '/.htaccess' === $relative_path
			&& HardeningSettings::enabled( HardeningSettings::PROTECT_SYSTEM_FOLDERS )
			&& FolderProtection::holds_only_includes_rules( $absolute_path ) ) {
			return true;
		}

		return parent::is_excluded( $relative_path, $absolute_path );
	}

	/**
	 * True for a core-bundled directory guard ("Silence is golden" index.php) that has
	 * no plugin or theme owner.  These sit at a directory root — wp-content/index.php or
	 * wp-content/{plugins,themes,mu-plugins,uploads,...}/index.php — never inside a
	 * specific component (which would be wp-content/plugins/{slug}/index.php, depth 3,
	 * owned by PluginFileHashCheck).  Hello Dolly's hello.php is not matched (it is a
	 * registered single-file plugin owned by PluginFileHashCheck).
	 */
	private function is_core_guard( string $path ): bool {
		return 'wp-content/index.php' === $path
			|| 1 === preg_match( '#^wp-content/[^/]+/index\.php$#', $path );
	}

	/**
	 * Verifies core-bundled directory guard files against the core feed.
	 *
	 * Guards live under wp-content/, so their on-disk location follows WP_CONTENT_DIR,
	 * which may be relocated.  We map each canonical 'wp-content/...' path to its real
	 * location and look it up in the file index by its ABSPATH-relative key.  When the
	 * content directory is relocated outside the WordPress root it cannot be indexed, so
	 * the guards are skipped rather than falsely reported missing; a guard whose directory
	 * went unindexed for any other reason is dropped by drop_unindexed_guards() for the
	 * same reason.  Returned paths are the canonical 'wp-content/...' paths so findings
	 * display correctly and originals resolve from core.svn at the same path.
	 *
	 * @param array<string, string|string[]> $guards Canonical wp-content/ path => expected MD5(s).
	 * @return array{modified: string[], deleted: string[]}
	 */
	private function verify_guards( array $guards ): array {
		$modified = array();
		$deleted  = array();

		if ( empty( $guards ) || null === $this->file_index || ! $this->is_index_complete() || ! defined( 'WP_CONTENT_DIR' ) ) {
			return array(
				'modified' => $modified,
				'deleted'  => $deleted,
			);
		}

		$content_dir = trailingslashit( WP_CONTENT_DIR );
		$abspath     = trailingslashit( ABSPATH );

		// FileIndexCheck indexes the content directory whenever it lives under ABSPATH —
		// the canonical wp-content/ or a relocated/renamed one (WP Ghost's "assets", etc.),
		// because walk_top_level() adds the relocated root's top segment to the walk. A
		// content dir outside ABSPATH is never walked, so its guards have no index rows and
		// would all look "deleted": skip rather than misreport.
		if ( ! Str::starts_with( $content_dir, $abspath ) ) {
			return array(
				'modified' => $modified,
				'deleted'  => $deleted,
			);
		}

		$abspath_len    = strlen( $abspath );
		$prefix_len     = strlen( 'wp-content/' );
		$known_batch    = array();
		$modified_batch = array();
		$deleted_dirs   = array();

		foreach ( $guards as $path => $expected ) {
			$on_disk = $content_dir . substr( $path, $prefix_len );

			// Honour user scan exclusions, like scan_known_files() does.
			if ( $this->is_excluded( $path, $on_disk ) ) {
				continue;
			}

			$index_rel = (string) substr( $on_disk, $abspath_len );
			$md5       = $this->file_index->get_md5( $index_rel );

			if ( null === $md5 ) {
				$deleted[]             = $path;
				$deleted_dirs[ $path ] = dirname( $index_rel );
			} elseif ( '' === $md5 ) {
				// Oversized guard is implausible for a tiny index.php; skip rather than misreport.
				continue;
			} elseif ( $this->hash_matches( $index_rel, $md5, $expected ) || $this->matches_with_lf_endings( $index_rel, $on_disk, $expected ) ) {
				// hash_matches() handles every entry shape, including the array-of-MD5s one the TM API feed can carry.
				$known_batch[] = $index_rel;
			} elseif ( $this->hash_unverifiable( $index_rel, $md5, $expected ) ) {
				// No indexed SHA-256 for an entry decided on one: unverifiable, not modified. Skipped like
				// the oversized case; guards sit outside the directories phase 2 reports added files in.
				continue;
			} else {
				$modified[]       = $path;
				$modified_batch[] = $index_rel;
			}
		}

		// Persist file_status for guards, mirroring scan_known_files()'s
		// flush_status_batches().  Without this they stay 'unchecked' and a
		// modified guard (a classic webshell drop target) is excluded from
		// RemoteMalwareAnalysisCheck, which selects file_status = 'modified'.
		if ( ! empty( $known_batch ) ) {
			$this->file_index->mark_known_batch( $known_batch );
		}
		if ( ! empty( $modified_batch ) ) {
			$this->file_index->mark_modified_batch( $modified_batch );
		}

		return array(
			'modified' => $modified,
			'deleted'  => $this->drop_unindexed_guards( $deleted, $deleted_dirs ),
		);
	}

	/**
	 * Drops guards whose directory the file index never covered — the same safety net
	 * AbstractIndexedFileHashCheck applies to a component dir, since a "deleted"
	 * verdict is only trustworthy when the directory was actually walked. Without it
	 * an unindexed content tree turns three tiny index.php guards into three HIGH
	 * "Missing WordPress core file" findings.
	 *
	 * Silent, like this method's other skips: a three-file gap does not warrant a
	 * finding of its own, and when the whole content tree went unindexed the plugin
	 * and theme checks already report it once per component.
	 *
	 * Checked per guard directory (not once for the content root) so a walk that
	 * reached wp-content/ but not wp-content/plugins/ is not mistaken for full
	 * coverage. `$modified` needs no such filter: its md5 came from the index, which
	 * is itself proof the directory was indexed.
	 *
	 * @param string[]              $deleted Canonical guard paths that resolved to no md5.
	 * @param array<string, string> $dirs    Guard path => ABSPATH-relative directory.
	 * @return string[]
	 */
	private function drop_unindexed_guards( array $deleted, array $dirs ): array {
		if ( empty( $deleted ) ) {
			return $deleted;
		}

		$indexed = array();

		return array_values(
			array_filter(
				$deleted,
				function ( string $path ) use ( $dirs, &$indexed ): bool {
					$dir = $dirs[ $path ] ?? '';
					if ( ! isset( $indexed[ $dir ] ) ) {
						$indexed[ $dir ] = $this->index()->has_indexed_files_in_dir( $dir );
					}
					return $indexed[ $dir ];
				}
			)
		);
	}

	/**
	 * Maps an ABSPATH-relative checksum path to its absolute on-disk location.
	 * wp-content/ guard paths follow WP_CONTENT_DIR (which may be relocated); every
	 * other core path is relative to ABSPATH.
	 */
	private function abs_for_rel( string $rel ): string {
		if ( Str::starts_with( $rel, 'wp-content/' ) && defined( 'WP_CONTENT_DIR' ) ) {
			return trailingslashit( WP_CONTENT_DIR ) . substr( $rel, strlen( 'wp-content/' ) );
		}
		return ABSPATH . $rel;
	}

	/**
	 * Tags a finding as a WordPress core file.  For wp-content/ guard files real_file
	 * points at the (possibly relocated) on-disk copy while `file` keeps the canonical
	 * wp-content/ path, so ScanIssueFileService::fetch_original() pulls the original from
	 * core.svn/tags/{version}/wp-content/... .
	 */
	private function core_component( CheckFinding $finding, string $rel, string $version ): CheckFinding {
		$finding->with_component( 'core', 'WordPress', $version, $this->abs_for_rel( $rel ) );
		if ( Str::starts_with( $rel, 'wp-content/' ) ) {
			$finding->data['file'] = $rel;
		}
		return $finding;
	}

	/**
	 * Phase 1: compare all known files against disk.
	 *
	 * @param array<string, mixed>|null $state
	 * @param array<string, string>     $checksums
	 * @param array<string, string|string[]> $guards Canonical wp-content/ guard path => expected MD5(s).
	 */
	private function run_phase1( ?array $state, array $checksums, array $guards, string $version ): CheckRunResult {
		$offset    = is_array( $state ) ? (int) ( $state['file_offset'] ?? 0 ) : 0;
		$modified  = is_array( $state ) ? (array) ( $state['modified'] ?? array() ) : array();
		$deleted   = is_array( $state ) ? (array) ( $state['deleted'] ?? array() ) : array();
		$oversized = is_array( $state ) ? (array) ( $state['oversized'] ?? array() ) : array();

		$result    = $this->scan_known_files( ABSPATH, $checksums, $offset );
		$modified  = array_merge( $modified, $result['modified'] );
		$deleted   = array_merge( $deleted, $result['deleted'] );
		$oversized = array_merge( $oversized, $result['oversized'] );

		if ( null !== $result['next_offset'] ) {
			return new CheckRunResult(
				array(),
				array(
					'phase'       => 1,
					'version'     => $version,
					'file_offset' => $result['next_offset'],
					'modified'    => $modified,
					'deleted'     => $deleted,
					'oversized'   => $oversized,
				)
			);
		}

		// Phase 1 over the ABSPATH file set is complete: verify the ownerless wp-content/
		// guard files (tiny, no offset resumption needed) and fold them into the lists.
		$guard_result = $this->verify_guards( $guards );
		$modified     = array_merge( $modified, $guard_result['modified'] );
		$deleted      = array_merge( $deleted, $guard_result['deleted'] );

		// Defer phase 2 to the next loopback if the timer is already exhausted.
		if ( null !== $this->timer && $this->timer->exceeded() ) {
			return new CheckRunResult(
				array(),
				array(
					'phase'     => 2,
					'version'   => $version,
					'modified'  => $modified,
					'deleted'   => $deleted,
					'oversized' => $oversized,
				)
			);
		}

		return $this->run_phase2(
			array(
				'phase'     => 2,
				'version'   => $version,
				'modified'  => $modified,
				'deleted'   => $deleted,
				'oversized' => $oversized,
			),
			$version
		);
	}

	/**
	 * Phase 2: scan for files not in the official checksums.
	 *
	 * Queries the file index for files with file_status = 'unchecked' in the root,
	 * wp-admin/, and wp-includes/ directories.  If the index is unavailable,
	 * phase 2 completes with no "added" findings (false negative over false positive).
	 *
	 * @param array<string, mixed>|null $state
	 */
	private function run_phase2( ?array $state, string $version ): CheckRunResult {
		$modified  = isset( $state['modified'] ) ? (array) $state['modified'] : array();
		$deleted   = isset( $state['deleted'] ) ? (array) $state['deleted'] : array();
		$oversized = isset( $state['oversized'] ) ? (array) $state['oversized'] : array();

		if ( ! $this->is_index_complete() ) {
			$findings = $this->emit_findings()
				? $this->make_findings( $modified, $deleted, $oversized, array(), $version )
				: array();
			return $this->complete( $findings );
		}

		return $this->run_phase2_indexed( $modified, $deleted, $oversized, $version );
	}

	/**
	 * Queries the file index for unknown files in core directories.
	 *
	 * @param string[] $modified
	 * @param string[] $deleted
	 * @param string[] $oversized
	 */
	private function run_phase2_indexed(
		array $modified,
		array $deleted,
		array $oversized,
		string $version
	): CheckRunResult {
		$added            = array();
		$added_index_rels = array();
		$abspath          = trailingslashit( ABSPATH );
		$abspath_len      = strlen( $abspath );

		// The root is not listed: it is where a host, a plugin or the owner keep files of their own
		// (a WAF bootstrap, a verification file, an included config), so a file the release lacks
		// there says nothing, and a clean site would be told to delete what it needs. A malicious
		// root file is still found by the signature pass, which reads every unchecked file.
		// Only the folders WordPress owns outright are listed.
		foreach ( array( 'wp-admin', 'wp-includes' ) as $subdir ) {
			foreach ( $this->index()->get_unknown_in_dir( $abspath . $subdir ) as $abs ) {
				$rel = (string) substr( $abs, $abspath_len );
				if ( ! in_array( $rel, self::LOCALE_VARIANT_FILES, true ) && ! $this->is_excluded( $rel, $abs ) ) {
					$added[]            = $rel;
					$added_index_rels[] = $rel;
				}
			}
		}

		if ( ! empty( $added_index_rels ) ) {
			$this->index()->mark_added_batch( $added_index_rels );
		}

		$findings = $this->emit_findings()
			? $this->make_findings( $modified, $deleted, $oversized, $added, $version )
			: array();
		return $this->complete( $findings );
	}

	/**
	 * Converts per-category file lists into one HIGH finding per affected file.
	 *
	 * @param string[] $modified
	 * @param string[] $deleted
	 * @param string[] $oversized
	 * @param string[] $added
	 * @return CheckFinding[]
	 */
	private function make_findings(
		array $modified,
		array $deleted,
		array $oversized,
		array $added,
		string $version
	): array {
		$findings = array();

		foreach ( $modified as $rel ) {
			$finding = $this->high(
				CheckFinding::TYPE_CORE_FILE,
				sprintf(
					/* translators: relative file path within WordPress root */
					__( 'Modified WordPress core file: %s', 'durabl' ),
					$rel
				),
				__( 'This WordPress core file has been modified and differs from the official release. This may indicate tampering or a failed update. Restore the original from a clean WordPress download.', 'durabl' ),
				array(
					'can_view' => true,
					'can_fix'  => true,
					'can_diff' => true,
				)
			);
			$findings[] = $this->core_component( $finding, $rel, $version );
		}

		foreach ( $deleted as $rel ) {
			$finding = $this->high(
				CheckFinding::TYPE_CORE_FILE,
				sprintf(
					/* translators: relative file path within WordPress root */
					__( 'Missing WordPress core file: %s', 'durabl' ),
					$rel
				),
				__( 'This file is part of the official WordPress release but is missing from disk. Reinstalling WordPress or copying the file from a clean download will restore it.', 'durabl' ),
				array(
					'can_fix'                       => true,
					CheckFinding::DATA_MISSING_FILE => true,
				)
			);
			$findings[] = $this->core_component( $finding, $rel, $version );
		}

		foreach ( $oversized as $rel ) {
			$mb      = intdiv( FileIndexCheck::MAX_FILE_SIZE, 1024 * 1024 );
			$finding = $this->high(
				CheckFinding::TYPE_CORE_FILE,
				sprintf(
					/* translators: relative file path within WordPress root */
					__( 'Oversized WordPress core file (not verified): %s', 'durabl' ),
					$rel
				),
				sprintf(
					/* translators: file size limit in megabytes */
					__( 'This core file exceeds the %d MB scan limit and could not be verified against the official release. A legitimate core file should not be this large — review it manually or restore it with Repair.', 'durabl' ),
					$mb
				),
				// Listed in the release, so it is restored, never removed.
				array_merge(
					array(
						'can_view'  => true,
						'can_fix'   => true,
						// Past the size limit no backup copy can be taken, so Repair asks for a go-ahead instead.
						'no_backup' => true,
					),
					$this->delete_flags( $rel, true )
				)
			);
			$findings[] = $this->core_component( $finding, $rel, $version );
		}

		foreach ( $added as $rel ) {
			$flags   = $this->delete_flags( $rel, false );
			$finding = $this->high(
				CheckFinding::TYPE_CORE_FILE,
				sprintf(
					/* translators: relative file path within WordPress root */
					__( 'Unrecognized file in WordPress core: %s', 'durabl' ),
					$rel
				),
				empty( $flags['can_delete'] )
					? __( 'This file is not part of the official WordPress release and was found in a core directory. It may have been injected. Review it manually.', 'durabl' )
					: __( 'This file is not included in the official WordPress release but was found in a core directory, so it may have been injected. Review it and delete it if you did not add it.', 'durabl' ),
				// The feed was read and does not list it: an extra file.
				array_merge(
					array( 'can_view' => true ),
					$flags
				)
			);
			$findings[] = $this->core_component( $finding, $rel, $version );
		}

		return $findings;
	}
}
