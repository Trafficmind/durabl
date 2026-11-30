<?php

namespace Durabl\Plugin\Tools\Cdn;

defined( 'ABSPATH' ) || exit;

/**
 * The access rules of one `.htaccess`, read the way the CDN inventory needs them: does
 * the origin keep a file in this directory from the public? A file the origin refuses
 * to everyone, or serves only to a signed-in visitor or a script, must not be copied to
 * the public storage.
 *
 * A file is refused by a rule that refuses every request or asks for a login, a cookie
 * or an address (`Require all denied`, `Deny from all`, `Require valid-user`, `local`,
 * `user`, `group`, `ip`, `host`, `expr` on the cookie, `Order Allow,Deny` without
 * `Allow from all`) and by a closing `RewriteRule` whose
 * pattern matches it ({@see self::rewrites()}). A `<Files>` or `<FilesMatch>`
 * section applies to the files whose name it matches, after the rules outside sections:
 * one that refuses access refuses those files, one that grants it (`Require all granted`,
 * `Allow from all`) serves them, as a plugin that denies all but its own stylesheets
 * and scripts does. A pattern that does not compile, or fails on a name, refuses (fail
 * closed). Rules in a parent's `.htaccess` or the server configuration are not read.
 *
 * Pure: it parses a string and reads no file, so the policy owns the filesystem.
 *
 * @phpstan-type Pattern array{glob:?string,regex:?string,negate:bool}
 * @phpstan-type Section array{pattern:Pattern,grants:bool,denies:bool}
 * @phpstan-type Rewrite array{pattern:Pattern,closes:bool}
 */
final class HtaccessAccessRules {

	/** A condition every visitor can meet, such as "the file exists". */
	private const CONDITION_EVERYONE = 2;

	/** A condition every visitor without the login cookie meets. */
	private const CONDITION_GUESTS = 1;

	/** A condition only some visitors meet: a referer, a user agent, an address. */
	private const CONDITION_SOME = 0;

	/** `RewriteRule` flags that refuse the request. */
	private const REFUSING_FLAGS = array( 'f', 'forbidden', 'g', 'gone', 'r=401', 'r=403' );

	/** @var bool Whether a rule outside sections refuses every file. */
	private $denied;

	/** @var array<int,Section> */
	private $sections;

	/** @var array<int,Rewrite> The closing and passing rewrites, in file order. */
	private $rewrites;

	/**
	 * Rules parsed by {@see self::parse()}.
	 *
	 * @param array<int,Section> $sections
	 * @param array<int,Rewrite> $rewrites
	 */
	private function __construct( bool $denied, array $sections, array $rewrites ) {
		$this->denied   = $denied;
		$this->sections = $sections;
		$this->rewrites = $rewrites;
	}

	/** The rules a `.htaccess` holds; an empty string holds none. */
	public static function parse( string $contents ): self {
		$contents   = self::for_reads( $contents );
		$section_re = '#<(Files(?:Match)?)\b([^>]*)>(.*?)</\1\s*>#is';
		$grant      = '/^\s*(?:require\s+all\s+granted|allow\s+from\s+all)\s*$/im';

		$sections = array();
		if ( 0 < (int) preg_match_all( $section_re, $contents, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $section ) {
				$sections[] = array(
					'pattern' => self::section_pattern( $section[1], $section[2] ),
					'grants'  => 1 === preg_match( $grant, $section[3] ),
					'denies'  => self::denies( $section[3] ),
				);
			}
		}

		$outside = (string) preg_replace( $section_re, '', $contents );

		return new self( self::denies( $outside ), $sections, self::rewrites( $outside ) );
	}

	/**
	 * The rules that apply to a visitor reading a file. A `<Limit>` section applies to the
	 * methods it names and a `<LimitExcept>` section to every other method, so their rules
	 * count only when they reach `GET`: `<Limit PUT DELETE>Deny from all</Limit>` closes
	 * nothing a visitor reads. An `<If>` or `<ElseIf>` section applies only to the
	 * requests its expression picks: one on the cookie keeps its rules, as a gate for
	 * visitors without the login cookie; any other, such as one on the requested path,
	 * is dropped, as a conditioned rewrite is ({@see self::rewrites()}). An `<Else>`
	 * section keeps its rules: it applies to whatever the conditions before it leave out,
	 * which is most requests.
	 */
	private static function for_reads( string $contents ): string {
		$contents = preg_replace_callback(
			'#<(Limit(?:Except)?)\b([^>]*)>(.*?)</\1\s*>#is',
			static function ( array $section ): string {
				$names_get = 1 === preg_match( '/(?:^|\s)GET(?:\s|$)/i', $section[2] );

				return ( 0 === strcasecmp( 'Limit', $section[1] ) ) === $names_get ? $section[3] : '';
			},
			$contents
		) ?? $contents;

		return preg_replace_callback(
			'#<(If|ElseIf)\b([^>]*)>(.*?)</\1\s*>#is',
			static function ( array $section ): string {
				return 1 === preg_match( '/%\{HTTP(?:_COOKIE|:Cookie)\}|req(?:uest)?\(\s*[\'"]cookie/i', $section[2] ) ? $section[3] : '';
			},
			$contents
		) ?? $contents;
	}

	/**
	 * Whether rules refuse every request or ask for a login, a cookie or an address. With
	 * `Order Allow,Deny` a request is refused unless an `Allow` line admits it, so that
	 * order without `Allow from all` refuses the public too.
	 */
	private static function denies( string $rules ): bool {
		$deny = '/^\s*(?:require\s+(?:all\s+denied|valid-user|local|user\s|group\s|ip\s|host\s|expr\s.*cookie)|deny\s+from\s+all\s*$)/im';

		return 1 === preg_match( $deny, $rules )
			|| ( 1 === preg_match( '/^\s*order\s+allow\s*,\s*deny\s*$/im', $rules ) && 1 !== preg_match( '/^\s*allow\s+from\s+all\s*$/im', $rules ) );
	}

	/**
	 * Whether no file of the directory can be public: a rule outside sections refuses
	 * every request and no section grants any file back. Other closures (a closing
	 * rewrite, a refusing section) are decided file by file through {@see self::refuses()}.
	 */
	public function refuses_every_file(): bool {
		if ( ! $this->denied ) {
			return false;
		}
		foreach ( $this->sections as $section ) {
			if ( $section['grants'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the origin keeps a file from the public.
	 *
	 * @param string $rel The file's path below the `.htaccess` directory.
	 */
	public function refuses( string $rel ): bool {
		$name   = basename( $rel );
		$denied = $this->denied;

		foreach ( $this->sections as $section ) {
			if ( $section['denies'] && self::pattern_matches( $section['pattern'], $name, true ) ) {
				$denied = true;
			} elseif ( $section['grants'] && self::pattern_matches( $section['pattern'], $name, false ) ) {
				$denied = false;
			}
		}

		foreach ( $this->rewrites as $rewrite ) {
			if ( self::pattern_matches( $rewrite['pattern'], $rel, $rewrite['closes'] ) ) {
				if ( $rewrite['closes'] ) {
					return true;
				}
				break;
			}
		}

		return $denied;
	}

	/**
	 * The patterns of the `RewriteRule`s that keep files from the public:
	 * - a rule that refuses the request (`[F]`, `[G]`, `[R=403]`, `[R=401]`);
	 * - a rule that hands the request to a PHP script, the way download and membership
	 *   plugins authorise each file (`^(.*)$ ../../index.php?file=$1`);
	 * - a rule that redirects or rewrites a visitor without the login cookie
	 *   (`RewriteCond %{HTTP_COOKIE} !…`) elsewhere.
	 *
	 * A condition binds only the next rule. One that every visitor meets, such as the
	 * file existing (`%{REQUEST_FILENAME} -f`) or a match on the requested path, leaves
	 * the rule closing; one only some visitors meet, such as the `Referer` check of
	 * hotlink protection, a `User-Agent` or a request for a missing file (`!-f`, the
	 * WordPress front controller), makes the rule refuse only them, and it does not
	 * count. Conditions joined by `[OR]` reach the broadest visitors any of them does.
	 *
	 * Rules are kept in file order together with the ones that pass a file through
	 * ({@see self::rule_passes()}): a file such a rule matches is served as it is, and
	 * the closing rules after it never see it. A front controller that hands every
	 * request to `index.php` after passing the existing files and directories through,
	 * as WordPress's network rules do, closes nothing a file can be asked for.
	 *
	 * @return array<int,Rewrite>
	 */
	private static function rewrites( string $rules ): array {
		$found      = array();
		$conditions = array();
		$existing   = array();
		$group      = null;
		$exists     = false;
		foreach ( (array) preg_split( '/\R/', $rules ) as $line ) {
			$line = (string) $line;
			if ( 1 === preg_match( '/^\s*rewritecond\s+("[^"]*"|\S+)\s+("[^"]*"|\S+)(?:\s+\[([^\]]*)\])?/i', $line, $condition ) ) {
				$test    = trim( $condition[1], '"' );
				$pattern = trim( $condition[2], '"' );
				$group   = max( $group ?? self::CONDITION_SOME, self::condition_reach( $test, $pattern ) );
				$exists  = $exists || self::holds_for_a_file( $test, $pattern );
				if ( array() === array_intersect( self::flags( $condition[3] ?? '' ), array( 'or', 'ornext' ) ) ) {
					$conditions[] = $group;
					$existing[]   = $exists;
					$group        = null;
					$exists       = false;
				}
				continue;
			}
			if ( 1 !== preg_match( '/^\s*rewriterule\s+("[^"]*"|\S+)\s+("[^"]*"|\S+)(?:\s+\[([^\]]*)\])?/i', $line, $rule ) ) {
				continue;
			}
			if ( null !== $group ) {
				$conditions[] = $group;
				$existing[]   = $exists;
			}

			$flags  = self::flags( $rule[3] ?? '' );
			$target = trim( $rule[2], '"' );
			$closes = self::rule_closes( $conditions, $target, $flags );
			if ( $closes || self::rule_passes( $existing, $target, $flags ) ) {
				$found[] = array(
					'pattern' => self::regex_pattern( trim( $rule[1], '"' ), array() !== array_intersect( $flags, array( 'nc', 'nocase' ) ) ),
					'closes'  => $closes,
				);
			}
			$conditions = array();
			$existing   = array();
			$group      = null;
			$exists     = false;
		}

		return $found;
	}

	/**
	 * Whether a rule serves the files it matches as they are and ends the rules: no
	 * substitution (`-`), the `L` or `END` flag, and every condition group holding for
	 * an existing file (`%{REQUEST_FILENAME} -f`, with `[OR]` any one of the group).
	 * Only such a condition counts, not one read as holding for everyone, such as a
	 * path pattern: a pass read too widely would publish a file a later rule closes.
	 *
	 * @param bool[]   $existing Whether each condition group of the rule holds for an existing file.
	 * @param string   $target   The substitution.
	 * @param string[] $flags    The rule's flags, lower case.
	 */
	private static function rule_passes( array $existing, string $target, array $flags ): bool {
		return '-' === $target
			&& ! in_array( false, $existing, true )
			&& array() !== array_intersect( $flags, array( 'l', 'last', 'end' ) )
			&& array() === array_intersect( $flags, self::REFUSING_FLAGS )
			&& array() === preg_grep( '/^r(?:edirect)?(?:=\d+)?$/', $flags );
	}

	/** Whether a `RewriteCond` holds for every file that exists. */
	private static function holds_for_a_file( string $test, string $pattern ): bool {
		return 1 === preg_match( '/^%\{(?:REQUEST_FILENAME|SCRIPT_FILENAME)\}$/i', $test ) && 1 === preg_match( '/^-[fFs]$/', $pattern );
	}

	/**
	 * Whether a rule keeps the files it matches from the public.
	 *
	 * @param int[]    $conditions The reach of each condition group of the rule.
	 * @param string   $target     The substitution.
	 * @param string[] $flags      The rule's flags, lower case.
	 */
	private static function rule_closes( array $conditions, string $target, array $flags ): bool {
		if ( in_array( self::CONDITION_SOME, $conditions, true ) ) {
			return false;
		}
		if ( array() !== array_intersect( $flags, self::REFUSING_FLAGS ) || 1 === preg_match( '/\.php(?:$|\?)/i', $target ) ) {
			return true;
		}

		return in_array( self::CONDITION_GUESTS, $conditions, true )
			&& ( '-' !== $target || array() !== preg_grep( '/^r(?:edirect)?(?:=\d+)?$/', $flags ) );
	}

	/** Which visitors a `RewriteCond` holds for. */
	private static function condition_reach( string $test, string $pattern ): int {
		if ( 1 === preg_match( '/^%\{HTTP(?:_COOKIE|:Cookie)\}$/i', $test ) ) {
			return '!' === substr( $pattern, 0, 1 ) ? self::CONDITION_GUESTS : self::CONDITION_SOME;
		}
		if ( 1 !== preg_match( '/^(?:%\{(?:REQUEST_FILENAME|SCRIPT_FILENAME|REQUEST_URI|DOCUMENT_ROOT)\})+$/i', $test ) ) {
			return self::CONDITION_SOME;
		}
		// A file that exists; any other test is a directory, a link or a missing file.
		if ( 1 === preg_match( '/^-[fsFU]$/', $pattern ) ) {
			return self::CONDITION_EVERYONE;
		}

		// A path pattern: read as matching, so a narrower one only keeps more files out.
		return 1 === preg_match( '/^!?-/', $pattern ) ? self::CONDITION_SOME : self::CONDITION_EVERYONE;
	}

	/**
	 * A rule's flags, lower case.
	 *
	 * @return string[]
	 */
	private static function flags( string $flags ): array {
		return array_map( 'trim', explode( ',', strtolower( $flags ) ) );
	}

	/**
	 * The file-name pattern of a `<Files>` (a wildcard, or a regular expression after
	 * `~`) or `<FilesMatch>` (a regular expression) section.
	 *
	 * @return Pattern
	 */
	private static function section_pattern( string $type, string $argument ): array {
		$argument = trim( $argument );
		$regex    = 0 === strcasecmp( 'FilesMatch', $type );
		if ( ! $regex && '~' === substr( $argument, 0, 1 ) ) {
			$regex    = true;
			$argument = ltrim( (string) substr( $argument, 1 ) );
		}
		$argument = trim( $argument, '"\'' );

		return $regex
			? self::regex_pattern( $argument )
			: array(
				'glob'   => $argument,
				'regex'  => null,
				'negate' => false,
			);
	}

	/**
	 * An Apache regular expression as a PCRE pattern, `!` in front negating it. The
	 * pattern is null when it does not compile.
	 *
	 * @param bool $nocase Whether the pattern ignores case (the `NC` flag of a rule).
	 * @return Pattern
	 */
	private static function regex_pattern( string $pattern, bool $nocase = false ): array {
		$negate = '!' === substr( $pattern, 0, 1 );
		$regex  = '#' . str_replace( '#', '\#', $negate ? (string) substr( $pattern, 1 ) : $pattern ) . '#' . ( $nocase ? 'i' : '' );

		return array(
			'glob'   => null,
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A pattern from a site's file may not compile; that is answered below.
			'regex'  => false === @preg_match( $regex, '' ) ? null : $regex,
			'negate' => $negate,
		);
	}

	/**
	 * Whether a pattern matches a file name or path. A pattern that does not compile, or
	 * fails on the subject (a backtracking or JIT stack limit), matches a refusing rule
	 * and never a granting one.
	 *
	 * @param Pattern $pattern
	 */
	private static function pattern_matches( array $pattern, string $subject, bool $denies ): bool {
		if ( null !== $pattern['glob'] ) {
			return fnmatch( $pattern['glob'], $subject );
		}
		if ( null === $pattern['regex'] ) {
			return $denies;
		}

		$matched = preg_match( $pattern['regex'], $subject );
		if ( false === $matched || PREG_NO_ERROR !== preg_last_error() ) {
			return $denies;
		}

		return ( 1 === $matched ) xor $pattern['negate'];
	}
}
