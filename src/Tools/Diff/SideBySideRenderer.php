<?php

namespace Durabl\Plugin\Tools\Diff;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a side-by-side diff as an HTML table.
 *
 * All line content is escaped with esc_html() before insertion; the returned
 * string is safe to echo without further escaping.
 */
class SideBySideRenderer {

	/**
	 * Renders grouped opcodes into a two-column diff table.
	 *
	 * @param string[]                                                           $a      Original lines.
	 * @param string[]                                                           $b      Modified (local) lines.
	 * @param array<int, array<int, array{0:string, 1:int, 2:int, 3:int, 4:int}>> $groups Output of SequenceMatcher::get_grouped_opcodes().
	 * @return string Safe HTML — all user content is esc_html'd.
	 */
	public function render( array $a, array $b, array $groups ): string {
		if ( empty( $groups ) ) {
			return '<p class="tm-diff-identical">' . esc_html__( 'The files are identical', 'durabl' ) . '</p>';
		}

		$html  = '<table class="tm-diff">';
		$html .= '<thead><tr>';
		$html .= '<th colspan="2" width="50%">' . esc_html__( 'The Original Version of the file', 'durabl' ) . '</th>';
		$html .= '<th colspan="2" width="50%">' . esc_html__( 'The Modified Version on your WordPress system', 'durabl' ) . '</th>';
		$html .= '</tr></thead>';

		foreach ( $groups as $g => $group ) {
			if ( $g > 0 ) {
				$html .= '<tbody class="tm-diff-skip">';
				$html .= '<tr><td colspan="4" class="tm-diff-skip-cell"><span>…</span></td></tr>';
				$html .= '</tbody>';
			}

			foreach ( $group as $op ) {
				$tag = $op[0];
				$i1  = $op[1];
				$i2  = $op[2];
				$j1  = $op[3];
				$j2  = $op[4];

				switch ( $tag ) {
					case 'equal':
						$html .= '<tbody class="tm-diff-eq">';
						for ( $i = $i1, $j = $j1; $i < $i2; $i++, $j++ ) {
							$html .= '<tr>';
							$html .= '<th class="tm-diff-num">' . ( $i + 1 ) . '</th>';
							$html .= '<td class="tm-diff-code">' . esc_html( $a[ $i ] ) . '</td>';
							$html .= '<th class="tm-diff-num">' . ( $j + 1 ) . '</th>';
							$html .= '<td class="tm-diff-code">' . esc_html( $b[ $j ] ) . '</td>';
							$html .= '</tr>';
						}
						$html .= '</tbody>';
						break;

					case 'replace':
						$left  = array_slice( $a, $i1, $i2 - $i1 );
						$right = array_slice( $b, $j1, $j2 - $j1 );
						$max   = max( count( $left ), count( $right ) );
						$html .= '<tbody class="tm-diff-chg">';
						for ( $k = 0; $k < $max; $k++ ) {
							$ln    = isset( $left[ $k ] ) ? ( $i1 + $k + 1 ) : '';
							$rn    = isset( $right[ $k ] ) ? ( $j1 + $k + 1 ) : '';
							$lc    = isset( $left[ $k ] ) ? esc_html( $left[ $k ] ) : '';
							$rc    = isset( $right[ $k ] ) ? esc_html( $right[ $k ] ) : '';
							$html .= '<tr>';
							$html .= '<th class="tm-diff-num">' . $ln . '</th>';
							$html .= '<td class="tm-diff-code">' . $lc . '</td>';
							$html .= '<th class="tm-diff-num">' . $rn . '</th>';
							$html .= '<td class="tm-diff-code">' . $rc . '</td>';
							$html .= '</tr>';
						}
						$html .= '</tbody>';
						break;

					case 'delete':
						$html .= '<tbody class="tm-diff-del">';
						for ( $i = $i1; $i < $i2; $i++ ) {
							$html .= '<tr>';
							$html .= '<th class="tm-diff-num">' . ( $i + 1 ) . '</th>';
							$html .= '<td class="tm-diff-code">' . esc_html( $a[ $i ] ) . '</td>';
							$html .= '<th class="tm-diff-num"></th>';
							$html .= '<td class="tm-diff-code"></td>';
							$html .= '</tr>';
						}
						$html .= '</tbody>';
						break;

					case 'insert':
						$html .= '<tbody class="tm-diff-ins">';
						for ( $j = $j1; $j < $j2; $j++ ) {
							$html .= '<tr>';
							$html .= '<th class="tm-diff-num"></th>';
							$html .= '<td class="tm-diff-code"></td>';
							$html .= '<th class="tm-diff-num">' . ( $j + 1 ) . '</th>';
							$html .= '<td class="tm-diff-code">' . esc_html( $b[ $j ] ) . '</td>';
							$html .= '</tr>';
						}
						$html .= '</tbody>';
						break;
				}
			}
		}

		$html .= '</table>';

		return $html;
	}
}
