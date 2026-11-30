<?php

namespace Durabl\Plugin\Tools\Expression;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the PCRE constructs a regular expression uses that RE2 does not support.
 *
 * The local engine runs `matches`/`regex` with PCRE, while the Trafficmind edge
 * compiles the same pattern with Go's `regexp` package, which implements RE2 syntax
 * (the panel's expr-lang checker calls `regexp.Compile` on every `matches` literal).
 * A pattern PCRE accepts and RE2 refuses passes local validation and is then refused
 * by the panel on every move into the zone, so {@see ExpressionValidator} rejects it
 * up front with {@see self::unsupported()}.
 *
 * What is refused — everything RE2 documents as not supported that PCRE accepts:
 * lookahead and lookbehind assertions, backreferences (`\1`, `\g…`, `\k…`,
 * `(?P=name)`), atomic groups, possessive quantifiers, conditional groups, recursion
 * and subroutine calls (`(?R)`, `(?1)`, `(?&name)`, `(?P>name)`), comments `(?#…)`,
 * branch-reset groups, backtracking control verbs `(*…)`, the escapes `\C`, `\K`,
 * `\G`, `\Z`, `\R`, `\X`, `\h`, `\H`, `\V`, `\N`, `\e`, `\c`, `\o`, inline flags other
 * than `i`, `m`, `s` and `U`, `(?'name'…)` groups, and repetition counts above 1000.
 *
 * It is a scanner, not a parser: it walks the pattern once, skipping escaped
 * characters, `\Q…\E` literals and character classes (where `(` and `?` are plain
 * characters), so `\(?=`, `[(?=]` and `a\+\+` are not mistaken for the constructs
 * they resemble. It decides only whether a construct RE2 lacks is present; whether
 * the rest of the pattern is valid is PCRE's job ({@see ExpressionCompiler}) and,
 * for the edge, the panel's. Byte-oriented, which is safe for UTF-8: every character
 * it looks for is ASCII, and no byte of a multi-byte sequence is.
 */
class Re2Syntax {

	/** The largest repetition count RE2 accepts (`{n}`, `{n,}`, `{n,m}`). */
	public const MAX_REPEAT = 1000;

	/** Escapes PCRE accepts outside a character class that RE2 refuses. */
	private const ESCAPES = array(
		'C' => 'single_byte',
		'K' => 'escape',
		'G' => 'escape',
		'Z' => 'escape',
		'R' => 'escape',
		'X' => 'escape',
		'h' => 'escape',
		'H' => 'escape',
		'V' => 'escape',
		'N' => 'escape',
		'e' => 'escape',
		'c' => 'escape',
		'o' => 'escape',
		'g' => 'backreference',
		'k' => 'backreference',
	);

	/** Inline flags RE2 accepts. */
	private const FLAGS = 'imsU';

	/**
	 * The first construct in `$pattern` that RE2 does not support, as a sentence
	 * fragment naming it, or null when there is none.
	 */
	public static function unsupported( string $pattern ): ?string {
		$kind = self::first_unsupported( $pattern );

		return null === $kind ? null : self::label( $kind );
	}

	/**
	 * The kind of the first construct RE2 does not support, or null — one of
	 * `lookaround`, `backreference`, `atomic`, `possessive`, `conditional`, `recursion`,
	 * `comment`, `branch_reset`, `verb`, `single_byte`, `escape`, `flag`,
	 * `named_group` or `repeat`.
	 */
	public static function first_unsupported( string $pattern ): ?string {
		$n = strlen( $pattern );
		$i = 0;

		while ( $i < $n ) {
			$c = $pattern[ $i ];

			if ( '\\' === $c ) {
				if ( $i + 1 >= $n ) {
					return null;
				}
				$next = $pattern[ $i + 1 ];
				if ( 'Q' === $next ) {
					// A literal run up to `\E`, or to the end of the pattern.
					$end = strpos( $pattern, '\\E', $i + 2 );
					$i   = false === $end ? $n : $end + 2;
					continue;
				}
				$kind = self::escape_kind( $pattern, $i + 1 );
				if ( null !== $kind ) {
					return $kind;
				}
				$i += 2;
				// `\x{…}`, `\p{…}` and `\P{…}` carry their braces: they are no count.
				if ( in_array( $next, array( 'x', 'p', 'P' ), true ) && '{' === ( $pattern[ $i ] ?? '' ) ) {
					$close = strpos( $pattern, '}', $i );
					$i     = false === $close ? $n : $close + 1;
				}
				$kind_q = null;
				$i      = self::after_quantifier_check( $pattern, $i, false, $kind_q );
				if ( null !== $kind_q ) {
					return $kind_q;
				}
				continue;
			}

			if ( '[' === $c ) {
				$end = self::class_end( $pattern, $i );
				if ( null === $end ) {
					// An unterminated class: PCRE refuses it, nothing for RE2 to add.
					return null;
				}
				$kind = self::class_kind( $pattern, $i, $end );
				if ( null !== $kind ) {
					return $kind;
				}
				$i      = $end + 1;
				$kind_q = null;
				$i      = self::after_quantifier_check( $pattern, $i, false, $kind_q );
				if ( null !== $kind_q ) {
					return $kind_q;
				}
				continue;
			}

			if ( '(' === $c ) {
				$kind = self::group_kind( $pattern, $i );
				if ( null !== $kind ) {
					return $kind;
				}
				// The `?` of a group opener is no quantifier.
				$i += '?' === ( $pattern[ $i + 1 ] ?? '' ) ? 2 : 1;
				continue;
			}

			if ( '*' === $c || '+' === $c || '?' === $c || '{' === $c ) {
				$kind_q = null;
				$after  = self::after_quantifier_check( $pattern, $i, true, $kind_q );
				if ( null !== $kind_q ) {
					return $kind_q;
				}
				$i = $after > $i ? $after : $i + 1;
				continue;
			}

			++$i;
		}

		return null;
	}

	/**
	 * A plain-language name of a construct kind, for a validation message.
	 */
	private static function label( string $kind ): string {
		switch ( $kind ) {
			case 'lookaround':
				return __( 'lookahead or lookbehind assertions', 'durabl' );
			case 'backreference':
				return __( 'backreferences', 'durabl' );
			case 'atomic':
				return __( 'atomic groups', 'durabl' );
			case 'possessive':
				return __( 'possessive quantifiers', 'durabl' );
			case 'conditional':
				return __( 'conditional groups', 'durabl' );
			case 'recursion':
				return __( 'recursion or subroutine calls', 'durabl' );
			case 'comment':
				return __( 'inline comments', 'durabl' );
			case 'branch_reset':
				return __( 'branch-reset groups', 'durabl' );
			case 'verb':
				return __( 'backtracking control verbs', 'durabl' );
			case 'single_byte':
				return __( 'the single-byte escape \\C', 'durabl' );
			case 'flag':
				return __( 'inline flags other than i, m, s and U', 'durabl' );
			case 'named_group':
				return __( 'named groups written as (?\'name\'…)', 'durabl' );
			case 'repeat':
				return sprintf(
					/* translators: %d: the largest repetition count the edge accepts. */
					__( 'repetition counts above %d', 'durabl' ),
					self::MAX_REPEAT
				);
			default:
				return __( 'escape sequences such as \\K, \\G, \\Z, \\R, \\h or \\e', 'durabl' );
		}
	}

	/**
	 * The kind of an escape outside a character class, `$at` being the character after
	 * the backslash; null when RE2 accepts it.
	 */
	private static function escape_kind( string $pattern, int $at ): ?string {
		$char = $pattern[ $at ];

		if ( ctype_digit( $char ) && '0' !== $char ) {
			// `\1`–`\9` is a backreference; RE2 reads `\1`–`\7` followed by another octal
			// digit as an octal escape, as PCRE does in a pattern with that few groups.
			$following = $pattern[ $at + 1 ] ?? '';
			if ( $char >= '8' || '' === $following || $following < '0' || $following > '7' ) {
				return 'backreference';
			}
			return null;
		}

		return self::ESCAPES[ $char ] ?? null;
	}

	/**
	 * The kind of an unsupported construct opening at a `(`, or null.
	 */
	private static function group_kind( string $pattern, int $at ): ?string {
		$next = $pattern[ $at + 1 ] ?? '';

		if ( '*' === $next ) {
			return 'verb';
		}
		if ( '?' !== $next ) {
			return null;
		}

		$c = $pattern[ $at + 2 ] ?? '';
		$d = $pattern[ $at + 3 ] ?? '';

		switch ( $c ) {
			case '=':
			case '!':
				return 'lookaround';
			case '<':
				// `(?<=` / `(?<!` look behind; `(?<name>` is a named group RE2 accepts.
				return '=' === $d || '!' === $d ? 'lookaround' : null;
			case '>':
				return 'atomic';
			case '#':
				return 'comment';
			case '|':
				return 'branch_reset';
			case '(':
				return 'conditional';
			case '&':
			case 'R':
			case '+':
				return 'recursion';
			case '\'':
				return 'named_group';
			case 'P':
				if ( '=' === $d ) {
					return 'backreference';
				}
				return '>' === $d ? 'recursion' : null;
			case ':':
				return null;
		}

		if ( ctype_digit( $c ) || ( '-' === $c && ctype_digit( $d ) ) ) {
			return 'recursion';
		}

		// Inline flags: `(?flags)` or `(?flags:…)`, with an optional `-`.
		for ( $i = $at + 2, $n = strlen( $pattern ); $i < $n; $i++ ) {
			$f = $pattern[ $i ];
			if ( ')' === $f || ':' === $f ) {
				return null;
			}
			if ( '-' !== $f && false === strpos( self::FLAGS, $f ) ) {
				return 'flag';
			}
		}

		return null;
	}

	/**
	 * Check what follows a quantifier.
	 *
	 * With `$is_quantifier` the character at `$at` is the candidate quantifier itself
	 * (`*`, `+`, `?` or `{`); otherwise `$at` is where an atom has just ended and the
	 * quantifier, if any, starts there. A repetition count above {@see self::MAX_REPEAT}
	 * and a possessive `+` after a quantifier are reported through `$kind`.
	 *
	 * @param string|null $kind Receives the kind found, or null.
	 * @return int Where scanning resumes.
	 */
	private static function after_quantifier_check( string $pattern, int $at, bool $is_quantifier, ?string &$kind = null ): int {
		$kind = null;
		$n    = strlen( $pattern );
		if ( $at >= $n ) {
			return $at;
		}

		$c = $pattern[ $at ];
		if ( '*' === $c || '+' === $c || '?' === $c ) {
			$end = $at + 1;
		} elseif ( '{' === $c && 1 === preg_match( '/\G\{(\d+)(?:,(\d*))?\}/', $pattern, $m, 0, $at ) ) {
			if ( (int) $m[1] > self::MAX_REPEAT || ( isset( $m[2] ) && '' !== $m[2] && (int) $m[2] > self::MAX_REPEAT ) ) {
				$kind = 'repeat';
				return $at;
			}
			$end = $at + strlen( $m[0] );
		} else {
			// Not a quantifier: `{` that opens no count is a literal in both engines.
			return $is_quantifier ? $at + 1 : $at;
		}

		$after = $pattern[ $end ] ?? '';
		if ( '+' === $after ) {
			$kind = 'possessive';
			return $end;
		}

		return '?' === $after ? $end + 1 : $end;
	}

	/**
	 * Where the character class opening at `$at` ends — the offset of its `]` — or null
	 * when it never does. A `]` right after `[` or `[^` is a literal, a backslash escapes
	 * the next character, and a POSIX class (`[:alpha:]`) is skipped whole.
	 */
	private static function class_end( string $pattern, int $at ): ?int {
		$n = strlen( $pattern );
		$i = $at + 1;
		if ( $i < $n && '^' === $pattern[ $i ] ) {
			++$i;
		}
		if ( $i < $n && ']' === $pattern[ $i ] ) {
			++$i;
		}

		while ( $i < $n ) {
			$c = $pattern[ $i ];
			if ( '\\' === $c ) {
				$i += 2;
				continue;
			}
			if ( '[' === $c && ':' === ( $pattern[ $i + 1 ] ?? '' ) ) {
				$close = strpos( $pattern, ':]', $i + 2 );
				if ( false !== $close ) {
					$i = $close + 2;
					continue;
				}
			}
			if ( ']' === $c ) {
				return $i;
			}
			++$i;
		}

		return null;
	}

	/**
	 * The kind of an unsupported escape inside a character class, or null. Inside a
	 * class `(` and `?` are plain characters; only the escapes can be RE2-incompatible.
	 */
	private static function class_kind( string $pattern, int $at, int $end ): ?string {
		for ( $i = $at + 1; $i < $end; $i++ ) {
			if ( '\\' !== $pattern[ $i ] ) {
				continue;
			}
			$char = $pattern[ $i + 1 ] ?? '';
			// `\b` is a backspace inside a class in both engines; a digit escape and the
			// escapes RE2 lacks are refused there as they are outside.
			if ( isset( self::ESCAPES[ $char ] ) || ( ctype_digit( $char ) && '0' !== $char ) ) {
				return self::escape_kind( $pattern, $i + 1 );
			}
			++$i;
		}

		return null;
	}
}
