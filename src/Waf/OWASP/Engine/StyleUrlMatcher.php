<?php
namespace Durabl\Plugin\Waf\OWASP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * The answer of rule 941140's expression, `(?i)[a-z]+=(?:[^:=]+:[^;]+;)*?[^:=]+:url\(javascript`
 * (a `javascript:` URL in a style attribute), in time linear in the value.
 *
 * The model it implements. A match starts at the first letter of a run of letters that an `=`
 * follows; after the `=` it reads declarations, each decided by its bytes alone: a name up to the
 * first `:` or `=` (at least one byte, and it must end at a `:`), then a value up to the first `;`
 * (at least one byte). Before each declaration it tries the end of the match instead: a name up to
 * the first `:` or `=`, which must be a `:` followed by `url(javascript` in any case. So the walk
 * from a boundary (the byte after the `=`, or after a declaration's `;`) is fixed, and two walks
 * that reach the same boundary go on alike. The expression walks again from every start, and the
 * starts of one stretch without a `;` all read its declarations to the same `;`: quadratic on
 * ordinary markup (0.68 s for one call on 2 MiB of block editor HTML with JIT, four times as much
 * at twice the size) and on `a=b:c` repeated. This reads the boundaries of all walks once, in
 * increasing order, keeping for each the earliest start that reached it, and answers the earliest
 * start whose walk ends in a match, from its first letter to the end of `url(javascript`, which is
 * the match the expression finds.
 *
 * The generator pins the expression this implements (`tools/crs-convert/matcher-links.php`);
 * `OwaspStyleUrlMatcherTest` compares the two on random values, the match text included.
 */
final class StyleUrlMatcher {

	/** What follows the colon at the end of a match, compared without regard to case. */
	private const URL = 'url(javascript';

	/**
	 * The text of the leftmost match, null when the value holds none, or false when a PCRE call
	 * failed (an engine error, which the rule scores; the expression is not read instead).
	 *
	 * @return string|null|false
	 */
	public static function match( string $value ) {
		// Every match ends with the URL: a value without it has none.
		if ( false === stripos( $value, self::URL ) ) {
			return null;
		}
		$length = strlen( $value );
		// Boundaries the walks reached and have not left, in increasing order (a walk's next boundary is
		// never before the previous one's): boundary => the earliest start (a letter run's offset)
		// that reached it, and the boundaries in order.
		$queue = array();
		/** @var \SplQueue<int> $keys */
		$keys = new \SplQueue();
		// The next start: the boundary after a letter run's `=`, and the run's offset.
		$start  = 0;
		$equals = self::next_start( $value, 0, $start );
		// The first `:` or `=` at or after a position, and the first `;`: both are asked about in
		// increasing order, so one answer covers every position up to it.
		$name_from = -1;
		$name_end  = -1;
		$semi_from = -1;
		$semi_at   = -1;
		$best      = null;
		$best_at   = 0;

		while ( true ) {
			$queued = $keys->isEmpty() ? null : $keys->bottom();
			if ( null === $equals && null === $queued ) {
				break;
			}
			if ( null !== $equals && ( null === $queued || $equals + 1 <= $queued ) ) {
				$boundary = $equals + 1;
				$origin   = $start;
				if ( $boundary === $queued ) {
					$origin = $queue[ $queued ] < $origin ? $queue[ $queued ] : $origin;
					unset( $queue[ $queued ] );
					$keys->dequeue();
				}
				$equals = self::next_start( $value, $boundary, $start );
			} else {
				$boundary = $queued;
				$origin   = $queue[ $boundary ];
				unset( $queue[ $boundary ] );
				$keys->dequeue();
			}

			if ( null !== $best && $origin >= $best ) {
				continue;
			}

			if ( $boundary < $name_from || $boundary > $name_end ) {
				$name_from = $boundary;
				$found     = preg_match( '/[:=]/', $value, $stop, PREG_OFFSET_CAPTURE, $boundary );
				if ( false === $found ) {
					return false;
				}
				$name_end = 1 === $found ? $stop[0][1] : $length;
			}
			$colon = $name_end;
			if ( $colon === $boundary || $colon >= $length || ':' !== $value[ $colon ] ) {
				continue;
			}
			if ( self::URL === strtolower( (string) substr( $value, $colon + 1, strlen( self::URL ) ) ) ) {
				$best    = $origin;
				$best_at = $colon;
				continue;
			}
			if ( $colon + 1 >= $length || ';' === $value[ $colon + 1 ] ) {
				continue;
			}
			if ( $colon + 1 < $semi_from || $colon + 1 > $semi_at ) {
				$semi_from = $colon + 1;
				$found     = strpos( $value, ';', $colon + 1 );
				$semi_at   = false === $found ? $length : $found;
			}
			if ( $semi_at >= $length ) {
				continue;
			}
			$next = $semi_at + 1;
			if ( isset( $queue[ $next ] ) ) {
				$queue[ $next ] = $origin < $queue[ $next ] ? $origin : $queue[ $next ];
			} else {
				$queue[ $next ] = $origin;
				$keys->enqueue( $next );
			}
		}

		// The match runs from the start's first letter through the colon and the URL.
		return null === $best ? null : (string) substr( (string) substr( $value, 0, $best_at ), $best ) . (string) substr( $value, $best_at, 1 + strlen( self::URL ) );
	}

	/**
	 * The offset of the next `=` at or after a position that a letter precedes, with the offset of
	 * that run of letters; null when there is none.
	 *
	 * @param int $start Out: the first letter of the run.
	 */
	private static function next_start( string $value, int $from, int &$start ): ?int {
		for ( $equals = strpos( $value, '=', $from ); false !== $equals; $equals = strpos( $value, '=', $equals + 1 ) ) {
			$first = $equals;
			while ( $first > 0 && self::letter( $value[ $first - 1 ] ) ) {
				--$first;
			}
			if ( $first < $equals ) {
				$start = $first;
				return $equals;
			}
		}

		return null;
	}

	/** Whether a byte is an ASCII letter (`[a-z]` with the expression's `(?i)`). */
	private static function letter( string $byte ): bool {
		$lower = $byte | ' ';

		return $lower >= 'a' && $lower <= 'z';
	}
}
