<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

// Exception messages here are plain text for the JSON answer, never HTML output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * What Find and replace looks for and what it puts in its place (Tools → Database,
 * TM-3009), compiled once from the form and applied to one cell at a time.
 *
 * Every mode is one PCRE pattern, so plain text, Match case, Whole words only and a
 * regular expression share one code path and one first-match report:
 * - plain text is quoted; with Match case off the pattern takes `i` and `u`, so letters
 *   beyond ASCII fold too;
 * - in plain mode the JSON-escaped form of the term (`http:\/\/…`, what `json_encode()`
 *   writes without the quotes) is an alternative of the same pattern and is replaced by
 *   the JSON-escaped replacement, so a URL inside a JSON blob moves with the rest;
 * - Whole words only wraps the term in look-arounds over Unicode letters, digits and `_`
 *   (`\b` knows ASCII only);
 * - a regular expression is typed without delimiters; `chr(1)` is the delimiter, so no
 *   character needs escaping and input holding it is refused. `$1`, `${1}` and `\1` in the
 *   replacement are its groups. One that matches empty text is refused too: it would
 *   insert the replacement between every two characters.
 *
 * A cell the pattern cannot run on — not valid UTF-8 under `u`, or past PCRE's backtrack
 * limit — is reported and left alone, never written half-replaced.
 */
final class ReplacePattern {

	/** The cell is not valid UTF-8, which the pattern needs. */
	public const INVALID_TEXT = 'invalid_text';

	/** PCRE gave up on the cell (backtrack or recursion limit). */
	public const PATTERN_ERROR = 'pattern_error';

	private const DELIMITER = "\x01";

	/** Letters, digits and `_` on neither side: a whole word. */
	private const WORD_START = '(?<![\p{L}\p{N}_])';
	private const WORD_END   = '(?![\p{L}\p{N}_])';

	/** @var string */
	private $pattern;

	/** @var string */
	private $replacement;

	/** @var string|null The JSON-escaped replacement, in plain mode with a JSON form. */
	private $json_replacement;

	/** @var bool */
	private $regex;

	/** @var bool */
	private $serialized;

	private function __construct( string $pattern, string $replacement, ?string $json_replacement, bool $regex, bool $serialized ) {
		$this->pattern          = $pattern;
		$this->replacement      = $replacement;
		$this->json_replacement = $json_replacement;
		$this->regex            = $regex;
		$this->serialized       = $serialized;
	}

	/**
	 * Compile the form.
	 *
	 * @param array{find:string,replace:string,match_case:bool,whole_words:bool,regex:bool,serialized:bool} $params
	 * @throws \InvalidArgumentException With the sentence the form shows under Find.
	 */
	public static function compile( array $params ): self {
		$find    = (string) $params['find'];
		$replace = (string) $params['replace'];
		$regex   = (bool) $params['regex'];
		if ( '' === $find ) {
			throw new \InvalidArgumentException( __( 'Enter the text to find', 'durabl' ) );
		}
		if ( $regex && false !== strpos( $find, self::DELIMITER ) ) {
			throw new \InvalidArgumentException( __( 'The regular expression contains a character that is not allowed', 'durabl' ) );
		}

		$json      = null;
		$json_with = null;
		if ( ! $regex ) {
			$json = self::json_form( $find );
			if ( $json === $find ) {
				$json = null;
			}
			$json_with = null !== $json ? self::json_form( $replace ) : null;
			if ( null === $json_with ) {
				$json = null;
			}
		}

		$body = $regex ? $find : preg_quote( $find, self::DELIMITER );
		if ( null !== $json ) {
			$body = '(?:' . $body . ')|(?<json>' . preg_quote( $json, self::DELIMITER ) . ')';
		}
		if ( ! empty( $params['whole_words'] ) ) {
			$body = self::WORD_START . '(?:' . $body . ')' . self::WORD_END;
		}

		$unicode = $regex || ! empty( $params['whole_words'] ) || empty( $params['match_case'] );
		$flags   = ( $unicode ? 'u' : '' ) . ( empty( $params['match_case'] ) ? 'i' : '' );
		$pattern = self::DELIMITER . $body . self::DELIMITER . $flags;

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the compile warning is read back below
		$probe = @preg_match( $pattern, '' );
		if ( false === $probe ) {
			$error = error_get_last();
			$why   = is_array( $error ) ? preg_replace( '/^preg_match\(\):\s*(?:Compilation failed:\s*)?/', '', $error['message'] ) : '';
			throw new \InvalidArgumentException(
				'' !== (string) $why
					/* translators: %s: the regular expression engine's explanation. */
					? sprintf( __( 'The regular expression is not valid: %s', 'durabl' ), $why )
					: __( 'The regular expression is not valid', 'durabl' )
			);
		}
		if ( 1 === $probe ) {
			throw new \InvalidArgumentException( __( 'The regular expression matches empty text. Make it match at least one character.', 'durabl' ) );
		}

		return new self( $pattern, $replace, $json_with, $regex, ! empty( $params['serialized'] ) );
	}

	/**
	 * What a `LIKE` must find in a cell for the pattern to have a chance there: the term and
	 * its JSON-escaped form. None for a regular expression, which SQL cannot pre-select for.
	 *
	 * @param array<string,mixed> $params
	 * @return string[]
	 */
	public static function like_terms( array $params ): array {
		if ( ! empty( $params['regex'] ) || '' === (string) $params['find'] ) {
			return array();
		}

		$terms = array( (string) $params['find'] );
		$json  = self::json_form( (string) $params['find'] );
		if ( null !== $json && $json !== $terms[0] ) {
			$terms[] = $json;
		}

		return $terms;
	}

	/**
	 * The cell's new value: serialized values through {@see SerializedText} when Handle
	 * serialized data is on, everything else as text.
	 *
	 * @return array{value:string,count:int,first:array<string,mixed>|null}|string The result,
	 *         or the reason the cell is left alone.
	 */
	public function apply( string $value ) {
		if ( $this->serialized && SerializedText::looks_serialized( $value ) ) {
			return SerializedText::rewrite( $value, array( $this, 'replace' ) );
		}

		return $this->replace( $value );
	}

	/**
	 * Replace in one string as text.
	 *
	 * @return array{value:string,count:int,first:array{old_offset:int,old_length:int,new_offset:int,new_length:int,header:null}|null}|string
	 *         The result — `first` is where the first match was and how long its
	 *         replacement is — or {@see self::INVALID_TEXT} / {@see self::PATTERN_ERROR}.
	 */
	public function replace( string $subject ) {
		if ( 1 !== preg_match( $this->pattern, $subject, $match, PREG_OFFSET_CAPTURE ) ) {
			return null === $this->failure() ? self::unchanged( $subject ) : (string) $this->failure();
		}

		$first = null;
		$value = preg_replace_callback(
			$this->pattern,
			function ( array $groups ) use ( &$first ): string {
				$json = null !== $this->json_replacement && isset( $groups['json'] ) && '' !== $groups['json'];
				$with = $json ? (string) $this->json_replacement : $this->expand( $groups );
				if ( null === $first ) {
					$first = strlen( $with );
				}

				return $with;
			},
			$subject,
			-1,
			$count
		);
		if ( null === $value ) {
			return (string) $this->failure();
		}

		return array(
			'value' => $value,
			'count' => $count,
			'first' => array(
				'old_offset' => (int) $match[0][1],
				'old_length' => strlen( (string) $match[0][0] ),
				'new_offset' => (int) $match[0][1],
				'new_length' => (int) $first,
				'header'     => null,
			),
		);
	}

	/**
	 * What a match is replaced with: the replacement as typed, or in regex mode with its
	 * group references filled in.
	 *
	 * @param array<int|string,string> $groups
	 */
	private function expand( array $groups ): string {
		if ( ! $this->regex ) {
			return $this->replacement;
		}

		return (string) preg_replace_callback(
			'/\$\{(\d{1,2})\}|\$(\d{1,2})|\\\\(\d{1,2})/',
			static function ( array $reference ) use ( $groups ): string {
				$index = (int) ( '' !== $reference[1] ? $reference[1] : ( '' !== ( $reference[2] ?? '' ) ? $reference[2] : ( $reference[3] ?? '' ) ) );

				return (string) ( $groups[ $index ] ?? '' );
			},
			$this->replacement
		);
	}

	/** Why the last match failed, or null when it simply found nothing. */
	private function failure(): ?string {
		$error = preg_last_error();
		if ( PREG_NO_ERROR === $error ) {
			return null;
		}

		return PREG_BAD_UTF8_ERROR === $error || PREG_BAD_UTF8_OFFSET_ERROR === $error ? self::INVALID_TEXT : self::PATTERN_ERROR;
	}

	/**
	 * A string with nothing replaced.
	 *
	 * @return array{value:string,count:int,first:null}
	 */
	private static function unchanged( string $subject ): array {
		return array(
			'value' => $subject,
			'count' => 0,
			'first' => null,
		);
	}

	/** A string as `json_encode()` writes it, without the quotes; null when it cannot. */
	private static function json_form( string $text ): ?string {
		$json = json_encode( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- the exact escaping json_encode() applies is what is searched for

		return is_string( $json ) ? (string) substr( $json, 1, -1 ) : null;
	}
}
