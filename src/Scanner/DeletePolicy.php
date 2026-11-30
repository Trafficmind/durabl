<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * The one place that decides whether the scanner may offer to delete a file.
 *
 * Pure: it reads no filesystem, option or network. The caller states what it
 * knows about the file, and anything it does not know fails closed. Rules, from
 * the strictest:
 *
 * 1. A file the site needs to load or run (`wp-config.php`, the drop-ins,
 *    Durabl's own files) — forbidden.
 * 1a. A file PHP runs before WordPress ({@see PreloadedFiles}: the `auto_prepend_file` /
 *    `auto_append_file` targets, what `wp-config.php` includes, and what those include) —
 *    forbidden: deleting it makes every request fatal before WordPress loads, wp-admin and
 *    Restore included, so the copy could only be put back over FTP or SSH. A code file below
 *    a folder an include points into without naming the file (`config/` of
 *    `__DIR__ . '/config/' . $env . '.php'`) is treated the same, and when the class could
 *    not be read at all, so is every code file outside WordPress's own folders (`wp-admin/`,
 *    `wp-includes/`, the content directory): any of them may be the one.
 * 2. The root `.user.ini` / `php.ini` — forbidden: a whole-file delete is the
 *    wrong remedy (the fix is removing the injected line, the file also holds
 *    the host's settings).
 * 2a. Must-use plugins: WordPress itself loads only the `*.php` files at the top
 *    of the folder, so one of those is deletable after a warning (the site still
 *    loads, and Restore with it); anything deeper is what a loader `require`s, and
 *    a missing one is a fatal before recovery mode, which cannot pause a must-use
 *    plugin anyway — forbidden.
 * 3. WordPress core, recognised by location (wp-admin/, wp-includes/, the fixed
 *    root files, the index.php guards), so it holds without checksums — repair
 *    only. Only a core manifest that is known and does not list the file frees
 *    it (an injected extra).
 * 4. A file of an installed plugin or theme — forbidden when there is no
 *    official manifest to judge it by (a premium component, a failed fetch);
 *    repair only when the manifest lists it; deletable after a warning when the
 *    manifest is known and does not list it.
 * 5. Anything else is not in any official release — deletable after a warning.
 *
 * Paths are relative to ABSPATH, matched case-insensitively (a case-insensitive
 * filesystem serves `WP-Config.php` as `wp-config.php`).
 *
 * Which root files are reported at all is decided before this policy is asked:
 * `CoreFileHashCheck` reports a file the release lacks only in `wp-admin/` and
 * `wp-includes/`, never in the root, where a host, a plugin or the owner keep files of
 * their own (a WAF bootstrap, a verification file, an included config). A root file
 * reaches this policy only through a malware finding (a signature match), and is then
 * deletable unless one of the rules above protects it. The same split as Wordfence
 * (`wordfenceHash::checkKnownFileOther()` reports unknown core files in those two
 * folders only; `wp-config.php`, `.htaccess`, the `user_ini.filename` file and its WAF
 * bootstrap are never deleted) and Sucuri (its integrity check skips a list of root
 * files, `ignoreIntegrityFilepath()`); neither protects another tool's prepend file or
 * what `wp-config.php` includes, which rule 1a adds.
 */
final class DeletePolicy {

	public const REASON_INVALID_PATH            = 'invalid_path';
	public const REASON_REQUIRED_FILE           = 'required_file';
	public const REASON_CONFIG_FILE             = 'config_file';
	public const REASON_PRELOADED               = 'preloaded_file';
	public const REASON_PRELOAD_UNKNOWN         = 'preload_unknown';
	public const REASON_MUST_USE                = 'must_use';
	public const REASON_MUST_USE_INCLUDE        = 'must_use_include';
	public const REASON_CORE                    = 'core';
	public const REASON_UNVERIFIABLE_COMPONENT  = 'unverifiable_component';
	public const REASON_OFFICIAL_COMPONENT      = 'official_component';
	public const REASON_UNOFFICIAL_IN_COMPONENT = 'unofficial_in_component';
	public const REASON_UNOFFICIAL              = 'unofficial';

	/**
	 * Root files without which the site does not load.
	 *
	 * @var string[]
	 */
	private const REQUIRED_ROOT_FILES = array(
		'wp-config.php',
		'wp-config-local.php',
		'index.php',
		'wp-load.php',
		'wp-settings.php',
		'.htaccess',
		// wp-config.php may load its credentials from these (phpdotenv); without them it fails before WordPress, and Restore with it.
		'.env',
		'.env.local',
	);

	/**
	 * Root files of an official WordPress release (the required ones above are
	 * checked first).
	 *
	 * @var string[]
	 */
	private const CORE_ROOT_FILES = array(
		'license.txt',
		'readme.html',
		'wp-activate.php',
		'wp-blog-header.php',
		'wp-comments-post.php',
		'wp-config-sample.php',
		'wp-cron.php',
		'wp-links-opml.php',
		'wp-login.php',
		'wp-mail.php',
		'wp-signup.php',
		'wp-trackback.php',
		'xmlrpc.php',
	);

	/**
	 * Root files that configure PHP for the whole site.
	 *
	 * @var string[]
	 */
	private const CONFIG_ROOT_FILES = array( '.user.ini', 'php.ini' );

	/**
	 * Drop-ins WordPress loads from the content directory: a missing one breaks
	 * the request (`sunrise.php` fatals when SUNRISE is defined).
	 *
	 * @var string[]
	 */
	private const REQUIRED_DROP_INS = array( 'index.php', 'object-cache.php', 'advanced-cache.php', 'db.php', 'sunrise.php' );

	/**
	 * `index.php` guards of the release below the content directory that are
	 * official files but not needed to load.
	 *
	 * @var string[]
	 */
	private const CORE_GUARDS = array( 'plugins/index.php', 'themes/index.php' );

	/** @var string */
	private $content_prefix;

	/** @var string */
	private $mu_plugins_prefix;

	/** @var string[] */
	private $protected_prefixes;

	/** @var array<string,true> Normalised paths PHP runs before WordPress. */
	private $preloaded = array();

	/** @var string[] Normalised folders, with a trailing slash, an include points into without naming the file. */
	private $preload_unknown_dirs = array();

	/** @var bool Whether the preloaded files could not be read in full. */
	private $preload_unknown = false;

	/**
	 * The policy for this installation: content, must-use and Durabl directories as the running site has them.
	 */
	public static function for_site(): self {
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '';
		$mu      = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '';
		$own     = defined( 'DURABL_PLUGIN_DIR' ) ? DURABL_PLUGIN_DIR : '';

		$preloaded = PreloadedFiles::for_site();

		return new self(
			self::relative_to_root( $content ),
			self::relative_to_root( $mu ),
			array( self::relative_to_root( $own ) ),
			$preloaded->paths(),
			! $preloaded->is_complete(),
			$preloaded->unknown_dirs()
		);
	}

	/**
	 * A path relative to ABSPATH (forward slashes); a path outside it, and an empty one, come back unchanged apart from the slashes.
	 */
	public static function relative_to_root( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		if ( '' === $path ) {
			return $path;
		}

		// ABSPATH as written, then as the filesystem resolves it: a realpath() of a file under a symlinked install root starts with the latter.
		$roots = '' !== ABSPATH ? array( ABSPATH ) : array();
		$real  = realpath( ABSPATH );
		if ( false !== $real ) {
			$roots[] = $real;
		}
		foreach ( $roots as $root ) {
			$root = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
			if ( 0 === strncasecmp( $path, $root, strlen( $root ) ) ) {
				return (string) substr( $path, strlen( $root ) );
			}
		}
		return $path;
	}

	/**
	 * The finding data a check stores for one file: `can_delete` only when Delete may be offered, the reason either way, and the manifest fact the server re-checks the delete with.
	 *
	 * @param string              $path  File path relative to ABSPATH.
	 * @param array<string,mixed> $facts See decide().
	 * @return array<string,mixed>
	 */
	public function flags( string $path, array $facts = array() ): array {
		$decision = $this->decide( $path, $facts );
		$flags    = array( 'delete_reason' => $decision->reason() );
		if ( $decision->may_offer_delete() ) {
			$flags['can_delete'] = true;
		}
		if ( isset( $facts['in_release'] ) && is_bool( $facts['in_release'] ) ) {
			$flags['in_release'] = $facts['in_release'];
		}
		return $flags;
	}

	/**
	 * Names the directories the path rules are anchored to.
	 *
	 * @param string   $content_prefix     Content directory, relative to ABSPATH with a trailing slash (`wp-content/`; a relocated one, or an absolute path when it lies outside ABSPATH).
	 * @param string   $mu_plugins_prefix  Must-use directory in the same form; empty derives it from the content directory.
	 * @param string[] $protected_prefixes Further directories nothing may be deleted from, in the same form (Durabl's own plugin directory).
	 * @param string[] $preloaded          Files PHP runs before WordPress, relative to ABSPATH (absolute outside it); see PreloadedFiles.
	 * @param bool     $preload_unknown    The preloaded files could not be read in full: every code file outside wp-admin/, wp-includes/ and the content directory counts as one.
	 * @param string[] $unknown_dirs       Folders an include points into without naming the file, in the same form: every code file below one counts as preloaded.
	 */
	public function __construct( string $content_prefix = 'wp-content/', string $mu_plugins_prefix = '', array $protected_prefixes = array(), array $preloaded = array(), bool $preload_unknown = false, array $unknown_dirs = array() ) {
		// An empty prefix would match every path, so an unusable one falls back to the default.
		$content_dir             = self::directory( $content_prefix );
		$this->content_prefix    = '' !== $content_dir ? $content_dir : 'wp-content/';
		$mu_dir                  = self::directory( $mu_plugins_prefix );
		$this->mu_plugins_prefix = '' !== $mu_dir ? $mu_dir : $this->content_prefix . 'mu-plugins/';

		$protected = array( $this->content_prefix . 'durabl/' );
		foreach ( $protected_prefixes as $prefix ) {
			$directory = self::directory( (string) $prefix );
			if ( '' !== $directory ) {
				$protected[] = $directory;
			}
		}
		$this->protected_prefixes = $protected;

		foreach ( $preloaded as $path ) {
			$norm = self::normalize( (string) $path );
			if ( null !== $norm ) {
				$this->preloaded[ $norm ] = true;
			}
		}
		$this->preload_unknown = $preload_unknown;

		foreach ( $unknown_dirs as $dir ) {
			$directory = self::directory( (string) $dir );
			if ( '' !== $directory ) {
				$this->preload_unknown_dirs[] = $directory;
			}
		}
	}

	/**
	 * Decides whether Delete may be offered for one file.
	 *
	 * @param string              $path  File path relative to ABSPATH.
	 * @param array<string,mixed> $facts {
	 *     What the caller knows; every key is optional.
	 *
	 *     @type string    $owner      `plugin` or `theme` as ScanFileClassifier names the owner of a registered component; anything else means no component.
	 *     @type bool|null $in_release Whether the official manifest of the owner (core feed, or the component's checksums) lists the file; null when no manifest is available — never false for a manifest that failed to load.
	 * }
	 */
	public function decide( string $path, array $facts = array() ): DeleteDecision {
		$norm = self::normalize( $path );
		if ( null === $norm ) {
			return new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_INVALID_PATH );
		}

		if ( $this->is_required( $norm ) ) {
			return new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_REQUIRED_FILE );
		}

		if ( in_array( $norm, self::CONFIG_ROOT_FILES, true ) ) {
			return new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_CONFIG_FILE );
		}

		if ( isset( $this->preloaded[ $norm ] ) ) {
			return new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_PRELOADED );
		}

		if ( self::is_code_file( $norm ) && $this->may_be_preloaded( $norm ) ) {
			return new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_PRELOAD_UNKNOWN );
		}

		if ( Str::starts_with( $norm, $this->mu_plugins_prefix ) ) {
			$below = (string) substr( $norm, strlen( $this->mu_plugins_prefix ) );
			return false === strpos( $below, '/' ) && Str::ends_with( $below, '.php' )
				? new DeleteDecision( DeleteDecision::ALLOW_AFTER_WARNING, self::REASON_MUST_USE )
				: new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_MUST_USE_INCLUDE );
		}

		$owner      = (string) ( $facts['owner'] ?? '' );
		$in_release = isset( $facts['in_release'] ) && is_bool( $facts['in_release'] ) ? $facts['in_release'] : null;

		// Core is recognised by location, not by `owner`: the classifier files every root file under core, and a root `shell.php` is no release file.
		if ( $this->is_core_territory( $norm ) ) {
			// Only a known manifest that omits the file proves an extra.
			if ( false === $in_release ) {
				return new DeleteDecision( DeleteDecision::ALLOW_AFTER_WARNING, self::REASON_UNOFFICIAL );
			}
			return new DeleteDecision( DeleteDecision::REPAIR_ONLY, self::REASON_CORE );
		}

		if ( 'plugin' === $owner || 'theme' === $owner ) {
			if ( null === $in_release ) {
				return new DeleteDecision( DeleteDecision::FORBIDDEN, self::REASON_UNVERIFIABLE_COMPONENT );
			}
			if ( $in_release ) {
				return new DeleteDecision( DeleteDecision::REPAIR_ONLY, self::REASON_OFFICIAL_COMPONENT );
			}
			return new DeleteDecision( DeleteDecision::ALLOW_AFTER_WARNING, self::REASON_UNOFFICIAL_IN_COMPONENT );
		}

		return new DeleteDecision( DeleteDecision::ALLOW_AFTER_WARNING, self::REASON_UNOFFICIAL );
	}

	private function is_required( string $norm ): bool {
		if ( in_array( $norm, self::REQUIRED_ROOT_FILES, true ) ) {
			return true;
		}

		if ( Str::starts_with( $norm, $this->content_prefix ) ) {
			$below = substr( $norm, strlen( $this->content_prefix ) );
			if ( in_array( $below, self::REQUIRED_DROP_INS, true ) ) {
				return true;
			}
		}

		foreach ( $this->protected_prefixes as $prefix ) {
			if ( Str::starts_with( $norm, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_core_territory( string $norm ): bool {
		if ( Str::starts_with( $norm, 'wp-admin/' ) || Str::starts_with( $norm, 'wp-includes/' ) ) {
			return true;
		}

		if ( in_array( $norm, self::CORE_ROOT_FILES, true ) ) {
			return true;
		}

		if ( Str::starts_with( $norm, $this->content_prefix ) ) {
			return in_array( substr( $norm, strlen( $this->content_prefix ) ), self::CORE_GUARDS, true );
		}

		return false;
	}

	/**
	 * Lower-cased, forward-slashed, without `./` segments or doubled slashes.
	 * Null for an empty path or one that climbs out with `..`.
	 */
	private static function normalize( string $path ): ?string {
		$path = strtolower( str_replace( '\\', '/', $path ) );
		if ( '' === $path || false !== strpos( $path, "\0" ) ) {
			return null;
		}

		$absolute = '/' === $path[0] || 1 === preg_match( '#^[a-z]:/#', $path );
		$parts    = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '..' === $part ) {
				return null;
			}
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			$parts[] = $part;
		}
		if ( array() === $parts ) {
			return null;
		}

		return ( $absolute && 1 !== preg_match( '#^[a-z]:$#', $parts[0] ) ? '/' : '' ) . implode( '/', $parts );
	}

	/** A file of executable type, in the normalised form. */
	private static function is_code_file( string $norm ): bool {
		return 1 === preg_match( '/\.(?:php\d?|phtml|phar|inc)$/', $norm );
	}

	/**
	 * Whether a code file may be one PHP runs before WordPress without being named: below a
	 * folder an include points into, or — when the class could not be read — anywhere outside
	 * the folders WordPress itself loads from. Those (`wp-admin/`, `wp-includes/`, the content
	 * directory) are judged by their own rules: a missing file there fails after WordPress has
	 * loaded, where Restore still works.
	 */
	private function may_be_preloaded( string $norm ): bool {
		foreach ( $this->preload_unknown_dirs as $dir ) {
			if ( Str::starts_with( $norm, $dir ) ) {
				return true;
			}
		}

		return $this->preload_unknown
			&& ! Str::starts_with( $norm, 'wp-admin/' )
			&& ! Str::starts_with( $norm, 'wp-includes/' )
			&& ! in_array( $norm, self::CORE_ROOT_FILES, true )
			&& ! Str::starts_with( $norm, $this->content_prefix );
	}

	/** A directory in the normalised form with a trailing slash. */
	private static function directory( string $path ): string {
		$norm = self::normalize( $path );
		return null === $norm ? '' : $norm . '/';
	}
}
