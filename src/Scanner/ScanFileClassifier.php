<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\FileIndexCheck;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;

defined( 'ABSPATH' ) || exit;

/**
 * Scanner-scope file classification shared by the full scan's file index and the
 * incremental pipeline: which top-level entries are walked, which files are
 * indexable/content-scannable, which component owns a file, and which real
 * directories count as allowed roots.
 *
 * Extracted from FileIndexCheck so both pipelines answer those questions with
 * one implementation. The extension sets stay on FileIndexCheck (other checks
 * reference them there); this class reads them from it.
 *
 * Every WordPress lookup is memoised per instance: the inputs (constants, the
 * plugin and theme lists, options) do not change within one scan chunk or one
 * incremental tick. Nothing here reads file contents.
 */
class ScanFileClassifier {

	/**
	 * Replacement for default_content_roots(), see use_root_sources().
	 *
	 * @var (callable(): string[])|null
	 */
	private $content_roots_source = null;

	/**
	 * Replacement for the ABSPATH-derived root, see use_root_sources().
	 *
	 * @var (callable(): string)|null
	 */
	private $abspath_root_source = null;

	/**
	 * Plugin roots, lazy-loaded by get_plugin_roots().
	 *
	 * @var array<int,array{root:string,exact:bool,slug:string,name:string,version:string}>|null
	 */
	private $plugin_roots;

	/**
	 * Theme roots, lazy-loaded by get_theme_roots().
	 *
	 * @var array<int,array{root:string,slug:string,name:string,version:string}>|null
	 */
	private $theme_roots;

	/**
	 * Memoised walk_top_level() answer.
	 *
	 * @var array<string,true>|null
	 */
	private $walk_top_level;

	/** @var bool|null */
	private $non_code_scan;

	/** @var ScanExclusionMatcher|null */
	private $exclusions;

	/**
	 * Redirects the content-root and install-root lookups. FileIndexCheck routes
	 * its own overridable seams through here so fixtures that replace them keep
	 * steering the classification.
	 *
	 * @param callable(): string[] $content_roots Answers the content roots.
	 * @param callable(): string   $abspath_root  Answers the install root.
	 */
	public function use_root_sources( callable $content_roots, callable $abspath_root ): void {
		$this->content_roots_source = $content_roots;
		$this->abspath_root_source  = $abspath_root;
		$this->walk_top_level       = null;
	}

	/**
	 * Top-level ABSPATH entries walked when scan_outside_wordpress is off: the
	 * canonical FileIndexCheck::EXPECTED_TOP_LEVEL plus the first path segment of
	 * every content root that lives under ABSPATH at a non-canonical location.
	 *
	 * @return array<string,true>
	 */
	public function walk_top_level(): array {
		if ( null !== $this->walk_top_level ) {
			return $this->walk_top_level;
		}
		$set = FileIndexCheck::EXPECTED_TOP_LEVEL;
		foreach ( $this->relocated_root_segments() as $segment ) {
			$set[ $segment ] = true;
		}
		$this->walk_top_level = $set;
		return $set;
	}

	/**
	 * First-path-segment names of content roots under ABSPATH. Canonical roots
	 * collapse to 'wp-content'; a relocated root yields its real segment. Roots
	 * outside ABSPATH are ignored — the ABSPATH walk cannot reach them.
	 *
	 * @return string[]
	 */
	public function relocated_root_segments(): array {
		$abspath  = $this->abspath_root();
		$segments = array();
		foreach ( $this->content_roots() as $root ) {
			$root = rtrim( str_replace( '\\', '/', $root ), '/' );
			if ( '' === $root || ! Str::starts_with( $root . '/', $abspath ) ) {
				continue;
			}
			$rel = ltrim( (string) substr( $root . '/', strlen( $abspath ) ), '/' );
			$seg = explode( '/', $rel )[0];
			if ( '' !== $seg && '.' !== $seg && '..' !== $seg ) {
				$segments[ $seg ] = true;
			}
		}
		return array_keys( $segments );
	}

	/**
	 * Absolute WordPress content roots: the redirected source when one is set.
	 *
	 * @return string[]
	 */
	public function content_roots(): array {
		if ( null !== $this->content_roots_source ) {
			return (array) call_user_func( $this->content_roots_source );
		}
		return $this->default_content_roots();
	}

	/**
	 * WP_CONTENT_DIR, the plugin dirs, every installed theme's stylesheet
	 * directory (a register_theme_directory() root included) and the uploads
	 * basedir. Each source tolerates an unavailable WP API so coverage degrades to
	 * the canonical layout rather than fatal.
	 *
	 * @return string[]
	 */
	public function default_content_roots(): array {
		$roots = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$roots[] = WP_PLUGIN_DIR;
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$roots[] = WPMU_PLUGIN_DIR;
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$roots[] = (string) get_theme_root();
		}
		foreach ( $this->get_theme_roots() as $theme ) {
			$roots[] = $theme['root'];
		}
		if ( function_exists( 'wp_get_upload_dir' ) ) {
			$uploads = wp_get_upload_dir();
			if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
				$roots[] = (string) $uploads['basedir'];
			}
		}
		return $roots;
	}

	/** The install root with forward slashes and one trailing slash. */
	public function abspath_root(): string {
		if ( null !== $this->abspath_root_source ) {
			return (string) call_user_func( $this->abspath_root_source );
		}
		return rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) . '/';
	}

	/**
	 * Real directories a file may resolve into: realpath of ABSPATH and of every
	 * content root. A content root outside ABSPATH is listed too — it is where
	 * relocated plugins/themes really live — but no walk starts from it.
	 *
	 * @return string[] Real paths with forward slashes and a trailing slash, deduplicated.
	 */
	public function allowed_real_roots(): array {
		$out = array();
		foreach ( array_merge( array( $this->abspath_root() ), $this->content_roots() ) as $root ) {
			$real = '' !== $root ? realpath( $root ) : false;
			if ( false !== $real && is_dir( $real ) ) {
				$out[ rtrim( str_replace( '\\', '/', $real ), '/' ) . '/' ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Index/scan classification of one file, without reading it. Null when the
	 * file is not indexable: unknown extension, excluded, or a non-code format
	 * outside every component while the "scan as executable" option is off.
	 *
	 * @return array{rel_path:string,content_scannable:bool,for_hash:bool,is_non_code:bool,component:array{type:string,slug:string,name:string,version:string}}|null
	 */
	public function classify( string $abs ): ?array {
		list( $content_scannable, $for_hash, $is_non_code ) = $this->name_class( $abs );

		if ( ! $content_scannable && ! $for_hash ) {
			return null;
		}

		$rel = $this->relative_path( $abs );

		if ( $this->is_excluded( $rel, $abs ) ) {
			return null;
		}

		$component = $this->resolve_component( $abs );

		// With the option off, non-code formats are indexed only inside component
		// directories, where official checksums make the hash worth computing.
		if ( $is_non_code && '' === $component['type'] && ! $this->non_code_scan_enabled() ) {
			return null;
		}

		return array(
			'rel_path'          => $rel,
			'content_scannable' => $content_scannable,
			'for_hash'          => $for_hash,
			'is_non_code'       => $is_non_code,
			'component'         => $component,
		);
	}

	/**
	 * The `content_scannable` answer of classify() without resolving the owning
	 * component: by name, and not excluded. The component can only turn away a
	 * non-code file while non-code scanning is off — and such a file is not
	 * content-scannable in the first place — so this is the same answer without
	 * the plugin/theme lookups, cheap enough for upload hooks and a per-file walk.
	 */
	public function content_scannable( string $abs ): bool {
		return $this->name_class( $abs )[0] && ! $this->is_excluded( $this->relative_path( $abs ), $abs );
	}

	/**
	 * What the file name alone says: content-scannable, indexable for hashing,
	 * a non-code format.
	 *
	 * @return array{0:bool,1:bool,2:bool}
	 */
	private function name_class( string $abs ): array {
		$ext         = strtolower( (string) pathinfo( $abs, PATHINFO_EXTENSION ) );
		$is_non_code = isset( FileIndexCheck::NON_CODE_EXTENSIONS[ $ext ] );

		// Non-code formats are content-scanned only when the operator opts into
		// treating them as executable; code files are always content-scannable.
		$content_scannable = isset( FileIndexCheck::SCANNED_FILENAMES[ basename( $abs ) ] )
			|| isset( FileIndexCheck::CODE_EXTENSIONS[ $ext ] )
			|| ( $is_non_code && $this->non_code_scan_enabled() );
		$for_hash          = $content_scannable || isset( FileIndexCheck::HASH_ONLY_EXTENSIONS[ $ext ] ) || $is_non_code;

		return array( $content_scannable, $for_hash, $is_non_code );
	}

	/**
	 * Which installed component (plugin, theme, core) owns the file; empty
	 * strings outside every component directory (uploads/, cache/, …).
	 *
	 * @return array{type:string,slug:string,name:string,version:string}
	 */
	public function resolve_component( string $abs ): array {
		foreach ( $this->get_plugin_roots() as $plugin ) {
			// Single-file plugins (Hello Dolly's hello.php) match by exact path: a
			// directory-prefix match would wrongly attribute siblings such as a
			// quarantined "hello.php.suspected" to the plugin.
			$matched = ! empty( $plugin['exact'] )
				? $abs === $plugin['root']
				: Str::starts_with( $abs, $plugin['root'] );
			if ( $matched ) {
				return array(
					'type'    => 'plugin',
					'slug'    => $plugin['slug'],
					'name'    => $plugin['name'],
					'version' => $plugin['version'],
				);
			}
		}
		foreach ( $this->get_theme_roots() as $theme ) {
			if ( Str::starts_with( $abs, $theme['root'] ) ) {
				return array(
					'type'    => 'theme',
					'slug'    => $theme['slug'],
					'name'    => $theme['name'],
					'version' => $theme['version'],
				);
			}
		}
		$abspath = $this->normalize_path( ABSPATH );
		if (
			Str::starts_with( $abs, $abspath . 'wp-admin/' ) ||
			Str::starts_with( $abs, $abspath . 'wp-includes/' ) ||
			! Str::contains( (string) substr( $abs, strlen( $abspath ) ), '/' )
		) {
			return array(
				'type'    => 'core',
				'slug'    => '',
				'name'    => 'WordPress',
				'version' => get_bloginfo( 'version' ),
			);
		}
		return array(
			'type'    => '',
			'slug'    => '',
			'name'    => '',
			'version' => '',
		);
	}

	/**
	 * Plugin roots with name and version, lazy-loaded once.
	 *
	 * @return array<int,array{root:string,exact:bool,slug:string,name:string,version:string}>
	 */
	public function get_plugin_roots(): array {
		if ( null !== $this->plugin_roots ) {
			return $this->plugin_roots;
		}
		$this->plugin_roots = array();
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			return $this->plugin_roots;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $plugin_file => $data ) {
			$plugin_file = (string) $plugin_file;
			$parts       = explode( '/', $plugin_file );

			if ( count( $parts ) < 2 ) {
				// Single-file plugin: keyed by its exact file path. The slug mirrors
				// PluginFileHashCheck::resolve_single_file() (TextDomain, else filename).
				$text_domain          = trim( (string) ( $data['TextDomain'] ?? '' ) );
				$this->plugin_roots[] = array(
					'root'    => WP_PLUGIN_DIR . '/' . $plugin_file,
					'exact'   => true,
					'slug'    => '' !== $text_domain ? $text_domain : basename( $plugin_file, '.php' ),
					'name'    => CheckFinding::plain_text( (string) ( $data['Name'] ?? $plugin_file ) ),
					'version' => (string) ( $data['Version'] ?? '' ),
				);
				continue;
			}
			$this->plugin_roots[] = array(
				'root'    => trailingslashit( WP_PLUGIN_DIR . '/' . $parts[0] ),
				'exact'   => false,
				'slug'    => $parts[0],
				'name'    => CheckFinding::plain_text( (string) ( $data['Name'] ?? $parts[0] ) ),
				'version' => (string) ( $data['Version'] ?? '' ),
			);
		}
		return $this->plugin_roots;
	}

	/**
	 * Theme roots with name and version, lazy-loaded once. Tolerates a non-array
	 * `wp_get_themes()` (unavailable API, a filter returning junk).
	 *
	 * @return array<int,array{root:string,slug:string,name:string,version:string}>
	 */
	public function get_theme_roots(): array {
		if ( null !== $this->theme_roots ) {
			return $this->theme_roots;
		}
		$themes            = function_exists( 'wp_get_themes' ) ? wp_get_themes() : null;
		$this->theme_roots = array();
		foreach ( is_array( $themes ) ? $themes : array() as $slug => $theme ) {
			$this->theme_roots[] = array(
				'root'    => trailingslashit( $theme->get_stylesheet_directory() ),
				'slug'    => (string) $slug,
				'name'    => CheckFinding::plain_text( (string) $theme->get( 'Name' ) ),
				'version' => (string) $theme->get( 'Version' ),
			);
		}
		return $this->theme_roots;
	}

	/** Path relative to ABSPATH; an absolute path outside it is returned unchanged. */
	public function relative_path( string $abs ): string {
		$base = $this->normalize_path( ABSPATH );
		if ( Str::starts_with( $abs, $base ) ) {
			return ltrim( (string) substr( $abs, strlen( $base ) ), '/' );
		}
		return $abs;
	}

	public function normalize_path( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		if ( is_dir( $path ) ) {
			return trailingslashit( $path );
		}
		return $path;
	}

	/**
	 * Whether non-code formats are indexed outside components and content-scanned.
	 * Memoised so the option lookup happens once, not per file.
	 */
	public function non_code_scan_enabled(): bool {
		if ( null === $this->non_code_scan ) {
			$this->non_code_scan = ScanGeneral::is_enabled( ScanGeneral::OPTION_SCAN_NON_CODE_FILES );
		}
		return $this->non_code_scan;
	}

	public function is_excluded( string $relative_path, string $absolute_path ): bool {
		if ( null === $this->exclusions ) {
			$this->exclusions = ScanExclusionMatcher::from_options();
		}
		return $this->exclusions->is_excluded( $relative_path, $absolute_path );
	}
}
