<?php

namespace Durabl\Plugin\Tools\Expression;

use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Tools\Ip\IpUtil;
use Durabl\Plugin\Tools\PcreError;

defined( 'ABSPATH' ) || exit;

/**
 * Compiles Wireshark-style filter expressions into callable matchers.
 *
 * Usage:
 *   $compiler = new ExpressionCompiler();
 *   $matcher  = $compiler->compile( 'ip.src eq "1.2.3.4" and http.request.method eq "POST"' );
 *   if ( null !== $matcher ) { $verdict = $matcher( $context ); }
 *
 * **A matcher is tri-state: `true` | `false` | `null`.** `null` means the regex
 * engine could not decide — `preg_match()` returned `false` — not that the
 * expression did not match. Only the `regex`/`matches` leaf can produce it; every
 * other operator is a pure PHP comparison that always decides. `not`/`and`/`or`
 * propagate it by three-valued (Kleene) logic, so a branch that is determined
 * without the failing leaf still decides: `and(null,false)` is `false`,
 * `or(null,true)` is `true`.
 *
 * Callers **must** resolve a `null` themselves, by the security direction of the
 * action the rule carries — an undecided expression must never land on the
 * permissive side. See Waf\ExpressionVerdict and TM-2569: collapsing `null` into
 * `false` is a fail-open, and collapsing it into `true` fails open in turn for
 * the permissive `allow` action and under negation.
 *
 * Grammar (precedence: not > and > or; left-associative):
 *   or_expr    := and_expr ( 'or' and_expr )*
 *   and_expr   := not_expr ( 'and' not_expr )*
 *   not_expr   := 'not' not_expr | atom
 *   atom       := '(' or_expr ')' | comparison
 *   comparison := field OP value
 *   field      := IDENT ( '[' STRING ']' )?
 *   value      := STRING | '{' ( STRING ','? )* '}'
 *   OP         := eq | ne | contains | starts_with | not starts_with | ends_with
 *               | matches | regex | in | not in
 *
 * `not starts_with` is accepted only on a field only the edge can read.
 *
 * A field only the Trafficmind edge can read ({@see self::EDGE_ONLY_FIELDS})
 * parses, but {@see self::compile()} never returns a matcher for an expression that
 * names one; {@see self::accepts_for_edge()} checks such an expression for the zone.
 */
class ExpressionCompiler {

	private const DEFAULT_FIELD_ALIASES = array(
		'ip.src'                 => 'ip',
		'ip.geoip.country'       => 'country',
		'http.request.method'    => 'method',
		'http.user_agent'        => 'user_agent',
		'http.request.uri'       => 'uri',
		'http.request.uri.path'  => 'uri_path',
		'http.request.uri.query' => 'uri_query_string',
		'http.cookie'            => 'cookie',
		'http.referer'           => 'referer',
		'http.request.version'   => 'http_version',
		'http.x_forwarded_for'   => 'x_forwarded_for',
		'http.request.mime_type' => 'mime_type',
	);

	/**
	 * Fields only the Trafficmind edge can read, each with the operators the panel
	 * offers for it. PHP never sees the TLS handshake, so the JA4 fingerprint of a
	 * request is unknown here: a matcher would read an empty string, so `ne`,
	 * `not in` or `not` would match every visitor and an `allow` would exempt them.
	 * The panel offers its negated word operators, `not starts_with` among them,
	 * on every text field; this server accepts `not starts_with` on these fields
	 * only.
	 */
	private const EDGE_ONLY_FIELDS = array(
		'tls.ja4' => array( 'eq', 'ne', 'starts_with', 'not starts_with', 'in', 'not in' ),
	);

	/**
	 * The edge-only fields the expression parsed last names, read through
	 * {@see self::edge_only_fields()}. Reset by every parse.
	 *
	 * @var string[]
	 */
	private $edge_only_fields = array();

	/**
	 * PCRE error code behind the most recent undecided match, for diagnostics.
	 *
	 * Request-scoped and only meaningful immediately after a matcher returned
	 * null — `preg_last_error()` cannot be read by the caller instead, because a
	 * later leaf in the same expression tree resets it. Read through
	 * {@see self::last_engine_error()}; never a control-flow input.
	 *
	 * @var int|null
	 */
	private static $last_engine_error;

	/**
	 * Whether the expression being compiled belongs to a permissive rule.
	 *
	 * Set by every parse ({@see self::compile()} and
	 * {@see self::accepts_for_edge()}) and read while the leaf closures are built,
	 * never after — compilation is synchronous, so a compiler reused across rules
	 * (both firewalls keep one) cannot carry one rule's answer into another.
	 *
	 * @var bool
	 */
	private $permissive = false;

	/**
	 * The `regex`/`matches` patterns of the expression parsed last, as written —
	 * read through {@see self::regex_patterns()}. Reset by every parse
	 * ({@see self::compile()} and {@see self::accepts_for_edge()}).
	 *
	 * @var string[]
	 */
	private $regex_patterns = array();

	/**
	 * DSL field name → request-context key.
	 *
	 * @var array<string,string>
	 */
	private $field_aliases;

	/**
	 * Build a compiler with an optional custom field-alias map.
	 *
	 * @param array<string,string>|null $field_aliases Custom alias map (DSL name → context key).
	 */
	public function __construct( ?array $field_aliases = null ) {
		$this->field_aliases = $field_aliases ?? self::DEFAULT_FIELD_ALIASES;
	}

	/**
	 * Compile an expression string into a `fn(array $ctx): ?bool` matcher.
	 *
	 * Returns null on any parse or validation error — a *compile-time* failure,
	 * distinct from the matcher's own `null`, which is a *runtime* engine failure.
	 *
	 * `$permissive` says what matching this expression would *do*: true for a rule
	 * whose match relaxes the security decision (a custom `allow`). It only
	 * governs the BAD_UTF8 fallback in the `regex`/`matches` leaf — see there.
	 *
	 * An expression that names a field only the edge can read is null as well,
	 * however well formed: this server cannot evaluate it.
	 *
	 * @return (callable(array<string, mixed>): ?bool)|null
	 */
	public function compile( string $expression, bool $permissive = false ): ?callable {
		$matcher = $this->parse( $expression, $permissive );

		return array() === $this->edge_only_fields ? $matcher : null;
	}

	/**
	 * Whether the expression is valid for the Trafficmind edge: what
	 * {@see self::compile()} accepts, plus a field only the edge can read
	 * ({@see self::EDGE_ONLY_FIELDS}) with an operator the panel offers for it.
	 * It never returns a matcher, so a rule that passes only here never runs on
	 * this server.
	 */
	public function accepts_for_edge( string $expression ): bool {
		return null !== $this->parse( $expression, false );
	}

	/**
	 * The fields only the edge can read that the expression parsed last names,
	 * in order. Empty for every expression {@see self::compile()} runs.
	 *
	 * @return string[]
	 */
	public function edge_only_fields(): array {
		return $this->edge_only_fields;
	}

	/**
	 * The matcher of a whole expression, edge-only leaves included, or null on a
	 * parse or validation error.
	 *
	 * @return (callable(array<string, mixed>): ?bool)|null
	 */
	private function parse( string $expression, bool $permissive ): ?callable {
		$this->permissive       = $permissive;
		$this->regex_patterns   = array();
		$this->edge_only_fields = array();

		try {
			$tokens  = $this->tokenize( $expression );
			$pos     = 0;
			$matcher = $this->parse_or( $tokens, $pos );
			if ( 'EOF' !== ( $tokens[ $pos ]['type'] ?? 'EOF' ) ) {
				return null;
			}
			return $matcher;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Split an expression string into a flat token stream.
	 *
	 * @return array<int,array{type:string,value:string}>
	 */
	private function tokenize( string $input ): array {
		$tokens = array();
		$i      = 0;
		$n      = strlen( $input );
		while ( $i < $n ) {
			$c = $input[ $i ];
			// ',' is treated as insignificant, same as whitespace, so a set
			// literal can be written either space- or comma-separated
			// (`{"a" "b"}` or `{"a", "b"}`) — both compile to the same set.
			if ( ctype_space( $c ) || ',' === $c ) {
				++$i;
				continue;
			}
			if ( in_array( $c, array( '(', ')', '{', '}', '[', ']' ), true ) ) {
				$tokens[] = array(
					'type'  => $c,
					'value' => $c,
				);
				++$i;
				continue;
			}
			if ( '"' === $c ) {
				$j     = $i + 1;
				$value = '';
				while ( $j < $n && '"' !== $input[ $j ] ) {
					if ( '\\' === $input[ $j ] && $j + 1 < $n ) {
						$next    = $input[ $j + 1 ];
						$escapes = array(
							'n'  => "\n",
							't'  => "\t",
							'r'  => "\r",
							'"'  => '"',
							'\\' => '\\',
						);
						$value  .= $escapes[ $next ] ?? $next;
						$j      += 2;
					} else {
						$value .= $input[ $j ];
						++$j;
					}
				}
				if ( $j >= $n ) {
					throw new \RuntimeException( 'Unterminated string literal.' );
				}
				$tokens[] = array(
					'type'  => 'STRING',
					'value' => $value,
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
				);
				$i        = $j;
				continue;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not output to the browser; caught by compile().
			throw new \RuntimeException( 'Unexpected character: ' . $c );
		}
		$tokens[] = array(
			'type'  => 'EOF',
			'value' => '',
		);
		return $tokens;
	}

	/**
	 * Parse `or_expr := and_expr ( 'or' and_expr )*`.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 * @return callable(array<string, mixed>): ?bool
	 */
	private function parse_or( array $tokens, int &$pos ): callable {
		$children = array( $this->parse_and( $tokens, $pos ) );
		while ( $this->match_kw( $tokens, $pos, 'or' ) ) {
			$children[] = $this->parse_and( $tokens, $pos );
		}
		if ( 1 === count( $children ) ) {
			return $children[0];
		}
		// Kleene `or`: one true decides; otherwise an undecided child leaves the
		// whole disjunction undecided, because that child might have been true.
		return static function ( array $ctx ) use ( $children ): ?bool {
			$undecided = false;
			foreach ( $children as $child ) {
				$value = $child( $ctx );
				if ( true === $value ) {
					return true;
				}
				if ( null === $value ) {
					$undecided = true;
				}
			}
			return $undecided ? null : false;
		};
	}

	/**
	 * Parse `and_expr := not_expr ( 'and' not_expr )*`.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 * @return callable(array<string, mixed>): ?bool
	 */
	private function parse_and( array $tokens, int &$pos ): callable {
		$children = array( $this->parse_not( $tokens, $pos ) );
		while ( $this->match_kw( $tokens, $pos, 'and' ) ) {
			$children[] = $this->parse_not( $tokens, $pos );
		}
		if ( 1 === count( $children ) ) {
			return $children[0];
		}
		// Kleene `and`: one false decides — which is what keeps an engine failure
		// from over-blocking a request another branch already ruled out.
		return static function ( array $ctx ) use ( $children ): ?bool {
			$undecided = false;
			foreach ( $children as $child ) {
				$value = $child( $ctx );
				if ( false === $value ) {
					return false;
				}
				if ( null === $value ) {
					$undecided = true;
				}
			}
			return $undecided ? null : true;
		};
	}

	/**
	 * Parse `not_expr := 'not' not_expr | atom`.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 * @return callable(array<string, mixed>): ?bool
	 */
	private function parse_not( array $tokens, int &$pos ): callable {
		if ( $this->match_kw( $tokens, $pos, 'not' ) ) {
			$inner = $this->parse_not( $tokens, $pos );
			// An undecided inner expression stays undecided: negating it would
			// turn an engine failure into a positive match.
			return static function ( array $ctx ) use ( $inner ): ?bool {
				$value = $inner( $ctx );
				return null === $value ? null : ! $value;
			};
		}
		return $this->parse_atom( $tokens, $pos );
	}

	/**
	 * Parse `atom := '(' or_expr ')' | comparison`.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 * @return callable(array<string, mixed>): ?bool
	 */
	private function parse_atom( array $tokens, int &$pos ): callable {
		if ( '(' === ( $tokens[ $pos ]['type'] ?? '' ) ) {
			++$pos;
			$inner = $this->parse_or( $tokens, $pos );
			if ( ')' !== ( $tokens[ $pos ]['type'] ?? '' ) ) {
				throw new \RuntimeException( 'Expected ")".' );
			}
			++$pos;
			return $inner;
		}
		return $this->parse_comparison( $tokens, $pos );
	}

	/**
	 * Parse `comparison := field OP value` and produce the matcher closure.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 * @return callable(array<string, mixed>): ?bool
	 */
	private function parse_comparison( array $tokens, int &$pos ): callable {
		$field = $this->parse_field( $tokens, $pos );

		$flag = $this->flag( $field );
		if ( null !== $flag ) {
			return $flag;
		}

		$op_tok = $tokens[ $pos ] ?? array(
			'type'  => 'EOF',
			'value' => '',
		);
		if ( 'IDENT' !== $op_tok['type'] ) {
			throw new \RuntimeException( 'Expected operator after field.' );
		}
		++$pos;

		$op = $op_tok['value'];
		// Compound operators: `not in` and `not starts_with` are tokenized as two
		// IDENTs; merge them.
		if ( 'not' === $op && 'IDENT' === ( $tokens[ $pos ]['type'] ?? '' ) && in_array( $tokens[ $pos ]['value'], array( 'in', 'starts_with' ), true ) ) {
			$op = 'not ' . $tokens[ $pos ]['value'];
			++$pos;
		}

		$value   = $this->parse_value( $tokens, $pos );
		$matcher = isset( self::EDGE_ONLY_FIELDS[ $field ] )
			? $this->edge_only_leaf( $field, $op, $value )
			: $this->compile_leaf( $field, $op, $value );
		if ( null === $matcher ) {
			throw new \RuntimeException( 'Unsupported field/operator/value combination.' );
		}
		return $matcher;
	}

	/**
	 * Check a comparison on a field only the edge can read and record the field.
	 * The operator must be one the panel offers for the field; `in`/`not in` take a
	 * set and every other operator one string, and neither may be empty — the empty
	 * prefix would match every request at the edge. Returns null otherwise.
	 *
	 * The closure is a placeholder that is never evaluated: {@see self::compile()}
	 * discards every expression that names such a field.
	 *
	 * @param mixed $value
	 * @return (callable(array<string, mixed>): ?bool)|null
	 */
	private function edge_only_leaf( string $field, string $op, $value ): ?callable {
		if ( ! in_array( $op, self::EDGE_ONLY_FIELDS[ $field ] ?? array(), true )
			|| in_array( $op, array( 'in', 'not in' ), true ) !== is_array( $value )
			|| array() === $value
			|| in_array( '', (array) $value, true ) ) {
			return null;
		}

		$this->edge_only_fields[] = $field;

		return static function (): ?bool {
			throw new \LogicException( 'A field only the Trafficmind edge can read is never evaluated locally.' );
		};
	}

	/**
	 * Parse `field := IDENT ( '[' STRING ']' )?`.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 */
	private function parse_field( array $tokens, int &$pos ): string {
		$tok = $tokens[ $pos ] ?? array(
			'type'  => 'EOF',
			'value' => '',
		);
		if ( 'IDENT' !== $tok['type'] ) {
			throw new \RuntimeException( 'Expected field identifier.' );
		}
		++$pos;
		$field = $tok['value'];

		if ( '[' === ( $tokens[ $pos ]['type'] ?? '' ) ) {
			++$pos;
			$key = $tokens[ $pos ] ?? array(
				'type'  => 'EOF',
				'value' => '',
			);
			if ( 'STRING' !== $key['type'] ) {
				throw new \RuntimeException( 'Expected string inside [].' );
			}
			++$pos;
			if ( ']' !== ( $tokens[ $pos ]['type'] ?? '' ) ) {
				throw new \RuntimeException( 'Expected "]".' );
			}
			++$pos;
			$field .= '["' . $key['value'] . '"]';
		}

		return $field;
	}

	/**
	 * Parse `value := STRING | '{' STRING* '}'`.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 * @return string|string[]
	 */
	private function parse_value( array $tokens, int &$pos ) {
		$tok = $tokens[ $pos ] ?? array(
			'type'  => 'EOF',
			'value' => '',
		);
		if ( 'STRING' === $tok['type'] ) {
			++$pos;
			return $tok['value'];
		}
		if ( '{' === $tok['type'] ) {
			++$pos;
			$values = array();
			while ( '}' !== ( $tokens[ $pos ]['type'] ?? 'EOF' ) && 'EOF' !== ( $tokens[ $pos ]['type'] ?? 'EOF' ) ) {
				$v = $tokens[ $pos ];
				if ( 'STRING' !== $v['type'] ) {
					throw new \RuntimeException( 'Expected string inside set.' );
				}
				++$pos;
				$values[] = $v['value'];
			}
			if ( '}' !== ( $tokens[ $pos ]['type'] ?? '' ) ) {
				throw new \RuntimeException( 'Expected "}".' );
			}
			++$pos;
			return $values;
		}
		throw new \RuntimeException( 'Expected value (string or set).' );
	}

	/**
	 * Consume one IDENT token if its value equals the given keyword.
	 *
	 * @param array<int,array{type:string,value:string}> $tokens
	 */
	private function match_kw( array $tokens, int &$pos, string $kw ): bool {
		$tok = $tokens[ $pos ] ?? array(
			'type'  => 'EOF',
			'value' => '',
		);
		if ( 'IDENT' === $tok['type'] && $tok['value'] === $kw ) {
			++$pos;
			return true;
		}
		return false;
	}

	/**
	 * The matcher of a field that stands alone, without an operator and a value, or
	 * null when `$field` is not one. The WAF grammar has none.
	 *
	 * @return (callable(array<string, mixed>): ?bool)|null
	 */
	protected function flag( string $field ): ?callable { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return null;
	}

	/**
	 * Build a matcher closure for a single `field OP value` triple.
	 *
	 * Returns null when the triple is unsupported (a compile-time rejection). The
	 * closure itself returns bool for every operator except `regex`/`matches`,
	 * which returns ?bool — see the class docblock.
	 *
	 * @param mixed $value
	 * @return (callable(array<string, mixed>): ?bool)|null
	 */
	protected function compile_leaf( string $field, string $op, $value ): ?callable {
		$extractor = $this->field_extractor( $field );
		if ( null === $extractor ) {
			return null;
		}

		// IP fields: validate literals at compile time. Runtime values are
		// compared as-is — equivalent IPv4/IPv6 forms (mapped, compatible,
		// 6to4) will NOT compare equal; rules must match the format the
		// request actually carries. The grammar is the panel's: an operator
		// expr-lang cannot express (case-insensitive equality, a CIDR match) is
		// not offered, so every rule here can run at the edge as well.
		$is_ip_field = 'ip' === ( $this->field_aliases[ $field ] ?? null );
		if ( $is_ip_field ) {
			if ( is_string( $value ) ) {
				if ( ! IpUtil::is_valid( $value ) ) {
					return null;
				}
			} elseif ( is_array( $value ) ) {
				foreach ( $value as $v ) {
					if ( ! IpUtil::is_valid( (string) $v ) ) {
						return null;
					}
				}
			}
		}

		switch ( $op ) {
			case 'eq':
				$expected = (string) $value;
				return static function ( array $ctx ) use ( $expected, $extractor ): bool {
					return $expected === (string) $extractor( $ctx );
				};

			case 'ne':
				$expected = (string) $value;
				return static function ( array $ctx ) use ( $expected, $extractor ): bool {
					return $expected !== (string) $extractor( $ctx );
				};

			case 'contains':
				$needle = (string) $value;
				if ( '' === $needle ) {
					return null;
				}
				return static function ( array $ctx ) use ( $extractor, $needle ): bool {
					return Str::contains( (string) $extractor( $ctx ), $needle );
				};

			case 'starts_with':
				$prefix = (string) $value;
				return static function ( array $ctx ) use ( $extractor, $prefix ): bool {
					return Str::starts_with( (string) $extractor( $ctx ), $prefix );
				};

			case 'ends_with':
				$suffix = (string) $value;
				return static function ( array $ctx ) use ( $extractor, $suffix ): bool {
					return Str::ends_with( (string) $extractor( $ctx ), $suffix );
				};

			case 'regex':
			case 'matches':
				// The compile-time probe runs against '', which is always valid
				// UTF-8 — it proves the *pattern* is well formed and can never
				// surface a *subject*-dependent failure. That is why a rule saved
				// through ExpressionValidator still has to handle one at runtime.
				$body    = str_replace( '~', '\\~', (string) $value );
				$pattern = '~' . $body . '~u';
				if ( false === @preg_match( $pattern, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					return null;
				}
				$this->regex_patterns[] = (string) $value;
				// Byte-mode sibling, used for one purpose: to decide a subject PCRE
				// refused to decode at all (PREG_BAD_UTF8_ERROR — one stray 0x80-0xFF
				// byte in a Cookie or User-Agent, which RFC 7230 allows and neither
				// Apache nor nginx strips). Without it every such request would be
				// undecided, so a regex `block` rule would start blocking every
				// visitor carrying a legacy latin-1 header, matching or not. Built
				// from the same escaped body and only for a pattern that already
				// compiled with /u, so it never widens what is accepted; a body that
				// will not compile without /u simply has no sibling and those
				// subjects stay undecided. This is also what the Go edge does for the
				// same stored rule — RE2 has no runtime-error path at all.
				//
				// **Restrictive rules only.** Byte mode is not /u with the check
				// switched off: `.`, a negated class and every quantifier count
				// bytes rather than characters, so it can match where /u would not
				// (`[^/]{3}` against three continuation bytes). On a rule that
				// blocks, a wider answer errs towards blocking; on a permissive
				// `allow` it would hand out an exemption the /u pattern refused —
				// the very fail-open direction ExpressionVerdict exists to prevent,
				// resolved one layer too early to be seen there. A permissive rule
				// therefore gets no sibling and stays undecided, which
				// ExpressionVerdict then reads as "no allow".
				$bytes = null;
				if ( ! $this->permissive ) {
					$bytes = '~' . $body . '~';
					if ( false === @preg_match( $bytes, '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						$bytes = null;
					}
				}
				return static function ( array $ctx ) use ( $extractor, $pattern, $bytes ): ?bool {
					$subject = (string) $extractor( $ctx );

					$result = @preg_match( $pattern, $subject ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( false !== $result ) {
						return 1 === $result;
					}

					if ( null !== $bytes && PREG_BAD_UTF8_ERROR === preg_last_error() ) {
						$result = @preg_match( $bytes, $subject ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						if ( false !== $result ) {
							return 1 === $result;
						}
					}

					// A resource limit (backtrack, recursion, JIT stack) or an
					// internal error: undecided, never a silent no-match.
					self::$last_engine_error = preg_last_error();
					return null;
				};

			case 'in':
				if ( ! is_array( $value ) ) {
					return null;
				}
				$set = array_flip( array_map( 'strval', $value ) );
				return static function ( array $ctx ) use ( $set, $extractor ): bool {
					return isset( $set[ (string) $extractor( $ctx ) ] );
				};

			case 'not in':
				if ( ! is_array( $value ) ) {
					return null;
				}
				$not_in_set = array_flip( array_map( 'strval', $value ) );
				return static function ( array $ctx ) use ( $not_in_set, $extractor ): bool {
					return ! isset( $not_in_set[ (string) $extractor( $ctx ) ] );
				};

			default:
				return null;
		}
	}

	/**
	 * The `regex`/`matches` patterns of the expression parsed last (by
	 * {@see self::compile()} or {@see self::accepts_for_edge()}), in order. PCRE
	 * accepts more than the Trafficmind edge's RE2 does, so
	 * {@see ExpressionValidator} checks these with {@see Re2Syntax} before a rule is
	 * saved; the matcher itself runs any pattern PCRE compiles.
	 *
	 * @return string[]
	 */
	public function regex_patterns(): array {
		return $this->regex_patterns;
	}

	/**
	 * Name of the PCRE error behind the most recent undecided match, or null.
	 *
	 * Diagnostic only — call it right after a matcher returned null, and use the
	 * result for logging, never to decide anything. An unmapped code is returned
	 * as its integer so a future PCRE error never reads as "no error".
	 */
	public static function last_engine_error(): ?string {
		if ( null === self::$last_engine_error || PREG_NO_ERROR === self::$last_engine_error ) {
			return null;
		}

		return PcreError::name( self::$last_engine_error );
	}

	/**
	 * Reads `$field` out of a matcher's context as a string, or null for an unknown field.
	 *
	 * @return (callable(array<string, mixed>): string)|null
	 */
	protected function field_extractor( string $field ): ?callable {
		$key = $this->field_aliases[ $field ] ?? null;
		if ( null === $key ) {
			return null;
		}

		return static function ( array $ctx ) use ( $key ): string {
			return (string) ( $ctx[ $key ] ?? '' );
		};
	}
}
