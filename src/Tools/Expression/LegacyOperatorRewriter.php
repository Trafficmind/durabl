<?php

namespace Durabl\Plugin\Tools\Expression;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\Ip\IpUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the three operators earlier releases accepted and the grammar no longer
 * offers (`ieq`, `icontains`, `cidr`) into ones it does, for the rules stored before
 * they were removed ({@see \Durabl\Plugin\Migration\Migration0022RewriteLegacyExpressionOperators}).
 *
 * Only the comparison using a removed operator is rewritten; every other byte of the
 * expression is kept as written:
 *
 * - `field ieq "v"` → `field eq "v"` when `v` has no letter case to ignore, otherwise
 *   `field matches "(?i)^v$"` with `v` regex-escaped;
 * - `field icontains "v"` → `field contains "v"` or `field matches "(?i)v"`, the same way;
 * - `ip.src cidr "a/n"` → `ip.src eq "a"` for a single address, `ip.src in { … }` with
 *   every address of a range of at most {@see self::MAX_RANGE_ADDRESSES}, each spelled
 *   canonically (`inet_ntop()`, the form the request address is normalised to).
 *
 * `(?i)` folds case by Unicode rules where `ieq`/`icontains` folded ASCII only, so it
 * also matches a few characters that fold to an ASCII letter (U+017F, U+212A) — on a
 * subject the client writes, a match it could already produce by sending the plain
 * letter. Anything else is not rewritten: a larger range has no form the grammar can
 * hold, and an `ieq`/`icontains` the result does not compile for (a cased literal on an
 * IP field, which takes no regex) has none either. The caller decides what happens to
 * such a rule; a rewrite is only returned once {@see ExpressionValidator} accepts it.
 */
class LegacyOperatorRewriter {

	/** The removed operators. */
	public const OPERATORS = array( 'ieq', 'icontains', 'cidr' );

	/**
	 * The largest range a `cidr` comparison is enumerated for: a /25 of IPv4 or a /121
	 * of IPv6. The set also has to fit {@see ExpressionValidator::MAX_LENGTH} with the
	 * rest of the expression — a /24 of IPv4 does not — which the validation of the
	 * result checks.
	 */
	public const MAX_RANGE_ADDRESSES = 128;

	/** The grammar's logical keywords — never a field in front of an operator. */
	private const KEYWORDS = array( 'and', 'or', 'not' );

	/** @var ExpressionValidator */
	private $validator;

	public function __construct( ?ExpressionValidator $validator = null ) {
		$this->validator = $validator ?? new ExpressionValidator();
	}

	/**
	 * Whether the expression compares with a removed operator. False for an expression
	 * that does not tokenise at all — that one was never valid in any release.
	 */
	public function uses_removed_operator( string $expression ): bool {
		$tokens = $this->tokenize( $expression );

		return null !== $tokens && array() !== $this->operator_positions( $tokens );
	}

	/**
	 * The expression with every removed operator rewritten, the expression unchanged
	 * when it uses none, or null when one of them has no equivalent the grammar can
	 * express (or the result would not compile).
	 */
	public function rewrite( string $expression ): ?string {
		$tokens = $this->tokenize( $expression );
		if ( null === $tokens ) {
			return $expression;
		}

		$positions = $this->operator_positions( $tokens );
		if ( array() === $positions ) {
			return $expression;
		}

		// Right to left, so the offsets of the comparisons not yet rewritten hold.
		$rewritten = $expression;
		foreach ( array_reverse( $positions ) as $i ) {
			$operator = $tokens[ $i ];
			$value    = $tokens[ $i + 1 ];
			$leaf     = $this->rewrite_leaf( $operator['value'], $value['value'] );
			if ( null === $leaf ) {
				return null;
			}

			$rewritten = substr( $rewritten, 0, $operator['start'] ) . $leaf . substr( $rewritten, $value['end'] );
		}

		return $this->validator->is_valid( $rewritten ) ? $rewritten : null;
	}

	/**
	 * `OP "value"` in the current grammar for one removed operator, or null.
	 */
	private function rewrite_leaf( string $operator, string $value ): ?string {
		switch ( $operator ) {
			case 'ieq':
				return $this->has_case( $value )
					? 'matches ' . self::literal( '(?i)^' . self::regex_quote( $value ) . '$' )
					: 'eq ' . self::literal( $value );

			case 'icontains':
				// Refused by every release: an empty needle matches everything.
				if ( '' === $value ) {
					return null;
				}
				return $this->has_case( $value )
					? 'matches ' . self::literal( '(?i)' . self::regex_quote( $value ) )
					: 'contains ' . self::literal( $value );

			case 'cidr':
				$addresses = $this->range_addresses( $value );
				if ( null === $addresses ) {
					return null;
				}
				if ( 1 === count( $addresses ) ) {
					return 'eq ' . self::literal( $addresses[0] );
				}
				return 'in {' . implode( ', ', array_map( array( self::class, 'literal' ), $addresses ) ) . '}';
		}

		return null;
	}

	/**
	 * Every address of a CIDR range, in order, or null when it is not a range the
	 * removed `cidr` accepted or holds more than {@see self::MAX_RANGE_ADDRESSES}.
	 *
	 * @return string[]|null
	 */
	private function range_addresses( string $range ): ?array {
		if ( ! Str::contains( $range, '/' ) || ! IpUtil::is_valid_range( $range ) ) {
			return null;
		}

		list( $subnet, $bits ) = explode( '/', $range, 2 );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- validated above; the falsy return is the signal.
		$packed = @inet_pton( $subnet );
		if ( false === $packed ) {
			return null;
		}

		$host_bits = strlen( $packed ) * 8 - (int) $bits;
		if ( ( 1 << min( $host_bits, 31 ) ) > self::MAX_RANGE_ADDRESSES ) {
			return null;
		}

		// At most eight host bits: only the last byte varies.
		$last      = strlen( $packed ) - 1;
		$network   = ord( $packed[ $last ] ) & ( 0xFF << $host_bits ) & 0xFF;
		$addresses = array();
		for ( $host = 0; $host < ( 1 << $host_bits ); $host++ ) {
			$address     = substr( $packed, 0, $last ) . chr( $network | $host );
			$addresses[] = (string) inet_ntop( $address );
		}

		return $addresses;
	}

	/**
	 * Whether ignoring letter case changes what `$value` matches. The removed
	 * operators folded ASCII only (`strcasecmp()`, `stripos()`), so a value without an
	 * ASCII letter compares exactly the same with case.
	 */
	private function has_case( string $value ): bool {
		return 1 === preg_match( '/[A-Za-z]/', $value );
	}

	/**
	 * Escape a literal for a regular expression read by both PCRE and RE2 (the edge).
	 */
	private static function regex_quote( string $value ): string {
		return (string) preg_replace( '/[\\\\.+*?()\[\]{}|^$]/', '\\\\$0', $value );
	}

	/**
	 * A string literal of the expression grammar holding `$value`. The tokenizer reads
	 * `\X` as `X` for any other `X`, so the backslash itself has to be doubled.
	 */
	private static function literal( string $value ): string {
		return '"' . strtr(
			$value,
			array(
				'\\' => '\\\\',
				'"'  => '\\"',
				"\n" => '\\n',
				"\r" => '\\r',
				"\t" => '\\t',
			)
		) . '"';
	}

	/**
	 * Indexes of the tokens that are a removed operator in operator position: after a
	 * field (an identifier that is not a keyword, or the `]` closing a keyed field) and
	 * before a string value.
	 *
	 * @param array<int, array{type: string, value: string, start: int, end: int}> $tokens
	 * @return int[]
	 */
	private function operator_positions( array $tokens ): array {
		$positions = array();
		$count     = count( $tokens );
		for ( $i = 1; $i < $count - 1; $i++ ) {
			$token = $tokens[ $i ];
			// Matched exactly, as the compiler matched them.
			if ( 'IDENT' !== $token['type'] || ! in_array( $token['value'], self::OPERATORS, true ) ) {
				continue;
			}

			$previous = $tokens[ $i - 1 ];
			$is_field = ( 'IDENT' === $previous['type'] && ! in_array( $previous['value'], self::KEYWORDS, true ) )
				|| ']' === $previous['type'];
			if ( $is_field && 'STRING' === $tokens[ $i + 1 ]['type'] ) {
				$positions[] = $i;
			}
		}

		return $positions;
	}

	/**
	 * The token stream of {@see ExpressionCompiler}, with each token's byte span in the
	 * expression and string values decoded. Null when the expression does not tokenise.
	 *
	 * @return array<int, array{type: string, value: string, start: int, end: int}>|null
	 */
	private function tokenize( string $input ): ?array {
		$tokens = array();
		$i      = 0;
		$n      = strlen( $input );
		while ( $i < $n ) {
			$c = $input[ $i ];
			if ( ctype_space( $c ) || ',' === $c ) {
				++$i;
				continue;
			}
			if ( in_array( $c, array( '(', ')', '{', '}', '[', ']' ), true ) ) {
				$tokens[] = array(
					'type'  => $c,
					'value' => $c,
					'start' => $i,
					'end'   => $i + 1,
				);
				++$i;
				continue;
			}
			if ( '"' === $c ) {
				$j     = $i + 1;
				$value = '';
				while ( $j < $n && '"' !== $input[ $j ] ) {
					if ( '\\' === $input[ $j ] && $j + 1 < $n ) {
						$escapes = array(
							'n'  => "\n",
							't'  => "\t",
							'r'  => "\r",
							'"'  => '"',
							'\\' => '\\',
						);
						$value  .= $escapes[ $input[ $j + 1 ] ] ?? $input[ $j + 1 ];
						$j      += 2;
					} else {
						$value .= $input[ $j ];
						++$j;
					}
				}
				if ( $j >= $n ) {
					return null;
				}
				$tokens[] = array(
					'type'  => 'STRING',
					'value' => $value,
					'start' => $i,
					'end'   => $j + 1,
				);
				$i        = $j + 1;
				continue;
			}
			if ( ctype_alpha( $c ) || '_' === $c ) {
				$j = $i;
				while ( $j < $n && ( ctype_alnum( $input[ $j ] ) || '_' === $input[ $j ] || '.' === $input[ $j ] ) ) {
					++$j;
				}
				$tokens[] = array(
					'type'  => 'IDENT',
					'value' => (string) substr( $input, $i, $j - $i ),
					'start' => $i,
					'end'   => $j,
				);
				$i        = $j;
				continue;
			}

			return null;
		}

		return $tokens;
	}
}
