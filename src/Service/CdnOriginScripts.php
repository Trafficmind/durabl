<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Tools\Cdn\CdnScriptLoaderDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Decides, at upload time, which files the push keeps on the origin
 * ({@see \Durabl\Plugin\Model\CdnFile::STATUS_ORIGIN}) instead of uploading them.
 *
 * - A file the {@see self::FILTER} filter names, whatever its type.
 * - A script that loads files relative to its own address, or that is too large to
 *   check ({@see CdnScriptLoaderDetector}).
 * - Any script in a folder where a script starts a worker from a URL: the worker file is
 *   often named by a URL the page builds in PHP, and the URL rewriter would move that URL
 *   to the CDN, where the browser refuses to start a worker. The push applies this in two
 *   directions: the loader's verdict keeps its folder on the origin
 *   ({@see self::check()} reports it), and a script uploaded later in that folder is
 *   checked against the loaders already kept there ({@see self::is_worker_folder()}).
 *
 * The verdict is not stored: a changed file is checked again on its next upload.
 */
class CdnOriginScripts {

	/**
	 * Filter: whether a file stays on the origin. Receives `false` and the file's path
	 * relative to `ABSPATH`; return `true` to keep it off the CDN. It applies when the
	 * file is next uploaded, that is after it changes or after a full resynchronization.
	 */
	public const FILTER = DURABL_PREFIX . 'cdn_origin_only';

	/** The file was named by {@see self::FILTER}. */
	public const REASON_FILTER = 'filter';

	/** The file sits in a folder where a script starts a worker from a URL. */
	public const REASON_FOLDER = 'folder';

	/**
	 * A stylesheet whose references could not be rewritten to the origin
	 * ({@see CdnCssRewriter}): too large to parse, or holding a reference it cannot map.
	 * The push decides it during the transfer, not here.
	 */
	public const REASON_STYLESHEET = 'stylesheet';

	/** Extensions the detector inspects. */
	private const SCRIPT_EXTENSIONS = array( 'js', 'mjs' );

	/** @var CdnFilesRepository */
	private $repository;

	/**
	 * The directory the stored paths are relative to.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Folders already decided in this request: `true` when a script there starts a
	 * worker from a URL.
	 *
	 * @var array<string,bool>
	 */
	private $worker_folders = array();

	/**
	 * Reads the scripts of the table through `$repository`.
	 *
	 * @param string|null $root The directory the stored paths are relative to; `ABSPATH`
	 *                          when null.
	 */
	public function __construct( CdnFilesRepository $repository, ?string $root = null ) {
		$this->repository = $repository;
		$this->root       = null === $root ? ABSPATH : rtrim( $root, '/\\' ) . '/';
	}

	/**
	 * Why a file stays on the origin.
	 *
	 * `reasons` is empty when the file may be uploaded. `folder` is true when the file is
	 * a script that starts a worker from a URL, so every script of its folder has to stay
	 * on the origin too. A script that cannot be read is not decided here: the upload
	 * reports the real failure.
	 *
	 * @param string $rel_path The file's path relative to `ABSPATH`.
	 * @param string $abs      Its absolute path.
	 * @return array{reasons:string[],folder:bool}
	 */
	public function check( string $rel_path, string $abs ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
		if ( (bool) apply_filters( self::FILTER, false, $rel_path ) ) {
			return self::verdict( array( self::REASON_FILTER ) );
		}

		if ( ! self::is_script( $rel_path ) ) {
			return self::verdict( array() );
		}

		$source = self::read( $abs );
		if ( null === $source ) {
			return self::verdict( array() );
		}

		$result = CdnScriptLoaderDetector::inspect( $source );
		$folder = self::folder_of( $rel_path );

		if ( $result->keeps_folder_on_origin() ) {
			$this->worker_folders[ $folder ] = true;

			return self::verdict( $result->reasons(), true );
		}

		if ( $result->keeps_on_origin() ) {
			return self::verdict( $result->reasons() );
		}

		if ( $this->is_worker_folder( $folder ) ) {
			return self::verdict( array( self::REASON_FOLDER ) );
		}

		return self::verdict( array() );
	}

	/** The folder of a path relative to `ABSPATH`, as the repository matches it. */
	public static function folder_of( string $rel_path ): string {
		$folder = dirname( ltrim( $rel_path, '/' ) );

		return '.' === $folder ? '' : $folder;
	}

	/**
	 * Whether a script already kept on the origin in `$folder` starts a worker from a URL.
	 * Those scripts are read again rather than remembered, so a loader that changed is
	 * judged by what it holds now. The answer is kept for the rest of the request.
	 */
	private function is_worker_folder( string $folder ): bool {
		if ( isset( $this->worker_folders[ $folder ] ) ) {
			return $this->worker_folders[ $folder ];
		}

		$found = false;
		foreach ( $this->repository->origin_scripts_in_folder( $folder ) as $rel_path ) {
			$source = self::read( $this->root . ltrim( $rel_path, '/' ) );
			if ( null !== $source && CdnScriptLoaderDetector::inspect( $source )->keeps_folder_on_origin() ) {
				$found = true;
				break;
			}
		}

		$this->worker_folders[ $folder ] = $found;

		return $found;
	}

	private static function is_script( string $rel_path ): bool {
		return in_array( strtolower( (string) pathinfo( $rel_path, PATHINFO_EXTENSION ) ), self::SCRIPT_EXTENSIONS, true );
	}

	/**
	 * A script's source, at most one byte past {@see CdnScriptLoaderDetector::MAX_BYTES}, so
	 * that the detector can tell a longer file without the whole of it in memory. Null
	 * when the file cannot be read.
	 */
	private static function read( string $abs ): ?string {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file that may vanish; the upload reports the failure.
		$source = @file_get_contents( $abs, false, null, 0, CdnScriptLoaderDetector::MAX_BYTES + 1 );

		return is_string( $source ) ? $source : null;
	}

	/**
	 * The shape {@see self::check()} answers with.
	 *
	 * @param string[] $reasons
	 * @return array{reasons:string[],folder:bool}
	 */
	private static function verdict( array $reasons, bool $folder = false ): array {
		return array(
			'reasons' => $reasons,
			'folder'  => $folder,
		);
	}
}
