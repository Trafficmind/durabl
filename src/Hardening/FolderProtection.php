<?php

namespace Durabl\Plugin\Hardening;

use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Filesystem\AtomicFile;

defined( 'ABSPATH' ) || exit;

/**
 * "Protect system folders": `.htaccess` rules that refuse direct requests for PHP files
 * in `wp-includes` and in the uploads trees.
 *
 * Apache and LiteSpeed only — nginx and IIS never read `.htaccess`, so there the switch
 * is refused ({@see self::supported()}). The rules live between this plugin's markers,
 * so whatever else a file holds is kept, and a file left with nothing else is deleted.
 * The uploads tree is the main site's: it contains every subsite's `sites/<id>/`. A
 * network that keeps uploads in `blogs.dir` (`ms_files_rewriting`) gets that folder too.
 * A subsite whose `upload_path` points elsewhere is not covered.
 *
 * Nothing is written while {@see self::refusal()} has an objection: a folder that is or
 * contains the WordPress root, `wp-admin`, `wp-content`, the plugins or themes folder
 * would refuse PHP files the site runs on. A file is replaced through a temporary file
 * renamed over it, or written in place when the rename would change who can read it;
 * never through a symbolic link. A process running as root does all of that as the
 * folder's owner ({@see self::as_owner_of()}).
 */
final class FolderProtection {

	private const FILE = '.htaccess';

	private const BEGIN = '# BEGIN Durabl';

	private const END = '# END Durabl';

	/** A protected folder is, or contains, a folder whose PHP files the site runs. */
	public const UNSAFE_FOLDER = 'unsafe_folder';

	/** A protected folder's `.htaccess` is a symbolic link. */
	public const LINKED_FILE = 'linked_file';

	/** WordPress reports no uploads folder, so it cannot be protected. */
	public const UPLOADS_UNRESOLVED = 'uploads_unresolved';

	/**
	 * Every extension Apache may hand to the PHP handler, also where another extension
	 * follows it: `AddHandler` maps `x.php.jpg` to PHP as well.
	 */
	private const SCRIPTS = '\.(?i:php[0-9]?|phtml|phar|pht|phps)(?:\.|$)';

	/** The two files in `wp-includes` WordPress itself serves directly. */
	private const INCLUDES_ENTRY_POINTS = '^(?:wp-tinymce|ms-files)\.php$';

	public static function supported(): bool {
		global $is_apache;

		return ! empty( $is_apache );
	}

	/**
	 * Why the rules must not be written on this install (one of the constants above),
	 * or null when every protected folder may receive them.
	 */
	public static function refusal(): ?string {
		if ( null === self::uploads() ) {
			return self::UPLOADS_UNRESOLVED;
		}

		$guarded = self::guarded_folders();

		foreach ( array_keys( self::targets() ) as $dir ) {
			$folder = self::canonical( $dir );

			foreach ( $guarded as $other ) {
				if ( 0 === strpos( $other, $folder ) ) {
					return self::UNSAFE_FOLDER;
				}
			}

			if ( is_link( $dir . '/' . self::FILE ) ) {
				return self::LINKED_FILE;
			}
		}

		return null;
	}

	/**
	 * Whether a protected folder's `.htaccess` is a symbolic link. Rules are never
	 * written through one, also when they would be removed.
	 */
	public static function has_linked_file(): bool {
		foreach ( array_keys( self::targets() ) as $dir ) {
			if ( is_link( $dir . '/' . self::FILE ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Write the rules into every protected folder; true only when all were written.
	 * Writes nothing while {@see self::refusal()} objects.
	 */
	public static function apply(): bool {
		if ( null !== self::refusal() ) {
			return false;
		}

		$written = true;

		foreach ( self::targets() as $dir => $rules ) {
			$written = self::as_owner_of(
				$dir,
				static function () use ( $dir, $rules ): bool {
					if ( ! is_dir( $dir ) ) {
						wp_mkdir_p( $dir );
					}

					return self::write( $dir . '/' . self::FILE, $rules );
				}
			) && $written;
		}

		return $written;
	}

	/**
	 * Take the rules out of every protected folder; true only when all were removed.
	 * A linked `.htaccess` holding rules is left as it is and counts as not removed.
	 * Also deletes the probe's canaries a cut-short check left behind; a canary that
	 * could not be deleted does not change the answer.
	 */
	public static function remove(): bool {
		$removed = true;

		foreach ( array_keys( self::targets() ) as $dir ) {
			$removed = self::as_owner_of(
				$dir,
				static function () use ( $dir ): bool {
					$removed = self::write( $dir . '/' . self::FILE, '' );
					FolderProtectionProbe::discard_canaries( $dir );

					return $removed;
				}
			) && $removed;
		}

		return $removed;
	}

	/**
	 * The protected folders, each with the URL it is served at when it lies outside
	 * `ABSPATH` ({@see \Durabl\Plugin\Tools\LoopbackRequest::dir_url()}).
	 *
	 * @return array<string, string> Folder => URL.
	 */
	public static function folders(): array {
		$folders = array( self::includes_dir() => includes_url() );

		$uploads = self::uploads();
		if ( null !== $uploads ) {
			$folders[ $uploads['dir'] ] = $uploads['url'];
		}

		$legacy = self::legacy_uploads_dir();
		if ( '' !== $legacy ) {
			$folders[ $legacy ] = content_url( 'blogs.dir' );
		}

		return $folders;
	}

	/**
	 * Whether $file holds this plugin's `wp-includes` rules and nothing else, exactly
	 * as {@see self::apply()} writes them.
	 */
	public static function holds_only_includes_rules( string $file ): bool {
		if ( ! is_file( $file ) ) {
			return false;
		}

		return self::block( self::rules( true ) ) === (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	/**
	 * The protected folders, each with the rules it receives.
	 *
	 * @return array<string, string>
	 */
	private static function targets(): array {
		$targets = array( self::includes_dir() => self::rules( true ) );

		$uploads = self::uploads();
		if ( null !== $uploads ) {
			$targets[ $uploads['dir'] ] = self::rules( false );
		}

		$legacy = self::legacy_uploads_dir();
		if ( '' !== $legacy ) {
			$targets[ $legacy ] = self::rules( false );
		}

		return $targets;
	}

	/**
	 * The folders whose PHP files the site runs, canonical: no protected folder may be
	 * one of them or contain one.
	 *
	 * @return string[]
	 */
	private static function guarded_folders(): array {
		$folders = array( ABSPATH . 'wp-admin', WP_CONTENT_DIR, (string) get_theme_root() );

		foreach ( array( 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $constant ) {
			if ( defined( $constant ) ) {
				$folders[] = (string) constant( $constant );
			}
		}

		$guarded = array( self::canonical( ABSPATH ) );
		foreach ( $folders as $folder ) {
			if ( '' !== $folder ) {
				$guarded[] = self::canonical( $folder );
			}
		}

		return $guarded;
	}

	/**
	 * $path with links and `.`/`..` resolved, `/`-separated and ending in `/`. The part
	 * that exists is resolved by `realpath()`; what lies below it cannot be a link yet,
	 * so it is resolved by name.
	 */
	private static function canonical( string $path ): string {
		$base   = '' === $path ? '.' : $path;
		$suffix = '';

		// Silenced: a folder outside `open_basedir` warns and answers false.
		$real = @realpath( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		while ( false === $real ) {
			$parent = dirname( $base );
			if ( $parent === $base ) {
				$real = $base;
				break;
			}
			$suffix = '/' . basename( $base ) . $suffix;
			$base   = $parent;
			$real   = @realpath( $base ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$parts = array();
		foreach ( explode( '/', wp_normalize_path( $real . $suffix ) ) as $index => $part ) {
			if ( '..' === $part ) {
				if ( count( $parts ) > 1 ) {
					array_pop( $parts );
				}
				continue;
			}
			if ( '.' === $part || ( '' === $part && $index > 0 ) ) {
				continue;
			}
			$parts[] = $part;
		}

		return implode( '/', $parts ) . '/';
	}

	private static function includes_dir(): string {
		return rtrim( ABSPATH . WPINC, '/\\' );
	}

	/**
	 * The main site's uploads folder and its URL.
	 *
	 * @return array{dir: string, url: string}|null
	 */
	private static function uploads(): ?array {
		$main     = is_multisite() ? (int) Network::main_site_id() : 0;
		$switched = $main > 0 && get_current_blog_id() !== $main;

		if ( $switched ) {
			switch_to_blog( $main );
		}

		try {
			$uploads = wp_upload_dir( null, false );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}

		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return null;
		}

		return array(
			'dir' => rtrim( (string) $uploads['basedir'], '/\\' ),
			'url' => (string) ( $uploads['baseurl'] ?? '' ),
		);
	}

	/**
	 * `blogs.dir`, where a network with `ms_files_rewriting` keeps every subsite's
	 * uploads; '' on single-site and on a network that has never used it.
	 */
	private static function legacy_uploads_dir(): string {
		if ( ! is_multisite() ) {
			return '';
		}

		$dir = rtrim( defined( 'UPLOADBLOGSDIR' ) ? ABSPATH . UPLOADBLOGSDIR : WP_CONTENT_DIR . '/blogs.dir', '/\\' );

		return (bool) get_site_option( 'ms_files_rewriting' ) || is_dir( $dir ) ? $dir : '';
	}

	private static function rules( bool $includes ): string {
		$rules = self::section( self::SCRIPTS, false );

		if ( $includes ) {
			$rules .= self::section( self::INCLUDES_ENTRY_POINTS, true );
		}

		return $rules;
	}

	/**
	 * A `<FilesMatch>` section for Apache 2.4 (`mod_authz_core`) and 2.2 alike. A later
	 * section overrides an earlier one, which is how the entry points are let through.
	 */
	private static function section( string $pattern, bool $allow ): string {
		return '<FilesMatch "' . $pattern . "\">\n"
			. "\t<IfModule mod_authz_core.c>\n"
			. "\t\tRequire all " . ( $allow ? 'granted' : 'denied' ) . "\n"
			. "\t</IfModule>\n"
			. "\t<IfModule !mod_authz_core.c>\n"
			. "\t\tOrder allow,deny\n"
			. ( $allow ? "\t\tAllow from all\n" : "\t\tDeny from all\n" )
			. "\t</IfModule>\n"
			. "</FilesMatch>\n";
	}

	/** $rules between this plugin's markers. */
	private static function block( string $rules ): string {
		return self::BEGIN . "\n" . $rules . self::END . "\n";
	}

	/**
	 * Run $work, which does all file work in $dir, and return its answer; false when it
	 * may not run.
	 *
	 * The protected folders are usually writable by the web server user, and PHP has no
	 * call that changes a file without following a link at its name. A process running
	 * as root (WP-CLI with `--allow-root`) would therefore follow any link that user
	 * swaps in, and read, chmod or write any file on the server. So root never works in
	 * a folder another user can change:
	 * - the folder (where it does not exist yet, its nearest existing ancestor, in which
	 *   `wp_mkdir_p()` creates it) belongs to another user: $work runs as that user,
	 *   with that user's own primary and supplementary groups (never the folder's group,
	 *   which the user may not belong to), and root is restored afterwards, also when it
	 *   throws;
	 * - it belongs to root: $work runs as root only while no other user can change the
	 *   folder or any folder above it (none is a link, group- or world-writable or owned
	 *   by another user).
	 * Anything else, a failed identity switch included, is refused, and the caller
	 * reports it like any other failed write. Without the POSIX functions root cannot
	 * be recognised (Windows, or a PHP build without them), and $work runs as it is.
	 *
	 * @param callable(): bool $work Writes or removes the folder's files; true on success.
	 */
	private static function as_owner_of( string $dir, callable $work ): bool {
		if ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) {
			return (bool) $work();
		}

		clearstatcache();

		$folder = self::absolute( $dir );
		while ( ! is_dir( $folder ) && dirname( $folder ) !== $folder ) {
			$folder = dirname( $folder );
		}

		$stat = @stat( $folder ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $stat ) {
			return false;
		}

		if ( 0 === (int) $stat['uid'] ) {
			return self::root_alone_writes( $folder ) ? (bool) $work() : false;
		}

		return self::as_user( (int) $stat['uid'], $work );
	}

	/** $path, relative to the working directory when it is not absolute. */
	private static function absolute( string $path ): string {
		return 0 === strpos( $path, '/' ) ? $path : getcwd() . '/' . $path;
	}

	/**
	 * Whether no user but root can change $folder or any folder above it: none is a
	 * link, each belongs to root and none is writable by its group or by others.
	 */
	private static function root_alone_writes( string $folder ): bool {
		$path = $folder;

		while ( true ) {
			$stat = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_link( $path ) || false === $stat || 0 !== (int) $stat['uid'] || 0 !== ( $stat['mode'] & 0022 ) ) {
				return false;
			}

			$parent = dirname( $path );
			if ( $parent === $path ) {
				return true;
			}
			$path = $parent;
		}
	}

	/**
	 * Run $work as user $uid with that user's primary group and supplementary groups
	 * from the account database, then return to root. Nothing runs when a step of the
	 * switch fails; the steps already taken are undone in reverse order.
	 *
	 * @param callable(): bool $work Writes or removes the folder's files; true on success.
	 */
	private static function as_user( int $uid, callable $work ): bool {
		foreach ( array( 'posix_getpwuid', 'posix_getegid', 'posix_initgroups', 'posix_setegid', 'posix_seteuid' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}

		$user = posix_getpwuid( $uid );
		$root = posix_getpwuid( 0 );
		if ( ! is_array( $user ) || '' === $user['name'] || ! is_array( $root ) || '' === $root['name'] ) {
			return false;
		}

		$gid = $user['gid'];

		$egid  = posix_getegid();
		$taken = 0;

		try {
			if ( ! posix_initgroups( $user['name'], $gid ) ) {
				return false;
			}
			$taken = 1;

			if ( ! posix_setegid( $gid ) ) {
				return false;
			}
			$taken = 2;

			if ( ! posix_seteuid( $uid ) ) {
				return false;
			}
			$taken = 3;

			return (bool) $work();
		} finally {
			if ( $taken >= 3 ) {
				posix_seteuid( 0 );
			}
			if ( $taken >= 2 ) {
				posix_setegid( $egid );
			}
			// A failure here cannot undo the work, and throwing would replace its result
			// or its exception, so it is logged and the method answers as it would have.
			if ( $taken >= 1 && ! posix_initgroups( $root['name'], $egid ) ) {
				Logger::log_warning(
					'The supplementary groups could not be restored after working in a protected folder as its owner.',
					array( 'error' => posix_strerror( posix_get_last_error() ) )
				);
			}
		}
	}

	/**
	 * Replace this plugin's block in `$file` with `$rules` ('' drops it), keeping the
	 * rest of the file. A symbolic link is never written through, and a read-only file
	 * is neither replaced nor deleted.
	 */
	private static function write( string $file, string $rules ): bool {
		$linked = is_link( $file );

		// Refused before anything is read: rules are never built from a link's target.
		// A removal still reads one, only to answer whether it holds a block, and writes nothing.
		if ( $linked && '' !== $rules ) {
			return false;
		}

		$current = is_file( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$rest    = rtrim( (string) preg_replace( self::block_pattern(), '', $current ) );
		$content = '' === $rest ? '' : $rest . "\n";

		if ( '' !== $rules ) {
			$content .= ( '' === $content ? '' : "\n" ) . self::block( $rules );
		}

		if ( $content === $current ) {
			return true;
		}

		$exists = file_exists( $file );
		if ( $linked || is_link( $file ) || ( $exists && ! is_writable( $file ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable
			return false;
		}

		if ( '' === $content ) {
			wp_delete_file( $file );
			clearstatcache( true, $file );

			return ! file_exists( $file );
		}

		return AtomicFile::replace( $file, $content, $exists );
	}

	private static function block_pattern(): string {
		return '/^' . preg_quote( self::BEGIN, '/' ) . '\R.*?^' . preg_quote( self::END, '/' ) . '\R?/ms';
	}
}
