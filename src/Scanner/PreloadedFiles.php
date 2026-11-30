<?php

namespace Durabl\Plugin\Scanner;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * The files PHP runs before WordPress is loaded, which no tool may delete: a missing one makes
 * every request fatal before WordPress starts, wp-admin and the Restore route included, so the
 * copy could only be put back over FTP or SSH.
 *
 * The class, all of it read from the running site and never from a list of names:
 *
 * 1. The `auto_prepend_file` / `auto_append_file` targets of the PHP configuration (`ini_get()`
 *    sees `php.ini`, `.user.ini`, `.htaccess`, FPM pool and virtual-host values alike, but only
 *    those of the current request's directory) — a WAF bootstrap is the usual one.
 * 2. The same two directives written in a `.htaccess`, `.user.ini` (under the name
 *    `user_ini.filename` gives) or `php.ini` of the root, of `wp-admin/` (where the admin and
 *    its AJAX requests run) and of the folders above the root inside the document root — the
 *    values `ini_get()` does not show from a cron, CLI or front-end request.
 * 3. Every file `wp-config.php` includes or requires — in the root or, when it lives one level
 *    above, there.
 * 4. To a bounded depth, every file the files of 1–3 include in turn: whatever its extension,
 *    an included file runs as PHP.
 *
 * A path is resolved statically from string literals, `__DIR__`, `__FILE__` under `dirname()`,
 * `ABSPATH` and the string constants already defined. Files of WordPress's boot, of
 * `wp-admin/`/`wp-includes/` and of the plugin and theme folders are recorded but never read:
 * their own release protects them, and walking them would run into computed paths on every
 * site (Wordfence's bootstrap among them) and read as incomplete.
 *
 * A path that cannot be resolved is narrowed to the folder its literal start names
 * (`__DIR__ . '/config/' . $env . '.php'` → `config/`, {@see self::unknown_dirs()}). Anything
 * else that cannot be read in full (a path with no known folder, an unreadable or oversized
 * file, a chain past the bounds) makes {@see self::is_complete()} false: the caller then treats
 * every code file outside WordPress's own folders as preloaded, since it cannot tell which one is.
 */
final class PreloadedFiles {

	/** Include depth followed below `wp-config.php`. */
	private const MAX_DEPTH = 3;

	/** Files read in all. */
	private const MAX_FILES = 25;

	/** Largest file that is parsed, in bytes. */
	private const MAX_BYTES = 524288;

	/** Largest `.htaccess` / ini file that is searched for the two directives, in bytes (a block list makes an `.htaccess` large). */
	public const MAX_CARRIER_BYTES = 4194304;

	/** Folders above the root, inside the document root, whose PHP configuration is read. */
	private const MAX_PARENT_DIRS = 5;

	/**
	 * WordPress's own boot files: recorded when included, never read for their includes — they
	 * belong to the release, which the policy protects by location, and following them would
	 * walk the whole core on every site.
	 */
	private const CORE_BOOT_FILES = array( 'wp-settings.php', 'wp-load.php', 'wp-blog-header.php', 'index.php' );

	/** @var string Site root, forward slashes, trailing slash. */
	private $root;

	/** @var string[] Raw values of `auto_prepend_file` and `auto_append_file`. */
	private $ini_values;

	/** @var string Name of the per-directory ini file. */
	private $user_ini_name;

	/** @var callable(string,int):(string|null|false) Reads a file up to a size: its content, null when absent, false when it cannot be read. */
	private $reader;

	/** @var string[] Folders whose files are recorded but never read (plugins, themes), forward slashes, trailing slash. */
	private $component_dirs = array();

	/** @var string[] Folders whose `.htaccess` / ini files are searched for the two directives, forward slashes, trailing slash. */
	private $carrier_dirs = array();

	/** @var callable(string):(string|null) The value of a constant, or null when it is not a defined string. */
	private $constant;

	/** @var array<string,true> */
	private $found = array();

	/** @var array<string,true> Folders a path that could not be resolved in full points into. */
	private $unknown = array();

	/** @var array<string,true> */
	private $read = array();

	/** @var bool */
	private $complete = true;

	/** @var bool */
	private $resolved = false;

	/**
	 * The files of this installation.
	 */
	public static function for_site(): self {
		$user_ini = ini_get( 'user_ini.filename' );

		$components = array();
		if ( defined( 'WP_PLUGIN_DIR' ) ) {
			$components[] = WP_PLUGIN_DIR;
		}
		if ( function_exists( 'get_theme_root' ) ) {
			$components[] = (string) get_theme_root();
		} elseif ( defined( 'WP_CONTENT_DIR' ) ) {
			$components[] = WP_CONTENT_DIR . '/themes';
		}

		// stripslashes() is wp_unslash() for a string, without needing WordPress loaded in full.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- a path, only compared with ABSPATH.
		$document_root = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? stripslashes( $_SERVER['DOCUMENT_ROOT'] ) : '';

		return new self(
			ABSPATH,
			array( (string) ini_get( 'auto_prepend_file' ), (string) ini_get( 'auto_append_file' ) ),
			is_string( $user_ini ) && '' !== $user_ini ? $user_ini : '.user.ini',
			null,
			$components,
			self::carrier_dirs_for( ABSPATH, $document_root )
		);
	}

	/**
	 * The folders whose PHP configuration reaches a request of this site: the root, `wp-admin/`
	 * and the folders above the root inside the document root (PHP reads `.user.ini` from the
	 * script's folder up to it, Apache every `.htaccess` above the script).
	 *
	 * @return string[]
	 */
	public static function carrier_dirs_for( string $root, string $document_root ): array {
		$root = rtrim( self::lexical( $root ), '/' );
		$dirs = array( $root . '/', $root . '/wp-admin/' );

		$top = '' !== trim( $document_root ) ? rtrim( self::lexical( $document_root ), '/' ) : '';
		if ( '' === $top || 0 !== strncasecmp( $root . '/', $top . '/', strlen( $top ) + 1 ) ) {
			return $dirs;
		}

		$dir     = $root;
		$top_len = strlen( $top );
		for ( $n = 0; $n < self::MAX_PARENT_DIRS; $n++ ) {
			if ( strlen( $dir ) <= $top_len ) {
				break;
			}
			$dir    = dirname( $dir );
			$dirs[] = rtrim( $dir, '/' ) . '/';
		}
		return $dirs;
	}

	/**
	 * Reads nothing yet: the site is read on the first question.
	 *
	 * @param string                                      $root           Site root.
	 * @param string[]                                    $ini_values     Values of `auto_prepend_file` and `auto_append_file`.
	 * @param string                                      $user_ini_name  Name of the per-directory ini file.
	 * @param callable(string,int):(string|null|false)|null $reader       Reads a file up to a size; null reads the filesystem.
	 * @param string[]                                    $component_dirs Plugin and theme folders: their files are recorded, never read.
	 * @param string[]                                    $carrier_dirs   Folders whose `.htaccess` / ini files are searched; empty means the root and `wp-admin/`.
	 * @param callable(string):(string|null)|null         $constant       Value of a constant; null reads the string constants defined.
	 */
	public function __construct( string $root, array $ini_values = array(), string $user_ini_name = '.user.ini', ?callable $reader = null, array $component_dirs = array(), array $carrier_dirs = array(), ?callable $constant = null ) {
		$this->root          = rtrim( self::lexical( $root ), '/' ) . '/';
		$this->ini_values    = $ini_values;
		$this->user_ini_name = $user_ini_name;
		$this->reader        = $reader ?? array( self::class, 'read_file' );
		$this->constant      = $constant ?? static function ( string $name ): ?string {
			return defined( $name ) && is_string( constant( $name ) ) ? (string) constant( $name ) : null;
		};

		foreach ( $component_dirs as $dir ) {
			if ( '' !== trim( (string) $dir ) ) {
				$this->component_dirs[] = rtrim( self::lexical( (string) $dir ), '/' ) . '/';
			}
		}
		foreach ( array() !== $carrier_dirs ? $carrier_dirs : array( $this->root, $this->root . 'wp-admin/' ) as $dir ) {
			$this->carrier_dirs[] = rtrim( self::lexical( (string) $dir ), '/' ) . '/';
		}
		$this->carrier_dirs = array_values( array_unique( $this->carrier_dirs ) );
	}

	/**
	 * Paths of the preloaded files: relative to the root when inside it, absolute otherwise.
	 *
	 * @return string[]
	 */
	public function paths(): array {
		$this->resolve();
		return array_keys( $this->found );
	}

	/**
	 * Folders an include whose path could not be resolved in full points into, with a trailing
	 * slash: relative to the root when inside it, absolute otherwise. Any code file below one
	 * may be preloaded.
	 *
	 * @return string[]
	 */
	public function unknown_dirs(): array {
		$this->resolve();
		return array_keys( $this->unknown );
	}

	/** False when something could not be resolved to a file or a folder, so a preloaded file may be anywhere. */
	public function is_complete(): bool {
		$this->resolve();
		return $this->complete;
	}

	/**
	 * Reads a file on disk.
	 *
	 * @param int $max_bytes Largest file read; a larger one cannot be read.
	 * @return string|null|false
	 */
	public static function read_file( string $path, int $max_bytes = self::MAX_BYTES ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a prepend target may lie outside open_basedir; that is "absent", not a warning per request.
		if ( ! @is_file( $path ) ) {
			return null;
		}
		$size = filesize( $path );
		if ( false === $size || $size > $max_bytes || ! is_readable( $path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		$content = file_get_contents( $path );
		return false === $content ? false : $content;
	}

	private function resolve(): void {
		if ( $this->resolved ) {
			return;
		}
		$this->resolved = true;

		foreach ( $this->ini_values as $value ) {
			$this->add_ini_value( $value, $this->root );
		}

		foreach ( $this->carrier_dirs as $dir ) {
			foreach ( array( '.htaccess', $this->user_ini_name, 'php.ini' ) as $carrier ) {
				$text = $this->read( $dir . $carrier, self::MAX_CARRIER_BYTES );
				if ( false === $text ) {
					$this->complete = false;
				} elseif ( null !== $text ) {
					$this->scan_directives( $text, $dir );
				}
			}
		}

		$config = $this->root . 'wp-config.php';
		if ( null === $this->read( $config ) ) {
			// WordPress also accepts it one level above the root.
			$config = dirname( rtrim( $this->root, '/' ) ) . '/wp-config.php';
		}
		$this->scan_php( $config, 1 );
	}

	/**
	 * Reads a file through the reader.
	 *
	 * @return string|null|false
	 */
	private function read( string $path, int $max_bytes = self::MAX_BYTES ) {
		return call_user_func( $this->reader, $path, $max_bytes );
	}

	/** Records, then follows, the targets of the two directives found in an ini-style file of a folder. */
	private function scan_directives( string $text, string $dir ): void {
		$directives = self::directives( $text );
		if ( null === $directives ) {
			$this->complete = false;
			return;
		}
		foreach ( $directives as $directive ) {
			$this->add_ini_value( $directive['value'], $dir );
		}
	}

	/**
	 * The `auto_prepend_file` / `auto_append_file` directives written in an `.htaccess`,
	 * `.user.ini` or `php.ini`, in file order; null when the text could not be searched.
	 *
	 * @return array<int, array{name: string, value: string}>|null
	 */
	public static function directives( string $text ): ?array {
		$pattern = '/^[ \t]*(?:php_(?:admin_)?value[ \t]+)?auto_(prepend|append)_file[ \t]*=?[ \t]*(?:"([^"\r\n]*)"|\'([^\'\r\n]*)\'|([^\s;#"\'=]+))/im';
		if ( false === preg_match_all( $pattern, $text, $matches, PREG_SET_ORDER ) ) {
			return null;
		}

		$directives = array();
		foreach ( $matches as $match ) {
			$directives[] = array(
				'name'  => 'auto_' . strtolower( $match[1] ) . '_file',
				'value' => '' !== ( $match[2] ?? '' ) ? $match[2] : ( '' !== ( $match[3] ?? '' ) ? $match[3] : ( $match[4] ?? '' ) ),
			);
		}

		return $directives;
	}

	/**
	 * Records, then follows, an `auto_prepend_file` / `auto_append_file` value, which PHP may also
	 * give as a list. A relative one is tried against the folder that set it and the root.
	 */
	private function add_ini_value( string $value, string $base_dir ): void {
		$value = trim( $value );
		if ( '' === $value || 'none' === strtolower( $value ) ) {
			return;
		}

		$parts = array( $value );
		if ( false !== strpos( $value, PATH_SEPARATOR ) && 1 !== preg_match( '#^[A-Za-z]:[\\\\/]#', $value ) ) {
			foreach ( explode( PATH_SEPARATOR, $value ) as $part ) {
				if ( '' !== trim( $part ) ) {
					$parts[] = trim( $part );
				}
			}
		}

		foreach ( $parts as $part ) {
			foreach ( $this->add_target( $part, $base_dir ) as $candidate ) {
				// The prepended file runs before anything else, so what it includes is in the class too; it is read at the depth of `wp-config.php`.
				$this->follow( $candidate, 0 );
			}
		}
	}

	/**
	 * Records a path a file names; a relative one is tried against the including file's folder
	 * and the root. Returns the absolute candidates.
	 *
	 * @return string[]
	 */
	private function add_target( string $path, string $base_dir ): array {
		$path = str_replace( '\\', '/', $path );
		if ( '/' === ( $path[0] ?? '' ) || 1 === preg_match( '#^[A-Za-z]:/#', $path ) ) {
			$candidates = array( self::lexical( $path ) );
		} else {
			$candidates = array_values( array_unique( array( self::lexical( rtrim( $base_dir, '/' ) . '/' . $path ), self::lexical( $this->root . $path ) ) ) );
		}

		foreach ( $candidates as $candidate ) {
			$this->found[ Str::starts_with( strtolower( $candidate ), strtolower( $this->root ) ) ? (string) substr( $candidate, strlen( $this->root ) ) : $candidate ] = true;
		}
		return $candidates;
	}

	/** Whether an absolute path is one of WordPress's own boot files or lies in `wp-admin/` or `wp-includes/`. */
	private function is_core_file( string $absolute ): bool {
		if ( ! Str::starts_with( strtolower( $absolute ), strtolower( $this->root ) ) ) {
			return false;
		}
		$rel = strtolower( (string) substr( $absolute, strlen( $this->root ) ) );

		return in_array( $rel, self::CORE_BOOT_FILES, true ) || Str::starts_with( $rel, 'wp-admin/' ) || Str::starts_with( $rel, 'wp-includes/' );
	}

	/** Whether an absolute path lies in a plugin or theme folder. */
	private function is_component_file( string $absolute ): bool {
		foreach ( $this->component_dirs as $dir ) {
			if ( Str::starts_with( strtolower( $absolute ), strtolower( $dir ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Reads a recorded file that exists for what it includes in turn, unless it belongs to
	 * WordPress or to a plugin or theme, whose release protects it.
	 */
	private function follow( string $candidate, int $depth ): void {
		if ( $this->is_core_file( $candidate ) || $this->is_component_file( $candidate ) || null === $this->read( $candidate ) ) {
			return;
		}
		if ( $depth >= self::MAX_DEPTH ) {
			$this->complete = false;
			return;
		}
		$this->scan_php( $candidate, $depth + 1 );
	}

	/**
	 * Records the folder an include whose path is known only up to `$prefix` points into. A
	 * prefix naming no folder below the root (`ABSPATH . $file`, `__DIR__ . '/../' . $x`) could
	 * be any file, which makes the class incomplete.
	 */
	private function add_unknown( string $prefix, string $base_dir ): void {
		$prefix = str_replace( '\\', '/', $prefix );
		$slash  = strrpos( $prefix, '/' );
		$dir    = false === $slash ? '' : (string) substr( $prefix, 0, $slash + 1 );

		if ( '/' === ( $dir[0] ?? '' ) || 1 === preg_match( '#^[A-Za-z]:/#', $dir ) ) {
			$candidates = array( self::lexical( $dir ) );
		} else {
			$candidates = array( self::lexical( rtrim( $base_dir, '/' ) . '/' . $dir ), self::lexical( $this->root . $dir ) );
		}

		foreach ( array_unique( $candidates ) as $candidate ) {
			$folder = rtrim( $candidate, '/' ) . '/';
			// The root itself, or a folder above it, holds every file of the site.
			if ( Str::starts_with( strtolower( $this->root ), strtolower( $folder ) ) ) {
				$this->complete = false;
				continue;
			}
			$this->unknown[ Str::starts_with( strtolower( $folder ), strtolower( $this->root ) ) ? (string) substr( $folder, strlen( $this->root ) ) : $folder ] = true;
		}
	}

	/** Reads one PHP file and records, then follows, everything it includes. */
	private function scan_php( string $path, int $depth ): void {
		$path = self::lexical( $path );
		if ( isset( $this->read[ $path ] ) ) {
			return;
		}
		if ( count( $this->read ) >= self::MAX_FILES ) {
			$this->complete = false;
			return;
		}
		$this->read[ $path ] = true;

		$code = $this->read( $path );
		if ( null === $code ) {
			return;
		}
		if ( false === $code ) {
			$this->complete = false;
			return;
		}

		$tokens = array();
		foreach ( token_get_all( $code ) as $token ) {
			$token = is_array( $token ) ? $token : array( 0, $token );
			if ( in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = $token;
		}

		$includes = array( T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE );
		$count    = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! in_array( $tokens[ $i ][0], $includes, true ) ) {
				continue;
			}

			$expression = array();
			$level      = 0;
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$text = $tokens[ $j ][1];
				if ( T_CLOSE_TAG === $tokens[ $j ][0] || ( 0 === $level && ';' === $text ) ) {
					break;
				}
				$level += '(' === $text ? 1 : ( ')' === $text ? -1 : 0 );
				if ( $level < 0 ) {
					break;
				}
				$expression[] = $tokens[ $j ];
			}

			$prefix = '';
			$target = $this->evaluate( $expression, $path, $prefix );
			if ( null === $target ) {
				$this->add_unknown( $prefix, dirname( $path ) );
				continue;
			}

			foreach ( $this->add_target( $target, dirname( $path ) ) as $candidate ) {
				// Whatever its extension, an included file runs as PHP.
				$this->follow( $candidate, $depth );
			}
		}
	}

	/**
	 * The path an include expression names, or null when it is not a literal one.
	 *
	 * @param array<int,array{0:int,1:string}> $tokens Tokens of the expression, without whitespace.
	 * @param string                           $file   The file the expression is in.
	 * @param string                           $prefix Set to the literal start of a path that is not literal as a whole ('' when there is none).
	 */
	private function evaluate( array $tokens, string $file, string &$prefix ): ?string {
		$i       = 0;
		$partial = '';
		$value   = $this->concatenation( $tokens, $i, $file, $partial );
		if ( null !== $value && count( $tokens ) === $i ) {
			return $value;
		}
		// Only a concatenation that breaks off at an operand narrows the path; trailing tokens (a ternary, `or die()`) may name anything.
		$prefix = null === $value ? $partial : '';
		return null;
	}

	/**
	 * One or more operands joined with a dot.
	 *
	 * @param array<int,array{0:int,1:string}> $tokens
	 * @param string                           $partial Set to the operands joined before the first one that is not literal.
	 */
	private function concatenation( array $tokens, int &$i, string $file, string &$partial = '' ): ?string {
		$value = $this->operand( $tokens, $i, $file );
		if ( null === $value ) {
			$partial = '';
			return null;
		}
		while ( isset( $tokens[ $i ] ) && '.' === $tokens[ $i ][1] ) {
			++$i;
			$next = $this->operand( $tokens, $i, $file );
			if ( null === $next ) {
				$partial = $value;
				return null;
			}
			$value .= $next;
		}
		$partial = $value;
		return $value;
	}

	/**
	 * One operand: a string, `__DIR__`, `ABSPATH`, a defined string constant, a `dirname()` call
	 * or a parenthesised expression.
	 *
	 * @param array<int,array{0:int,1:string}> $tokens
	 */
	private function operand( array $tokens, int &$i, string $file ): ?string {
		if ( ! isset( $tokens[ $i ] ) ) {
			return null;
		}
		list( $id, $text ) = $tokens[ $i ];

		if ( '(' === $text ) {
			++$i;
			$value = $this->concatenation( $tokens, $i, $file );
			if ( null === $value || ! isset( $tokens[ $i ] ) || ')' !== $tokens[ $i ][1] ) {
				return null;
			}
			++$i;
			return $value;
		}

		if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
			++$i;
			$inner = (string) substr( $text, 1, -1 );
			return "'" === $text[0] ? str_replace( array( '\\\\', "\\'" ), array( '\\', "'" ), $inner ) : stripcslashes( $inner );
		}

		if ( T_DIR === $id ) {
			++$i;
			return self::lexical( dirname( $file ) );
		}

		if ( T_STRING === $id ) {
			$name = strtoupper( $text );
			if ( 'ABSPATH' === $name ) {
				++$i;
				return $this->root;
			}
			$call = isset( $tokens[ $i + 1 ] ) && ( '(' === $tokens[ $i + 1 ][1] || T_DOUBLE_COLON === $tokens[ $i + 1 ][0] );
			if ( 'DIRNAME' === $name && $call ) {
				return $this->dirname_call( $tokens, $i, $file );
			}
			// A constant already has the value it had when `wp-config.php` ran (`WP_CONTENT_DIR`, a host's own).
			if ( ! $call ) {
				$value = call_user_func( $this->constant, $text );
				if ( is_string( $value ) ) {
					++$i;
					return $value;
				}
			}
		}

		return null;
	}

	/**
	 * `dirname( <expression> [, <levels>] )`, `<expression>` being `__FILE__` or another operand.
	 *
	 * @param array<int,array{0:int,1:string}> $tokens
	 */
	private function dirname_call( array $tokens, int &$i, string $file ): ?string {
		$i += 2;
		if ( isset( $tokens[ $i ] ) && T_FILE === $tokens[ $i ][0] ) {
			++$i;
			$base = $file;
		} else {
			$base = $this->concatenation( $tokens, $i, $file );
		}
		if ( null === $base ) {
			return null;
		}

		$levels = 1;
		if ( isset( $tokens[ $i ] ) && ',' === $tokens[ $i ][1] ) {
			if ( ! isset( $tokens[ $i + 1 ] ) || T_LNUMBER !== $tokens[ $i + 1 ][0] ) {
				return null;
			}
			$levels = max( 1, (int) $tokens[ $i + 1 ][1] );
			$i     += 2;
		}
		if ( ! isset( $tokens[ $i ] ) || ')' !== $tokens[ $i ][1] ) {
			return null;
		}
		++$i;

		for ( $n = 0; $n < $levels; $n++ ) {
			$base = dirname( self::lexical( $base ) );
		}
		return self::lexical( $base );
	}

	/** Forward slashes, no doubled slashes, `.` and `..` folded; no filesystem access. */
	private static function lexical( string $path ): string {
		$path     = str_replace( '\\', '/', $path );
		$absolute = '/' === ( $path[0] ?? '' );
		$prefix   = '';
		if ( 1 === preg_match( '#^[A-Za-z]:/#', $path ) ) {
			$prefix   = substr( $path, 0, 2 );
			$path     = (string) substr( $path, 2 );
			$absolute = true;
		}

		$parts = array();
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part ) {
				continue;
			}
			if ( '..' === $part ) {
				array_pop( $parts );
				continue;
			}
			$parts[] = $part;
		}

		return $prefix . ( $absolute ? '/' : '' ) . implode( '/', $parts );
	}
}
