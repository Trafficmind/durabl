<?php

namespace Durabl\Plugin\Tools\Diff;

defined( 'ABSPATH' ) || exit;

/**
 * Computes a minimal edit sequence between two line arrays.
 *
 * Port of Python's difflib.SequenceMatcher using the recursive longest-match
 * algorithm (Ratcliff/Obershelp).  Lines appearing in more than 1 % of the
 * target sequence are treated as junk and excluded from anchor matching —
 * this prevents blank lines and common punctuation from dominating the LCS.
 */
class SequenceMatcher {

	/** @var list<string> */
	private $a;
	/** @var list<string> */
	private $b;

	/**
	 * Line content → positions in $b (junk excluded). A line holding a decimal integer
	 * is an int key, as PHP stores it; the lookup by line converts the same way.
	 *
	 * @var array<array-key, list<int>>
	 */
	private $b2j;

	/**
	 * Prepares the match index over the two line arrays.
	 *
	 * @param list<string> $a Original lines.
	 * @param list<string> $b Modified lines.
	 */
	public function __construct( array $a, array $b ) {
		$this->a = $a;
		$this->b = $b;
		$this->build_b2j();
	}

	private function build_b2j(): void {
		$this->b2j = array();
		foreach ( $this->b as $i => $line ) {
			$this->b2j[ $line ][] = $i;
		}
		$threshold = max( 100, (int) ( count( $this->b ) * 0.01 ) );
		foreach ( array_keys( $this->b2j ) as $line ) {
			if ( count( $this->b2j[ $line ] ) > $threshold ) {
				unset( $this->b2j[ $line ] );
			}
		}
	}

	/**
	 * Returns the longest matching block in a[alo:ahi] vs b[blo:bhi].
	 *
	 * @return int[] [i, j, k] where a[i:i+k] == b[j:j+k]; k=0 means no match.
	 */
	public function find_longest_match( int $alo, int $ahi, int $blo, int $bhi ): array {
		$best_i = $alo;
		$best_j = $blo;
		$best_k = 0;
		$j2len  = array();

		for ( $i = $alo; $i < $ahi; $i++ ) {
			$new_j2len = array();
			$indices   = $this->b2j[ $this->a[ $i ] ] ?? array();
			foreach ( $indices as $j ) {
				if ( $j < $blo ) {
					continue;
				}
				if ( $j >= $bhi ) {
					break;
				}
				$k               = ( $j2len[ $j - 1 ] ?? 0 ) + 1;
				$new_j2len[ $j ] = $k;
				if ( $k > $best_k ) {
					$best_i = $i - $k + 1;
					$best_j = $j - $k + 1;
					$best_k = $k;
				}
			}
			$j2len = $new_j2len;
		}

		return array( $best_i, $best_j, $best_k );
	}

	/**
	 * Returns all matching blocks sorted by position in a, plus a sentinel [la, lb, 0].
	 *
	 * @return int[][]
	 */
	private function get_matching_blocks(): array {
		$queue    = array( array( 0, count( $this->a ), 0, count( $this->b ) ) );
		$matching = array();

		while ( ! empty( $queue ) ) {
			$segment = array_pop( $queue );
			$alo     = $segment[0];
			$ahi     = $segment[1];
			$blo     = $segment[2];
			$bhi     = $segment[3];

			$block = $this->find_longest_match( $alo, $ahi, $blo, $bhi );
			$i     = $block[0];
			$j     = $block[1];
			$k     = $block[2];

			if ( 0 === $k ) {
				continue;
			}
			$matching[] = array( $i, $j, $k );
			if ( $alo < $i && $blo < $j ) {
				$queue[] = array( $alo, $i, $blo, $j );
			}
			if ( $i + $k < $ahi && $j + $k < $bhi ) {
				$queue[] = array( $i + $k, $ahi, $j + $k, $bhi );
			}
		}

		usort(
			$matching,
			static function ( $x, $y ) {
				return $x[0] <=> $y[0];
			}
		);

		// Merge contiguous adjacent blocks.
		$result = array();
		$i1     = 0;
		$j1     = 0;
		$k1     = 0;
		foreach ( $matching as $block ) {
			$i2 = $block[0];
			$j2 = $block[1];
			$k2 = $block[2];
			if ( $i1 + $k1 === $i2 && $j1 + $k1 === $j2 ) {
				$k1 += $k2;
			} else {
				if ( $k1 > 0 ) {
					$result[] = array( $i1, $j1, $k1 );
				}
				$i1 = $i2;
				$j1 = $j2;
				$k1 = $k2;
			}
		}
		if ( $k1 > 0 ) {
			$result[] = array( $i1, $j1, $k1 );
		}
		$result[] = array( count( $this->a ), count( $this->b ), 0 ); // sentinel

		return $result;
	}

	/**
	 * Returns opcodes describing how to turn a into b.
	 * Each entry is [tag, i1, i2, j1, j2] where tag ∈ {equal, replace, delete, insert}.
	 *
	 * @return array<int, array{0:string, 1:int, 2:int, 3:int, 4:int}>
	 */
	public function get_opcodes(): array {
		$opcodes = array();
		$i       = 0;
		$j       = 0;

		foreach ( $this->get_matching_blocks() as $block ) {
			$ai   = $block[0];
			$bj   = $block[1];
			$size = $block[2];
			$tag  = '';

			if ( $i < $ai && $j < $bj ) {
				$tag = 'replace';
			} elseif ( $i < $ai ) {
				$tag = 'delete';
			} elseif ( $j < $bj ) {
				$tag = 'insert';
			}

			if ( '' !== $tag ) {
				$opcodes[] = array( $tag, $i, $ai, $j, $bj );
			}
			$i = $ai + $size;
			$j = $bj + $size;
			if ( $size > 0 ) {
				$opcodes[] = array( 'equal', $ai, $i, $bj, $j );
			}
		}

		return $opcodes;
	}

	/**
	 * Groups opcodes into change blocks, each surrounded by at most $n context lines.
	 * Large equal sections are collapsed.
	 *
	 * @return array<int, array<int, array{0:string, 1:int, 2:int, 3:int, 4:int}>>
	 */
	public function get_grouped_opcodes( int $n = 3 ): array {
		$codes = $this->get_opcodes();
		if ( empty( $codes ) ) {
			return array();
		}

		// Trim leading equal block.
		if ( 'equal' === $codes[0][0] ) {
			$op       = $codes[0];
			$codes[0] = array( $op[0], max( $op[1], $op[2] - $n ), $op[2], max( $op[3], $op[4] - $n ), $op[4] );
		}

		// Trim trailing equal block.
		$last = count( $codes ) - 1;
		if ( 'equal' === $codes[ $last ][0] ) {
			$op             = $codes[ $last ];
			$codes[ $last ] = array( $op[0], $op[1], min( $op[2], $op[1] + $n ), $op[3], min( $op[4], $op[3] + $n ) );
		}

		$groups = array();
		$group  = array();

		foreach ( $codes as $op ) {
			$tag = $op[0];
			$i1  = $op[1];
			$i2  = $op[2];
			$j1  = $op[3];
			$j2  = $op[4];

			if ( 'equal' === $tag && ( $i2 - $i1 ) > 2 * $n ) {
				// Close current group with leading context, open new group with trailing context.
				$group[]  = array( $tag, $i1, min( $i2, $i1 + $n ), $j1, min( $j2, $j1 + $n ) );
				$groups[] = $group;
				$group    = array();
				$i1       = max( $i1, $i2 - $n );
				$j1       = max( $j1, $j2 - $n );
			}

			$group[] = array( $tag, $i1, $i2, $j1, $j2 );
		}

		// Only emit the last group when it contains at least one non-equal opcode.
		$has_change = false;
		foreach ( $group as $op ) {
			if ( 'equal' !== $op[0] ) {
				$has_change = true;
				break;
			}
		}
		if ( $has_change ) {
			$groups[] = $group;
		}

		return $groups;
	}
}
