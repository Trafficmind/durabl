<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * Base for hash checks that iterate over a list of installed components (plugins, themes)
 * and apply two phases per component:
 *
 *   Phase 1 — scan_known_files() compares checksums against disk with offset-based
 *              resumption so large components can span multiple loopbacks.
 *
 *   Phase 2 — queries the file index for unknown files (known_file = 0) in the
 *              component directory.  Deferred to a fresh loopback when the stage
 *              timer fires at the end of phase 1.
 *
 * Subclasses implement three methods:
 *   all_items()     — returns [key => raw_data] for all installed components.
 *   resolve()       — converts one raw item into a scan descriptor, or null to skip.
 *   make_findings() — converts per-category file lists into CheckFinding objects.
 */
abstract class AbstractIndexedFileHashCheck extends AbstractFileHashCheck {

	/**
	 * Reason codes of the low "could not verify" finding ({@see CheckFinding::DATA_UNVERIFIED_REASON}),
	 * beside ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH for a vendor map of another build.
	 * A core-bundled component that matched no release on record:
	 */
	public const UNVERIFIED_BUNDLED = 'bundled_unmatched';

	/**
	 * A plugin updated from outside wordpress.org without a usable vendor map: one code
	 * for the ChecksumsFetcher::PREMIUM_MISS_NOT_PUBLISHED, _NO_CREDENTIAL, _NOT_CONSENTED
	 * and _UNAVAILABLE misses. They give the same finding text and switch between scans on
	 * their own (a cached 404 expires, a platform call fails, a site is disconnected or
	 * copied, a consent changes), so a
	 * code per miss would bring an ignored finding back. The scan log names the miss.
	 */
	public const UNVERIFIED_NO_VENDOR_MAP = 'no_vendor_map';

	/** A component directory the file index holds no rows for. */
	public const UNVERIFIED_NOT_INDEXED = 'not_indexed';

	/** A component installed outside the WordPress root, which the file index does not walk. */
	public const UNVERIFIED_OUTSIDE_ROOT = 'outside_root';

	/**
	 * Whether the component in progress was resolved as checked against its vendor's
	 * release (the descriptor's `premium`) on the step that started it, or null on that
	 * first step. resolve() keeps that decision for the rest of the component: the signals
	 * it rests on can change between steps, and the files already marked and listed were
	 * compared with the map it chose.
	 *
	 * @var bool|null
	 */
	protected $resumed_premium = null;

	/**
	 * Returns all components to scan as key => raw_data.
	 * The key is the canonical identifier used to pin the item across loopbacks.
	 *
	 * @return array<string, mixed>
	 */
	abstract protected function all_items(): array;

	/**
	 * Resolves one item into a scan descriptor, or returns null to skip.
	 *
	 * Required keys in the returned array:
	 *   id          string               Stable identifier stored in state (plugin file or slug).
	 *   slug        string               WP.org slug.
	 *   name        string               Human-readable display name.
	 *   version     string               Installed version.
	 *   dir         string               Absolute component root with trailing slash.
	 *   checksums   array<string,mixed>  Relative-path => ExpectedDigest entry (SHA-256 where the source has one).
	 *   find_added  bool                 Whether to run phase 2 (false for single-file plugins).
	 *   c_type      string               Component type for non-bundled findings ('plugin'|'theme').
	 *   bundled     bool                 True when the component is core-bundled.
	 *   core_prefix string               Canonical wp-content/ path prefix on core.svn
	 *                                    (e.g. 'wp-content/plugins/' or 'wp-content/themes/{slug}/').
	 *   wp_version  string               WordPress version (the core.svn tag to fetch originals from).
	 *   premium     bool                 True when checksums are a third party's map of the vendor's release.
	 *
	 * A component nothing official can be compared with resolves to `unverified` instead,
	 * with `id`, `slug`, `name`, `version`, the reason code `unverified_reason` and,
	 * optionally, the finding's text `unverified_description`.
	 *
	 * @param string $key  Array key as returned by all_items().
	 * @param mixed  $data Array value as returned by all_items(), or null if the key is gone.
	 * @return array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool}|array{id: string, slug: string, name: string, version: string, unverified: true, unverified_reason: string, unverified_description?: string}|null
	 */
	abstract protected function resolve( string $key, $data ): ?array;

	/**
	 * Attaches component metadata to a finding, routing core-bundled files to the
	 * core checksum/SVN feed.
	 *
	 * A core-bundled file (Hello Dolly, the bundled Akismet, a default theme) physically
	 * lives under wp-content/ but ships with WordPress, so its authoritative original is
	 * core.svn/tags/{wp_version}/wp-content/... — not the per-plugin/per-theme SVN, which
	 * serves a different build (or 404s) for the same version.  We tag c_type='core' with
	 * the WordPress version and the canonical wp-content/ path so ScanIssueFileService::fetch_original()
	 * selects the core source.  real_file stays the true on-disk path (set from $item['dir'])
	 * so diff/repair still read the local copy regardless of where wp-content lives.
	 *
	 * Non-bundled components keep their own c_type and per-component version as before.
	 *
	 * @param array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool} $item
	 */
	protected function tag_finding( CheckFinding $finding, array $item, string $rel ): CheckFinding {
		if ( ! empty( $item['bundled'] ) ) {
			$finding->with_component( 'core', $item['name'], $item['wp_version'] ?? null, $item['dir'] . $rel );
			// Override the ABSPATH-relative path with_component() derived from real_file:
			// the original is fetched from core.svn at this canonical wp-content/ path,
			// which differs from real_file when WP_CONTENT_DIR / WP_PLUGIN_DIR is relocated.
			$finding->data['file'] = ( $item['core_prefix'] ?? '' ) . $rel;
			// c_version names the core release, which a core upgrade moves without
			// touching the bundled component: Repair/Delete compare the component's own version.
			$finding->data['c_bundled']           = $item['c_type'] ?? 'plugin';
			$finding->data['c_component_version'] = $item['version'];
			return $finding;
		}
		return $finding->with_component( $item['c_type'] ?? 'plugin', $item['name'], $item['version'], $item['dir'] . $rel );
	}

	/**
	 * Converts per-category file lists into findings.
	 * Each subclass provides component-specific severity, messages, and component metadata.
	 *
	 * @param string[]                                                                                                                          $modified
	 * @param string[]                                                                                                                          $deleted
	 * @param string[]                                                                                                                          $oversized
	 * @param string[]                                                                                                                          $added
	 * @param array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool} $item
	 * @return CheckFinding[]
	 */
	abstract protected function make_findings(
		array $modified,
		array $deleted,
		array $oversized,
		array $added,
		array $item
	): array;

	/**
	 * Returns the CheckFinding::TYPE_* constant used when a component cannot be verified
	 * (e.g. installed outside ABSPATH).
	 */
	abstract protected function file_finding_type(): string;

	/**
	 * Hook called once, on the check's first step (state === null), to pre-warm the
	 * checksums cache for all components in a single batched request before the
	 * per-component loop begins.  Default is a no-op; subclasses with a batch
	 * endpoint override it.
	 *
	 * @param array<string, mixed> $items The same map returned by all_items().
	 */
	protected function prefetch_checksums( array $items ): void {}

	/**
	 * Runs one loopback iteration, advancing through components phase by phase.
	 *
	 * @param array<string, mixed>|null $state Null on the first step. Reads `phase` (int),
	 *                                        `index` (int), `id` (string), `file_offset` (int),
	 *                                        `premium` (bool), and `modified`, `deleted` and
	 *                                        `oversized` (string[]), each optional.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		$items = $this->all_items();

		// First step of this check (the engine resets state to null when advancing
		// to the next check): warm the checksums cache for every component in one
		// batched request, so the per-component loop below hits warm transients
		// instead of issuing one GET per plugin/theme.
		if ( null === $state ) {
			$this->prefetch_checksums( $items );
		}

		// Without a complete file-index walk, every un-walked file would appear
		// deleted.  scan_known_files() returns empty while the index is incomplete,
		// so the check would finish with zero findings and read as "all clean".
		// Mark unverified so the absence of findings is not a verdict.
		if ( ! $this->is_index_complete() ) {
			return $this->complete_unverified( array() );
		}

		$keys  = array_keys( $items );
		$total = count( $keys );
		$index = is_array( $state ) ? (int) ( $state['index'] ?? 0 ) : 0;
		$phase = is_array( $state ) ? (int) ( $state['phase'] ?? 1 ) : 1;

		if ( $index >= $total ) {
			return $this->complete( array() );
		}

		// Pin the item key across loopbacks so a list change mid-scan does not shift
		// accumulated results onto a different component.
		$key                   = is_array( $state ) && isset( $state['id'] ) ? (string) $state['id'] : $keys[ $index ];
		$this->resumed_premium = is_array( $state ) && isset( $state['id'], $state['premium'] ) ? (bool) $state['premium'] : null;
		$item                  = $this->resolve( $key, $items[ $key ] ?? null );

		if ( null === $item ) {
			return $this->advance( array(), $index + 1, $total );
		}

		// A component nothing official can be weighed against: a core-bundled one that
		// matches no release on record (a bundle left stale by a core update beyond the
		// lookup window, or a modified anchor file), or a vendor plugin whose own map is
		// missing or describes another build. Verify nothing, but emit a low finding so
		// the gap is visible rather than a silent skip. Handled before the ABSPATH check
		// because the descriptor carries no 'dir'.
		if ( ! empty( $item['unverified'] ) ) {
			$findings = array();
			if ( $this->emit_findings() ) {
				$findings[] = $this->unverified_finding(
					$item,
					$item['unverified_reason'],
					sprintf(
						/* translators: %s: plugin or theme name */
						__( 'Could not verify %s against official checksums', 'durabl' ),
						$item['name']
					),
					isset( $item['unverified_description'] ) && is_string( $item['unverified_description'] )
						? $item['unverified_description']
						: sprintf(
							/* translators: %s: plugin or theme name */
							__( '"%s" is a WordPress-bundled component but matches no official release on record. It may be older than the installed WordPress version, or it may have been modified. Review it manually.', 'durabl' ),
							$item['name']
						)
				);
			}
			return $this->advance( $findings, $index + 1, $total );
		}

		// Components installed outside ABSPATH are not indexed by FileIndexCheck.
		// Skip verification and emit a low finding so the user knows about the gap.
		if ( ! $this->under_wordpress_root( $item['dir'] ) ) {
			$findings = array();
			if ( $this->emit_findings() ) {
				$findings[] = $this->unverified_finding(
					$item,
					self::UNVERIFIED_OUTSIDE_ROOT,
					sprintf(
						/* translators: %s: plugin or theme name */
						__( 'Cannot verify %s: installed outside the WordPress root', 'durabl' ),
						$item['name']
					),
					sprintf(
						/* translators: 1: plugin or theme name, 2: absolute directory path */
						__( '"%1$s" is installed at "%2$s", which is outside the WordPress root directory. File integrity cannot be verified by the scanner.', 'durabl' ),
						$item['name'],
						$item['dir']
					)
				);
			}
			return $this->advance( $findings, $index + 1, $total );
		}

		return 2 === $phase
			? $this->do_phase2( $state, $index, $item, $total )
			: $this->do_phase1( $state, $index, $item, $total );
	}

	/**
	 * Whether a component directory lies under ABSPATH, the only tree FileIndexCheck indexes.
	 * resolve() asks it as well, so both agree on which components can be verified.
	 */
	protected function under_wordpress_root( string $dir ): bool {
		return Str::starts_with( $dir, ABSPATH );
	}

	/**
	 * The low finding for a plugin or theme whose files could not be verified at all.
	 *
	 * It is filed under its component (`c_type`, `c_key` = the plugin's slug (its folder,
	 * or for a single-file plugin its text domain or file name without `.php`) or the
	 * theme's directory, `c_version` = the component's own version, also for a bundled one) and
	 * names no file, so it offers no file action and no "until the file changes" ignore.
	 * Its ignore identity is the component, the reason and the version
	 * (ScanIgnoreRuleService), so an ignore holds across scans until either changes.
	 *
	 * @param array{slug: string, name: string, version: string} $item
	 * @param string $reason An UNVERIFIED_* code or ChecksumsFetcher::PREMIUM_MISS_BUILD_MISMATCH.
	 */
	private function unverified_finding( array $item, string $reason, string $title, string $description ): CheckFinding {
		$finding = $this->low(
			$this->file_finding_type(),
			$title,
			$description,
			array(
				'c_key'                              => $item['slug'],
				CheckFinding::DATA_UNVERIFIED_REASON => $reason,
			)
		);

		return $finding->with_component(
			CheckFinding::TYPE_THEME_FILE === $this->file_finding_type() ? 'theme' : 'plugin',
			$item['name'],
			$item['version']
		);
	}

	/**
	 * Phase 1: compare all known files against disk with offset-based resumption.
	 *
	 * @param array<string, mixed>|null $state
	 * @param array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool} $item
	 */
	private function do_phase1( ?array $state, int $index, array $item, int $total ): CheckRunResult {
		$offset    = is_array( $state ) ? (int) ( $state['file_offset'] ?? 0 ) : 0;
		$modified  = is_array( $state ) ? (array) ( $state['modified'] ?? array() ) : array();
		$deleted   = is_array( $state ) ? (array) ( $state['deleted'] ?? array() ) : array();
		$oversized = is_array( $state ) ? (array) ( $state['oversized'] ?? array() ) : array();

		$scan      = $this->scan_known_files( $item['dir'], $item['checksums'], $offset, empty( $item['premium'] ) );
		$modified  = array_merge( $modified, $scan['modified'] );
		$deleted   = array_merge( $deleted, $scan['deleted'] );
		$oversized = array_merge( $oversized, $scan['oversized'] );

		if ( null !== $scan['next_offset'] ) {
			return new CheckRunResult(
				array(),
				$this->phase1_state( $index, $item['id'], $scan['next_offset'], $modified, $deleted, $oversized, ! empty( $item['premium'] ) )
			);
		}

		// Phase 1 complete. Safety net before its "missing from disk" verdict is trusted:
		// a component dir the file index never covered resolves every checksum path to a
		// null md5, so the whole component looks deleted (the pre-fix false positive on a
		// relocated layout FileIndexCheck::walk_top_level() did not reach). Asking here,
		// rather than before verification, keeps a deliberately excluded component quiet —
		// its files are skipped before the index lookup, so they never reach $deleted at
		// all. An incomplete walk likewise yields no $deleted (scan_known_files() returns
		// empty until the walk is complete), so the guard cannot fire on one. The rare
		// genuine case of a component whose files were all deleted degrades to this single
		// low finding rather than N medium ones — an acceptable trade for never crying wolf.
		if (
			! empty( $deleted )
			&& null !== $this->file_index
			&& ! $this->file_index->has_indexed_files_in_dir( $this->index_dir( $item['dir'] ) )
		) {
			return $this->advance( $this->unindexed_findings( $item ), $index + 1, $total );
		}

		// Defer phase 2 index query to the next loopback if budget is gone.
		if ( null !== $this->timer && $this->timer->exceeded() ) {
			return new CheckRunResult(
				array(),
				$this->phase2_state( $index, $item['id'], $modified, $deleted, $oversized, ! empty( $item['premium'] ) )
			);
		}

		return $this->do_phase2(
			$this->phase2_state( $index, $item['id'], $modified, $deleted, $oversized, ! empty( $item['premium'] ) ),
			$index,
			$item,
			$total
		);
	}

	/**
	 * The file index's lookup key for a component directory. Derived exactly as
	 * scan_known_files() derives its per-file key, so the guard and the verdict it
	 * guards share every path-normalisation assumption. Safe because run() already
	 * established that the dir is under ABSPATH.
	 */
	private function index_dir( string $abs_dir ): string {
		return (string) substr( $abs_dir, strlen( ABSPATH ) );
	}

	/**
	 * The single low finding standing in for a component whose directory the file
	 * index never covered, so nothing about it could be verified.
	 *
	 * @param array{slug: string, name: string, version: string, dir: string} $item
	 * @return CheckFinding[]
	 */
	private function unindexed_findings( array $item ): array {
		if ( ! $this->emit_findings() ) {
			return array();
		}

		return array(
			$this->unverified_finding(
				$item,
				self::UNVERIFIED_NOT_INDEXED,
				sprintf(
					/* translators: %s: plugin or theme name */
					__( 'Could not verify %s: its files were not indexed', 'durabl' ),
					$item['name']
				),
				sprintf(
					/* translators: 1: plugin or theme name, 2: absolute directory path */
					__( '"%1$s" is installed at "%2$s", but no files there were indexed by the scan, so its file integrity could not be verified. This can happen when a security plugin relocates the content directory to a non-standard location.', 'durabl' ),
					$item['name'],
					$item['dir']
				)
			),
		);
	}

	/**
	 * Phase 2: find files on disk absent from the official release.
	 *
	 * Queries the file index for files with file_status = 'unchecked' in the
	 * component directory — these were not claimed as known/modified/oversized/unverified
	 * by phase 1 and therefore are not part of the official release.
	 * Matched files are marked 'added' in the index.
	 *
	 * @param array<string, mixed>|null $state
	 * @param array{id: string, slug: string, name: string, version: string, dir: string, checksums: array<string, string|string[]|array{md5: string[], sha256: string[]}>, find_added: bool, c_type?: string, bundled?: bool, core_prefix?: string, wp_version?: string, premium?: bool} $item
	 */
	private function do_phase2( ?array $state, int $index, array $item, int $total ): CheckRunResult {
		$modified  = is_array( $state ) ? (array) ( $state['modified'] ?? array() ) : array();
		$deleted   = is_array( $state ) ? (array) ( $state['deleted'] ?? array() ) : array();
		$oversized = is_array( $state ) ? (array) ( $state['oversized'] ?? array() ) : array();
		$added     = array();

		if ( $item['find_added'] && $this->is_index_complete() ) {
			$abs_paths        = $this->index()->get_unknown_in_dir( $item['dir'] );
			$dir_len          = strlen( $item['dir'] );
			$abspath_len      = strlen( ABSPATH );
			$added_index_rels = array();
			foreach ( $abs_paths as $abs ) {
				$rel = (string) substr( $abs, $dir_len );
				if ( ! $this->is_excluded( $rel, $abs ) ) {
					$added[]            = $rel;
					$added_index_rels[] = (string) substr( $abs, $abspath_len );
				}
			}
			if ( ! empty( $added_index_rels ) ) {
				$this->index()->mark_added_batch( $added_index_rels );
			}
		}

		$findings = $this->emit_findings()
			? $this->make_findings( $modified, $deleted, $oversized, $added, $item )
			: array();
		return $this->advance( $findings, $index + 1, $total );
	}

	/**
	 * Advance to the next item, or complete the check when all items are processed.
	 * Findings from the just-finished item are included so they are persisted immediately.
	 *
	 * Intentionally omits 'id' from the next state: key-pinning via 'id' is only needed
	 * when accumulated results (modified/deleted/oversized) are in flight — shifting those
	 * onto a different component would corrupt findings.  At the transition between items
	 * all accumulators are empty, so a list shift at most causes one component to be
	 * re-scanned from scratch, which is harmless.
	 *
	 * @param CheckFinding[] $findings
	 */
	private function advance( array $findings, int $next_index, int $total ): CheckRunResult {
		if ( $next_index >= $total ) {
			return $this->complete( $findings );
		}
		return new CheckRunResult(
			$findings,
			array(
				'phase'       => 1,
				'index'       => $next_index,
				'file_offset' => 0,
				'modified'    => array(),
				'deleted'     => array(),
				'oversized'   => array(),
			)
		);
	}

	/**
	 * Builds the state array for an in-progress phase 1 scan.
	 *
	 * @param string[] $modified
	 * @param string[] $deleted
	 * @param string[] $oversized
	 * @return array<string, mixed>
	 */
	private function phase1_state(
		int $index,
		string $id,
		int $offset,
		array $modified,
		array $deleted,
		array $oversized,
		bool $premium
	): array {
		return array(
			'phase'       => 1,
			'index'       => $index,
			'id'          => $id,
			'premium'     => $premium,
			'file_offset' => $offset,
			'modified'    => $modified,
			'deleted'     => $deleted,
			'oversized'   => $oversized,
		);
	}

	/**
	 * Builds the state array for an in-progress phase 2 scan.
	 *
	 * @param string[] $modified
	 * @param string[] $deleted
	 * @param string[] $oversized
	 * @return array<string, mixed>
	 */
	private function phase2_state(
		int $index,
		string $id,
		array $modified,
		array $deleted,
		array $oversized,
		bool $premium
	): array {
		return array(
			'phase'     => 2,
			'index'     => $index,
			'id'        => $id,
			'premium'   => $premium,
			'modified'  => $modified,
			'deleted'   => $deleted,
			'oversized' => $oversized,
		);
	}
}
