<?php
namespace Durabl\Plugin\Waf\OWASP\Transform;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

class TransformPipeline {

	public const NONE                 = 'none';
	public const URL_DECODE_UNI       = 'urlDecodeUni';
	public const HTML_ENTITY_DECODE   = 'htmlEntityDecode';
	public const UTF8_TO_UNICODE      = 'utf8toUnicode';
	public const REMOVE_NULLS         = 'removeNulls';
	public const CMD_LINE             = 'cmdLine';
	public const COMPRESS_WHITESPACE  = 'compressWhitespace';
	public const CSS_DECODE           = 'cssDecode';
	public const ESCAPE_SEQ_DECODE    = 'escapeSeqDecode';
	public const JS_DECODE            = 'jsDecode';
	public const NORMALIZE_PATH       = 'normalizePath';
	public const NORMALIZE_PATH_WIN   = 'normalizePathWin';
	public const LOWERCASE            = 'lowercase';
	public const REMOVE_COMMENTS_CHAR = 'removeCommentsChar';
	public const REMOVE_WHITESPACE    = 'removeWhitespace';
	public const REPLACE_COMMENTS     = 'replaceComments';
	public const BASE64_DECODE        = 'base64Decode';
	public const LENGTH               = 'length';

	/**
	 * A value shorter than this is transformed again for every rule rather than remembered: it is
	 * cheap, and a request carries many of them.
	 */
	public const MEMO_MIN_BYTES = 4096;

	/**
	 * The most bytes of transformed values the pipeline remembers for one request. A 4 MiB body of
	 * Cyrillic text (the trusted body limit) becomes 12 MiB after `utf8toUnicode`, and about 2 MiB
	 * after each later step of the cross-site scripting chains, which twenty and more rules share.
	 */
	public const MEMO_MAX_BYTES = 33554432;

	/**
	 * The transformed values of long inputs: chain prefix (the transform names, each after a comma)
	 * => input => the value after that prefix. Every transform is a function of its input alone, so
	 * a prefix that several rules share (`utf8toUnicode,urlDecodeUni` opens 32 links) is computed once
	 * per input and request. A failed step is never remembered.
	 *
	 * @var array<string, array<string, string>>
	 */
	private $memo = array();

	/**
	 * A run `utf8toUnicode` leaves as it is: continuation bytes no lead byte opens, or a lead byte
	 * followed by more or fewer continuation bytes than its sequence takes.
	 */
	private const UNDECODABLE = '(?<![\x80-\xF4])[\x80-\xBF]++|(?:[\xC0-\xDF](?:[\x80-\xBF]{2,})?|[\xE0-\xEF](?:[\x80-\xBF]?|[\x80-\xBF]{3,})|[\xF0-\xF4](?:[\x80-\xBF]{0,2}|[\x80-\xBF]{4,}))(?![\x80-\xBF])';

	/** Joins the segments of one batch of {@see self::utf8_to_unicode()}: a lead byte no run of a segment can take. */
	private const SEGMENT_SEPARATOR = "\xC0";

	/** The bytes of a value one batch of {@see self::utf8_to_unicode()} covers. */
	private const SEGMENT_BATCH_BYTES = 16384;

	/** @var int The bytes {@see self::$memo} holds. */
	private $memo_bytes = 0;

	/**
	 * Apply SecRule-style transformations in their configured order.
	 *
	 * @param string[] $transforms
	 */
	public function apply( string $value, array $transforms, ?int &$engine_error = null ): string {
		$results = $this->run( $value, $transforms, $engine_error );

		// On a failed step this is the last value the engine did produce: see run().
		return (string) end( $results );
	}

	/**
	 * Apply transforms and return the value after every step, including the
	 * untransformed input. Used by rules with multiMatch semantics, where the
	 * regex must be evaluated against the input and after each transformation.
	 *
	 * @param string[] $transforms
	 * @return string[]
	 */
	public function apply_steps( string $value, array $transforms, ?int &$engine_error = null ): array {
		return $this->run( $value, $transforms, $engine_error );
	}

	/**
	 * The input and its value after every step, each step read from the memo when an earlier rule
	 * computed it for the same input.
	 *
	 * When a step's own PCRE call fails there is no transformed value to match: the error is
	 * reported and the steps stop there. Collapsing the failure to '' was a fail-open (TM-2569):
	 * an empty candidate matches nothing, so the rule scored zero and looked like a clean pass. The
	 * values produced before the failing step stay in the list, so a payload one of them already
	 * exposes is still matched, and a genuine match on the input or an earlier step still wins.
	 *
	 * @param string[] $transforms
	 * @return non-empty-list<string>
	 */
	private function run( string $value, array $transforms, ?int &$engine_error ): array {
		$engine_error = null;
		$results      = array( $value );
		$memoise      = strlen( $value ) >= self::MEMO_MIN_BYTES;
		$current      = $value;
		$prefix       = '';

		foreach ( $transforms as $transform ) {
			if ( self::NONE === $transform ) {
				continue;
			}

			$prefix .= ',' . $transform;
			if ( $memoise && isset( $this->memo[ $prefix ][ $value ] ) ) {
				$current   = $this->memo[ $prefix ][ $value ];
				$results[] = $current;
				continue;
			}

			$step = $this->apply_one( $current, $transform );
			if ( null === $step ) {
				$engine_error = preg_last_error();
				return $results;
			}

			$current   = $step;
			$results[] = $current;
			if ( $memoise && $this->memo_bytes + strlen( $current ) <= self::MEMO_MAX_BYTES ) {
				$this->memo[ $prefix ][ $value ] = $current;
				$this->memo_bytes               += strlen( $current );
			}
		}

		return $results;
	}

	/**
	 * Apply one transform, or return null when its own PCRE call failed.
	 *
	 * Null is an engine failure, never an empty result: the callers turn it into
	 * the same ENGINE-ERROR OWASPFirewall::matches_value() reports for a failing
	 * preg_match(), so the rule is scored rather than silently dropped.
	 */
	private function apply_one( string $value, string $transform ): ?string {
		switch ( $transform ) {
			case self::URL_DECODE_UNI:
				return $this->url_decode_uni( $value );
			case self::HTML_ENTITY_DECODE:
				return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			case self::UTF8_TO_UNICODE:
				return $this->utf8_to_unicode( $value );
			case self::REMOVE_NULLS:
				return str_replace( "\0", '', $value );
			case self::CMD_LINE:
				return $this->cmd_line( $value );
			case self::COMPRESS_WHITESPACE:
				return $this->compress_whitespace( $value );
			case self::CSS_DECODE:
				return $this->css_decode( $value );
			case self::ESCAPE_SEQ_DECODE:
				return $this->escape_seq_decode( $value );
			case self::JS_DECODE:
				return $this->js_decode( $value );
			case self::NORMALIZE_PATH:
				return $this->normalize_path( $value, false );
			case self::NORMALIZE_PATH_WIN:
				return $this->normalize_path( $value, true );
			case self::LOWERCASE:
				return strtolower( $value );
			case self::REMOVE_COMMENTS_CHAR:
				return $this->remove_comments_char( $value );
			case self::REMOVE_WHITESPACE:
				return preg_replace( '/\s+/', '', $value );
			case self::REPLACE_COMMENTS:
				return $this->replace_comments( $value );
			case self::BASE64_DECODE:
				return $this->base64_decode( $value );
			case self::LENGTH:
				// The value's length in bytes, as CRS compares it with a limit (`t:length`).
				return (string) strlen( $value );
			default:
				throw new \InvalidArgumentException( sprintf( 'Unknown OWASP transform: %s', esc_html( $transform ) ) );
		}
	}

	/**
	 * `t:urlDecodeUni`: every `%uXXXX` becomes one byte ({@see self::unicode_codepoint_to_byte()}),
	 * then the value is URL-decoded.
	 *
	 * The byte is the code point's low byte, except for the full-width forms U+FF01 to U+FF5E, so
	 * `%uXXYY` can become `%YY` and leave the decoding to `urldecode()` with no callback per sequence
	 * (0.33 s per MiB of `utf8toUnicode` output, which every link with that transform reads next).
	 * That is the same value unless a byte the first step writes is read again by the second: a `%`
	 * or `+` written (a low byte of 0x25 or 0x2B), or a written byte completing a `%` escape that the
	 * value opens just before (`%%u0034…`, `%4%u0031`). Those values, and the full-width range, take
	 * the callback.
	 */
	private function url_decode_uni( string $value ): ?string {
		$reread = preg_match( '/%[0-9a-fA-F]?%u[0-9a-fA-F]{4}|%u[0-9a-fA-F]{2}(?:25|2[bB])|%u[fF]{2}[0-5][0-9a-fA-F]/', $value );
		if ( 0 === $reread ) {
			$value = preg_replace( '/%u[0-9a-fA-F]{2}([0-9a-fA-F]{2})/', '%$1', $value );

			return null === $value ? null : urldecode( $value );
		}
		if ( false === $reread ) {
			return null;
		}

		$value = preg_replace_callback(
			'/%u([0-9a-fA-F]{4})/',
			function ( array $m ): string {
				return chr( $this->unicode_codepoint_to_byte( (int) hexdec( $m[1] ) ) );
			},
			$value
		);

		return null === $value ? null : urldecode( $value );
	}

	/**
	 * `t:utf8toUnicode`: every run of a byte from 0x80 to 0xF4 and the continuation bytes after it
	 * becomes `%uXXXX` (lower-case hex, at least four digits) when it is a two-, three- or four-byte
	 * sequence {@see self::utf8_codepoint()} decodes, and stays as it is otherwise.
	 *
	 * One callback per run took 0.39 s per MiB of Cyrillic, paid again by each of the 32 links that
	 * carry the transform. The runs are read in segments instead: a segment is what lies between the
	 * runs that do not decode and the continuation bytes no lead byte opens, which stay as they are,
	 * as before; it holds ASCII, bytes 0xF5 to 0xFF (no run, left as they are) and runs that decode (a
	 * lead byte followed by exactly the continuation bytes its sequence takes).
	 * Inside a segment the three- and four-byte runs are replaced first, then the two-byte runs from
	 * a table. A value that is valid UTF-8 is one segment.
	 */
	private function utf8_to_unicode( string $value ): ?string {
		$high = preg_match( '/[\x80-\xFF]/', $value );
		if ( 1 !== $high ) {
			return 0 === $high ? $value : null;
		}
		if ( 1 === preg_match( '//u', $value ) ) {
			return $this->utf8_segment_to_unicode( $value );
		}

		// The runs that do not decode, and the continuation bytes no lead byte opens, separate the
		// segments: each is a whole run, so a segment starts and ends on a run boundary. They stay as
		// they are, and so do the bytes 0xF5 to 0xFF, which no run contains, and the ASCII bytes between
		// them, so one match takes a stretch of up to 64 such units (a value of nothing else, such as
		// Windows-1251 text, is read in few calls). The value is read once, from left to right.
		//
		// The segments are converted in batches of about SEGMENT_BATCH_BYTES of the value, never one
		// by one: each `strtr()` call costs about 3.4 µs for its table whatever the segment's length,
		// so a value alternating runs that decode with runs that do not (`\xC3\xA9\xC3` repeated, one
		// segment every three bytes) took 1.3 s per MiB in one call the deadline cannot interrupt.
		// A batch joins its segments with SEGMENT_SEPARATOR, which no conversion touches: it is
		// neither a continuation byte nor a lead byte that one follows, since every segment ends with
		// a whole run and starts with a byte that is not a continuation, and a converted segment holds
		// no byte from 0x80 to 0xF4, so the separators are exactly where the batch splits again.
		// The memory is the answer's and one batch's, whatever the number of runs.
		$answer    = '';
		$segments  = '';
		$stretches = array();
		$batch_at  = 0;
		$offset    = 0;
		$length    = strlen( $value );
		while ( $offset < $length ) {
			$found = preg_match(
				'/(?:' . self::UNDECODABLE . '|[\xF5-\xFF]++)(?:' . self::UNDECODABLE . '|[\x00-\x7F\xF5-\xFF]++){0,63}+/',
				$value,
				$stretch,
				PREG_OFFSET_CAPTURE,
				$offset
			);
			if ( false === $found ) {
				return null;
			}
			$at          = 1 === $found ? (int) $stretch[0][1] : $length;
			$segments   .= ( array() === $stretches ? '' : self::SEGMENT_SEPARATOR ) . (string) substr( $value, $offset, $at - $offset );
			$stretches[] = 1 === $found ? $stretch[0][0] : '';
			$offset      = 1 === $found ? $at + strlen( $stretch[0][0] ) : $length;
			if ( $offset - $batch_at >= self::SEGMENT_BATCH_BYTES || $offset >= $length ) {
				$batch = $this->utf8_batch_to_unicode( $segments, $stretches );
				if ( null === $batch ) {
					return null;
				}
				$answer   .= $batch;
				$segments  = '';
				$stretches = array();
				$batch_at  = $offset;
			}
		}

		return $answer;
	}

	/**
	 * A batch of {@see self::utf8_to_unicode()}: the segments joined by {@see self::SEGMENT_SEPARATOR},
	 * and the stretch that follows each of them ('' after the last segment of the value).
	 *
	 * @param string[] $stretches
	 */
	private function utf8_batch_to_unicode( string $segments, array $stretches ): ?string {
		$converted = $this->utf8_segment_to_unicode( $segments );
		if ( null === $converted ) {
			return null;
		}
		$parts = explode( self::SEGMENT_SEPARATOR, $converted );
		if ( count( $parts ) !== count( $stretches ) ) {
			return null;
		}
		$answer = '';
		foreach ( $stretches as $i => $stretch ) {
			$answer .= $parts[ $i ] . $stretch;
		}

		return $answer;
	}

	/**
	 * A segment of {@see self::utf8_to_unicode()}: ASCII and runs that decode, nothing else.
	 */
	private function utf8_segment_to_unicode( string $segment ): ?string {
		$segment = preg_replace_callback(
			'/[\xE0-\xF4][\x80-\xBF]{2,3}/',
			function ( array $m ): string {
				return sprintf( '%%u%04x', (int) $this->utf8_codepoint( $m[0] ) );
			},
			$segment
		);

		return null === $segment ? null : strtr( $segment, self::two_byte_table() );
	}

	/**
	 * Every two-byte sequence {@see self::utf8_codepoint()} decodes (lead 0xC0 to 0xDF, overlong
	 * forms included) => its `%uXXXX` form.
	 *
	 * @return array<string, string>
	 */
	private static function two_byte_table(): array {
		static $table = null;
		if ( null === $table ) {
			$table = array();
			for ( $lead = 0xC0; $lead <= 0xDF; $lead++ ) {
				for ( $next = 0x80; $next <= 0xBF; $next++ ) {
					$table[ chr( $lead ) . chr( $next ) ] = sprintf( '%%u%04x', ( ( $lead & 0x1F ) << 6 ) | ( $next & 0x3F ) );
				}
			}
		}

		return $table;
	}

	private function cmd_line( string $value ): ?string {
		$value = str_replace( array( '\\', '"', "'", '^' ), '', $value );

		$value = preg_replace( '/(?<![\s\x0b])[\s\x0b]++([\/\(])/', '$1', $value );
		if ( null === $value ) {
			return null;
		}

		$value = str_replace( array( ',', ';' ), ' ', $value );
		$value = preg_replace( '/[\s\x0b]+/', ' ', $value );

		return null === $value ? null : strtolower( $value );
	}

	private function compress_whitespace( string $value ): ?string {
		return preg_replace( '/[\s\x0b]+/', ' ', $value );
	}

	private function css_decode( string $value ): ?string {
		return preg_replace_callback(
			'/\\\\([0-9a-fA-F]{1,6}\s?|.)/s',
			function ( array $m ): string {
				if ( 1 === preg_match( '/^[0-9a-fA-F]/', $m[1] ) ) {
					return $this->codepoint_to_utf8( (int) hexdec( trim( $m[1] ) ) );
				}

				return substr( $m[1], 0, 1 );
			},
			$value
		);
	}

	/**
	 * ANSI C escapes decoded as Coraza decodes them (`escapeSeqDecode`, after ModSecurity):
	 * `\a \b \f \n \r \t \v \\ \? \' \"`, `\xHH`/`\XHH`, one to three octal digits
	 * (low byte kept), and any other escaped byte stands for itself — the backslash is
	 * dropped, so `wh\oam\i` reads `whoami` as a shell would. A trailing backslash stays.
	 * A byte scan, so it has no PCRE failure path.
	 */
	private function escape_seq_decode( string $value ): string {
		$next = strpos( $value, '\\' );
		if ( false === $next ) {
			return $value;
		}

		$simple = array(
			'a'  => "\x07",
			'b'  => "\x08",
			'f'  => "\f",
			'n'  => "\n",
			'r'  => "\r",
			't'  => "\t",
			'v'  => "\v",
			'\\' => '\\',
			'?'  => '?',
			"'"  => "'",
			'"'  => '"',
		);
		$length = strlen( $value );
		$out    = (string) substr( $value, 0, $next );
		$i      = $next;

		while ( $i < $length ) {
			if ( '\\' !== $value[ $i ] || $i + 1 >= $length ) {
				$next = strpos( $value, '\\', $i + 1 );
				$end  = false === $next ? $length : $next;
				$out .= (string) substr( $value, $i, $end - $i );
				$i    = $end;
				continue;
			}

			$escaped = $value[ $i + 1 ];
			if ( isset( $simple[ $escaped ] ) ) {
				$out .= $simple[ $escaped ];
				$i   += 2;
			} elseif ( ( 'x' === $escaped || 'X' === $escaped ) && $i + 3 < $length && ctype_xdigit( (string) substr( $value, $i + 2, 2 ) ) ) {
				$out .= chr( (int) hexdec( (string) substr( $value, $i + 2, 2 ) ) );
				$i   += 4;
			} elseif ( $escaped >= '0' && $escaped <= '7' ) {
				$digits = 1;
				while ( $digits < 3 && $i + 1 + $digits < $length && $value[ $i + 1 + $digits ] >= '0' && $value[ $i + 1 + $digits ] <= '7' ) {
					++$digits;
				}
				$out .= chr( (int) octdec( (string) substr( $value, $i + 1, $digits ) ) & 0xFF );
				$i   += 1 + $digits;
			} else {
				$out .= $escaped;
				$i   += 2;
			}
		}

		return $out;
	}

	private function js_decode( string $value ): ?string {
		return preg_replace_callback(
			'/\\\\(?:u([0-9a-fA-F]{4})|x([0-9a-fA-F]{2})|([nrtbfv\\\\\'"]))/',
			function ( array $m ): string {
				// Group 1 is always present: an unmatched group before a matched one is ''.
				if ( '' !== $m[1] ) {
					return $this->codepoint_to_utf8( (int) hexdec( $m[1] ) );
				}

				// Group 1 did not match, so group 2 or 3 did, and group 2 is present.
				if ( '' !== $m[2] ) {
					return chr( (int) hexdec( $m[2] ) );
				}

				$escapes = array(
					'n'  => "\n",
					'r'  => "\r",
					't'  => "\t",
					'b'  => "\x08",
					'f'  => "\f",
					'v'  => "\v",
					'\\' => '\\',
					"'"  => "'",
					'"'  => '"',
				);

				// Only group 3 is left, and its class lists exactly the keys above.
				return $escapes[ $m[3] ];
			},
			$value
		);
	}

	private function normalize_path( string $value, bool $windows ): string {
		if ( $windows ) {
			$value = str_replace( '\\', '/', $value );
		}

		$prefix      = '';
		$is_absolute = Str::starts_with( $value, '/' );

		if ( 1 === preg_match( '/^[A-Za-z]:/', $value, $m ) ) {
			$prefix      = $m[0];
			$value       = (string) substr( $value, 2 );
			$is_absolute = Str::starts_with( $value, '/' );
		}

		$segments = array();

		foreach ( explode( '/', $value ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}

			if ( '..' === $segment ) {
				if ( ! empty( $segments ) && '..' !== end( $segments ) ) {
					array_pop( $segments );
					continue;
				}

				if ( ! $is_absolute ) {
					$segments[] = $segment;
				}

				continue;
			}

			$segments[] = $segment;
		}

		$normalized = implode( '/', $segments );

		if ( $is_absolute ) {
			$normalized = '/' . $normalized;
		}

		return $prefix . $normalized;
	}

	private function remove_comments_char( string $value ): string {
		return str_replace( array( '/*', '*/', '--', '#', ';' ), '', $value );
	}

	/**
	 * Unrolled-loop form, not the obvious lazy `.*?` one.
	 *
	 * On an unterminated comment opener the lazy scan backtracks once per remaining
	 * character and exhausts `pcre.backtrack_limit` at ~1,000,000 of them — and
	 * `Request::MAX_BODY_BYTES` truncates a body to exactly 1 MiB, so *every*
	 * oversized body landed inside that window. Six paranoia-level-1 CRITICAL
	 * rules carry this transform, so one failure became six. This form is linear
	 * and matches the same substrings.
	 */
	private function replace_comments( string $value ): ?string {
		return preg_replace( '~/\*[^*]*\*+(?:[^/*][^*]*\*+)*/~', ' ', $value );
	}

	private function base64_decode( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Implements the explicit CRS t:base64Decode transform.
		$decoded = base64_decode( trim( $value ), true );

		return false === $decoded ? $value : $decoded;
	}

	private function unicode_codepoint_to_byte( int $codepoint ): int {
		if ( $codepoint >= 0xFF01 && $codepoint <= 0xFF5E ) {
			return $codepoint - 0xFEE0;
		}

		return $codepoint & 0xFF;
	}

	private function codepoint_to_utf8( int $codepoint ): string {
		if ( $codepoint <= 0x7F ) {
			return chr( $codepoint );
		}

		if ( $codepoint <= 0x7FF ) {
			return chr( 0xC0 | ( $codepoint >> 6 ) ) . chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		if ( $codepoint <= 0xFFFF ) {
			return chr( 0xE0 | ( $codepoint >> 12 ) )
				. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		if ( $codepoint <= 0x10FFFF ) {
			return chr( 0xF0 | ( $codepoint >> 18 ) )
				. chr( 0x80 | ( ( $codepoint >> 12 ) & 0x3F ) )
				. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		return '';
	}

	private function utf8_codepoint( string $value ): ?int {
		$bytes = unpack( 'C*', $value );
		if ( false === $bytes ) {
			return null;
		}

		$bytes = array_values( $bytes );
		$count = count( $bytes );

		if ( 2 === $count && ( $bytes[0] & 0xE0 ) === 0xC0 ) {
			return ( ( $bytes[0] & 0x1F ) << 6 ) | ( $bytes[1] & 0x3F );
		}

		if ( 3 === $count && ( $bytes[0] & 0xF0 ) === 0xE0 ) {
			return ( ( $bytes[0] & 0x0F ) << 12 ) | ( ( $bytes[1] & 0x3F ) << 6 ) | ( $bytes[2] & 0x3F );
		}

		if ( 4 === $count && ( $bytes[0] & 0xF8 ) === 0xF0 ) {
			return ( ( $bytes[0] & 0x07 ) << 18 ) | ( ( $bytes[1] & 0x3F ) << 12 ) | ( ( $bytes[2] & 0x3F ) << 6 ) | ( $bytes[3] & 0x3F );
		}

		return null;
	}
}
