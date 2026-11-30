<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Scanner\ScanFileClassifier;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

/**
 * First-pass file walker that populates the per-scan file index.
 *
 * Runs before all file-based checks (hash checks, malware content check).
 * Every indexable file is md5-hashed once here; downstream checks read
 * cached hashes from ScanFileEntriesRepository instead of calling md5_file() again.
 *
 * Extension sets are defined here as the canonical source of truth:
 *
 *   CODE_EXTENSIONS — PHP and client-side files: both content-scanned for
 *                        malware signatures and hash-checked against official releases.
 *   HASH_ONLY_EXTENSIONS — server executables and scripts: hash-checked only.
 *   NON_CODE_EXTENSIONS — images, media, archives, dumps: formats that should
 *                        never contain executable code. Inside component directories
 *                        they are always indexed and hashed (know-good verification
 *                        against official checksums); outside components (uploads/,
 *                        cache/, ...) they are indexed only when the "scan as
 *                        executable" general option is enabled, and content-scanned
 *                        only under that option.
 *                        scansEnabled_scanImages behaviour. See make_row().
 *
 * SCANNED_FILENAMES covers extension-less files (.htaccess, .user.ini, php.ini).
 * MAX_FILE_SIZE is the single size threshold shared by all file-based checks.
 */
class FileIndexCheck extends AbstractCheck {

	/**
	 * Extensions whose file contents are scanned for malware signatures
	 * AND flagged when found outside official release checksums.
	 *
	 * @var array<string,true>
	 */
	const CODE_EXTENSIONS = array(
		// PHP variants
		'php'   => true,
		'php3'  => true,
		'php4'  => true,
		'php5'  => true,
		'php7'  => true,
		'php8'  => true,
		'phtml' => true,
		'phar'  => true,
		'inc'   => true,
		// Client-side code that can carry malicious payloads
		'js'    => true,
		'html'  => true,
		'htm'   => true,
		'svg'   => true,
	);

	/**
	 * Additional extensions flagged by hash checks when found outside official
	 * releases, but NOT content-scanned — regex matching adds no signal over the
	 * hash-based finding for these formats.
	 *
	 * Hash check coverage = CODE_EXTENSIONS ∪ HASH_ONLY_EXTENSIONS.
	 *
	 * @var array<string,true>
	 */
	const HASH_ONLY_EXTENSIONS = array(
		// Stylesheets — hash-checked because CSS injection (ad spam, hiding
		// wp-admin elements, @import exfil) is a known WordPress attack vector.
		'css'       => true,
		// Web-executable scripts (CGI / FastCGI environments)
		'py'        => true,
		'pl'        => true,
		'cgi'       => true,
		'sh'        => true,
		// Windows executables and scripts (IIS / Windows Server environments)
		'exe'       => true,
		'bat'       => true,
		'cmd'       => true,
		'ps1'       => true,
		'vbs'       => true,
		// ASP.NET (IIS with ASP.NET alongside PHP)
		'asp'       => true,
		'aspx'      => true,
		// Quarantined files renamed by external security tools (e.g. evil.php.suspected).
		// Indexed so SuspectedFilesCheck can query them via the file index instead of
		// walking the filesystem independently.
		'suspected' => true,
		// JSON manifests (e.g. block.json) — tampering can redirect block resources
		// or alter registration metadata. Binary assets, fonts, and translation files
		// are intentionally excluded: they cannot execute code directly.
		'json'      => true,
		'txt'       => true,
	);

	/**
	 * Formats that should never contain executable code but are abused to hide
	 * payloads (PHP polyglots in images, webshells appended to media, malware in
	 * archives, code injected into logs/dumps).
	 *
	 * Coverage is decided in make_row():
	 *  - inside component directories (core/plugin/theme) these files are always
	 *    indexed and hashed — a tampered or injected file is caught by the hash
	 *    checks against official checksums even with the option off;
	 *  - outside components (uploads/, cache/, ...) they are indexed only when the
	 *    "scan as executable" option is on — there are no checksums to verify them
	 *    against, so hashing them otherwise is pure I/O cost;
	 *  - their contents are scanned for code signatures only under that option.
	 *
	 * SVG is intentionally NOT listed here: it is XML/script-like and lives in
	 * CODE_EXTENSIONS so it is always content-scanned. JS likewise.
	 *
	 * @var array<string,true>
	 */
	const NON_CODE_EXTENSIONS = array(
		// Raster images
		'jpg'  => true,
		'jpeg' => true,
		'png'  => true,
		'gif'  => true,
		'webp' => true,
		'bmp'  => true,
		'ico'  => true,
		'tif'  => true,
		'tiff' => true,
		'avif' => true,
		// Audio / video
		'mp3'  => true,
		'mp4'  => true,
		'm4v'  => true,
		'mov'  => true,
		'avi'  => true,
		// Archives
		'zip'  => true,
		'gz'   => true,
		'tgz'  => true,
		'tar'  => true,
		'bz2'  => true,
		'tbz2' => true,
		'xz'   => true,
		// Dumps and logs (log poisoning, payloads hidden in SQL dumps)
		'sql'  => true,
		'log'  => true,
	);

	/**
	 * Filenames always indexed and content-scanned regardless of extension.
	 *
	 * @var array<string,true>
	 */
	const SCANNED_FILENAMES = array(
		'.htaccess' => true,
		'.user.ini' => true,
		'php.ini'   => true,
	);

	/**
	 * Canonical top-level entries shipped with a stock WordPress install
	 * (plus a few well-known host artefacts). When `scan_outside_wordpress`
	 * is off, only these names below ABSPATH are walked; everything else at
	 * the install root is left untouched and surfaced as a finding by
	 * build_skipped_paths_finding() when the walk completes.
	 *
	 * @var array<string, true>
	 */
	public const EXPECTED_TOP_LEVEL = array(
		// Apache / nginx hidden files
		'.htaccess'            => true,
		'.well-known'          => true,
		'.user.ini'            => true,
		// Root-level WP files
		'index.php'            => true,
		'license.txt'          => true,
		'readme.html'          => true,
		'wp-activate.php'      => true,
		'wp-app.php'           => true,
		'wp-blog-header.php'   => true,
		'wp-comments-post.php' => true,
		'wp-config.php'        => true,
		'wp-config-sample.php' => true,
		'wp-cron.php'          => true,
		'wp-links-opml.php'    => true,
		'wp-load.php'          => true,
		'wp-login.php'         => true,
		'wp-mail.php'          => true,
		'wp-pass.php'          => true,
		'wp-register.php'      => true,
		'wp-settings.php'      => true,
		'wp-signup.php'        => true,
		'wp-trackback.php'     => true,
		'xmlrpc.php'           => true,
		// Canonical directories
		'wp-admin'             => true,
		'wp-content'           => true,
		'wp-includes'          => true,
		// Common shared-hosting CGI root
		'cgi-bin'              => true,
	);

	/**
	 * Files larger than this are recorded in the index with an empty md5.
	 * All file-based checks reference this constant so the limit is defined once.
	 */
	const MAX_FILE_SIZE = 50 * 1024 * 1024; // 50 MB

	/** Rows to accumulate before flushing a batch insert. */
	private const BATCH_SIZE = 500;

	/** Cap on the number of skipped paths embedded in the finding description. */
	private const SKIPPED_PATHS_MAX_SAMPLES = 10;

	/** @var ScanFileEntriesRepository */
	private $file_index;

	/**
	 * Roots, top-level set, component attribution and file classes — shared with
	 * the incremental pipeline. Built lazily so this check's own overridable seams
	 * (content_roots(), abspath_root()) steer it.
	 *
	 * @var ScanFileClassifier|null
	 */
	private $classifier;

	public function __construct( ScanFileEntriesRepository $file_index ) {
		$this->file_index = $file_index;
	}

	private function classifier(): ScanFileClassifier {
		if ( null === $this->classifier ) {
			$this->classifier = new ScanFileClassifier();
			$this->classifier->use_root_sources(
				function (): array {
					return $this->content_roots();
				},
				function (): string {
					return $this->abspath_root();
				}
			);
		}
		return $this->classifier;
	}

	/**
	 * Top-level ABSPATH entries the walk descends into when scan_outside_wordpress
	 * is off — see ScanFileClassifier::walk_top_level().
	 *
	 * @return array<string,true>
	 */
	private function walk_top_level(): array {
		return $this->classifier()->walk_top_level();
	}

	/**
	 * Absolute WordPress content roots consulted by
	 * ScanFileClassifier::relocated_root_segments() through classifier().
	 * Extracted as a seam so tests can supply a fixture layout without redefining
	 * the WP_* constants (which cannot be re-defined once set in a test process).
	 *
	 * @return string[]
	 */
	protected function content_roots(): array {
		return $this->classifier()->default_content_roots();
	}

	public function id(): string {
		return ScanSettings::CHECK_FILE_INDEX;
	}

	public function label(): string {
		return __( 'Building file index for scan', 'durabl' );
	}

	/**
	 * Walks the WordPress installation and populates the file index.
	 *
	 * State shape:
	 *   {pending_dirs: string[], current_dir: string, entries: string[], entry_index: int}
	 *
	 * @param array<string, mixed>|null $state Null on the first step; the shape above, each
	 *                                        key optional.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		if ( $this->run_id <= 0 ) {
			return $this->complete( array() );
		}

		$cursor       = $this->scan_cursor( $state );
		$batch        = array();
		$indexed      = 0;
		$abspath      = $this->normalize_path( ABSPATH );
		$scan_outside = ScanGeneral::is_enabled( ScanGeneral::OPTION_SCAN_OUTSIDE_WORDPRESS );
		$walk_names   = $this->walk_top_level();

		while ( true ) {
			if ( empty( $cursor['current_dir'] ) || ! isset( $cursor['entries'][ $cursor['entry_index'] ] ) ) {
				$cursor = $this->advance_to_next_directory( $cursor );

				if ( null === $cursor ) {
					$flushed = $this->flush_batch( $batch );
					$this->file_index->delete_not_seen_in_run( $this->run_id );
					$this->file_index->mark_walk_complete( $this->run_id );
					$this->report_progress( $flushed, null, true );

					$indexed_total = null !== $this->status ? $this->status->current_done() : $indexed;
					$this->log_info(
						'index_complete',
						sprintf(
							/* translators: %d: total number of files indexed by the walk */
							__( 'File index built (%d files)', 'durabl' ),
							$indexed_total
						),
						array( 'files' => $indexed_total )
					);

					// Walk finished: when scan_outside_wordpress is off the root
					// entries skipped above were never inspected — surface them
					// as a single coverage warning. Emitted only here (the unique
					// completion point), so it is resume-safe and never fires on a
					// scan that performed no file walk.
					$finding = $scan_outside ? null : $this->build_skipped_paths_finding();
					if ( null !== $finding ) {
						$this->log_info(
							'files_skipped',
							sprintf(
								/* translators: %d: number of skipped top-level paths */
								__( '%d path(s) outside WordPress were skipped', 'durabl' ),
								(int) ( $finding->data['total'] ?? 0 )
							),
							array( 'skipped' => (int) ( $finding->data['total'] ?? 0 ) )
						);
					}
					return $this->complete( null !== $finding ? array( $finding ) : array() );
				}

				if ( null !== $this->timer && $this->timer->exceeded() ) {
					$flushed = $this->flush_batch( $batch );
					$this->report_progress( $flushed, null, true );
					return new CheckRunResult( array(), $cursor );
				}
			}

			$at_root = ( $cursor['current_dir'] === $abspath );

			while ( isset( $cursor['entries'][ $cursor['entry_index'] ] ) ) {
				$name = $cursor['entries'][ $cursor['entry_index'] ];
				$abs  = $cursor['current_dir'] . $name;
				++$cursor['entry_index'];

				// At the ABSPATH root only the WordPress-owned entries are walked
				// (canonical names plus any relocated content root under ABSPATH);
				// everything else is left untouched and surfaced as a
				// TYPE_SKIPPED_PATHS coverage finding when the walk completes
				// (see build_skipped_paths_finding()).
				if ( $at_root && ! $scan_outside && ! isset( $walk_names[ $name ] ) ) {
					continue;
				}

				if ( is_dir( $abs ) ) {
					$real = realpath( $abs );
					if ( false !== $real && ! isset( $cursor['visited'][ $real ] ) ) {
						$cursor['visited'][ $real ] = true;
						$cursor['pending_dirs'][]   = trailingslashit( $abs );
					}
				} elseif ( is_file( $abs ) ) {
					$row = $this->make_row( $abs );
					if ( null !== $row ) {
						$batch[] = $row;
						++$indexed;
						if ( count( $batch ) >= self::BATCH_SIZE ) {
							$this->report_progress( $this->flush_batch( $batch ) );
							$batch = array();
						}
					}
				}

				if ( null !== $this->timer && $this->timer->exceeded() ) {
					$flushed = $this->flush_batch( $batch );
					$this->report_progress( $flushed, null, true );
					return new CheckRunResult( array(), $cursor );
				}
			}

			$cursor['current_dir'] = '';
			$cursor['entries']     = array();
			$cursor['entry_index'] = 0;
		}
	}

	/**
	 * MD5 and SHA-256 of one read of the file, so both describe the same bytes;
	 * two empty strings when the file cannot be read to the end.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function digests( string $abs ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Hashing a local file; a vanished file is unreadable.
		$handle = @fopen( $abs, 'rb' );
		if ( false === $handle ) {
			return array( '', '' );
		}
		$md5    = hash_init( 'md5' );
		$sha256 = hash_init( 'sha256' );
		while ( ! feof( $handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming read of a local file.
			$chunk = Stream::read( $handle, 1048576 );
			if ( false === $chunk ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above.
				fclose( $handle );
				return array( '', '' );
			}
			hash_update( $md5, $chunk );
			hash_update( $sha256, $chunk );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with fopen above.
		fclose( $handle );
		return array( hash_final( $md5 ), hash_final( $sha256 ) );
	}

	/**
	 * Builds an index row for a file, or returns null if the file is not indexable.
	 *
	 * @return array{rel_path:string,abs_path:string,md5:string,sha256:string,content_scannable:bool,component_type:string,component_slug:string,component_name:string,component_version:string}|null
	 */
	private function make_row( string $abs ): ?array {
		$class = $this->classifier()->classify( $abs );
		if ( null === $class ) {
			return null;
		}

		$md5    = '';
		$sha256 = '';
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- filesize() can fail if the file disappears between is_file() and here; treat as unreadable.
		$size = @filesize( $abs );
		if ( false !== $size && $size <= self::MAX_FILE_SIZE && is_readable( $abs ) ) {
			list( $md5, $sha256 ) = self::digests( $abs );
		}

		$component = $class['component'];
		return array(
			'rel_path'          => $class['rel_path'],
			'abs_path'          => $abs,
			'md5'               => $md5,
			'sha256'            => $sha256,
			'content_scannable' => $class['content_scannable'],
			'component_type'    => $component['type'],
			'component_slug'    => $component['slug'],
			'component_name'    => $component['name'],
			'component_version' => $component['version'],
		);
	}

	/**
	 * Writes a batch of index rows and returns how many it held.
	 *
	 * @param array<int,array{rel_path:string,abs_path:string,md5:string,sha256:string,content_scannable:bool,component_type:string,component_slug:string,component_name:string,component_version:string}> $batch
	 */
	private function flush_batch( array $batch ): int {
		if ( empty( $batch ) ) {
			return 0;
		}
		$this->file_index->upsert_batch( $this->run_id, $batch );
		return count( $batch );
	}

	/**
	 * Normalizes a persisted scan cursor, or returns the initial cursor.
	 *
	 * Visited paths map (realpath => true) used to detect and skip circular symlinks.
	 * Persisted in state so that resume after a timeout does not lose the set.
	 *
	 * @param array<string,mixed>|null $state
	 * @return array{pending_dirs:string[],current_dir:string,entries:string[],entry_index:int,visited:array<string,true>}
	 */
	private function scan_cursor( ?array $state ): array {
		if ( ! is_array( $state ) ) {
			$abspath = $this->normalize_path( ABSPATH );
			$real    = realpath( $abspath );
			return array(
				'pending_dirs' => array( $abspath ),
				'current_dir'  => '',
				'entries'      => array(),
				'entry_index'  => 0,
				'visited'      => false !== $real ? array( $real => true ) : array(),
			);
		}

		$visited = array();
		foreach ( (array) ( $state['visited'] ?? array() ) as $path => $_ ) {
			if ( is_string( $path ) && '' !== $path ) {
				$visited[ $path ] = true;
			}
		}

		return array(
			'pending_dirs' => array_values(
				array_filter(
					array_map( 'strval', (array) ( $state['pending_dirs'] ?? array() ) ),
					static function ( string $d ): bool {
						return '' !== $d;
					}
				)
			),
			'current_dir'  => (string) ( $state['current_dir'] ?? '' ),
			'entries'      => array_values(
				array_filter(
					array_map( 'strval', (array) ( $state['entries'] ?? array() ) ),
					static function ( string $e ): bool {
						return '' !== $e;
					}
				)
			),
			'entry_index'  => max( 0, (int) ( $state['entry_index'] ?? 0 ) ),
			'visited'      => $visited,
		);
	}

	/**
	 * Pops the next pending directory and loads its entries into the cursor.
	 *
	 * @param array{pending_dirs:string[],current_dir:string,entries:string[],entry_index:int} $cursor
	 * @return array{pending_dirs:string[],current_dir:string,entries:string[],entry_index:int}|null
	 */
	private function advance_to_next_directory( array $cursor ): ?array {
		while ( ! empty( $cursor['pending_dirs'] ) ) {
			$dir = array_pop( $cursor['pending_dirs'] );

			if ( ! is_dir( $dir ) || ! is_readable( $dir ) ) {
				continue;
			}

			$cursor['current_dir'] = trailingslashit( $dir );
			$cursor['entries']     = $this->directory_entries( $dir );
			$cursor['entry_index'] = 0;

			if ( ! empty( $cursor['entries'] ) ) {
				return $cursor;
			}
		}

		return null;
	}

	/**
	 * Returns direct directory entries (filenames, no dots) for the given path.
	 *
	 * @return string[]
	 */
	private function directory_entries( string $dir ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- Scanner needs direct local filesystem traversal.
		$entries = scandir( $dir );

		if ( false === $entries ) {
			return array();
		}

		return array_values(
			array_filter(
				$entries,
				static function ( string $e ): bool {
					return '.' !== $e && '..' !== $e;
				}
			)
		);
	}

	private function normalize_path( string $path ): string {
		return $this->classifier()->normalize_path( $path );
	}

	/**
	 * Builds the TYPE_SKIPPED_PATHS coverage finding listing root entries left
	 * out of the walk because scan_outside_wordpress is off. Returns null when
	 * nothing was skipped. Called once, at walk completion.
	 */
	private function build_skipped_paths_finding(): ?CheckFinding {
		$skipped = $this->list_skipped_top_level();
		if ( empty( $skipped ) ) {
			return null;
		}

		$total   = count( $skipped );
		$samples = array_slice( $skipped, 0, self::SKIPPED_PATHS_MAX_SAMPLES );
		$more    = $total - count( $samples );

		$listing = implode( ', ', $samples );
		if ( $more > 0 ) {
			$listing .= sprintf(
				/* translators: %d = number of additional skipped paths beyond the sample list */
				_n( ' …and %d more', ' …and %d more', $more, 'durabl' ),
				$more
			);
		}

		return $this->low(
			CheckFinding::TYPE_SKIPPED_PATHS,
			__( 'Files outside the WordPress installation were skipped by the scan', 'durabl' ),
			sprintf(
				/* translators: 1: total skipped count, 2: comma-separated list (with optional "and N more" tail) */
				__( '%1$d file(s) or director(ies) live alongside your WordPress installation but were not inspected: %2$s. The "Include files outside the WordPress installation" option is off by default to keep scans focused on WordPress itself. Enable it in Durabl → Vulnerability Scanner settings to include these in future scans, or ignore this notice if those paths are expected.', 'durabl' ),
				$total,
				$listing
			),
			array(
				'paths'  => $skipped,
				'total'  => $total,
				'option' => ScanGeneral::OPTION_SCAN_OUTSIDE_WORDPRESS,
			)
		);
	}

	/**
	 * Resolves the WordPress install root for the skipped-paths listing.
	 * Extracted so tests can point it at a sandboxed fixture directory
	 * instead of the real ABSPATH.
	 */
	protected function abspath_root(): string {
		return rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
	}

	/**
	 * Returns ABSPATH-root entries that are not part of the canonical
	 * WordPress install. Sorted alphabetically for stable output.
	 *
	 * @return string[]
	 */
	private function list_skipped_top_level(): array {
		$abspath = $this->abspath_root();

		if ( '/' === $abspath || ! is_dir( $abspath ) || ! is_readable( $abspath ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- Scanner needs direct local filesystem traversal.
		$entries = scandir( $abspath );
		if ( false === $entries ) {
			return array();
		}

		$walk_names = $this->walk_top_level();
		$out        = array();
		foreach ( $entries as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( isset( $walk_names[ $name ] ) ) {
				continue;
			}
			$out[] = $name;
		}

		sort( $out, SORT_STRING );
		return $out;
	}
}
