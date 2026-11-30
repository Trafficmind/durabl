<?php
namespace Durabl\Plugin\Waf\OWASP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * The answer of rule 942521's expression over the whole value, in time linear in the value:
 *
 *     (?i)^(?:[^']*?(?:'[^']*?'[^']*?)*?'|[^"]*?(?:"[^"]*?"[^"]*?)*?"|[^`]*?(?:`[^`]*?`[^`]*?)*?`)[\s\x0b]*([0-9A-Z_a-z]+)\b
 *
 * with the `m` and `s` flags (an odd number of quotes of one kind from a line start, then a word:
 * `a'or'a`, where the chained link tests whether the word is `and` or `or`).
 *
 * The model it implements. A match starts at a line start (the start of the value, or the byte
 * after a line feed). For each quote kind in the expression's order (single, double, backtick), the
 * branch ends at the first quote of that kind after the line start that has an odd number of its
 * kind before it, counted from the line start, and that optional whitespace and a word byte follow;
 * the match then runs over the whitespace to the end of the word, which is group 1. The first kind
 * that has such a quote is the answer for that line start, and the first line start that has an
 * answer is the match.
 *
 * Counted from the start of the value instead, the quotes a line start needs are those whose index
 * among the quotes of their kind has the parity of the first such quote after it. So for each kind
 * and parity the matcher keeps the first quote, at or after the line start being read, that a word
 * follows; as line starts only move forward, it searches again only past the quote it last found,
 * and each quote is read a bounded number of times. The expression's own search read the quotes
 * again from every line start (quadratic, which is why the link was read in windows, blind to an
 * injection past the first window of a line: `a'or'a` after 16 KiB of text).
 *
 * The expression's line start is a line feed: `self::applies()` checks that the PCRE in use agrees.
 * Where it does not, the engine reads the expression itself in windows, as before this matcher, with
 * that blind spot (`RuleEvaluator::MATCHER_FALLBACK_WINDOWED`). A failed PCRE call of the matcher is
 * the link's engine error and scores the rule; the expression is not read instead.
 * `OwaspQuoteParityMatcherTest` compares the two on random values, the match text and group included.
 */
final class QuoteParityMatcher {

	/** The quote kinds, in the order the expression's branches try them. */
	private const KINDS = array( "'", '"', '`' );

	/** The bytes of `[\s\x0b]`. */
	private const SPACE = " \t\n\x0b\x0c\r";

	/** The bytes of `[0-9A-Z_a-z]`. */
	private const WORD = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz';

	/**
	 * Whether the PCRE in use starts a line after a line feed only, once known.
	 *
	 * @var bool|null
	 */
	private static $applies;

	/**
	 * Whether the PCRE in use starts a line after a line feed only, as this matcher does (the
	 * default PCRE builds PHP ships and links against).
	 */
	public static function applies(): bool {
		if ( null === self::$applies ) {
			self::$applies = 1 === preg_match( '/^b/m', "a\nb" ) && 0 === preg_match( '/^b/m', "a\rb" );
		}

		return self::$applies;
	}

	/**
	 * The leftmost match: the matched text and group 1, null when the value holds none, or false
	 * when a PCRE call failed (an engine error, which the rule scores).
	 *
	 * @return array{0: string, 1: string}|null|false
	 */
	public static function match( string $value ) {
		$length = strlen( $value );
		// Per kind: how many quotes of it lie before the line start being read, where that count was
		// taken, and per parity the first quote at or after the line start that a word follows (its
		// offset, the value's length when there is none, or -1 when it is not known yet).
		$counted = array( 0, 0, 0 );
		$at      = 0;
		$found   = array_fill( 0, count( self::KINDS ), array( -1, -1 ) );
		$line    = 0;

		// The kinds that can still answer: a kind with no quote of either parity that a word follows,
		// from some line start on, answers no later line start.
		$alive = self::KINDS;

		while ( $line <= $length ) {
			if ( $line > $at ) {
				foreach ( $alive as $kind => $quote ) {
					$counted[ $kind ] += substr_count( $value, $quote, $at, $line - $at );
				}
				$at = $line;
			}

			foreach ( $alive as $kind => $quote ) {
				$parity = $counted[ $kind ] & 1;
				if ( $found[ $kind ][ $parity ] < $line ) {
					$next = self::next_quotes( $value, $quote, $line, $counted[ $kind ], $parity );
					if ( null === $next ) {
						return false;
					}
					$found[ $kind ] = self::merge( $found[ $kind ], $next, $line );
				}
				$quote_at = $found[ $kind ][ $parity ];
				if ( $quote_at < $length ) {
					$word  = $quote_at + 1 + strspn( $value, self::SPACE, $quote_at + 1 );
					$group = (string) substr( $value, $word, strspn( $value, self::WORD, $word ) );

					return array( (string) substr( $value, $line, $word + strlen( $group ) - $line ), $group );
				}
				if ( $found[ $kind ][ 1 - $parity ] >= $length ) {
					unset( $alive[ $kind ] );
				}
			}
			if ( array() === $alive ) {
				return null;
			}

			// Every later line start before the next quote of any kind sees the same quotes.
			$next = strcspn( $value, '\'"`', $line ) + $line;
			if ( $next >= $length ) {
				return null;
			}
			$feed = strpos( $value, "\n", $next > $line ? $next - 1 : $line );
			if ( false === $feed ) {
				return null;
			}
			$line = $feed + 1;
		}

		return null;
	}

	/**
	 * The answers of a new search over those already known: what the search could not tell (-1)
	 * keeps an answer that still holds, a quote at or after the line start or none until the end,
	 * which no later line start changes.
	 *
	 * @param array{0: int, 1: int} $known
	 * @param array{0: int, 1: int} $searched
	 * @return array{0: int, 1: int}
	 */
	private static function merge( array $known, array $searched, int $line ): array {
		return array(
			-1 === $searched[0] && $known[0] >= $line ? $known[0] : $searched[0],
			-1 === $searched[1] && $known[1] >= $line ? $known[1] : $searched[1],
		);
	}

	/**
	 * Per parity, the offset of the first quote of a kind at or after `$from` whose index among the
	 * quotes of its kind has that parity and that optional whitespace and a word byte follow: the
	 * value's length when there is none, -1 when the search stopped before it could tell (it stops
	 * at the parity asked for). Null when a PCRE call failed.
	 *
	 * @param int $index  The index of the first quote of the kind at or after `$from`.
	 * @param int $parity The parity asked for, 0 or 1.
	 * @return array{0: int, 1: int}|null
	 */
	private static function next_quotes( string $value, string $quote, int $from, int $index, int $parity ): ?array {
		$length  = strlen( $value );
		$first   = array( -1, -1 );
		$pattern = '/' . $quote . '(?=[\s\x0b]*+[0-9A-Z_a-z])/';
		$found   = preg_match( $pattern, $value, $match, PREG_OFFSET_CAPTURE, $from );
		while ( 1 === $found ) {
			$position = (int) $match[0][1];
			if ( $position > $from ) {
				$index += substr_count( $value, $quote, $from, $position - $from );
			}
			if ( -1 === $first[ $index & 1 ] ) {
				$first[ $index & 1 ] = $position;
			}
			if ( -1 !== ( 0 === $parity ? $first[0] : $first[1] ) ) {
				return $first;
			}
			++$index;
			$from  = $position + 1;
			$found = preg_match( $pattern, $value, $match, PREG_OFFSET_CAPTURE, $from );
		}
		if ( false === $found ) {
			return null;
		}

		return array( -1 === $first[0] ? $length : $first[0], -1 === $first[1] ? $length : $first[1] );
	}
}
