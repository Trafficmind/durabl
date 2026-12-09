<?php
namespace Durabl\Plugin\Waf\OWASP\Engine;

use Durabl\Plugin\Waf\OWASP\Libinjection\Sqli;
use Durabl\Plugin\Waf\OWASP\Libinjection\Xss;
use Durabl\Plugin\Waf\OWASP\Transform\TransformPipeline;

defined( 'ABSPATH' ) || exit;

/**
 * Evaluates one CRS rule, as generated from the pinned CRS release by `make crs-php`
 * (`resources/owasp-crs/rules.php`), against the request — with Coraza's semantics, since
 * the edge runs the same rule:
 *
 * - each link of a chain must match; a later link reads the previous link's matches
 *   through MATCHED_VAR(S) and the transaction variables earlier links set (`capture`,
 *   `setvar`);
 * - every member of every variable is transformed and tested, and each member that
 *   matches counts — the edge scores a rule once per matched member, a chain once;
 * - `!` variables leave members out, `&` variables count them, `multiMatch` tests the
 *   value after every transformation step.
 *
 * **An undecidable rule is reported, never read as a clean pass** (TM-2569): a PCRE failure
 * in a transform or an operator is held back while the other members are tested, and is
 * the result only when nothing matched. Truncating input or raising PCRE limits is not the
 * answer to it — see `Waf/OWASP/CLAUDE.md`.
 *
 * @phpstan-import-type VarSpec from RequestVariables
 * @phpstan-import-type Item from RequestVariables
 * @phpstan-type Link array{vars: list<VarSpec>, op: string, arg: mixed, neg?: bool, t: list<string>, mm?: bool, capture?: bool, setvar?: list<array{0: string, 1: string}>, win?: bool, wc?: bool, wm?: bool, steps?: bool, alts?: list<string>, gap?: string}
 */
final class RuleEvaluator {

	/**
	 * The longest value one `rx` call of a windowed link (`win`) reads. Such a link's
	 * pattern costs time quadratic in the value under PCRE (the edge's RE2 is linear) or
	 * trips a PCRE limit on a long one, and no PCRE limit interrupts a JIT match, so one call
	 * on a crafted 1 MiB value ran for minutes. A window bounds one call; the request's time
	 * limit bounds the sum. Windows see a match only up to about half the overlap across
	 * their edges, so only the links the generator marks read them
	 * (`tools/crs-convert/windowed-links.php`); every other link reads the whole value.
	 */
	const RX_WINDOW  = 16384;
	const RX_OVERLAP = 2048;
	/** PCRE steps per byte a `steps` link may use ({@see self::raise_step_limit()}). */
	const STEPS_PER_BYTE = 8;
	/** The length from which a gap link is answered by {@see CommentedCallMatcher}; a shorter value is read by the link's own expression. */
	const GAP_MIN_BYTES = 16384;

	/**
	 * How the link's own expression reads a value its matcher does not answer ({@see self::rx_matcher()}),
	 * by matcher: true reads it in windows, false whole. `style_url` declines only a value shorter than
	 * {@see self::GAP_MIN_BYTES}, which its expression reads fast whole. `quote_parity` declines on a
	 * PCRE whose line start is not a line feed alone (`QuoteParityMatcher::applies()`), and there 942521's
	 * expression is quadratic in the value, so it is read in windows: the windowed residual of
	 * `windowed-links.php` (an injection past the first window of a line is not seen) on such a host only.
	 */
	private const MATCHER_FALLBACK_WINDOWED = array(
		'style_url'    => false,
		'quote_parity' => true,
	);

	/**
	 * The window and overlap without PCRE's JIT. One window is one `preg_match()` call, which
	 * the request deadline cannot interrupt, and without JIT the slowest listed links are
	 * quadratic in it: 12 s for a 16 KiB window of `$(` (932235), under 1 s at 4 KiB. The
	 * smaller overlap keeps the bytes read close to the value's length; a match longer than
	 * about half of it that crosses a window edge is the (smaller) residual on such a host.
	 */
	const RX_WINDOW_NO_JIT  = 4096;
	const RX_OVERLAP_NO_JIT = 1024;

	/**
	 * The length a run of one repeated whitespace byte is shortened to for the second read of
	 * a windowed link (`wc`), and the shortest run that is shortened.
	 *
	 * A window cannot see `1 union<16 KiB of spaces>select`, because the filler is longer than
	 * the window's overlap. The padded value is read a second time with every run of one
	 * repeated whitespace byte cut to this length. That cannot create a match the original does
	 * not have, for a link the generator marks `wc`: the generator marks a link only when the
	 * sum of all its counted quantifiers is below this length (the maximum of `{n,m}`, `{n}`,
	 * and the minimum of `{n,}`) and no counted quantifier is applied to a group that contains a
	 * quantifier, which would multiply instead of add (`whitespace-collapse.php`). So no chain
	 * of counted tokens can fill a run of this length, and whatever consumes it must be an
	 * unbounded token (`*`, `+`, `{n,}`) that consumes a longer run as well. The
	 * rest of the text is unchanged, and a run of one byte looks the same from every position
	 * in it (a newline run changes no `^` or `$` the pattern can tell apart). The copy is made
	 * in one pass and read in windows like the original, so the cost stays linear. A link that
	 * treats every whitespace byte alike (`collapsible-links.php`, flag `wm`) also loses runs of
	 * mixed whitespace, replaced by spaces. Other fillers (other bytes) remain the documented residual.
	 */
	const WS_RUN_KEEP = 128;

	/** Collections whose member values a WordPress rule exclusion may leave out. */
	private const EXCLUDABLE = array( 'ARGS', 'ARGS_GET', 'ARGS_POST' );

	/** Collections whose members an exact-name exclusion leaves out as names. */
	private const NAME_COLLECTIONS = array( 'ARGS_NAMES', 'ARGS_GET_NAMES', 'ARGS_POST_NAMES' );

	/** Collections whose members a header exclusion leaves out, by the header's name. */
	private const HEADER_COLLECTIONS = array( 'REQUEST_HEADERS', 'REQUEST_HEADERS_NAMES' );

	/**
	 * Collections a member exclusion may leave a member of out: the raw body as a whole, a
	 * cookie by its exact name and value, and a cookie's name by the exact name (the member's
	 * value is the name itself).
	 */
	private const MEMBER_COLLECTIONS = array( 'REQUEST_BODY', 'REQUEST_COOKIES', 'REQUEST_COOKIES_NAMES' );

	/** @var RequestVariables */
	private $variables;

	/** @var TransformPipeline */
	private $transforms;

	/** @var float|null When the evaluation must stop (microtime), or null for no limit. */
	private $deadline;

	/** @var bool Whether an evaluation stopped at the deadline. */
	private $timed_out = false;

	/**
	 * The transaction variables (`TX:`), lowercase names; set by `capture` and `setvar`.
	 *
	 * @var array<int|string, string>
	 */
	private $tx = array();

	/** @var array<int|string, string> The transaction variables a request starts with. */
	private $tx_defaults;

	/**
	 * An evaluator for one request.
	 *
	 * @param array<int|string, string> $tx_defaults The transaction variables a request starts with
	 *                                                (`resources/owasp-crs/tx.php`: the CRS defaults with the edge's settings).
	 */
	public function __construct( RequestVariables $variables, TransformPipeline $transforms, array $tx_defaults = array() ) {
		$this->variables   = $variables;
		$this->transforms  = $transforms;
		$this->tx_defaults = $tx_defaults;
		$this->tx          = $tx_defaults;
	}

	/**
	 * Stop evaluating once `$seconds` have passed from now.
	 */
	public function limit_time( float $seconds ): void {
		$this->deadline = microtime( true ) + $seconds;
	}

	/**
	 * Whether an evaluation ran past the time limit; its rule was not decided and nothing
	 * after it should run.
	 */
	public function timed_out(): bool {
		return $this->timed_out;
	}

	/**
	 * Evaluate a rule.
	 *
	 * @param array{links: list<Link>} $rule
	 * @param list<string>                             $excluded_args    Argument names whose values the rule skips.
	 * @param list<string>                             $excluded_headers Lowercase header names the rule skips.
	 * @param list<string>                             $excluded_names   Argument names the rule skips as names (`ARGS_NAMES` and its GET and POST forms), compared whole and as sent.
	 * @param list<string>                             $excluded_fields  Arguments whose values the rule skips, by the exact name as sent: no `a[b]` to `a.b` rewriting, so `pwd[]` and `.pwd` are not `pwd`.
	 * @param array<string, list<array{0: string, 1: string|null}>> $excluded_members Members of `REQUEST_BODY`, `REQUEST_COOKIES` and `REQUEST_COOKIES_NAMES` the rule skips: collection => [ exact name, exact value or null for any value ]. The raw body is the member named `''`. Other collections are ignored.
	 * @return array{count:int, var:string, key:string, value:string, matched:string, error:int|null}|null
	 *         Null for no match. With `error` set, the rule could not be decided and `count` is 0.
	 */
	public function evaluate( array $rule, array $excluded_args = array(), array $excluded_headers = array(), array $excluded_names = array(), array $excluded_fields = array(), array $excluded_members = array() ): ?array {
		$previous = array();
		$first    = null;
		$count    = 0;
		$chained  = count( $rule['links'] ) > 1;

		foreach ( $rule['links'] as $index => $link ) {
			$outcome = $this->evaluate_link( $link, $previous, $excluded_args, $excluded_headers, $excluded_names, $excluded_fields, $excluded_members );

			if ( array() === $outcome['matches'] ) {
				if ( null === $outcome['error'] ) {
					return null;
				}
				// Undecidable: a link that could not be evaluated may have matched.
				return null === $first
					? self::result( 0, $outcome['error_label'], '', '', '', $outcome['error'] )
					: self::result( 1, $first['label'], $first['name'], $first['value'], $first['matched'], null );
			}

			if ( 0 === $index ) {
				$first = $outcome['matches'][0];
				$count = count( $outcome['matches'] );
			}

			$previous = array();
			foreach ( $outcome['matches'] as $match ) {
				$previous[] = array(
					'name'  => $match['label'],
					'value' => $match['transformed'],
				);
			}
		}

		if ( null === $first ) {
			return null;
		}

		return self::result( $chained ? 1 : $count, $first['label'], $first['name'], $first['value'], $first['matched'], null );
	}

	/**
	 * Forget the transaction variables (a new request).
	 */
	public function reset(): void {
		$this->tx = $this->tx_defaults;
	}

	/**
	 * Every member of the link's variables that matches its operator.
	 *
	 * @param Link         $link
	 * @param list<Item>   $previous The previous link's matches.
	 * @param list<string> $excluded_args
	 * @param list<string> $excluded_headers
	 * @param list<string> $excluded_names
	 * @param list<string> $excluded_fields
	 * @param array<string, list<array{0: string, 1: string|null}>> $excluded_members
	 * @return array{matches: list<array{label:string, name:string, value:string, matched:string, transformed:string}>, error: int|null, error_label: string}
	 */
	private function evaluate_link( array $link, array $previous, array $excluded_args, array $excluded_headers, array $excluded_names, array $excluded_fields, array $excluded_members ): array {
		$matches     = array();
		$error       = null;
		$error_label = '';
		$exclusions  = array();
		$misses      = array();
		$miss_bytes  = 0;
		$memoise     = empty( $link['neg'] ) && TransformPipeline::class === get_class( $this->transforms )
			&& ( ! is_string( $link['arg'] ) || false === strpos( $link['arg'], '%{' ) );

		foreach ( $link['vars'] as $spec ) {
			if ( ! empty( $spec['not'] ) ) {
				$exclusions[ $spec['c'] ][] = $spec;
			}
		}

		foreach ( $link['vars'] as $spec ) {
			if ( ! empty( $spec['not'] ) ) {
				continue;
			}

			$items = $this->variables->items( $spec, $this->tx, $previous );
			if ( null === $items ) {
				continue;
			}

			foreach ( $items as $item ) {
				if ( $this->timed_out ) {
					break 2;
				}

				if ( empty( $spec['count'] ) && $this->left_out( $spec['c'], $item['name'], $exclusions, $excluded_args ) ) {
					continue;
				}
				if ( array() !== $excluded_headers && in_array( $spec['c'], self::HEADER_COLLECTIONS, true )
					&& in_array( strtolower( $item['name'] ), $excluded_headers, true ) ) {
					continue;
				}
				if ( empty( $spec['count'] ) && self::left_out_exactly( $spec['c'], $item['name'], $excluded_fields, $excluded_names ) ) {
					continue;
				}
				if ( empty( $spec['count'] ) && self::left_out_as_member( $spec['c'], $item, $excluded_members ) ) {
					continue;
				}

				if ( null !== $this->deadline && microtime( true ) > $this->deadline ) {
					$this->timed_out = true;
					break 2;
				}

				if ( $memoise && isset( $misses[ $item['value'] ] ) ) {
					continue;
				}
				$engine    = null;
				$candidate = '';
				$matched   = $this->test( $link, $item['value'], $engine, $candidate );

				if ( null !== $engine && null === $error ) {
					$error       = $engine;
					$error_label = $spec['c'];
				}

				if ( null === $matched ) {
					if ( $memoise && null === $engine && $miss_bytes + strlen( $item['value'] ) + 128 <= 65536 ) {
						$misses[ $item['value'] ] = true;
						$miss_bytes              += strlen( $item['value'] ) + 128;
					}
					continue;
				}
				$label = '' === $item['name'] ? $spec['c'] : $spec['c'] . ':' . $item['name'];

				// MATCHED_VAR is the value as the operator saw it — transformed, as in ModSecurity
				// and Coraza — so a chained link tests what the link before it matched.
				$matches[] = array(
					'label'       => $label,
					'name'        => $item['name'],
					'value'       => $item['value'],
					'matched'     => $matched,
					'transformed' => $candidate,
				);
				$this->set_variables( $link, $candidate, $label );
			}
		}

		return array(
			'matches'     => $matches,
			'error'       => array() === $matches ? $error : null,
			'error_label' => $error_label,
		);
	}

	/**
	 * Whether a member is left out by an exact name: the value of an argument in `$fields`, or the
	 * name of an argument in `$names`. The name is the one the client sent, compared whole.
	 *
	 * @param list<string> $fields
	 * @param list<string> $names
	 */
	private static function left_out_exactly( string $collection, string $name, array $fields, array $names ): bool {
		if ( array() !== $fields && in_array( $collection, self::EXCLUDABLE, true ) && in_array( $name, $fields, true ) ) {
			return true;
		}

		return array() !== $names && in_array( $collection, self::NAME_COLLECTIONS, true ) && in_array( $name, $names, true );
	}

	/**
	 * Whether a member of the raw body, of the cookies or of the cookies' names is left out: an
	 * entry names it exactly, and either fixes no value or the member's value is exactly the one
	 * it fixes, so a second member under the same name with another value is still read.
	 *
	 * @param Item                                                   $item
	 * @param array<string, list<array{0: string, 1: string|null}>> $members
	 */
	private static function left_out_as_member( string $collection, array $item, array $members ): bool {
		if ( ! isset( $members[ $collection ] ) || ! in_array( $collection, self::MEMBER_COLLECTIONS, true ) ) {
			return false;
		}

		foreach ( $members[ $collection ] as $member ) {
			if ( $member[0] === $item['name'] && ( null === $member[1] || $member[1] === $item['value'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a member is left out: by a `!` variable of its collection, or as the value of
	 * an argument a WordPress rule exclusion names.
	 *
	 * @param array<string, list<VarSpec>> $exclusions
	 * @param list<string>                 $excluded_args
	 */
	private function left_out( string $collection, string $name, array $exclusions, array $excluded_args ): bool {
		foreach ( $exclusions[ $collection ] ?? array() as $spec ) {
			if ( ! isset( $spec['k'] ) && ! isset( $spec['kr'] ) ) {
				return true;
			}
			if ( RequestVariables::selected( $name, $spec ) ) {
				return true;
			}
		}

		if ( array() === $excluded_args || ! in_array( $collection, self::EXCLUDABLE, true ) ) {
			return false;
		}

		$normalized = trim( (string) preg_replace( '/\[([^]]*)]/', '.$1', $name ), '.' );
		foreach ( $excluded_args as $pattern ) {
			// The whole name, case as sent; `*` stands for exactly one segment.
			if ( 1 === preg_match( '/^' . str_replace( '\*', '[^.]+', preg_quote( $pattern, '/' ) ) . '$/D', $normalized ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Transform a value and test it; the matched text, or null.
	 *
	 * @param Link     $link
	 * @param int|null $engine_error Out: the PCRE error when the value could not be tested.
	 * @param string   $candidate    Out: the transformed value that matched.
	 */
	private function test( array $link, string $value, ?int &$engine_error, string &$candidate = '' ): ?string {
		$engine_error    = null;
		$transform_error = null;
		$transforms      = $link['t'];

		$candidates = array() === $transforms
			? array( $value )
			: ( ! empty( $link['mm'] )
				? $this->transforms->apply_steps( $value, $transforms, $transform_error )
				: array( $this->transforms->apply( $value, $transforms, $transform_error ) ) );

		$engine_error       = $transform_error;
		$previous_candidate = null;

		foreach ( $candidates as $candidate_value ) {
			// An unchanged step repeats the same operator and capture writes, with no
			// intervening transaction update. Keep any earlier error without retrying it.
			if ( $candidate_value === $previous_candidate ) {
				continue;
			}
			$previous_candidate = $candidate_value;
			$operator_error     = null;
			$matched            = $this->operate( $link, $candidate_value, $operator_error );

			if ( null !== $operator_error ) {
				$engine_error = $operator_error;
				continue;
			}

			if ( null !== $matched ) {
				$candidate = $candidate_value;
				return $matched;
			}
		}

		return null;
	}

	/**
	 * Apply the operator (and its negation); the matched text, or null.
	 *
	 * @param Link $link
	 */
	private function operate( array $link, string $value, ?int &$engine_error ): ?string {
		$engine_error = null;
		$hit          = $this->hit( (string) $link['op'], $link['arg'], $value, ! empty( $link['capture'] ), ! empty( $link['win'] ), ! empty( $link['wc'] ), $engine_error, ! empty( $link['steps'] ), $link['alts'] ?? null, $link['gap'] ?? null, ! empty( $link['wm'] ), $link['matcher'] ?? null );

		if ( null === $hit ) {
			return null;
		}

		if ( ! empty( $link['neg'] ) ) {
			return false === $hit ? $value : null;
		}

		return false === $hit ? null : $hit;
	}

	/**
	 * The operator's own verdict: the matched text, false for no match, null for an engine error.
	 *
	 * @param mixed $arg
	 * @param bool  $windowed Whether an `rx` pattern reads a long value in windows.
	 * @param bool  $collapsible Whether a windowed `rx` pattern is read again over the value with long whitespace runs shortened.
	 * @param bool $stepped Whether the link is linear in time but needs more PCRE steps than the default limit on a long value: its call may use {@see self::STEPS_PER_BYTE} per byte.
	 * @param list<string>|null $alternatives Expressions that together answer what `$arg` answers, each linear ({@see self::rx_leftmost()}).
	 * @param string|null       $gap The expression that finds the names of a link {@see CommentedCallMatcher} answers once the value is {@see self::GAP_MIN_BYTES} long.
	 * @param bool              $mixed_ws Whether the second read of a collapsible link also shortens runs of mixed whitespace (`collapsible-links.php`).
	 * @param string|null       $matcher The matcher that answers the link (`matcher-links.php`, {@see self::rx_matcher()}).
	 * @return string|false|null
	 */
	private function hit( string $op, $arg, string $value, bool $capture, bool $windowed, bool $collapsible, ?int &$engine_error, bool $stepped = false, ?array $alternatives = null, ?string $gap = null, bool $mixed_ws = false, ?string $matcher = null ) {
		switch ( $op ) {
			case 'rx':
				// A linear substitute (split alternatives, a gap matcher, a link's matcher) answers for the
				// link's own expression, which is the expensive one. A substitute's engine error is the
				// link's engine error, so the rule scores: the combined expression is never read after it,
				// since that one call is the quadratic read the substitute exists to avoid, and the
				// request's deadline cannot interrupt it. Null means that no substitute answers this
				// value, and the link's own expression reads it (a short value of a gap or `style_url`
				// link, whole; a 942521 value on a PCRE whose line starts the matcher does not model, in
				// windows).
				$result = null;
				// A stepped link's raised limit covers its split alternatives too: each is as linear
				// as the link, and a limit error in one would score the rule.
				$limit = $stepped ? $this->raise_step_limit( strlen( $value ) ) : null;
				try {
					if ( ! $windowed && null !== $alternatives ) {
						$result = $this->rx_leftmost( $alternatives, $value, $groups, $engine_error );
					} elseif ( ! $windowed && null !== $gap && strlen( $value ) >= self::GAP_MIN_BYTES ) {
						$result = $this->rx_commented_call( $gap, $value, $groups, $engine_error );
					} elseif ( ! $windowed && null !== $matcher ) {
						$result = $this->rx_matcher( $matcher, $value, $groups, $engine_error );
						if ( null === $result && ! empty( self::MATCHER_FALLBACK_WINDOWED[ $matcher ] ) ) {
							$windowed = true;
						}
					}
					if ( null === $result ) {
						$result = $this->rx( (string) $arg, $value, $windowed, $groups, $engine_error, $collapsible, $mixed_ws );
					}
				} finally {
					if ( null !== $limit ) {
						ini_set( 'pcre.backtrack_limit', $limit ); // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- restores the limit raised for one call.
					}
				}
				if ( false === $result ) {
					return null;
				}
				if ( 1 !== $result ) {
					return false;
				}
				if ( $capture ) {
					for ( $i = 0; $i <= 9; $i++ ) {
						if ( isset( $groups[ $i ] ) ) {
							$this->tx[ (string) $i ] = $groups[ $i ];
						} else {
							unset( $this->tx[ (string) $i ] );
						}
					}
				}
				return $groups[0] ?? '';

			case 'detectSQLi':
				// libinjection, ported from the library Coraza calls. With `capture`, TX:0 takes the
				// fingerprint, as in Coraza. The whole value is the matched text: libinjection finds no substring.
				$fingerprint = Sqli::fingerprint( $value );
				if ( '' === $fingerprint ) {
					return false;
				}
				if ( $capture ) {
					$this->tx['0'] = $fingerprint;
				}
				return $value;

			case 'detectXSS':
				return Xss::is_xss( $value ) ? $value : false;

			case 'pm':
				$haystack = strtolower( $value );
				// The generated trie proves a negative in one scan. Matching text and
				// prefilter errors still use the original ordered phrase list.
				if ( isset( $arg['pattern'] ) && 0 === preg_match( $arg['pattern'], $haystack ) ) {
					return false;
				}
				foreach ( $arg['phrases'] ?? (array) $arg as $phrase ) {
					if ( false !== strpos( $haystack, (string) $phrase ) ) {
						return (string) $phrase;
					}
				}
				return false;

			case 'within':
				return '' === $value || false !== strpos( $this->expand( (string) $arg ), $value ) ? $value : false;
			case 'streq':
				return $this->expand( (string) $arg ) === $value ? $value : false;
			case 'contains':
				$needle = $this->expand( (string) $arg );
				return '' === $needle || false !== strpos( $value, $needle ) ? $needle : false;
			case 'beginsWith':
				$needle = $this->expand( (string) $arg );
				return 0 === strncmp( $value, $needle, strlen( $needle ) ) ? $needle : false;
			case 'endsWith':
				$needle = $this->expand( (string) $arg );
				return '' === $needle || substr( $value, -strlen( $needle ) ) === $needle ? $needle : false;

			case 'eq':
			case 'ge':
			case 'gt':
			case 'lt':
			case 'le':
				return self::compare( $op, self::number( $value ), self::number( $this->expand( (string) $arg ) ) ) ? $value : false;

			case 'validateByteRange':
				return self::outside_ranges( $value, (array) $arg ) ? $value : false;
			case 'validateUrlEncoding':
				return 1 === preg_match( '/%(?![0-9a-fA-F]{2})/', $value ) ? $value : false;
			case 'validateUtf8Encoding':
				return 1 !== preg_match( '//u', $value ) ? $value : false;
			case 'unconditionalMatch':
				return $value;
		}

		return false;
	}

	/**
	 * The match of a link made of several expressions: the one that starts first, the earlier
	 * expression at the same start, which is the combined expression's own answer. A link is split
	 * when its alternation costs time the parts do not (`tools/crs-convert/split-links.php`).
	 *
	 * @param list<string>                $patterns The expressions, in the combined expression's order.
	 * @param array<int|string, string>   $groups   Out: the match's groups.
	 * @param-out array<int|string, string> $groups
	 * @param int|null                    $engine_error Out: the PCRE error of the expression that failed.
	 * @return int|false 1 on a match, 0, or false when an expression hit an engine error, which is the link's.
	 */
	private function rx_leftmost( array $patterns, string $value, ?array &$groups, ?int &$engine_error ) {
		$groups = array();
		$best   = null;
		foreach ( $patterns as $pattern ) {
			$found = preg_match( $pattern, $value, $match, PREG_OFFSET_CAPTURE );
			if ( false === $found ) {
				$engine_error = self::pcre_error();
				return false;
			}
			if ( 1 === $found && ( null === $best || $match[0][1] < $best[0][1] ) ) {
				$best = $match;
			}
		}

		if ( null === $best ) {
			return 0;
		}
		foreach ( $best as $key => $group ) {
			$groups[ $key ] = (string) $group[0];
		}

		return 1;
	}

	/**
	 * The answer of {@see CommentedCallMatcher} for a link of that shape.
	 *
	 * @param array<int|string, string> $groups Out: the match's groups.
	 * @param-out array<int|string, string> $groups
	 * @param int|null                  $engine_error Out: the PCRE error of the names expression.
	 * @return int|false 1 on a match, 0, or false when the names expression hit an engine error, which is the link's.
	 */
	private function rx_commented_call( string $names, string $value, ?array &$groups, ?int &$engine_error ) {
		$groups = array();
		$text   = CommentedCallMatcher::match( $names, $value );
		if ( false === $text ) {
			$engine_error = self::pcre_error();
			return false;
		}
		if ( null === $text ) {
			return 0;
		}
		$groups = array( 0 => $text );

		return 1;
	}

	/**
	 * The answer of the matcher that implements a link's expression (`matcher-links.php`): 1 with the
	 * match's groups, 0, false when a PCRE call of the matcher failed (an engine error, which is the
	 * link's), or null when the matcher does not answer this value and the link's own expression
	 * must: `style_url` below {@see self::GAP_MIN_BYTES}, which the expression reads fast, and
	 * `quote_parity` on a PCRE whose line starts the matcher does not model, which reads it in
	 * windows ({@see self::MATCHER_FALLBACK_WINDOWED}).
	 *
	 * @param array<int|string, string> $groups Out: the match's groups.
	 * @param-out array<int|string, string> $groups
	 * @param int|null                  $engine_error Out: the PCRE error of the matcher.
	 * @return int|false|null
	 */
	private function rx_matcher( string $matcher, string $value, ?array &$groups, ?int &$engine_error ) {
		$groups = array();
		switch ( $matcher ) {
			case 'style_url':
				if ( strlen( $value ) < self::GAP_MIN_BYTES ) {
					return null;
				}
				$text = StyleUrlMatcher::match( $value );
				if ( false === $text ) {
					$engine_error = self::pcre_error();
					return false;
				}
				if ( null === $text ) {
					return 0;
				}
				$groups = array( 0 => $text );
				return 1;

			case 'quote_parity':
				if ( ! QuoteParityMatcher::applies() ) {
					return null;
				}
				$match = QuoteParityMatcher::match( $value );
				if ( false === $match ) {
					$engine_error = self::pcre_error();
					return false;
				}
				if ( null === $match ) {
					return 0;
				}
				$groups = array(
					0 => $match[0],
					1 => $match[1],
				);
				return 1;
		}

		return null;
	}

	/** The error of the PCRE call that just failed, never "no error": a failed call is an engine error. */
	private static function pcre_error(): int {
		$error = preg_last_error();

		return PREG_NO_ERROR === $error ? PREG_INTERNAL_ERROR : $error;
	}

	/**
	 * Raise `pcre.backtrack_limit` to {@see self::STEPS_PER_BYTE} steps per byte of a value when
	 * that is more than the limit now in force.
	 *
	 * @return string|null The limit to restore, or null when it was left alone (the value needs no
	 *                     more, or the host does not allow `ini_set()`).
	 */
	private function raise_step_limit( int $length ): ?string {
		// A function listed in `disable_functions` does not exist on PHP 8 (calling it throws) and
		// warns and answers null on PHP 7, so it is looked up first and only a string answer counts.
		if ( ! function_exists( 'ini_set' ) ) {
			return null;
		}
		$current = (string) ini_get( 'pcre.backtrack_limit' );
		$wanted  = self::STEPS_PER_BYTE * $length;
		if ( $wanted <= (int) $current || ! is_string( ini_set( 'pcre.backtrack_limit', (string) $wanted ) ) ) { // phpcs:ignore WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- a stepped link needs more steps for one call.
			return null;
		}

		return $current;
	}

	/**
	 * `preg_match()` over the value — for a windowed link, or when the whole value hits a
	 * PCRE limit, in overlapping windows of {@see self::RX_WINDOW} bytes when it is longer
	 * ({@see self::RX_WINDOW_NO_JIT} without PCRE's JIT):
	 * 1 on the first match, 0, or false on an engine error — a whole value's limit error
	 * included when its windows find nothing, never a clean 0. A windowed link that is marked
	 * collapsible and found nothing is read once more over the value with long runs of one
	 * whitespace byte shortened ({@see self::WS_RUN_KEEP}), and with runs of mixed whitespace
	 * too when the link is marked `wm`.
	 *
	 * A window's edges are not the value's, so `^` or `$` would match there: a window other
	 * than the first accepts a match only if it starts past half the overlap, and a window
	 * other than the last only if it ends before the window does. Every position of the value
	 * is a valid start in exactly one window, which still holds half the overlap after it.
	 *
	 * @param array<int|string, string> $groups Out: the match's groups.
	 * @param-out array<int|string, string> $groups
	 * @return int|false
	 */
	private function rx( string $pattern, string $value, bool $windowed, ?array &$groups, ?int &$engine_error = null, bool $collapsible = false, bool $mixed_ws = false ) {
		$engine_error = null;
		$length       = strlen( $value );
		// PCRE_JIT_SUPPORT exists from PHP 7.3; before it, a PCRE without JIT is not told apart.
		$jit     = (bool) ini_get( 'pcre.jit' ) && ( ! defined( 'PCRE_JIT_SUPPORT' ) || constant( 'PCRE_JIT_SUPPORT' ) );
		$size    = $jit ? self::RX_WINDOW : self::RX_WINDOW_NO_JIT;
		$overlap = $jit ? self::RX_OVERLAP : self::RX_OVERLAP_NO_JIT;
		// The error of a whole-value read that hit a PCRE limit: the windows below can find a
		// match the edge sees, but not every one (a match longer than the overlap crosses
		// every window edge), so when they find nothing the read stays undecided.
		$whole_error = null;
		if ( ! $windowed || $length <= $size ) {
			$result       = preg_match( $pattern, $value, $groups );
			$engine_error = false === $result ? preg_last_error() : null;
			if ( false !== $result || $length <= $size ) {
				return $result;
			}
			$whole_error  = $engine_error;
			$engine_error = null;
		}

		$groups = array();
		$error  = false;
		$step   = $size - $overlap;
		$margin = intdiv( $overlap, 2 );

		for ( $offset = 0; $offset < $length; $offset += $step ) {
			if ( null !== $this->deadline && microtime( true ) > $this->deadline ) {
				$this->timed_out = true;
				break;
			}

			$window = (string) substr( $value, $offset, $size );
			$last   = $offset + $size >= $length;
			// One match at a time, never `preg_match_all()`: its matches do not overlap, so a
			// long match refused for crossing the window's end consumed the bytes of a short
			// one inside it, and no other window may report that one. A refused match is
			// searched past its start instead. The search starts at the first valid start.
			$from     = 0 === $offset ? 0 : $margin;
			$verified = false;

			while ( true ) {
				if ( null !== $this->deadline && microtime( true ) > $this->deadline ) {
					$this->timed_out = true;
					break 2;
				}

				$found = preg_match( $pattern, $window, $match, PREG_OFFSET_CAPTURE, $from );
				if ( false === $found ) {
					$error        = true;
					$engine_error = $engine_error ?? preg_last_error();
					break;
				}
				if ( 0 === $found ) {
					break;
				}

				$start = (int) $match[0][1];
				$end   = $start + strlen( (string) $match[0][0] );
				if ( $last || ( $start < $size - $margin && $end < $size ) ) {
					foreach ( $match as $key => $group ) {
						$groups[ $key ] = (string) $group[0];
					}
					$engine_error = null;
					return 1;
				}
				if ( $start >= $size - $margin ) {
					// Every later start belongs to the next window.
					break;
				}
				// The match runs into the window's cut, so no window can accept it. Read the
				// value from the first such start of the window, anchored there: a match is one
				// the edge sees (a run the cut only shortened). Once per window, since the cut
				// can also make a match (`$`), and each read may cost the rest of the value.
				// A limit error here is not a verdict; the window search goes on.
				if ( ! $verified ) {
					$verified = true;
					$anchored = preg_match( $pattern . 'A', $value, $whole, 0, $offset + $start );
				} else {
					$anchored = 0;
				}
				if ( 1 === $anchored ) {
					$groups       = array_map( 'strval', $whole );
					$engine_error = null;
					return 1;
				}
				$from = $start + 1;
			}

			if ( $last ) {
				break;
			}
		}

		if ( ! $error && $collapsible && ! $this->timed_out ) {
			// One pass per whitespace byte, each over a single-byte run. A pattern with a
			// backreference (`(\s)\1{128,}`) exhausts the JIT stack on PCRE 8.x (PHP 7.1, 7.2).
			$shortened = $value;
			foreach ( array( ' ', "\t", "\n", "\r", "\x0b", "\f" ) as $byte ) {
				$shortened = is_string( $shortened ) ? preg_replace( '/' . preg_quote( $byte, '/' ) . '{' . ( self::WS_RUN_KEEP + 1 ) . ',}/', str_repeat( $byte, self::WS_RUN_KEEP ), $shortened ) : null;
			}
			// A link that treats every whitespace byte alike (`collapsible-links.php`) also loses the
			// filler of mixed whitespace: a run of any whitespace bytes becomes spaces.
			if ( $mixed_ws && is_string( $shortened ) ) {
				$shortened = preg_replace( '/[ \t\n\r\x0b\f]{' . ( self::WS_RUN_KEEP + 1 ) . ',}/', str_repeat( ' ', self::WS_RUN_KEEP ), $shortened );
			}
			if ( is_string( $shortened ) && strlen( $shortened ) < $length ) {
				return $this->rx( $pattern, $shortened, true, $groups, $engine_error );
			}
		}

		if ( null !== $whole_error ) {
			$engine_error = $engine_error ?? $whole_error;
			return false;
		}

		return $error ? false : 0;
	}

	/**
	 * Run a matched link's `setvar` actions, macros expanded with this match.
	 *
	 * @param Link $link
	 */
	private function set_variables( array $link, string $value, string $label ): void {
		foreach ( $link['setvar'] ?? array() as $setvar ) {
			$name = strtolower( $this->expand( (string) $setvar[0], $value, $label ) );
			$set  = $this->expand( (string) $setvar[1], $value, $label );

			if ( 1 === preg_match( '/^\+(\d+)$/D', $set, $increment ) ) {
				$set = (string) ( (int) ( $this->tx[ $name ] ?? 0 ) + (int) $increment[1] );
			}

			$this->tx[ $name ] = $set;
		}
	}

	/**
	 * Expand the macros a rule carries at runtime: `%{tx.x}`, `%{matched_var}`,
	 * `%{matched_var_name}`, `%{request_headers.x}`, `%{args.x}`. Any other macro expands
	 * to nothing.
	 */
	private function expand( string $text, string $matched_var = '', string $matched_var_name = '' ): string {
		if ( false === strpos( $text, '%{' ) ) {
			return $text;
		}

		return (string) preg_replace_callback(
			'/%\{([^}]*+)\}/',
			function ( array $macro ) use ( $matched_var, $matched_var_name ): string {
				$name = strtolower( $macro[1] );
				if ( 'matched_var' === $name ) {
					return $matched_var;
				}
				if ( 'matched_var_name' === $name ) {
					return $matched_var_name;
				}
				if ( 0 === strpos( $name, 'tx.' ) ) {
					return $this->tx[ (string) substr( $name, 3 ) ] ?? '';
				}

				return (string) $this->variables->macro( $name );
			},
			$text
		);
	}

	/** Coraza's integer reading of an operand: a leading integer, else 0. */
	private static function number( string $value ): int {
		return 1 === preg_match( '/^\s*([+-]?\d+)/', $value, $digits ) ? (int) $digits[1] : 0;
	}

	private static function compare( string $op, int $value, int $operand ): bool {
		switch ( $op ) {
			case 'eq':
				return $value === $operand;
			case 'ge':
				return $value >= $operand;
			case 'gt':
				return $value > $operand;
			case 'lt':
				return $value < $operand;
			default:
				return $value <= $operand;
		}
	}

	/**
	 * Whether any byte of the value lies outside every allowed range.
	 *
	 * @param array<mixed> $ranges List of `[lo, hi]`.
	 */
	private static function outside_ranges( string $value, array $ranges ): bool {
		$allowed = array();
		foreach ( $ranges as $range ) {
			if ( is_array( $range ) && 2 === count( $range ) ) {
				for ( $byte = (int) $range[0]; $byte <= (int) $range[1]; $byte++ ) {
					$allowed[ $byte ] = true;
				}
			}
		}

		$present = count_chars( $value, 1 );
		if ( ! is_array( $present ) ) {
			return false;
		}

		foreach ( array_keys( $present ) as $byte ) {
			if ( ! isset( $allowed[ $byte ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A rule's outcome.
	 *
	 * @return array{count:int, var:string, key:string, value:string, matched:string, error:int|null}
	 */
	private static function result( int $count, string $label, string $key, string $value, string $matched, ?int $error ): array {
		return array(
			'count'   => $count,
			'var'     => $label,
			'key'     => $key,
			'value'   => $value,
			'matched' => $matched,
			'error'   => $error,
		);
	}
}
