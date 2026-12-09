<?php
/**
 * SQL injection detection: a byte-level port of libinjection-go v0.3.7.
 *
 * The library libinjection-go (https://github.com/corazawaf/libinjection-go) is what the edge's Coraza
 * calls for `@detectSQLi`; it is a Go port of libinjection by Nick Galbreath. This file follows its
 * `sqli.go`, `sqli_parse.go`, `sqli_helpers.go` and `sqli_token.go` function by function, so that
 * the plugin and the edge answer alike. The keyword and fingerprint map is generated
 * (`resources/libinjection/sqli-keywords.php`, `make libinjection-php`).
 *
 * Copyright (c) 2022-Present, Coraza
 * All rights reserved.
 *
 * Redistribution and use in source and binary forms, with or without modification, are permitted
 * provided that the conditions of the BSD 3-Clause licence in the LICENSE file beside this one are
 * met: the copyright notice and the disclaimer are retained, and the names of Coraza and its
 * contributors are not used to endorse or promote derived products. THIS SOFTWARE IS PROVIDED "AS
 * IS", WITHOUT WARRANTY OF ANY KIND; see the LICENSE file for the full text.
 *
 * Conventions of the port: PHP strings are byte strings, so every index is a byte index, as in Go.
 * A token is an array (a value, as Go's struct is) with the keys `pos`, `len`, `count`, `cat`,
 * `open`, `close` and `val`; an empty string stands for Go's zero byte in `cat`, `open` and
 * `close`. Every scan runs forward only, so the cost is linear in the input (see
 * GHSA-974q-67pr-5pc2, the quadratic string-literal scan fixed in v0.3.3).
 *
 * @package Durabl
 */

namespace Durabl\Plugin\Waf\OWASP\Libinjection;

defined( 'ABSPATH' ) || exit;

final class Sqli {

	private const FLAG_QUOTE_NONE   = 1;
	private const FLAG_QUOTE_SINGLE = 2;
	private const FLAG_QUOTE_DOUBLE = 4;
	private const FLAG_SQL_ANSI     = 8;
	private const FLAG_SQL_MYSQL    = 16;

	private const MAX_TOKENS = 5;
	private const TOKEN_SIZE = 32;

	private const LOWER = 'abcdefghijklmnopqrstuvwxyz';
	private const UPPER = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/** Characters that end a bare word (Go's `wordAcceptTable`): the space, the punctuation, 0xA0 and NUL. */
	private const WORD_STOP = " []{}<>:\\?=@!#~+-*/&|^%(),';\t\n\v\f\r\"\xA0\0";

	/** Characters that end a variable name (`varAcceptTable`). */
	private const VAR_STOP = " <>:\\?=@!#~+-*/&|^%(),';\t\n\v\f\r'`\"";

	/** @var array<string, string>|null The keyword map. */
	private static $keywords;

	/** @var array<int, int>|null Byte => parser code. */
	private static $dispatch;

	/** @var string */
	private $in = '';

	/** @var int */
	private $n = 0;

	/** @var int */
	private $flags = 0;

	/** @var int */
	private $pos = 0;

	/** @var array<int, array<string, mixed>> Eight tokens: one beyond the maximum decides the type of the previous. */
	private $tv = array();

	/** @var int Index in `$tv` of the token being filled (Go's `current`). */
	private $cur = 0;

	/** @var string */
	private $fp = '';

	/** @var int */
	private $stats_comment_ddx = 0;

	/** @var int */
	private $stats_comment_hash = 0;

	/** @var int */
	private $stats_folds = 0;

	/** @var int */
	private $stats_tokens = 0;

	/**
	 * Whether the input is SQL injection.
	 */
	public static function is_sqli( string $input ): bool {
		$state = new self();
		$state->init( $input, 0 );
		return $state->check();
	}

	/**
	 * The fingerprint of the input when it is SQL injection, else an empty string.
	 */
	public static function fingerprint( string $input ): string {
		$state = new self();
		$state->init( $input, 0 );
		return $state->check() ? $state->fp : '';
	}

	/**
	 * The tokens of the input before folding, one `type value` line each (the corpus' `tokens` format).
	 *
	 * @param int $flags FLAG_* mask; the public values are 1 none, 2 single, 4 double, 8 ANSI, 16 MySQL.
	 * @return string[]
	 */
	public static function tokens( string $input, int $flags ): array {
		$state = new self();
		$state->init( $input, $flags );
		$out = array();
		while ( $state->tokenize() ) {
			$out[] = $state->print_token( $state->tv[ $state->cur ] );
		}
		return $out;
	}

	/**
	 * The tokens of the input after folding (the corpus' `folding` format).
	 *
	 * @return string[]
	 */
	public static function folded( string $input, int $flags ): array {
		$state = new self();
		$state->init( $input, $flags );
		$count = $state->fold();
		$out   = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$out[] = $state->print_token( $state->tv[ $i ] );
		}
		return $out;
	}

	/**
	 * One token as the corpus prints it: its type, a space and its value.
	 *
	 * @param array<string, mixed> $t
	 */
	private function print_token( array $t ): string {
		$value = $t['val'];
		if ( 's' === $t['cat'] ) {
			$text = $t['open'] . $value . $t['close'];
		} elseif ( 'v' === $t['cat'] ) {
			$text = ( 1 === $t['count'] ? '@' : ( 2 === $t['count'] ? '@@' : '' ) ) . $t['open'] . $value . $t['close'];
		} else {
			$text = $value;
		}
		return rtrim( $t['cat'] . ' ' . $text, "\n\r" );
	}

	/**
	 * The keyword map, loaded once.
	 *
	 * @return array<string, string>
	 */
	private static function keywords(): array {
		if ( null === self::$keywords ) {
			self::$keywords = require dirname( __DIR__, 4 ) . '/resources/libinjection/sqli-keywords.php';
		}
		return self::$keywords;
	}

	private function init( string $input, int $flags ): void {
		if ( 0 === $flags ) {
			$flags = self::FLAG_QUOTE_NONE | self::FLAG_SQL_ANSI;
		}
		$this->in                 = $input;
		$this->n                  = strlen( $input );
		$this->flags              = $flags;
		$this->pos                = 0;
		$this->cur                = 0;
		$this->fp                 = '';
		$this->stats_comment_ddx  = 0;
		$this->stats_comment_hash = 0;
		$this->stats_folds        = 0;
		$this->stats_tokens       = 0;
		$this->tv                 = array();
		for ( $i = 0; $i < 8; $i++ ) {
			$this->tv[ $i ] = self::blank();
		}
	}

	/**
	 * An empty token.
	 *
	 * @return array<string, mixed>
	 */
	private static function blank(): array {
		return array(
			'pos'   => 0,
			'len'   => 0,
			'count' => 0,
			'cat'   => '',
			'open'  => '',
			'close' => '',
			'val'   => '',
		);
	}

	/**
	 * Go's `assign`: the token keeps at most 31 bytes of its value.
	 *
	 * @param string|null $source The text the value is cut from; the input from `$pos` when null.
	 */
	private function assign( string $cat, int $pos, int $len, ?string $source = null ): void {
		$last = $len < self::TOKEN_SIZE ? $len : self::TOKEN_SIZE - 1;
		$val  = null === $source ? substr( $this->in, $pos, $last ) : substr( $source, 0, $last );

		$token        = &$this->tv[ $this->cur ];
		$token['cat'] = $cat;
		$token['pos'] = $pos;
		$token['len'] = $last;
		$token['val'] = (string) $val;
	}

	/**
	 * ASCII upper case (locale independent).
	 */
	private static function upper( string $s ): string {
		return strtr( $s, self::LOWER, self::UPPER );
	}

	/**
	 * Go's `toUpperCmp`.
	 */
	private static function upper_cmp( string $expected_upper, string $s ): bool {
		return strlen( $expected_upper ) === strlen( $s ) && self::upper( $s ) === $expected_upper;
	}

	/**
	 * Go's `searchKeyword`: `strings.ToUpper` first. Unicode upper-casing maps two non-ASCII letters
	 * to ASCII ones (U+0131 to I, U+017F to S), so those two are mapped too; every other character
	 * stays non-ASCII, and no key holds one.
	 */
	private static function search_keyword( string $key ): string {
		$upper = self::upper( $key );
		if ( false !== strpos( $upper, "\xC4\xB1" ) || false !== strpos( $upper, "\xC5\xBF" ) ) {
			$upper = str_replace( array( "\xC4\xB1", "\xC5\xBF" ), array( 'I', 'S' ), $upper );
		}
		$keywords = self::keywords();
		return isset( $keywords[ $upper ] ) ? $keywords[ $upper ] : '';
	}

	private static function is_byte_white( int $ch ): bool {
		return 32 === $ch || ( $ch >= 9 && $ch <= 13 ) || 160 === $ch || 0 === $ch;
	}

	/**
	 * The byte at `$i`, or -1 past the end (where Go would panic).
	 */
	private function byte_at( int $i ): int {
		return $i >= 0 && $i < $this->n ? ord( $this->in[ $i ] ) : -1;
	}

	/**
	 * Length of the run of bytes from `$start` that are all in `$accept`.
	 *
	 * A NUL byte belongs to every accept set, as in C, where `strchr( accept, ch )` also matches the
	 * NUL that terminates `accept`: "0x<NUL>1" stays one hex number (libinjection-go v0.3.6).
	 */
	private function span( string $accept, int $start ): int {
		return $start >= $this->n ? 0 : strspn( $this->in, $accept . "\0", $start );
	}

	/**
	 * Length of the run of bytes from `$start` before the first one in `$stop`.
	 *
	 * The same C semantics from the rejecting side: a NUL byte ends every span, whether `$stop`
	 * names it or not (libinjection-go v0.3.6).
	 */
	private function cspan( string $stop, int $start ): int {
		return $start >= $this->n ? 0 : strcspn( $this->in, $stop . "\0", $start );
	}

	/**
	 * The first index of `$needle` at or after `$from`, or -1.
	 */
	private function index_of( string $needle, int $from ): int {
		if ( $from > $this->n ) {
			return -1;
		}
		$at = strpos( $this->in, $needle, $from );
		return false === $at ? -1 : $at;
	}

	// ---------------------------------------------------------------------------------------------
	// Tokenizer (sqli_parse.go, sqli_data.go).
	// ---------------------------------------------------------------------------------------------

	private function tokenize(): bool {
		if ( 0 === $this->n ) {
			return false;
		}
		$this->tv[ $this->cur ] = self::blank();

		// At the start of the string in single or double quote mode, pretend the input starts with a quote.
		if ( 0 === $this->pos && 0 !== ( $this->flags & ( self::FLAG_QUOTE_SINGLE | self::FLAG_QUOTE_DOUBLE ) ) ) {
			$delimiter = 0 !== ( $this->flags & self::FLAG_QUOTE_SINGLE ) ? "'" : ( 0 !== ( $this->flags & self::FLAG_QUOTE_DOUBLE ) ? '"' : '' );
			$this->pos = $this->parse_string_core( 0, 0, $delimiter );
			++$this->stats_tokens;
			return true;
		}

		$dispatch = self::dispatch();
		while ( $this->pos < $this->n ) {
			$this->pos = $this->parse( $dispatch[ ord( $this->in[ $this->pos ] ) ] );

			if ( '' !== $this->tv[ $this->cur ]['cat'] ) {
				++$this->stats_tokens;
				return true;
			}
		}
		return false;
	}

	/**
	 * Runs the parser a byte value maps to (Go's `parseByteFunctions`).
	 */
	private function parse( int $code ): int {
		switch ( $code ) {
			case 0:
				return $this->parse_word();
			case 1:
				return $this->parse_white();
			case 2:
				return $this->parse_operator2();
			case 3:
				return $this->parse_string();
			case 4:
				return $this->parse_hash();
			case 5:
				return $this->parse_money();
			case 6:
				return $this->parse_operator1();
			case 7:
				return $this->parse_byte();
			case 8:
				return $this->parse_dash();
			case 9:
				return $this->parse_number();
			case 10:
				return $this->parse_slash();
			case 11:
				return $this->parse_other();
			case 12:
				return $this->parse_var();
			case 13:
				return $this->parse_bstring();
			case 14:
				return $this->parse_estring();
			case 15:
				return $this->parse_nqstring();
			case 16:
				return $this->parse_qstring();
			case 17:
				return $this->parse_ustring();
			case 18:
				return $this->parse_xstring();
			case 19:
				return $this->parse_bword();
			case 20:
				return $this->parse_backslash();
			case 21:
				return $this->parse_tick();
		}
		return $this->parse_word();
	}

	/**
	 * The parser code for each byte value (Go's `byteParsers`): an index into {@see self::parse()}.
	 *
	 * @return array<int, int>
	 */
	private static function dispatch(): array {
		if ( null !== self::$dispatch ) {
			return self::$dispatch;
		}
		$table = array();
		for ( $b = 0; $b < 256; $b++ ) {
			$table[ $b ] = 0;
		}
		for ( $b = 0; $b <= 32; $b++ ) {
			$table[ $b ] = 1;
		}
		$table[127] = 1;
		$table[160] = 1;
		$named      = array(
			33  => 2,
			34  => 3,
			35  => 4,
			36  => 5,
			37  => 6,
			38  => 2,
			39  => 3,
			40  => 7,
			41  => 7,
			42  => 2,
			43  => 6,
			44  => 7,
			45  => 8,
			46  => 9,
			47  => 10,
			58  => 2,
			59  => 7,
			60  => 2,
			61  => 2,
			62  => 2,
			63  => 11,
			64  => 12,
			66  => 13,
			69  => 14,
			78  => 15,
			81  => 16,
			85  => 17,
			88  => 18,
			91  => 19,
			92  => 20,
			93  => 11,
			94  => 6,
			96  => 21,
			98  => 13,
			101 => 14,
			110 => 15,
			113 => 16,
			117 => 17,
			120 => 18,
			123 => 7,
			124 => 2,
			125 => 7,
			126 => 6,
		);
		foreach ( $named as $b => $method ) {
			$table[ $b ] = $method;
		}
		for ( $b = 48; $b <= 57; $b++ ) {
			$table[ $b ] = 9;
		}
		self::$dispatch = $table;
		return $table;
	}

	/**
	 * Go's `parseStringCore`: the string ends at the first delimiter that is neither backslash-escaped
	 * nor doubled. `$cursor` is where Go's `str` starts, so no slice is ever copied.
	 */
	private function parse_string_core( int $pos, int $offset, string $delimiter ): int {
		$start                          = $pos + $offset;
		$this->tv[ $this->cur ]['open'] = $offset > 0 ? $delimiter : '';

		$cursor = $start;
		for ( ;; ) {
			$index = '' === $delimiter ? -1 : $this->index_of( $delimiter, $cursor );

			if ( -1 === $index ) {
				// The string ended with no closing quote: take what is left.
				$this->assign( 's', $start, $this->n - $start );
				$this->tv[ $this->cur ]['close'] = '';
				return $this->n;
			}
			$cursor = $index;

			// An odd run of backslashes before the quote escapes it (counted back to the string's start only).
			$run = 0;
			for ( $i = $cursor - 1; $i >= $start && '\\' === $this->in[ $i ]; $i-- ) {
				++$run;
			}
			if ( 1 === $run % 2 ) {
				++$cursor;
				continue;
			}
			// A doubled delimiter.
			if ( $cursor + 1 < $this->n && $this->in[ $cursor + 1 ] === $this->in[ $cursor ] ) {
				$cursor += 2;
				continue;
			}

			$this->assign( 's', $start, $cursor - $start );
			$this->tv[ $this->cur ]['close'] = $delimiter;
			return $cursor + 1;
		}
	}

	private function parse_eol_comment(): int {
		$index = $this->index_of( "\n", $this->pos );
		if ( -1 === $index ) {
			$this->assign( 'c', $this->pos, $this->n - $this->pos );
			return $this->n;
		}
		$this->assign( 'c', $this->pos, $index - $this->pos );
		return $index + 1;
	}

	private function parse_money(): int {
		$pos = $this->pos;
		if ( $pos + 1 === $this->n ) {
			$this->assign( 'n', $pos, 1 );
			return $this->n;
		}

		// $1,000.00 or $1.000,00 are numbers.
		$length = $this->span( '0123456789.,', $pos + 1 );
		if ( 0 === $length ) {
			if ( '$' === $this->in[ $pos + 1 ] ) {
				// $$ ... $$ is a string.
				$index = $this->index_of( '$$', $pos + 2 );
				if ( -1 === $index ) {
					$this->assign( 's', $pos + 2, $this->n - ( $pos + 2 ) );
					$this->tv[ $this->cur ]['open']  = '$';
					$this->tv[ $this->cur ]['close'] = '';
					return $this->n;
				}
				$this->assign( 's', $pos + 2, $index - ( $pos + 2 ) );
				$this->tv[ $this->cur ]['open']  = '$';
				$this->tv[ $this->cur ]['close'] = '$';
				return $index + 2;
			}
			// Maybe a PostgreSQL $tag$ quoted string.
			$xlen = $this->span( self::LOWER . self::UPPER, $pos + 1 );
			if ( 0 === $xlen ) {
				$this->assign( 'n', $pos, 1 );
				return $pos + 1;
			}
			if ( $pos + $xlen + 1 === $this->n || '$' !== $this->in[ $pos + $xlen + 1 ] ) {
				// Not $tag$, or fell off the edge.
				$this->assign( 'n', $pos, 1 );
				return $pos + 1;
			}
			// $tag$: find it again.
			$index = $this->index_of( (string) substr( $this->in, $pos, $xlen + 2 ), $pos + $xlen + 2 );
			if ( -1 === $index ) {
				$this->assign( 's', $pos + $xlen + 2, $this->n - $pos - $xlen - 2 );
				$this->tv[ $this->cur ]['open']  = '$';
				$this->tv[ $this->cur ]['close'] = '';
				return $this->n;
			}
			$this->assign( 's', $pos + $xlen + 2, $index - ( $pos + $xlen + 2 ) );
			$this->tv[ $this->cur ]['open']  = '$';
			$this->tv[ $this->cur ]['close'] = '$';
			return $index + $xlen + 2;
		}
		if ( 1 === $length && '.' === $this->in[ $pos + 1 ] ) {
			return $this->parse_word();
		}
		$this->assign( '1', $pos, $length + 1 );
		return $pos + $length + 1;
	}

	private function parse_other(): int {
		$this->assign( '?', $this->pos, 1 );
		return $this->pos + 1;
	}

	private function parse_white(): int {
		return $this->pos + 1;
	}

	private function parse_operator1(): int {
		$this->assign( 'o', $this->pos, 1 );
		return $this->pos + 1;
	}

	private function parse_byte(): int {
		$this->assign( $this->in[ $this->pos ], $this->pos, 1 );
		return $this->pos + 1;
	}

	/**
	 * In ANSI mode the hash is an operator; in MySQL mode an end-of-line comment.
	 */
	private function parse_hash(): int {
		++$this->stats_comment_hash;
		if ( 0 !== ( $this->flags & self::FLAG_SQL_MYSQL ) ) {
			++$this->stats_comment_hash;
			return $this->parse_eol_comment();
		}
		$this->assign( 'o', $this->pos, 1 );
		return $this->pos + 1;
	}

	private function parse_dash(): int {
		$pos = $this->pos;
		if ( $pos + 2 < $this->n && '-' === $this->in[ $pos + 1 ] && self::is_byte_white( ord( $this->in[ $pos + 2 ] ) ) ) {
			return $this->parse_eol_comment();
		}
		if ( $pos + 2 === $this->n && '-' === $this->in[ $pos + 1 ] ) {
			return $this->parse_eol_comment();
		}
		if ( $pos + 1 < $this->n && '-' === $this->in[ $pos + 1 ] && 0 !== ( $this->flags & self::FLAG_SQL_ANSI ) ) {
			++$this->stats_comment_ddx;
			return $this->parse_eol_comment();
		}
		$this->assign( 'o', $pos, 1 );
		return $pos + 1;
	}

	private function parse_slash(): int {
		$pos = $this->pos;
		if ( $pos + 1 === $this->n || '*' !== $this->in[ $pos + 1 ] ) {
			return $this->parse_operator1();
		}

		// Skip the opening slash-star.
		$index = $this->index_of( '*/', $pos + 2 );
		$type  = 'c';
		if ( -1 === $index ) {
			$length = $this->n - $pos;
		} else {
			$length = $index + 2 - $pos;
		}

		// PostgreSQL allows nested comments and MySQL's conditional comments hold code: both are
		// "evil" and end the parse.
		if ( -1 !== $index && false !== strpos( (string) substr( $this->in, $pos + 2, $index + 1 - ( $pos + 2 ) ), '/*' ) ) {
			$type = 'X';
		} elseif ( $pos + 2 < $this->n && '!' === $this->in[ $pos + 2 ] ) {
			$type = 'X';
		}

		$this->assign( $type, $pos, $length );
		return $pos + $length;
	}

	/**
	 * The MySQL alias for NULL, `\N` (capital N only).
	 */
	private function parse_backslash(): int {
		$pos = $this->pos;
		if ( $pos + 1 < $this->n && 'N' === $this->in[ $pos + 1 ] ) {
			$this->assign( '1', $pos, 2 );
			return $pos + 2;
		}
		$this->assign( '\\', $pos, 1 );
		return $pos + 1;
	}

	private function parse_operator2(): int {
		$pos = $this->pos;
		if ( $pos + 1 >= $this->n ) {
			return $this->parse_operator1();
		}

		if ( $pos + 2 < $this->n && '<' === $this->in[ $pos ] && '=' === $this->in[ $pos + 1 ] && '>' === $this->in[ $pos + 2 ] ) {
			$this->assign( 'o', $pos, 3 );
			return $pos + 3;
		}

		$type = self::search_keyword( (string) substr( $this->in, $pos, 2 ) );
		if ( '' !== $type ) {
			$this->assign( $type, $pos, 2 );
			return $pos + 2;
		}

		// ':' is not an operator.
		if ( ':' === $this->in[ $pos ] ) {
			$this->assign( ':', $pos, 1 );
			return $pos + 1;
		}
		return $this->parse_operator1();
	}

	/**
	 * Used when the first byte is a quote.
	 */
	private function parse_string(): int {
		return $this->parse_string_core( $this->pos, 1, $this->in[ $this->pos ] );
	}

	private function parse_word(): int {
		$pos    = $this->pos;
		$length = $this->cspan( self::WORD_STOP, $pos );
		$this->assign( 'n', $pos, $length );

		// Look inside for "." and "`": what comes before may be a keyword ("SELECT.1", "SELECT `column`").
		$len = $this->tv[ $this->cur ]['len'];
		for ( $i = 0; $i < $len; $i++ ) {
			$delimiter = $this->tv[ $this->cur ]['val'][ $i ];
			if ( '.' === $delimiter || '`' === $delimiter ) {
				$type = self::search_keyword( (string) substr( $this->tv[ $this->cur ]['val'], 0, $i ) );
				if ( '' !== $type && 'n' !== $type ) {
					$this->tv[ $this->cur ] = self::blank();
					$this->assign( $type, $pos, $i );
					return $pos + $i;
				}
			}
		}

		// The normal lookup, with the dots.
		if ( $length < self::TOKEN_SIZE ) {
			$type = self::search_keyword( $this->tv[ $this->cur ]['val'] );
			if ( '' === $type ) {
				$type = 'n';
			}
			$this->tv[ $this->cur ]['cat'] = $type;
		}
		return $pos + $length;
	}

	private function parse_var(): int {
		$pos = $this->pos + 1;

		// Move past an optional second '@'.
		if ( $pos < $this->n && '@' === $this->in[ $pos ] ) {
			++$pos;
			$this->tv[ $this->cur ]['count'] = 2;
		} else {
			$this->tv[ $this->cur ]['count'] = 1;
		}

		// MySQL allows @@`version`.
		if ( $pos < $this->n ) {
			if ( '`' === $this->in[ $pos ] ) {
				$this->pos                     = $pos;
				$pos                           = $this->parse_tick();
				$this->tv[ $this->cur ]['cat'] = 'v';
				return $pos;
			}
			if ( "'" === $this->in[ $pos ] || '"' === $this->in[ $pos ] ) {
				$this->pos                     = $pos;
				$pos                           = $this->parse_string();
				$this->tv[ $this->cur ]['cat'] = 'v';
				return $pos;
			}
		}

		$length = $this->cspan( self::VAR_STOP, $pos );
		if ( 0 === $length ) {
			$this->assign( 'v', $pos, 0 );
			return $pos;
		}
		$this->assign( 'v', $pos, $length );
		return $pos + $length;
	}

	private static function is_digit( int $ch ): bool {
		return $ch >= 48 && $ch <= 57;
	}

	private function parse_number(): int {
		$have_e   = false;
		$have_exp = false;
		$p0       = $this->pos;

		if ( '0' === $this->in[ $p0 ] && $p0 + 1 < $this->n ) {
			$digits = '';
			$second = $this->in[ $p0 + 1 ];
			if ( 'X' === $second || 'x' === $second ) {
				$digits = '0123456789ABCDEFabcdef';
			} elseif ( 'B' === $second || 'b' === $second ) {
				$digits = '01';
			}

			if ( '' !== $digits ) {
				$length = $this->span( $digits, $p0 + 2 );
				if ( 0 === $length ) {
					$this->assign( 'n', $p0, 2 );
					return $p0 + 2;
				}
				$this->assign( '1', $p0, 2 + $length );
				return $p0 + 2 + $length;
			}
		}

		$pos   = $p0;
		$start = $p0;
		while ( $pos < $this->n && self::is_digit( ord( $this->in[ $pos ] ) ) ) {
			++$pos;
		}

		if ( $pos < $this->n && '.' === $this->in[ $pos ] ) {
			++$pos;
			while ( $pos < $this->n && self::is_digit( ord( $this->in[ $pos ] ) ) ) {
				++$pos;
			}
			if ( 1 === $pos - $start ) {
				// Only the dot.
				$this->assign( '.', $start, 1 );
				return $pos;
			}
		}

		if ( $pos < $this->n ) {
			$c = $this->in[ $pos ];
			if ( 'E' === $c || 'e' === $c ) {
				$have_e = true;
				++$pos;
				if ( $pos < $this->n && ( '+' === $this->in[ $pos ] || '-' === $this->in[ $pos ] ) ) {
					++$pos;
				}
				while ( $pos < $this->n && self::is_digit( ord( $this->in[ $pos ] ) ) ) {
					$have_exp = true;
					++$pos;
				}
			}
		}

		// Oracle's float or double suffix.
		if ( $pos < $this->n ) {
			$c = $this->in[ $pos ];
			if ( 'd' === $c || 'D' === $c || 'f' === $c || 'F' === $c ) {
				if ( $pos + 1 === $this->n ) {
					++$pos;
				} elseif ( self::is_byte_white( ord( $this->in[ $pos + 1 ] ) ) || ';' === $this->in[ $pos + 1 ] ) {
					++$pos;
				} elseif ( 'u' === $this->in[ $pos + 1 ] || 'U' === $this->in[ $pos + 1 ] ) {
					// Makes '1fUNION' parse as '1f UNION'.
					++$pos;
				}
			}
		}

		// "1234.e", "10.10E", ".E" and "1e+" are ignored by MySQL, so no token (libinjection-go v0.3.2).
		if ( ! ( $have_e && ! $have_exp ) ) {
			$this->assign( '1', $start, $pos - $start );
		}
		return $pos;
	}

	/**
	 * MySQL back ticks are a cross between a string and a bare word.
	 */
	private function parse_tick(): int {
		$pos = $this->parse_string_core( $this->pos, 1, '`' );

		$type                          = self::search_keyword( $this->tv[ $this->cur ]['val'] );
		$this->tv[ $this->cur ]['cat'] = 'f' === $type ? 'f' : 'n';
		return $pos;
	}

	private function parse_ustring(): int {
		$pos = $this->pos;
		if ( $pos + 2 < $this->n && '&' === $this->in[ $pos + 1 ] && "'" === $this->in[ $pos + 2 ] ) {
			$this->pos                     += 2;
			$pos                            = $this->parse_string();
			$this->tv[ $this->cur ]['open'] = 'u';
			if ( "'" === $this->tv[ $this->cur ]['close'] ) {
				$this->tv[ $this->cur ]['close'] = 'u';
			}
			return $pos;
		}
		return $this->parse_word();
	}

	private function parse_qstring(): int {
		return $this->parse_qstring_core( 0 );
	}

	private function parse_nqstring(): int {
		if ( $this->pos + 2 < $this->n && "'" === $this->in[ $this->pos + 1 ] ) {
			return $this->parse_estring();
		}
		return $this->parse_qstring_core( 1 );
	}

	/**
	 * Oracle's q string: q'(...)' and the like.
	 */
	private function parse_qstring_core( int $offset ): int {
		$pos = $this->pos + $offset;

		if ( $pos >= $this->n || ( 'q' !== $this->in[ $pos ] && 'Q' !== $this->in[ $pos ] ) || $pos + 2 >= $this->n || "'" !== $this->in[ $pos + 1 ] ) {
			return $this->parse_word();
		}

		// The C original relies on a signed char, so bytes of 0x80 and above are not delimiters.
		$ch = ord( $this->in[ $pos + 2 ] );
		if ( $ch < 33 || $ch > 127 ) {
			return $this->parse_word();
		}

		$close = array(
			'(' => ')',
			'[' => ']',
			'{' => '}',
			'<' => '>',
		);
		$c     = $this->in[ $pos + 2 ];
		$c     = isset( $close[ $c ] ) ? $close[ $c ] : $c;

		$index = $this->index_of( $c . "'", $pos + 3 );
		if ( -1 === $index ) {
			$this->assign( 's', $pos + 3, $this->n - $pos - 3 );
			$this->tv[ $this->cur ]['open']  = 'q';
			$this->tv[ $this->cur ]['close'] = '';
			return $this->n;
		}
		$this->assign( 's', $pos + 3, $index - ( $pos + 3 ) );
		$this->tv[ $this->cur ]['open']  = 'q';
		$this->tv[ $this->cur ]['close'] = 'q';
		return $index + 2;
	}

	/**
	 * Hex literal x'abc'.
	 */
	private function parse_xstring(): int {
		$pos = $this->pos;
		if ( $pos + 2 >= $this->n || "'" !== $this->in[ $pos + 1 ] ) {
			return $this->parse_word();
		}

		$length = $this->span( '0123456789abcdefABCDEF', $pos + 2 );
		if ( $pos + 2 + $length >= $this->n || "'" !== $this->in[ $pos + 2 + $length ] ) {
			return $this->parse_word();
		}

		$this->assign( '1', $pos, $length + 3 );
		return $pos + 2 + $length + 1;
	}

	/**
	 * Binary literal b'01'.
	 */
	private function parse_bstring(): int {
		$pos = $this->pos;
		if ( $pos + 2 >= $this->n || "'" !== $this->in[ $pos + 1 ] ) {
			return $this->parse_word();
		}

		$length = $this->span( '01', $pos + 2 );
		if ( $pos + 2 + $length >= $this->n || "'" !== $this->in[ $pos + 2 + $length ] ) {
			return $this->parse_word();
		}
		$this->assign( '1', $pos, $length + 3 );
		return $pos + 2 + $length + 1;
	}

	/**
	 * First byte E or e (PostgreSQL escaped string), or the quote after N or n (MySQL national character set).
	 */
	private function parse_estring(): int {
		$pos = $this->pos;
		if ( $pos + 2 >= $this->n || "'" !== $this->in[ $pos + 1 ] ) {
			return $this->parse_word();
		}
		return $this->parse_string_core( $pos, 2, "'" );
	}

	/**
	 * Microsoft SQL Server bracket words.
	 */
	private function parse_bword(): int {
		$pos = $this->pos;
		$end = $this->index_of( ']', $pos );
		if ( -1 === $end ) {
			$this->assign( 'n', $pos, $this->n - $pos );
			return $this->n;
		}
		$this->assign( 'n', $pos, $end - $pos + 1 );
		return $end + 1;
	}

	// ---------------------------------------------------------------------------------------------
	// Folding and fingerprints (sqli.go).
	// ---------------------------------------------------------------------------------------------

	/**
	 * Whether the token is a unary operator.
	 *
	 * @param array<string, mixed> $t
	 */
	private static function is_unary_op( array $t ): bool {
		if ( 'o' !== $t['cat'] ) {
			return false;
		}
		switch ( $t['len'] ) {
			case 1:
				return false !== strpos( '+-!~', $t['val'] );
			case 2:
				return '!!' === $t['val'];
			case 3:
				return self::upper_cmp( 'NOT', $t['val'] );
			default:
				return false;
		}
	}

	/**
	 * Whether the committed token before position `$left` is an operand: a number, a string, a
	 * bare word, a variable or a closing parenthesis. The tokens below `$left` are folded output
	 * already, so `$left - 1` is the real predecessor.
	 */
	private function is_operand_before( int $left ): bool {
		if ( 0 === $left ) {
			return false;
		}
		$cat = $this->tv[ $left - 1 ]['cat'];
		return '' !== $cat && false !== strpos( '1snv)', $cat );
	}

	/**
	 * Whether the token is an arithmetic operator.
	 *
	 * @param array<string, mixed> $t
	 */
	private static function is_arithmetic_op( array $t ): bool {
		return 'o' === $t['cat'] && 1 === $t['len'] && false !== strpos( '*/+-%', $t['val'] );
	}

	/**
	 * Merges two tokens into a compound SQL phrase ("UNION" + "ALL" is "UNION ALL"), when the phrase is known.
	 */
	private function merge( int $a, int $b ): bool {
		$first  = $this->tv[ $a ];
		$second = $this->tv[ $b ];

		$left_types  = 'knoUfETt';
		$right_types = 'knoUfETt&';
		if ( '' === $first['cat'] || false === strpos( $left_types, $first['cat'] ) ) {
			return false;
		}
		if ( '' === $second['cat'] || false === strpos( $right_types, $second['cat'] ) ) {
			return false;
		}

		// One byte for the space in the middle.
		if ( (int) $first['len'] + (int) $second['len'] + 1 > self::TOKEN_SIZE ) {
			return false;
		}

		$tmp  = $first['val'] . ' ' . $second['val'];
		$type = self::search_keyword( $tmp );
		if ( '' !== $type ) {
			$saved_cur = $this->cur;
			$this->cur = $a;
			$this->assign( $type, $first['pos'], strlen( $tmp ), $tmp );
			$this->cur = $saved_cur;
			return true;
		}
		return false;
	}

	/**
	 * Parses and folds the input into at most five tokens; the number of tokens.
	 */
	private function fold(): int {
		$max          = self::MAX_TOKENS;
		$pos          = 0;
		$left         = 0;
		$more         = true;
		$last_comment = self::blank();

		$this->cur = 0;
		while ( $more ) {
			$more = $this->tokenize();
			$cur  = $this->tv[ $this->cur ];
			if ( ! ( 'c' === $cur['cat'] || '(' === $cur['cat'] || 't' === $cur['cat'] || self::is_unary_op( $cur ) ) ) {
				break;
			}
		}

		if ( ! $more ) {
			// Only comments, unary operators or "(".
			return 0;
		}
		++$pos;

		for ( ;; ) {
			// With the maximum number of tokens, some special cases restart the fold.
			if ( $pos >= $max ) {
				$t = $this->tv;
				if (
					( '1' === $t[0]['cat'] && ( 'o' === $t[1]['cat'] || ',' === $t[1]['cat'] ) && '(' === $t[2]['cat'] && '1' === $t[3]['cat'] && ')' === $t[4]['cat'] ) ||
					( 'n' === $t[0]['cat'] && 'o' === $t[1]['cat'] && '(' === $t[2]['cat'] && ( 'n' === $t[3]['cat'] || '1' === $t[3]['cat'] ) && ')' === $t[4]['cat'] ) ||
					( '1' === $t[0]['cat'] && ')' === $t[1]['cat'] && ',' === $t[2]['cat'] && '(' === $t[3]['cat'] && '1' === $t[4]['cat'] ) ||
					( 'n' === $t[0]['cat'] && ')' === $t[1]['cat'] && 'o' === $t[2]['cat'] && '(' === $t[3]['cat'] && 'n' === $t[4]['cat'] )
				) {
					if ( $pos > $max ) {
						// Keep the extra token already read.
						$this->tv[1] = $this->tv[ $max ];
						$left        = 1;
						$pos         = 2;
					} else {
						$pos  = 1;
						$left = 0;
					}
				}
			}

			if ( ! $more || $left >= $max ) {
				$left = $pos;
				break;
			}

			// Get up to two tokens.
			while ( $more && $pos <= $max && $pos - $left < 2 ) {
				$this->cur = $pos;
				$more      = $this->tokenize();
				if ( $more ) {
					if ( 'c' === $this->tv[ $this->cur ]['cat'] ) {
						$last_comment = $this->tv[ $this->cur ];
					} else {
						$last_comment['cat'] = '';
						++$pos;
					}
				}
			}

			// Without two tokens the fold is done.
			if ( $pos - $left < 2 ) {
				$left = $pos;
				continue;
			}

			$a = $this->tv[ $left ];
			$b = $this->tv[ $left + 1 ];

			if ( 's' === $a['cat'] && 's' === $b['cat'] ) {
				// "foo" "bar" is valid SQL: ignore the second string.
				--$pos;
				++$this->stats_folds;
				continue;
			} elseif ( ';' === $a['cat'] && ';' === $b['cat'] ) {
				// Fold away repeated semicolons.
				--$pos;
				++$this->stats_folds;
				continue;
			} elseif ( ( 'o' === $a['cat'] || '&' === $a['cat'] ) && ( self::is_unary_op( $b ) || 't' === $b['cat'] ) ) {
				--$pos;
				++$this->stats_folds;
				$left = 0;
				continue;
			} elseif ( '(' === $a['cat'] && self::is_unary_op( $b ) ) {
				--$pos;
				++$this->stats_folds;
				if ( $left > 0 ) {
					--$left;
				}
				continue;
			} elseif ( $this->merge( $left, $left + 1 ) ) {
				--$pos;
				++$this->stats_folds;
				if ( $left > 0 ) {
					--$left;
				}
				continue;
			} elseif ( ';' === $a['cat'] && 'f' === $b['cat'] && ( 'I' === substr( $b['val'], 0, 1 ) || 'i' === substr( $b['val'], 0, 1 ) ) && ( 'F' === substr( $b['val'], 1, 1 ) || 'f' === substr( $b['val'], 1, 1 ) ) ) {
				// IF after a semicolon is a Transact-SQL control flow statement, not a function.
				$this->tv[ $left + 1 ]['cat'] = 'T';
				continue;
			} elseif (
				( 'n' === $a['cat'] || 'v' === $a['cat'] ) && '(' === $b['cat'] &&
				(
					self::upper_cmp( 'USER_ID', $a['val'] ) || self::upper_cmp( 'USER_NAME', $a['val'] ) ||
					self::upper_cmp( 'DATABASE', $a['val'] ) || self::upper_cmp( 'PASSWORD', $a['val'] ) || self::upper_cmp( 'USER', $a['val'] ) ||
					self::upper_cmp( 'CURRENT_USER', $a['val'] ) || self::upper_cmp( 'CURRENT_DATE', $a['val'] ) ||
					self::upper_cmp( 'CURRENT_TIME', $a['val'] ) || self::upper_cmp( 'CURRENT_TIMESTAMP', $a['val'] ) ||
					self::upper_cmp( 'LOCALTIME', $a['val'] ) || self::upper_cmp( 'LOCALTIMESTAMP', $a['val'] )
				)
			) {
				$this->tv[ $left ]['cat'] = 'f';
				continue;
			} elseif ( 'k' === $a['cat'] && ( self::upper_cmp( 'IN', $a['val'] ) || self::upper_cmp( 'NOT IN', $a['val'] ) ) ) {
				// "IN (" is an operator, any other IN is a word.
				$this->tv[ $left ]['cat'] = '(' === $b['cat'] ? 'o' : 'n';
				continue;
			} elseif ( 'o' === $a['cat'] && ( self::upper_cmp( 'LIKE', $a['val'] ) || self::upper_cmp( 'NOT LIKE', $a['val'] ) ) ) {
				if ( '(' === $b['cat'] && ! $this->is_operand_before( $left ) ) {
					// SELECT LIKE(...) is a function. After an operand ("1 LIKE (SELECT 1)") it can only
					// be the binary operator, so it is left alone (libinjection-go v0.3.6).
					$this->tv[ $left ]['cat'] = 'f';
				}
			} elseif ( 't' === $a['cat'] && false !== strpos( 'n1t(fvs', $b['cat'] ) && '' !== $b['cat'] ) {
				$this->tv[ $left ] = $this->tv[ $left + 1 ];
				--$pos;
				++$this->stats_folds;
				$left = 0;
				continue;
			} elseif ( 'A' === $a['cat'] && 'n' === $b['cat'] ) {
				// Too many collation types: a bare word with "_" is taken as a type.
				if ( false !== strpos( $b['val'], '_' ) ) {
					$this->tv[ $left + 1 ]['cat'] = 't';
					$left                         = 0;
				}
			} elseif ( '\\' === $a['cat'] ) {
				if ( self::is_arithmetic_op( $b ) ) {
					// TSQL parses '\%1' as '0 % 1'.
					$this->tv[ $left ]['cat'] = '1';
				} else {
					// TSQL parses \1 as "1".
					$this->tv[ $left ] = $this->tv[ $left + 1 ];
					--$pos;
					++$this->stats_folds;
				}
				$left = 0;
				continue;
			} elseif ( '(' === $a['cat'] && '(' === $b['cat'] ) {
				--$pos;
				$left = 0;
				++$this->stats_folds;
				continue;
			} elseif ( ')' === $a['cat'] && ')' === $b['cat'] ) {
				--$pos;
				$left = 0;
				++$this->stats_folds;
				continue;
			} elseif ( '{' === $a['cat'] && 'n' === $b['cat'] ) {
				// MySQL's "{``.``.id}" is a magic case: blacklist the empty one.
				if ( 0 === $b['len'] ) {
					$this->tv[ $left + 1 ]['cat'] = 'X';
					return $left + 2;
				}
				// ODBC / MySQL "{foo expr}" is "expr": strip the "{ foo".
				$left               = 0;
				$pos               -= 2;
				$this->stats_folds += 2;
				continue;
			} elseif ( '}' === $b['cat'] ) {
				--$pos;
				$left = 0;
				++$this->stats_folds;
				continue;
			}

			// All two-token cases are handled; get one more token.
			while ( $more && $pos <= $max && $pos - $left < 3 ) {
				$this->cur = $pos;
				$more      = $this->tokenize();
				if ( $more ) {
					if ( 'c' === $this->tv[ $this->cur ]['cat'] ) {
						$last_comment = $this->tv[ $this->cur ];
					} else {
						$last_comment['cat'] = '';
						++$pos;
					}
				}
			}

			// Without three tokens the fold is done.
			if ( $pos - $left < 3 ) {
				$left = $pos;
				continue;
			}

			$a = $this->tv[ $left ];
			$b = $this->tv[ $left + 1 ];
			$c = $this->tv[ $left + 2 ];

			if ( '1' === $a['cat'] && 'o' === $b['cat'] && '1' === $c['cat'] ) {
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( 'o' === $a['cat'] && '(' !== $b['cat'] && 'o' === $c['cat'] ) {
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( '&' === $a['cat'] && '&' === $c['cat'] ) {
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( 'v' === $a['cat'] && 'o' === $b['cat'] && ( 'v' === $c['cat'] || '1' === $c['cat'] || 'n' === $c['cat'] ) ) {
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( ( 'n' === $a['cat'] || '1' === $a['cat'] ) && 'o' === $b['cat'] && ( '1' === $c['cat'] || 'n' === $c['cat'] ) ) {
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( ( 'n' === $a['cat'] || '1' === $a['cat'] || 'v' === $a['cat'] || 's' === $a['cat'] ) && 'o' === $b['cat'] && '::' === substr( $b['val'], 0, $b['len'] ) && 't' === $c['cat'] ) {
				$pos               -= 2;
				$left               = 0;
				$this->stats_folds += 2;
				continue;
			} elseif ( ( 'n' === $a['cat'] || '1' === $a['cat'] || 's' === $a['cat'] || 'v' === $a['cat'] ) && ',' === $b['cat'] && ( '1' === $c['cat'] || 'n' === $c['cat'] || 's' === $c['cat'] || 'v' === $c['cat'] ) ) {
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( ( 'E' === $a['cat'] || 'B' === $a['cat'] || ',' === $a['cat'] ) && self::is_unary_op( $b ) && '(' === $c['cat'] ) {
				// SELECT + (, LIMIT + (: remove the unary operator.
				$this->tv[ $left + 1 ] = $this->tv[ $left + 2 ];
				--$pos;
				$left = 0;
				continue;
			} elseif ( ( 'k' === $a['cat'] || 'E' === $a['cat'] || 'B' === $a['cat'] ) && self::is_unary_op( $b ) && ( '1' === $c['cat'] || 'n' === $c['cat'] || 'v' === $c['cat'] || 's' === $c['cat'] || 'f' === $c['cat'] ) ) {
				// Remove unary operators: select -1.
				$this->tv[ $left + 1 ] = $this->tv[ $left + 2 ];
				--$pos;
				$left = 0;
				continue;
			} elseif ( ',' === $a['cat'] && self::is_unary_op( $b ) && ( '1' === $c['cat'] || 'n' === $c['cat'] || 'v' === $c['cat'] || 's' === $c['cat'] ) ) {
				// ", -1" is ",1"; back up to see whether more can be folded.
				$this->tv[ $left + 1 ] = $this->tv[ $left + 2 ];
				$left                  = 0;
				$pos                  -= 3;
				continue;
			} elseif ( ',' === $a['cat'] && self::is_unary_op( $b ) && 'f' === $c['cat'] ) {
				// 1,-sin(1) is 1,sin(1): just remove the unary operator.
				$this->tv[ $left + 1 ] = $this->tv[ $left + 2 ];
				--$pos;
				$left = 0;
				continue;
			} elseif ( 'n' === $a['cat'] && '.' === $b['cat'] && 'n' === $c['cat'] ) {
				// Ignore the ".n" (typically database.table).
				$pos -= 2;
				$left = 0;
				continue;
			} elseif ( 'E' === $a['cat'] && '.' === $b['cat'] && 'n' === $c['cat'] ) {
				// select . `foo` is select `foo`.
				$this->tv[ $left + 1 ] = $this->tv[ $left + 2 ];
				--$pos;
				$left = 0;
				continue;
			} elseif ( 'f' === $a['cat'] && '(' === $b['cat'] && ')' !== $c['cat'] ) {
				// USER() has no arguments: with USER(foo), USER is not a function.
				if ( self::upper_cmp( 'USER', $a['val'] ) ) {
					$this->tv[ $left ]['cat'] = 'n';
				}
			}

			// No folding: the left-most token is good; do not get another.
			++$left;
		}

		// With four or fewer tokens and a comment at the end, add it back.
		if ( $left < $max && 'c' === $last_comment['cat'] ) {
			$this->tv[ $left ] = $last_comment;
			++$left;
		}

		// A sixth token only helps to decide the type of the fifth.
		if ( $left > $max ) {
			$left = $max;
		}
		return $left;
	}

	private function fingerprint_of( int $flags ): string {
		$this->init( $this->in, $flags );
		$length = $this->fold();

		// The magic PHP backquote comment: an unclosed, empty, back-ticked last bare word is a comment.
		if ( $length > 2 && 'n' === $this->tv[ $length - 1 ]['cat'] && '`' === $this->tv[ $length - 1 ]['open'] && 0 === $this->tv[ $length - 1 ]['len'] && '' === $this->tv[ $length - 1 ]['close'] ) {
			$this->tv[ $length - 1 ]['cat'] = 'c';
		}

		$buf = '';
		for ( $i = 0; $i < $length; $i++ ) {
			$c = $this->tv[ $i ]['cat'];
			// 'X' means the parse could not be done accurately (PostgreSQL's double comments and the like).
			if ( 'X' === $c ) {
				$this->fp           = 'X';
				$this->tv[0]['cat'] = 'X';
				$this->tv[0]['val'] = 'X';
				return $this->fp;
			}
			$buf .= $c;
		}
		$this->fp = $buf;
		return $this->fp;
	}

	/**
	 * Whether the fingerprint is on the blacklist.
	 */
	private function blacklist(): bool {
		if ( strlen( $this->fp ) < 1 ) {
			return false;
		}
		$keywords = self::keywords();
		$key      = '0' . self::upper( $this->fp );
		return isset( $keywords[ $key ] ) && 'F' === $keywords[ $key ];
	}

	/**
	 * Given a positive fingerprint, further analysis that removes false positives.
	 */
	private function not_whitelist(): bool {
		$length = strlen( $this->fp );
		$tv     = $this->tv;

		if ( $length > 1 && 'c' === $this->fp[ $length - 1 ] ) {
			// A trailing comment holding 'sp_password' is SQL injection (Microsoft's audit log ignores it).
			if ( false !== strpos( $this->in, 'sp_password' ) ) {
				return true;
			}
		}

		if ( 2 === $length ) {
			// Two tokens: very small injections, hard to tell from normal input.
			if ( 'U' === $this->fp[1] ) {
				// "1 union" is only SQL injection when something else is present: it must have folded or hold comments.
				return 2 !== $this->stats_tokens;
			}

			// A '#' comment is too common.
			if ( '#' === substr( $tv[1]['val'], 0, 1 ) ) {
				return false;
			}

			// For 'nc', only '/' comments count: '--' and '#' endings are not SQL.
			if ( 'n' === $tv[0]['cat'] && 'c' === $tv[1]['cat'] && '/' !== substr( $tv[1]['val'], 0, 1 ) ) {
				return false;
			}

			// '1c' ending with a '/' comment is SQL injection.
			if ( '1' === $tv[0]['cat'] && 'c' === $tv[1]['cat'] && '/' === substr( $tv[1]['val'], 0, 1 ) ) {
				return true;
			}

			// Base64-looking values ("1234-ABCDEFEhfhihwuefi--") evaluate to '1c' but are not SQL: the '1' must be a real number.
			if ( '1' === $tv[0]['cat'] && 'c' === $tv[1]['cat'] ) {
				if ( $this->stats_tokens > 2 ) {
					// Folding happened: very likely SQL injection.
					return true;
				}

				// The next byte after the number: white space, '/*' or '--' is SQL injection.
				$ch = $this->byte_at( (int) $tv[0]['len'] );
				if ( $ch <= 32 ) {
					return true;
				}
				if ( 47 === $ch && 42 === $this->byte_at( (int) $tv[0]['len'] + 1 ) ) {
					return true;
				}
				if ( 45 === $ch && 45 === $this->byte_at( (int) $tv[0]['len'] + 1 ) ) {
					return true;
				}
				return false;
			}

			// Many people put '--' in plain text: only an input ending with '--' (1--, not 1-- foo) counts.
			if ( $tv[1]['len'] > 2 && '-' === substr( $tv[1]['val'], 0, 1 ) ) {
				return false;
			}
		} elseif ( 3 === $length ) {
			switch ( $this->fp ) {
				case 'sos':
				case 's&s':
					// ...foo' + 'bar...: no opening quote, no closing quote.
					if ( '' === $tv[0]['open'] && '' === $tv[2]['close'] && $tv[0]['close'] === $tv[2]['open'] ) {
						return true;
					}
					return false;
				case 's&n':
				case 'n&1':
				case '1&1':
				case '1&v':
				case '1&s':
					// 'sexy and 17' is not SQL injection; 'sexy and 17<18' is.
					if ( 3 === $this->stats_tokens ) {
						return false;
					}
					break;
			}
			if ( 'k' === $tv[1]['cat'] && ( $tv[1]['len'] < 5 || ! self::upper_cmp( 'INTO', (string) substr( $tv[1]['val'], 0, 4 ) ) ) ) {
				// Anything but INTO OUTFILE or INTO DUMPFILE (MySQL) is safe.
				return false;
			}
		}

		return true;
	}

	private function check_fingerprint(): bool {
		return $this->blacklist() && $this->not_whitelist();
	}

	private function reparse_as_mysql(): bool {
		return 0 !== $this->stats_comment_ddx || 0 !== $this->stats_comment_hash;
	}

	private function check(): bool {
		if ( 0 === $this->n ) {
			return false;
		}

		// The input as it is.
		$this->fingerprint_of( self::FLAG_QUOTE_NONE | self::FLAG_SQL_ANSI );
		if ( $this->check_fingerprint() ) {
			return true;
		} elseif ( $this->reparse_as_mysql() ) {
			$this->fingerprint_of( self::FLAG_QUOTE_NONE | self::FLAG_SQL_MYSQL );
			if ( $this->check_fingerprint() ) {
				return true;
			}
		}

		// With a single quote, test as if the input started with one: "1' = 1" as "'1' = 1".
		if ( false !== strpos( $this->in, "'" ) ) {
			$this->fingerprint_of( self::FLAG_QUOTE_SINGLE | self::FLAG_SQL_ANSI );
			if ( $this->check_fingerprint() ) {
				return true;
			} elseif ( $this->reparse_as_mysql() ) {
				$this->fingerprint_of( self::FLAG_QUOTE_SINGLE | self::FLAG_SQL_MYSQL );
				if ( $this->check_fingerprint() ) {
					return true;
				}
			}
		}

		// The same with a double quote.
		if ( false !== strpos( $this->in, '"' ) ) {
			$this->fingerprint_of( self::FLAG_QUOTE_DOUBLE | self::FLAG_SQL_MYSQL );
			if ( $this->check_fingerprint() ) {
				return true;
			}
		}

		return false;
	}
}
