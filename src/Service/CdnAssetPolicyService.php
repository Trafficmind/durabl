<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Model\CdnFile;
use Durabl\Plugin\Tools\Cdn\HtaccessAccessRules;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for CDN asset eligibility and path classification.
 *
 * The filesystem inventory and public URL rewriter must agree on extensions,
 * source scope, target roots and excluded subtrees. WordPress path helpers and
 * Settings-derived allowlists are memoised for the lifetime of this instance so
 * repeated URL checks in one request do not rebuild them for every asset.
 *
 * **It knows no blogs.** `cdn_files` keys on `rel_path_hash` alone — one row per file
 * for the whole install — and one scan fills the one storage every blog is served from,
 * so a path is either an eligible static asset or it is not. Uploads are still resolved
 * against the *network* root ({@see self::uploads_root()}), never the current blog's
 * `basedir`, so `sites/<id>/…` classifies as `uploads` on every blog instead of falling
 * through to `content` on its neighbours.
 */
class CdnAssetPolicyService {

	/**
	 * Static assets accepted by the CDN storage server. Lower-case, no dot.
	 *
	 * The storage server validates uploads against its MIME allowlist and drops
	 * rejected files after transfer. Keep this set aligned with that allowlist;
	 * audio/video, AVIF and ICO are intentionally absent until storage accepts
	 * their MIME types.
	 */
	private const STATIC_EXTENSIONS = array(
		// Images.
		'jpg'   => true,
		'jpeg'  => true,
		'png'   => true,
		'gif'   => true,
		'webp'  => true,
		'svg'   => true,
		'bmp'   => true,
		'tif'   => true,
		'tiff'  => true,
		// Fonts.
		'woff'  => true,
		'woff2' => true,
		'ttf'   => true,
		'otf'   => true,
		'eot'   => true,
		// Styles and scripts.
		'css'   => true,
		'js'    => true,
		'mjs'   => true,
		'map'   => true,
		// Documents.
		'pdf'   => true,
	);

	/**
	 * Settings file-type categories mapped to accepted extensions.
	 *
	 * Every accepted extension must belong to exactly one category so enabling
	 * all categories reproduces {@see self::STATIC_EXTENSIONS}.
	 */
	private const FILE_TYPE_EXTENSIONS = array(
		'css'       => array( 'css' ),
		'js'        => array( 'js', 'mjs', 'map' ),
		'fonts'     => array( 'woff', 'woff2', 'ttf', 'otf', 'eot' ),
		'images'    => array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'tif', 'tiff' ),
		'documents' => array( 'pdf' ),
	);

	/** Every source category produced by path classification. */
	private const SOURCE_LABELS = array(
		CdnFile::SOURCE_UPLOADS,
		CdnFile::SOURCE_THEME,
		CdnFile::SOURCE_PLUGIN,
		CdnFile::SOURCE_CORE,
		CdnFile::SOURCE_CONTENT,
	);

	/** Directory names whose complete subtree is excluded wherever they appear. */
	private const EXCLUDED_DIRS = array(
		'node_modules' => true,
	);

	/**
	 * Directories under `wp-content` that are never uploaded: page and asset caches,
	 * whose files are regenerated under new names and served from the origin by the
	 * plugin that wrote them, and core's update scratch space, which holds whole
	 * copies of plugins and themes while they are replaced.
	 */
	private const EXCLUDED_CONTENT_DIRS = array( 'cache', 'et-cache', 'litespeed', 'wphb-cache', 'upgrade', 'upgrade-temp-backup' );

	/**
	 * Directories under a site's uploads base that hold private downloads, form
	 * submissions, invoices, resumes, member and community files and logs: shop and
	 * download-manager files are served by their plugin after its own access check, and
	 * files visitors attach to a form or a profile are personal data that the site never
	 * links, so a public copy on the storage would bypass both.
	 * Matched under the network uploads root and under every subsite's `sites/<id>/`
	 * base. An entry may be a nested path, for a plugin that keeps its form uploads
	 * below a directory that also holds public files.
	 */
	private const EXCLUDED_UPLOADS_DIRS = array(
		'woocommerce_uploads',
		'wc-logs',
		'edd',
		'dlm_uploads',
		'_pda',
		'gravity_forms',
		'wpforms',
		'ninja-forms',
		'formidable',
		'forminator',
		'fluentform',
		'wpcf7_uploads',
		'elementor/forms',
		'jet-form-builder',
		'everest_forms_uploads',
		'ws-form',
		'wpo_wcpdf',
		'job-manager-uploads',
		'ultimatemember',
		'bb_medias',
		'bb_documents',
		'assignments',
	);

	/** Largest `.htaccess` read to decide whether a directory refuses web access. */
	private const HTACCESS_MAX_BYTES = 65536;

	/**
	 * Filter over the always-excluded directories: absolute paths with forward slashes,
	 * where a `*` segment stands for any one directory name. A directory listed here is
	 * not walked, not tracked when an attachment lands in it, and not rewritten.
	 */
	public const EXCLUDED_DIRS_FILTER = DURABL_PREFIX . 'cdn_excluded_dirs';

	/** @var CdnSettingsService|null */
	private $settings;

	/**
	 * Memoised CDN target roots.
	 *
	 * @var string[]|null
	 */
	private $target_dirs;

	/**
	 * Memoised inventory roots before nested ones are pruned.
	 *
	 * @var string[]|null
	 */
	private $root_dirs;

	/**
	 * Memoised source classification roots.
	 *
	 * @var array<string,string>|null
	 */
	private $source_bases;

	/**
	 * Memoised network uploads root — `''` when uploads are unavailable.
	 *
	 * Not the *current blog's* `basedir`: on a subsite that is `<root>/sites/<id>`, and
	 * classifying by it is what made one blog read another's media as `content` and
	 * store it against the network.
	 *
	 * @var string|null
	 */
	private $uploads_root;

	/**
	 * Memoised always-excluded directories, each split into its path segments.
	 *
	 * @var array<int,string[]>|null
	 */
	private $excluded_trees;

	/**
	 * Memoised Settings extension scope.
	 *
	 * @var array<string,bool>|null
	 */
	private $allowed_extensions;

	/**
	 * Memoised Settings source scope.
	 *
	 * @var array<string,bool>|null
	 */
	private $allowed_sources;

	/**
	 * Memoised real paths of the target roots, each with a trailing slash.
	 *
	 * @var string[]|null
	 */
	private $real_target_dirs;

	/**
	 * Memoised answers of {@see self::resolves_inside_targets()} for directories.
	 *
	 * @var array<string,bool>
	 */
	private $dir_inside_targets = array();

	/**
	 * Memoised `.htaccess` access rules ({@see self::access_rules()}), keyed by directory.
	 *
	 * @var array<string,HtaccessAccessRules>
	 */
	private $access_rules = array();

	/**
	 * Memoised {@see self::site_root_dirs()}.
	 *
	 * @var string[]|null
	 */
	private $site_roots;

	public function __construct( ?CdnSettingsService $settings = null ) {
		$this->settings = $settings;
	}

	/**
	 * Settings file-type category keys exposed by the compatibility facade/API.
	 *
	 * @return string[]
	 */
	public static function file_type_keys(): array {
		return array_keys( self::FILE_TYPE_EXTENSIONS );
	}

	/**
	 * Convert enabled Settings file-type categories to an extension lookup.
	 *
	 * @param array<string,bool> $file_types
	 * @return array<string,bool>
	 */
	public static function extensions_for_types( array $file_types ): array {
		$allowed = array();
		foreach ( self::FILE_TYPE_EXTENSIONS as $type => $extensions ) {
			if ( empty( $file_types[ $type ] ) ) {
				continue;
			}
			// Every category extension is a static extension, which
			// CdnAssetPolicyServiceTest holds.
			foreach ( $extensions as $extension ) {
				$allowed[ $extension ] = true;
			}
		}

		return $allowed;
	}

	/**
	 * Convert enabled Settings folder roots to a source lookup.
	 *
	 * Every source, `content` included, is a key of the scope: `content` is the rest
	 * of wp-content outside the other roots, and it is off unless switched on.
	 *
	 * @param array<string,bool> $folder_scope
	 * @return array<string,bool>
	 */
	public static function sources_for_scope( array $folder_scope ): array {
		$allowed = array();
		foreach ( self::SOURCE_LABELS as $source ) {
			if ( ! empty( $folder_scope[ $source ] ) ) {
				$allowed[ $source ] = true;
			}
		}

		return $allowed;
	}

	/**
	 * Whether a path has an accepted static extension.
	 *
	 * @param array<string,bool>|null $allowed Extension lookup or null for the full set.
	 */
	public static function has_static_extension( string $path, ?array $allowed = null ): bool {
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$set       = null === $allowed ? self::STATIC_EXTENSIONS : $allowed;

		return isset( $set[ $extension ] );
	}

	/**
	 * Whether a path holds no `#` or `?`. The storage host refuses a request whose path
	 * carries either one, even percent-encoded, so such a file is neither uploaded nor
	 * rewritten and stays on the origin.
	 */
	private static function has_url_safe_name( string $path ): bool {
		return false === strpbrk( $path, '#?' );
	}

	/**
	 * Full path policy used by the compatibility facade.
	 *
	 * Null allowlists preserve the legacy meaning: all configured CDN file types
	 * and sources are eligible, independent of the injected Settings service.
	 *
	 * @param array<string,bool>|null $allowed_extensions
	 * @param array<string,bool>|null $allowed_sources
	 */
	public function is_cdn_asset( string $abs, ?array $allowed_extensions = null, ?array $allowed_sources = null ): bool {
		return self::has_static_extension( $abs, $allowed_extensions )
			&& self::has_url_safe_name( $abs )
			&& ! $this->is_in_excluded_dir( $abs )
			&& $this->is_under_target_dir( $abs )
			&& $this->is_source_in_scope( $abs, $allowed_sources );
	}

	/** Whether a path is eligible under the current Settings scopes. */
	public function is_configured_cdn_asset( string $abs ): bool {
		return $this->is_cdn_asset( $abs, $this->allowed_extensions(), $this->allowed_sources() );
	}

	/**
	 * Extension/source gate used after a target-root walk or for an attachment.
	 *
	 * Target containment and excluded-subtree pruning are handled by the caller's
	 * traversal, matching the tracking service's existing attachment semantics.
	 *
	 * There is no ownership half to this gate any more: one scan indexes the whole
	 * install into one storage, so every static file in a configured source is in scope
	 * whichever blog's uploads subtree it sits in.
	 */
	public function is_configured_static_path( string $abs ): bool {
		return self::has_static_extension( $abs, $this->allowed_extensions() )
			&& self::has_url_safe_name( $abs )
			&& isset( $this->allowed_sources()[ $this->source_of( $abs ) ] )
			&& ! $this->is_in_excluded_tree( $abs )
			&& $this->resolves_inside_targets( $abs )
			&& ! $this->is_in_access_denied_dir( $abs )
			&& ! $this->is_excluded_through_links( $abs );
	}

	/**
	 * Whether a file the site still has is kept off the CDN for its place rather than for
	 * the scope settings: in an always-excluded directory, in one that refuses web access,
	 * or reached through a link into either. Such a file can be private, so an object
	 * already uploaded for it is removed at once instead of after the grace period.
	 */
	public function withholds( string $abs ): bool {
		$abs = wp_normalize_path( $abs );

		return $this->is_in_excluded_tree( $abs ) || $this->is_in_access_denied_dir( $abs ) || $this->is_excluded_through_links( $abs );
	}

	/**
	 * Whether the inventory walk may enter a symbolic link to a directory: only when
	 * it resolves inside one of the target roots. A link that leaves them would
	 * publish files the site never serves, such as a home directory or a mounted
	 * backup volume. A link directly in the plugins directory, a themes root or
	 * `uploads/sites/` is a root of its own ({@see self::linked_root_dirs()}) unless its
	 * target holds the site. A link into an always-excluded directory is not entered, whatever its place:
	 * the exclusion goes by the directory's own path, not by the name of the link.
	 *
	 * @param string $abs  The link's path.
	 * @param string $real The path it resolves to.
	 */
	public function is_followable_link( string $abs, string $real ): bool {
		return $this->is_inside_targets( $real ) && ! $this->is_in_excluded_tree( rtrim( wp_normalize_path( $real ), '/' ) );
	}

	/** Whether a single directory name denotes an excluded subtree. */
	public function is_excluded_directory_name( string $name ): bool {
		return isset( self::EXCLUDED_DIRS[ strtolower( $name ) ] );
	}

	/**
	 * Whether the inventory walk should enter a directory.
	 *
	 * Mirrors {@see self::is_configured_static_path()} one level up, so a subtree that
	 * cannot yield a file is never listed: an excluded directory is skipped, and so is
	 * one whose source is out of scope unless an enabled root lies below it — with
	 * `content` off, `wp-content` is still entered for `themes`, `plugins` and
	 * `uploads`, and nothing else in it is.
	 */
	public function is_walkable_directory( string $dir ): bool {
		$dir = rtrim( wp_normalize_path( $dir ), '/' );

		if ( $this->is_excluded_directory_name( basename( $dir ) ) || $this->is_in_excluded_tree( $dir ) || $this->access_rules( $dir )->refuses_every_file() ) {
			return false;
		}

		$allowed = $this->allowed_sources();
		if ( isset( $allowed[ $this->source_of( $dir ) ] ) ) {
			return true;
		}

		foreach ( $this->source_bases() as $source => $base ) {
			if ( isset( $allowed[ $source ] ) && '' !== $base && Str::starts_with( $base . '/', $dir . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The network's uploads root: `wp-content/uploads`, the directory a subsite's
	 * `sites/<id>/` subtree hangs off.
	 *
	 * Derived from the current blog's `basedir` by stripping that suffix rather than
	 * assembled from `WP_CONTENT_DIR`, so a relocated uploads directory still resolves.
	 */
	public function uploads_root(): string {
		if ( null !== $this->uploads_root ) {
			return $this->uploads_root;
		}

		$uploads = wp_get_upload_dir();
		$basedir = empty( $uploads['error'] ) && ! empty( $uploads['basedir'] )
			? wp_normalize_path( $uploads['basedir'] )
			: '';

		$this->uploads_root = (string) preg_replace( '#/sites/\d+$#', '', $basedir );

		return $this->uploads_root;
	}

	/**
	 * Absolute roots covered by CDN inventory, with nested roots removed.
	 *
	 * @return string[]
	 */
	public function target_dirs(): array {
		if ( null !== $this->target_dirs ) {
			return $this->target_dirs;
		}

		$this->target_dirs = self::prune_nested( $this->root_dirs() );
		return $this->target_dirs;
	}

	/**
	 * Every root covered by CDN inventory, nested roots included.
	 *
	 * @return string[]
	 */
	private function root_dirs(): array {
		if ( null !== $this->root_dirs ) {
			return $this->root_dirs;
		}

		$dirs = array(
			wp_normalize_path( ABSPATH . WPINC ),
			wp_normalize_path( WP_CONTENT_DIR ),
			wp_normalize_path( get_theme_root() ),
			wp_normalize_path( WP_PLUGIN_DIR ),
		);

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$dirs[] = wp_normalize_path( $uploads['basedir'] );
		}

		$this->root_dirs = $dirs;
		return $this->root_dirs;
	}

	/** The source category assigned to an absolute path. */
	public function source_of( string $abs ): string {
		foreach ( $this->source_bases() as $source => $base ) {
			if ( '' !== $base && Str::starts_with( $abs . '/', $base . '/' ) ) {
				return $source;
			}
		}

		return CdnFile::SOURCE_CONTENT;
	}

	/** Whether any path segment is an excluded directory name, or the path lies in an excluded directory. */
	private function is_in_excluded_dir( string $abs ): bool {
		foreach ( explode( '/', $abs ) as $segment ) {
			if ( $this->is_excluded_directory_name( $segment ) ) {
				return true;
			}
		}

		return $this->is_in_excluded_tree( $abs );
	}

	/** Whether a path is one of the always-excluded directories or lies below one. */
	private function is_in_excluded_tree( string $abs ): bool {
		$segments = explode( '/', $abs );

		foreach ( $this->excluded_trees() as $tree ) {
			if ( count( $tree ) > count( $segments ) ) {
				continue;
			}
			$matched = true;
			foreach ( $tree as $index => $segment ) {
				if ( '*' !== $segment && $segment !== $segments[ $index ] ) {
					$matched = false;
					break;
				}
			}
			if ( $matched ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The always-excluded directories, filtered through {@see self::EXCLUDED_DIRS_FILTER}
	 * and split into segments.
	 *
	 * @return array<int,string[]>
	 */
	private function excluded_trees(): array {
		if ( null !== $this->excluded_trees ) {
			return $this->excluded_trees;
		}

		$content = rtrim( wp_normalize_path( WP_CONTENT_DIR ), '/' );
		$dirs    = array();
		foreach ( self::EXCLUDED_CONTENT_DIRS as $name ) {
			$dirs[] = $content . '/' . $name;
		}

		$uploads_root = $this->uploads_root();
		if ( '' !== $uploads_root ) {
			foreach ( self::EXCLUDED_UPLOADS_DIRS as $name ) {
				$dirs[] = $uploads_root . '/' . $name;
				$dirs[] = $uploads_root . '/sites/*/' . $name;
			}
		}

		/**
		 * Filters the directories the CDN never uploads from.
		 *
		 * @param string[] $dirs Absolute paths with forward slashes; a `*` segment matches any one directory name.
		 */
		$filtered = apply_filters( self::EXCLUDED_DIRS_FILTER, $dirs ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.

		$trees = array();
		foreach ( is_array( $filtered ) ? $filtered : $dirs as $dir ) {
			if ( ! is_string( $dir ) ) {
				continue;
			}
			$dir = rtrim( wp_normalize_path( $dir ), '/' );
			if ( '' !== $dir ) {
				$trees[] = explode( '/', $dir );
			}
		}

		$this->excluded_trees = $trees;
		return $this->excluded_trees;
	}

	/**
	 * Whether a real (link-free) path lies inside the real path of a target root, so a
	 * root that is itself a link, such as an uploads directory on a mounted volume,
	 * still counts.
	 */
	private function is_inside_targets( string $real ): bool {
		if ( '' === $real ) {
			return false;
		}

		$real = rtrim( wp_normalize_path( $real ), '/' ) . '/';
		foreach ( $this->real_target_dirs() as $root ) {
			if ( Str::starts_with( $real, $root ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a file, followed through every link on its way, lies inside a target root:
	 * the same rule the walk applies to linked directories, for a file tracked without a
	 * walk (an attachment). A directory that does not exist holds no file to publish.
	 */
	private function resolves_inside_targets( string $abs ): bool {
		$dir = dirname( $abs );
		if ( ! isset( $this->dir_inside_targets[ $dir ] ) ) {
			$real                             = realpath( $dir );
			$this->dir_inside_targets[ $dir ] = false === $real || $this->is_inside_targets( $real );
		}

		return $this->dir_inside_targets[ $dir ]
			&& ( ! is_link( $abs ) || $this->is_inside_targets( (string) realpath( $abs ) ) );
	}

	/**
	 * Whether the real path of a file reached through a link lies in an always-excluded
	 * directory or in one that refuses web access. Both rules match a path, so a link
	 * named `uploads/public` that points to `uploads/wpforms` would otherwise publish
	 * the form uploads the target's own path keeps out.
	 */
	private function is_excluded_through_links( string $abs ): bool {
		$dir  = dirname( $abs );
		$real = is_link( $abs ) ? realpath( $abs ) : realpath( $dir );
		if ( false === $real ) {
			return false;
		}

		$real = rtrim( wp_normalize_path( $real ), '/' );
		if ( ! is_link( $abs ) ) {
			if ( $real === $dir ) {
				return false;
			}
			$real .= '/' . basename( $abs );
		}

		return $this->is_in_excluded_tree( $real ) || $this->is_in_access_denied_dir( $real );
	}

	/**
	 * The target roots resolved through links, each with a trailing slash.
	 *
	 * Built from every root, nested ones and the network uploads root included, not from
	 * {@see self::target_dirs()}: a root nested in another one can itself be a link that
	 * leaves it, such as an uploads directory or a plugins directory on a shared volume,
	 * and its files are still the site's own. So is a single plugin, theme or subsite
	 * uploads directory linked elsewhere ({@see self::linked_root_dirs()}).
	 *
	 * @return string[]
	 */
	private function real_target_dirs(): array {
		if ( null !== $this->real_target_dirs ) {
			return $this->real_target_dirs;
		}

		$roots = array();
		foreach ( array_merge( $this->root_dirs(), array( $this->uploads_root() ), $this->linked_root_dirs() ) as $dir ) {
			$real = '' === $dir ? false : realpath( $dir );
			if ( false !== $real ) {
				$roots[] = rtrim( wp_normalize_path( $real ), '/' ) . '/';
			}
		}

		$this->real_target_dirs = array_values( array_unique( $roots ) );
		return $this->real_target_dirs;
	}

	/**
	 * The links that sit directly in the plugins directory, in a themes root or in the
	 * network `uploads/sites/` directory. Each one is a whole plugin, theme or subsite
	 * uploads directory deployed from a shared volume, so its target is a root of its own.
	 * `uploads/sites/` is read from the network uploads root, not from the current blog's
	 * `basedir`, so another blog's linked directory counts too. A link anywhere deeper
	 * still has to resolve inside a root.
	 *
	 * A link whose target holds the WordPress root, a target root or another linked
	 * root's target, such as `/` or the parent of the site, is not a root: it would
	 * trust every file of the other sites below it.
	 *
	 * @return string[]
	 */
	private function linked_root_dirs(): array {
		$parents = array( WP_PLUGIN_DIR, get_theme_root() );
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $directory ) {
			$parents[] = (string) $directory;
		}
		$uploads_root = $this->uploads_root();
		if ( '' !== $uploads_root ) {
			$parents[] = $uploads_root . '/sites';
		}

		$links = array();
		foreach ( array_unique( array_map( 'wp_normalize_path', $parents ) ) as $parent ) {
			$parent = rtrim( $parent, '/' );
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- the directory may be missing or unreadable; listing a local code directory.
			$entries = '' === $parent ? false : @scandir( $parent );
			foreach ( false === $entries ? array() : $entries as $entry ) {
				$path = $parent . '/' . $entry;
				$real = '.' !== $entry && '..' !== $entry && is_link( $path ) && is_dir( $path ) ? realpath( $path ) : false;
				if ( false !== $real ) {
					$links[ $path ] = rtrim( wp_normalize_path( $real ), '/' ) . '/';
				}
			}
		}

		$held = array();
		foreach ( array_merge( array( ABSPATH ), $this->root_dirs(), array( $uploads_root ) ) as $dir ) {
			$real = '' === $dir ? false : realpath( $dir );
			if ( '' !== $dir ) {
				$held[] = rtrim( wp_normalize_path( $dir ), '/' ) . '/';
			}
			if ( false !== $real ) {
				$held[] = rtrim( wp_normalize_path( $real ), '/' ) . '/';
			}
		}

		$kept = array();
		foreach ( $links as $path => $target ) {
			$broad = false;
			foreach ( $held as $dir ) {
				$broad = $broad || Str::starts_with( $dir, $target );
			}
			foreach ( $links as $other ) {
				$broad = $broad || ( $other !== $target && Str::starts_with( $other, $target ) );
			}
			if ( ! $broad ) {
				$kept[] = $path;
			}
		}

		return $kept;
	}

	/**
	 * Whether a directory between the file and its target root, the root included,
	 * refuses the file. A real path outside the target roots, such as the target of a
	 * linked uploads directory, is measured from the real root that holds it.
	 *
	 * A target root inside the WordPress directory or the directory serving the home
	 * URL is measured from the outermost of them instead: media protection plugins write
	 * their rules, such as `RewriteRule ^wp-content/uploads/(.*)$ /getfile.php?f=$1`, to
	 * the `.htaccess` there, and Apache matches them against the path below it.
	 */
	private function is_in_access_denied_dir( string $abs ): bool {
		$root = '';
		foreach ( $this->target_dirs() as $dir ) {
			if ( Str::starts_with( $abs . '/', $dir . '/' ) && strlen( $dir ) > strlen( $root ) ) {
				$root = $dir;
			}
		}
		if ( '' === $root ) {
			foreach ( $this->real_target_dirs() as $dir ) {
				if ( Str::starts_with( $abs . '/', $dir ) && strlen( $dir ) > strlen( $root ) + 1 ) {
					$root = rtrim( $dir, '/' );
				}
			}
		}
		if ( '' === $root ) {
			return false;
		}

		$top = $root;
		foreach ( $this->site_roots() as $site_root ) {
			if ( Str::starts_with( $root . '/', $site_root . '/' ) && strlen( $site_root ) < strlen( $top ) ) {
				$top = $site_root;
			}
		}

		$dir = dirname( $abs );
		while ( Str::starts_with( $dir . '/', $top . '/' ) ) {
			if ( $this->access_rules( $dir )->refuses( (string) substr( $abs, strlen( $dir ) + 1 ) ) ) {
				return true;
			}
			$dir = dirname( $dir );
		}

		return false;
	}

	/**
	 * Memoised {@see self::site_root_dirs()}, without trailing slashes or the filesystem root.
	 *
	 * @return string[]
	 */
	private function site_roots(): array {
		if ( null !== $this->site_roots ) {
			return $this->site_roots;
		}

		$roots = array();
		foreach ( $this->site_root_dirs() as $dir ) {
			$dir = rtrim( wp_normalize_path( $dir ), '/' );
			if ( '' !== $dir ) {
				$roots[] = $dir;
			}
		}

		$this->site_roots = $roots;
		return $this->site_roots;
	}

	/**
	 * The WordPress directory and the directory serving the home URL, which differ when
	 * WordPress is installed in its own directory. Seam for tests.
	 *
	 * @return string[]
	 */
	protected function site_root_dirs(): array {
		return array(
			ABSPATH,
			ManagedRobotsTxt::home_root( ABSPATH, (string) get_option( 'home', '' ), (string) get_option( 'siteurl', '' ) ),
		);
	}

	/** The rules of a directory's `.htaccess`, read once; none without a readable file. */
	private function access_rules( string $dir ): HtaccessAccessRules {
		$dir = rtrim( $dir, '/' );
		if ( isset( $this->access_rules[ $dir ] ) ) {
			return $this->access_rules[ $dir ];
		}

		$file     = $dir . '/.htaccess';
		$contents = '';
		if ( is_file( $file ) && is_readable( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file read during the inventory walk.
			$contents = (string) file_get_contents( $file, false, null, 0, self::HTACCESS_MAX_BYTES );
		}

		$this->access_rules[ $dir ] = HtaccessAccessRules::parse( $contents );
		return $this->access_rules[ $dir ];
	}

	/** Whether a path is contained by one of the memoised target roots. */
	private function is_under_target_dir( string $abs ): bool {
		foreach ( $this->target_dirs() as $dir ) {
			if ( Str::starts_with( $abs . '/', $dir . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the classified source is in an optional source lookup.
	 *
	 * @param array<string,bool>|null $allowed_sources
	 */
	private function is_source_in_scope( string $abs, ?array $allowed_sources ): bool {
		return null === $allowed_sources || isset( $allowed_sources[ $this->source_of( $abs ) ] );
	}

	/**
	 * Drop roots nested inside another root so each subtree is walked once.
	 *
	 * @param string[] $dirs
	 * @return string[]
	 */
	private static function prune_nested( array $dirs ): array {
		$dirs = array_values(
			array_unique(
				array_filter(
					$dirs,
					static function ( string $value ): bool {
						return '' !== $value && '0' !== $value;
					}
				)
			)
		);
		$kept = array();

		foreach ( $dirs as $index => $dir ) {
			$nested = false;
			foreach ( $dirs as $other_index => $other ) {
				if ( $index !== $other_index && strlen( $other ) < strlen( $dir ) && Str::starts_with( $dir . '/', $other . '/' ) ) {
					$nested = true;
					break;
				}
			}
			if ( ! $nested ) {
				$kept[] = $dir;
			}
		}

		return $kept;
	}

	/**
	 * Source bases ordered most-specific first and memoised for this request.
	 *
	 * Uploads are keyed on the **network** root ({@see self::uploads_root()}), not the
	 * current blog's `basedir`: `source` is stored on the row and read back by
	 * `synced_core_hashes()` and the Control tab, so it has to mean the same thing to
	 * every blog. Keyed on `basedir`, a subsite's media seen from another blog missed
	 * this base entirely and fell through to `content` — the shared-tree bucket, which
	 * is stored network-owned.
	 *
	 * @return array<string,string>
	 */
	private function source_bases(): array {
		if ( null !== $this->source_bases ) {
			return $this->source_bases;
		}

		$bases        = array();
		$uploads_root = $this->uploads_root();
		if ( '' !== $uploads_root ) {
			$bases[ CdnFile::SOURCE_UPLOADS ] = $uploads_root;
		}
		$bases[ CdnFile::SOURCE_THEME ]   = wp_normalize_path( get_theme_root() );
		$bases[ CdnFile::SOURCE_PLUGIN ]  = wp_normalize_path( WP_PLUGIN_DIR );
		$bases[ CdnFile::SOURCE_CORE ]    = wp_normalize_path( ABSPATH . WPINC );
		$bases[ CdnFile::SOURCE_CONTENT ] = wp_normalize_path( WP_CONTENT_DIR );

		$this->source_bases = $bases;
		return $this->source_bases;
	}

	/**
	 * Extensions allowed by the current Settings scope.
	 *
	 * @return array<string,bool>
	 */
	private function allowed_extensions(): array {
		$this->allowed_extensions = $this->allowed_extensions ?? ( null === $this->settings
			? self::STATIC_EXTENSIONS
			: self::extensions_for_types( $this->settings->file_types() ) );

		return $this->allowed_extensions;
	}

	/**
	 * Sources allowed by the current Settings scope.
	 *
	 * @return array<string,bool>
	 */
	private function allowed_sources(): array {
		$this->allowed_sources = $this->allowed_sources ?? ( null === $this->settings
			? array_fill_keys( self::SOURCE_LABELS, true )
			: self::sources_for_scope( $this->settings->folder_scope() ) );

		return $this->allowed_sources;
	}
}
