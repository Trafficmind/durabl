<?php

namespace Durabl\Plugin\Waf\OWASP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Answers a CRS expression of the shape "a function name, then whitespace and comments, then an
 * opening parenthesis, then any closing parenthesis later" (933161) in linear time.
 *
 * Read as one PCRE expression it is quadratic: every name followed by a comment scans the rest of
 * the comment from its own start, and the comments of different names overlap, so a run of
 * `basename//` with no newline took 16 s for 1 MiB with PCRE's JIT. Every match of that expression
 * ends at the last `)` of the value and starts at the first name whose gap (whitespace, block
 * comments, `#` and `//` line comments) is followed by a `(`, so this finds the names with one
 * linear expression, reads each gap by hand and remembers where every comment ends, so a comment
 * is read once however many names precede it.
 *
 * The answer is the expression's: the same first start, the same text. `OwaspCommentedCallTest`
 * compares the two on random values. A failed call of the names expression is the link's engine
 * error, which the rule scores; the caller does not read the expression instead, since that one
 * call is the quadratic read this class exists to avoid.
 */
final class CommentedCallMatcher {

	/** The bytes `[\s\x0b]` matches. */
	const WHITESPACE = " \t\n\x0b\f\r";

	/**
	 * The value, cut after its last `)`.
	 *
	 * @var string
	 */
	private $subject;

	/**
	 * Where the first `*` of a block comment's closer was last found: the search start and the position.
	 *
	 * @var array{0: int, 1: int|false}
	 */
	private $closer = array( -1, false );

	/**
	 * The same for the line break that ends a line comment.
	 *
	 * @var array{0: int, 1: int|false}
	 */
	private $break = array( -1, false );

	/**
	 * What a gap that continues at a position (after a comment) comes to, one byte per position of
	 * the subject: `\0` not read yet, `\1` it leads to a `(`, `\2` it does not. Only that answer is
	 * used, so a 4 MiB value costs 4 MiB here, not an array entry of about 45 bytes per comment.
	 *
	 * @var string
	 */
	private $known = '';

	/**
	 * The text of the first match of the expression, or null for no match.
	 *
	 * @param string $names A PCRE expression that matches a name once, as group 1, where whitespace, a comment opener or `(` follows.
	 * @return string|null|false False when the names expression hit an engine error.
	 */
	public static function match( string $names, string $value ) {
		$last = strrpos( $value, ')' );
		if ( false === $last ) {
			return null;
		}

		$matcher          = new self();
		$matcher->subject = substr( $value, 0, $last + 1 );
		$matcher->known   = str_repeat( "\0", strlen( $matcher->subject ) );

		return $matcher->first( $names );
	}

	/**
	 * Read the names in order and return the text from the first one that opens a call.
	 *
	 * @return string|null|false
	 */
	private function first( string $names ) {
		$offset = 0;
		while ( true ) {
			$found = preg_match( $names, $this->subject, $match, PREG_OFFSET_CAPTURE, $offset );
			if ( false === $found ) {
				return false;
			}
			if ( 0 === $found ) {
				return null;
			}

			$start = (int) $match[0][1];
			$end   = (int) $match[1][1] + strlen( (string) $match[1][0] );
			if ( $this->opens_a_call( $end ) ) {
				return (string) substr( $this->subject, $start );
			}
			$offset = $start + 1;
		}
	}

	/**
	 * Whether whitespace and comments from a position lead to a `(`. Every `(` of the subject has
	 * a `)` after it, because the subject ends at one.
	 */
	private function opens_a_call( int $position ): bool {
		$length  = strlen( $this->subject );
		$visited = array();

		while ( true ) {
			if ( $position < $length && "\0" !== $this->known[ $position ] ) {
				$opens = "\1" === $this->known[ $position ];
				break;
			}
			$position += strspn( $this->subject, self::WHITESPACE, $position );
			if ( $position >= $length ) {
				$opens = false;
				break;
			}
			$byte = $this->subject[ $position ];
			if ( '(' === $byte ) {
				$opens = true;
				break;
			}

			$next = $byte . ( $this->subject[ $position + 1 ] ?? '' );
			if ( '/*' === $next ) {
				$end = $this->closer_after( $position + 2 );
				if ( false === $end ) {
					$opens = false;
					break;
				}
				$position = $end + 2;
			} elseif ( '//' === $next || '#' === $byte ) {
				$end = $this->break_after( $position + ( '#' === $byte ? 1 : 2 ) );
				if ( false === $end ) {
					$opens = false;
					break;
				}
				$position = $end + 1;
			} else {
				$opens = false;
				break;
			}
			$visited[] = $position;
		}

		$mark = $opens ? "\1" : "\2";
		foreach ( $visited as $at ) {
			if ( $at < $length ) {
				$this->known[ $at ] = $mark;
			}
		}

		return $opens;
	}

	/**
	 * The position of the first `*` of a `*` followed by `/` at or after a position, as the block
	 * comment expression's closer. One search serves every comment that ends at the same closer.
	 *
	 * @return int|false
	 */
	private function closer_after( int $from ) {
		if ( $from >= $this->closer[0] && ( false === $this->closer[1] || $from <= $this->closer[1] ) && -1 !== $this->closer[0] ) {
			return $this->closer[1];
		}
		$found        = $from <= strlen( $this->subject ) ? strpos( $this->subject, '*/', $from ) : false;
		$this->closer = array( $from, $found );

		return $found;
	}

	/**
	 * The position of the first CR or LF at or after a position, the end of a line comment.
	 *
	 * @return int|false
	 */
	private function break_after( int $from ) {
		if ( $from >= $this->break[0] && ( false === $this->break[1] || $from <= $this->break[1] ) && -1 !== $this->break[0] ) {
			return $this->break[1];
		}
		$size        = strlen( $this->subject );
		$length      = $from < $size ? strcspn( $this->subject, "\r\n", $from ) : 0;
		$found       = $from + $length < $size ? $from + $length : false;
		$this->break = array( $from, $found );

		return $found;
	}
}
