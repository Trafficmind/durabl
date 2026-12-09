<?php

namespace Durabl\Plugin\Tools\Expression;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Translates custom-rule expressions between the plugin's local Wireshark-style
 * grammar ({@see ExpressionCompiler}) and the platform's expr-lang grammar
 * (`exprutil.CompileBool` on the Go side).
 *
 * The plugin UI's ConditionBuilder only ever emits and parses the Wireshark
 * form (`http.request.uri contains "x"`), so Wireshark is the canonical form on
 * this side regardless of whether the site is connected. When a rule is written
 * to or read from the panel (connected sites) its expression is translated here
 * so the panel receives valid expr-lang (`uri contains "x"`) and the builder
 * receives back something it can parse.
 *
 * Scope: exactly the shapes the builder round-trips — comparisons
 * `field OP value`, string and set values, `and`/`or`/`not`, and parenthesised
 * groups. The two grammars differ only at the surface (operator spelling, field
 * names, set literals); the structure is identical, so this is a token-stream
 * rewrite, not a full re-parse. Anything it cannot tokenise is returned
 * unchanged — the panel's own validator stays the authority on writes.
 *
 * The local grammar offers no operator expr-lang lacks, and a regular expression
 * is accepted locally only in the RE2 syntax the panel compiles it with
 * ({@see Re2Syntax}, checked by {@see ExpressionValidator}), so every rule saved
 * locally has a remote form — a rule stored with a PCRE-only construct before that
 * check existed is flagged unsupported and cannot be enabled until it is edited. The
 * reverse does not hold: a rule written in the panel may use expr-lang the local
 * engine cannot compile, which is what
 * {@see \Durabl\Plugin\Service\WafLocalMirror} reports as edge-only. The one local
 * field the local engine cannot run, the JA4 fingerprint (`tls.ja4`), is accepted
 * only for a rule written to the zone, so it is edge-only on either side.
 */
class ExpressionTranslator {

	/** Wireshark DSL field → expr-lang field (values mirror the panel's CustomRuleEnv `expr` tags). */
	private const FIELD_TO_REMOTE = array(
		'ip.src'                 => 'ip',
		'ip.geoip.country'       => 'country',
		'http.request.method'    => 'request_method',
		'http.user_agent'        => 'user_agent',
		'http.request.uri'       => 'uri',
		'http.request.uri.path'  => 'uri_path',
		'http.request.uri.query' => 'uri_query_string',
		'http.cookie'            => 'cookie',
		'http.referer'           => 'referer',
		'http.request.version'   => 'http_version',
		'http.x_forwarded_for'   => 'x_forwarded_for',
		'http.request.mime_type' => 'mime_type',
		// The JA4 TLS client fingerprint: read at the edge only, never by the local
		// engine (ExpressionCompiler::EDGE_ONLY_FIELDS).
		'tls.ja4'                => 'ja4',
	);

	/**
	 * Wireshark word operator → expr-lang operator (single ident token; `not in`
	 * is `not` + `in`, `not starts_with` is `not` + `starts_with`). `regex` is
	 * listed before `matches` deliberately: both map
	 * to the same remote value, and array_flip() (used for the read direction)
	 * keeps whichever key comes *last* on a value collision — `matches` must win
	 * so to_local() never turns a panel rule's `matches` into the local `regex`
	 * alias.
	 */
	private const OP_TO_REMOTE = array(
		'eq'          => '==',
		'ne'          => '!=',
		'contains'    => 'contains',
		'starts_with' => 'startsWith',
		'ends_with'   => 'endsWith',
		'regex'       => 'matches',
		'matches'     => 'matches',
		'in'          => 'in',
	);

	/** Expr-lang two-char operator → Wireshark word (read direction). */
	private const OP2_TO_LOCAL = array(
		'==' => 'eq',
		'!=' => 'ne',
		'&&' => 'and',
		'||' => 'or',
	);

	/**
	 * Wireshark → expr-lang (write direction: plugin → panel).
	 */
	public function to_remote( string $expression ): string {
		return $this->translate( $expression, true );
	}

	/**
	 * Expr-lang → Wireshark (read direction: panel → plugin builder).
	 */
	public function to_local( string $expression ): string {
		return $this->translate( $expression, false );
	}

	private function translate( string $expression, bool $to_remote ): string {
		$trimmed = trim( $expression );
		if ( '' === $trimmed ) {
			return $expression;
		}

		$tokens = $this->tokenize( $trimmed );
		if ( null === $tokens ) {
			return $expression;
		}

		$field_map = $to_remote ? self::FIELD_TO_REMOTE : array_flip( self::FIELD_TO_REMOTE );
		$op_map    = $to_remote ? self::OP_TO_REMOTE : array_flip( self::OP_TO_REMOTE );

		$out   = array();
		$count = count( $tokens );
		// expr-lang binds a unary `not` tighter than a comparison, so a bare `not`
		// before an unbracketed comparison wraps that comparison in brackets on the
		// way to the panel; this counts the brackets still to close after its value.
		$open = 0;
		// phpcs:ignore Generic.CodeAnalysis.JumbledIncrementer.Found
		for ( $k = 0; $k < $count; $k++ ) {
			$type = $tokens[ $k ]['type'];
			$val  = $tokens[ $k ]['value'];

			// Set literal: Wireshark `{"a", "b"}` ↔ expr-lang `["a","b"]`.
			// Input tolerates either comma- or space-separated items (see
			// ExpressionCompiler::tokenize()); comma is just skipped like any
			// other punctuation here since only 'string' tokens are collected.
			if ( 'punct' === $type && ( '{' === $val || '[' === $val ) ) {
				$items = array();
				for ( ++$k; $k < $count; $k++ ) {
					if ( 'punct' === $tokens[ $k ]['type'] && in_array( $tokens[ $k ]['value'], array( '}', ']' ), true ) ) {
						break;
					}
					if ( 'string' === $tokens[ $k ]['type'] ) {
						$items[] = $tokens[ $k ]['value'];
					}
				}
				// expr-lang side: no space after the comma — a space
				// corrupts the value on the panel's own parser (doubled
				// quotes once redisplayed).
				$out[] = $to_remote
					? '[' . implode( ',', $items ) . ']'
					: '{' . implode( ', ', $items ) . '}';
				$this->close( $out, $open );
				continue;
			}

			if ( 'string' === $type ) {
				$out[] = $val;
				$this->close( $out, $open );
				continue;
			}

			if ( 'op2' === $type ) {
				$out[] = $to_remote ? $val : ( self::OP2_TO_LOCAL[ $val ] ?? $val );
				continue;
			}

			if ( 'ident' === $type ) {
				$lower = strtolower( $val );
				if ( isset( $field_map[ $val ] ) ) {
					$out[] = $field_map[ $val ];
				} elseif ( isset( $op_map[ $val ] ) ) {
					$out[] = $op_map[ $val ];
				} elseif ( in_array( $lower, array( 'and', 'or', 'not' ), true ) ) {
					$out[] = $lower;
					if ( $to_remote && 'not' === $lower && $this->opens_bare_comparison( $tokens, $k + 1 ) ) {
						$out[] = '(';
						++$open;
					}
				} else {
					$out[] = $val;
				}
				continue;
			}

			// Bare parentheses.
			$out[] = $val;
		}

		return $this->emit( $out );
	}

	/**
	 * Whether the token after a `not` starts a comparison with no bracket of its
	 * own: neither `(`, nor another `not` (which brackets what follows it
	 * itself), nor the second word of a negated operator (`not in`,
	 * `not starts_with`, `not contains`, …).
	 *
	 * @param array<int, array{type: string, value: string}> $tokens
	 */
	private function opens_bare_comparison( array $tokens, int $next ): bool {
		if ( ! isset( $tokens[ $next ] ) ) {
			return false;
		}
		if ( 'punct' === $tokens[ $next ]['type'] ) {
			return false;
		}
		if ( 'ident' !== $tokens[ $next ]['type'] ) {
			return true;
		}
		$word = strtolower( $tokens[ $next ]['value'] );
		return 'not' !== $word && ! isset( self::OP_TO_REMOTE[ $word ] );
	}

	/**
	 * Close the brackets a bare `not` opened, once its comparison's value is out.
	 *
	 * @param array<int, string> $out
	 */
	private function close( array &$out, int &$open ): void {
		for ( ; $open > 0; --$open ) {
			$out[] = ')';
		}
	}

	/**
	 * Split an expression into a flat token stream, preserving string literals
	 * verbatim (so field/operator names inside a value are never rewritten).
	 *
	 * @return array<int, array{type: string, value: string}>|null Null when a
	 *         string literal is unterminated or an unexpected char is hit.
	 */
	private function tokenize( string $input ): ?array {
		$tokens = array();
		$i      = 0;
		$n      = strlen( $input );

		while ( $i < $n ) {
			$c = $input[ $i ];

			if ( ctype_space( $c ) ) {
				++$i;
				continue;
			}

			if ( in_array( $c, array( '(', ')', '{', '}', '[', ']', ',' ), true ) ) {
				$tokens[] = array(
					'type'  => 'punct',
					'value' => $c,
				);
				++$i;
				continue;
			}

			if ( '"' === $c ) {
				$j = $i + 1;
				while ( $j < $n && '"' !== $input[ $j ] ) {
					$j += ( '\\' === $input[ $j ] && $j + 1 < $n ) ? 2 : 1;
				}
				if ( $j >= $n ) {
					return null;
				}
				$tokens[] = array(
					'type'  => 'string',
					'value' => (string) substr( $input, $i, $j - $i + 1 ),
				);
				$i        = $j + 1;
				continue;
			}

			$two = (string) substr( $input, $i, 2 );
			if ( in_array( $two, array( '==', '!=', '&&', '||' ), true ) ) {
				$tokens[] = array(
					'type'  => 'op2',
					'value' => $two,
				);
				$i       += 2;
				continue;
			}

			if ( ctype_alnum( $c ) || '_' === $c || '.' === $c ) {
				$j = $i;
				while ( $j < $n && ( ctype_alnum( $input[ $j ] ) || '_' === $input[ $j ] || '.' === $input[ $j ] ) ) {
					++$j;
				}
				$tokens[] = array(
					'type'  => 'ident',
					'value' => (string) substr( $input, $i, $j - $i ),
				);
				$i        = $j;
				continue;
			}

			return null;
		}

		return $tokens;
	}

	/**
	 * Join mapped tokens back into a string: single spaces between tokens,
	 * except no space after `(` or before `)`.
	 *
	 * @param array<int, string> $out
	 */
	private function emit( array $out ): string {
		$result = '';
		$prev   = null;
		foreach ( $out as $tok ) {
			if ( null !== $prev && '(' !== $prev && ')' !== $tok ) {
				$result .= ' ';
			}
			$result .= $tok;
			$prev    = $tok;
		}
		return $result;
	}
}
