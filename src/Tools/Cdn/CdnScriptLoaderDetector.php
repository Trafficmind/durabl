<?php

namespace Durabl\Plugin\Tools\Cdn;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a script must stay on the origin because it loads other files relative to
 * its own address.
 *
 * On the storage every file sits under a fingerprinted key ({@see CdnObjectKey}):
 * `chunk.js` is stored as `chunk.674d62c11e82.js`. A script served from there that
 * builds a URL in the browser (`import('./chunk.js')`, webpack's automatic public path,
 * `new URL( './w.js', import.meta.url )`) asks for the plain name and gets a 404. Such
 * a script stays on the origin, where the plain names exist; the files it loads are not
 * in the page, so they resolve on the origin too.
 *
 * A worker never runs from another origin, even when the file exists there: the browser
 * refuses `new Worker()` with a cross-origin URL. The worker file is often named by a URL
 * the page builds in PHP, and the URL rewriter moves that URL to the CDN, so the script
 * that creates the worker staying on the origin is not enough.
 * {@see self::keeps_folder_on_origin()} reports such a script, so that the caller keeps
 * the scripts of its whole folder on the origin. A worker built from a `Blob` or a `data:`
 * URL belongs to the page's origin and is not reported.
 *
 * The signals are plain text matches, comments included, and each one may report a file
 * that would work from the CDN. That costs a little CDN traffic; a missed loader is a
 * broken site. A match that fails to run (a PCRE limit) counts as a signal for the same
 * reason.
 *
 * A script longer than {@see self::MAX_BYTES} is not inspected and stays on the origin.
 *
 * Pure: it inspects a string and reads no file.
 */
final class CdnScriptLoaderDetector {

	/**
	 * The largest script that is inspected.
	 *
	 * The push reads a script whole to inspect it, inside a background request that
	 * runs under the WordPress memory limit (40 MB by default). A larger read can exhaust
	 * it, and a fatal error stops the push before it counts the attempt, so every later
	 * run fails on the same file. A caller reads at most one byte more than this, so that
	 * {@see self::inspect()} can tell a longer script.
	 */
	public const MAX_BYTES = 5 * 1024 * 1024;

	/** A script longer than {@see self::MAX_BYTES}, which is not inspected. */
	public const REASON_TOO_LARGE = 'too_large';

	/** `import()` of a relative path, a template literal or an expression. */
	public const REASON_DYNAMIC_IMPORT = 'dynamic_import';

	/** A static `import` or `export … from` of a relative path. */
	public const REASON_STATIC_IMPORT = 'static_import';

	/** `import.meta`, which resolves URLs against the module's own address. */
	public const REASON_IMPORT_META = 'import_meta';

	/** `document.currentScript` read for its `src`, as webpack's automatic public path does. */
	public const REASON_CURRENT_SCRIPT = 'current_script';

	/** A scan of the page's `<script>` tags for their `src`, as TinyMCE and CodeMirror do. */
	public const REASON_SCRIPT_SCAN = 'script_scan';

	/** The chunk loader of a webpack runtime. */
	public const REASON_WEBPACK_RUNTIME = 'webpack_runtime';

	/** A worker, service worker or worklet started from a URL. */
	public const REASON_WORKER = 'worker';

	/**
	 * The signals other than workers, in report order.
	 *
	 * Bare specifiers (`import( '@wordpress/a11y' )`, `from "@wordpress/interactivity"`)
	 * are not signals: the import map resolves them to absolute URLs.
	 */
	private const PATTERNS = array(
		self::REASON_DYNAMIC_IMPORT  => '/(?<![\w$.])import\s*\(\s*(?:`|[\'"](?:\.{1,2}\/|\/)|[^\'"`\s)])/',
		self::REASON_STATIC_IMPORT   => '/(?<![\w$.])(?:from|import)\s*[\'"](?:\.{1,2}\/|\/(?!\/))/',
		self::REASON_IMPORT_META     => '/(?<![\w$.])import\.meta\b/',
		self::REASON_CURRENT_SCRIPT  => '/\bcurrentScript\b[^;]{0,120}?\.src\b/',
		self::REASON_SCRIPT_SCAN     => '/(?:getElementsByTagName\(\s*[\'"]script[\'"]\s*\)|querySelectorAll\(\s*[\'"]script)[\s\S]{0,200}?\.src\b/',
		self::REASON_WEBPACK_RUNTIME => '/Automatic publicPath|ChunkLoadError|Loading chunk |Loading CSS chunk /',
	);

	/** Workers that always take a URL. */
	private const URL_WORKER_PATTERN = '/\bimportScripts\s*\(|\bserviceWorker\s*\.\s*register\s*\(|\.addModule\s*\(/';

	/** `new Worker(` and `new SharedWorker(`, which may also take a `Blob` or `data:` URL. */
	private const WORKER_PATTERN = '/\bnew\s+(?:Shared)?Worker\s*\(/';

	/** What marks the worker's argument as a `Blob` or `data:` URL. */
	private const PAGE_ORIGIN_WORKER_PATTERN = '/createObjectURL|[\'"`]data:/';

	/**
	 * How far around `new Worker(` to look for {@see self::PAGE_ORIGIN_WORKER_PATTERN}.
	 * Minified code builds the `Blob` URL just before the call, often in a variable.
	 */
	private const WORKER_CONTEXT_BEFORE = 300;
	private const WORKER_CONTEXT_AFTER  = 60;

	/** @var string[] */
	private $reasons;

	/**
	 * Signals found by {@see self::inspect()}.
	 *
	 * @param string[] $reasons
	 */
	private function __construct( array $reasons ) {
		$this->reasons = $reasons;
	}

	/**
	 * The signals a script's source holds, or only {@see self::REASON_TOO_LARGE} when it
	 * is longer than {@see self::MAX_BYTES}.
	 */
	public static function inspect( string $source ): self {
		if ( strlen( $source ) > self::MAX_BYTES ) {
			return new self( array( self::REASON_TOO_LARGE ) );
		}

		$reasons = array();

		foreach ( self::PATTERNS as $reason => $pattern ) {
			if ( 0 !== preg_match( $pattern, $source ) ) {
				$reasons[] = $reason;
			}
		}

		if ( self::starts_url_worker( $source ) ) {
			$reasons[] = self::REASON_WORKER;
		}

		return new self( $reasons );
	}

	/** Whether the script must be served from the origin. */
	public function keeps_on_origin(): bool {
		return array() !== $this->reasons;
	}

	/** Whether every script in the script's folder must be served from the origin. */
	public function keeps_folder_on_origin(): bool {
		return in_array( self::REASON_WORKER, $this->reasons, true );
	}

	/**
	 * The signals found, as `REASON_*` values in declaration order.
	 *
	 * @return string[]
	 */
	public function reasons(): array {
		return $this->reasons;
	}

	/** Whether the source starts a worker from a URL rather than from a `Blob` or `data:` URL. */
	private static function starts_url_worker( string $source ): bool {
		if ( 0 !== preg_match( self::URL_WORKER_PATTERN, $source ) ) {
			return true;
		}

		$found = preg_match_all( self::WORKER_PATTERN, $source, $matches, PREG_OFFSET_CAPTURE );
		if ( false === $found ) {
			return true;
		}

		foreach ( $matches[0] as $match ) {
			$start   = max( 0, $match[1] - self::WORKER_CONTEXT_BEFORE );
			$context = (string) substr( $source, $start, $match[1] - $start + self::WORKER_CONTEXT_AFTER );

			if ( 1 !== preg_match( self::PAGE_ORIGIN_WORKER_PATTERN, $context ) ) {
				return true;
			}
		}

		return false;
	}
}
