<?php
/**
 * Cross-site scripting detection: a byte-level port of libinjection-go v0.3.7.
 *
 * The library libinjection-go (https://github.com/corazawaf/libinjection-go) is what the edge's Coraza
 * calls for `@detectXSS`; it is a Go port of libinjection by Nick Galbreath. This file follows its
 * `xss.go`, `xss_helpers.go` and `html5.go` (the HTML5 tokenizer), so that the plugin and the edge
 * answer alike. The tag, attribute and event name lists are generated
 * (`resources/libinjection/xss-names.php`, `make libinjection-php`).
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
 * A token is a start offset and a length into the input (Go keeps a slice), and the tokenizer's
 * states are method names run through `$this->state`. Every scan moves forward only, so the cost is
 * linear in the input; the CDATA bounds fix of v0.3.4 (`stateCData` tests the loop cursor, not the
 * start) is part of the port.
 *
 * @package Durabl
 */

namespace Durabl\Plugin\Waf\OWASP\Libinjection;

defined( 'ABSPATH' ) || exit;

final class Xss {

	private const TYPE_DATA_TEXT      = 0;
	private const TYPE_TAG_NAME_OPEN  = 1;
	private const TYPE_TAG_NAME_CLOSE = 2;
	private const TYPE_TAG_NAME_SELF  = 3;
	private const TYPE_TAG_CLOSE      = 5;
	private const TYPE_ATTR_NAME      = 6;
	private const TYPE_ATTR_VALUE     = 7;
	private const TYPE_TAG_COMMENT    = 8;
	private const TYPE_DOC_TYPE       = 9;

	private const NAMES = array(
		self::TYPE_DATA_TEXT      => 'DATA_TEXT',
		self::TYPE_TAG_NAME_OPEN  => 'TAG_NAME_OPEN',
		self::TYPE_TAG_NAME_CLOSE => 'TAG_NAME_CLOSE',
		self::TYPE_TAG_NAME_SELF  => 'TAG_NAME_SELFCLOSE',
		4                         => 'TAG_DATA',
		self::TYPE_TAG_CLOSE      => 'TAG_CLOSE',
		self::TYPE_ATTR_NAME      => 'ATTR_NAME',
		self::TYPE_ATTR_VALUE     => 'ATTR_VALUE',
		self::TYPE_TAG_COMMENT    => 'TAG_COMMENT',
		self::TYPE_DOC_TYPE       => 'DOCTYPE',
	);

	private const FLAGS_DATA         = 0;
	private const FLAGS_NO_QUOTE     = 1;
	private const FLAGS_SINGLE_QUOTE = 2;
	private const FLAGS_DOUBLE_QUOTE = 3;
	private const FLAGS_BACK_QUOTE   = 4;

	private const ATTR_NONE     = 0;
	private const ATTR_BLACK    = 1;
	private const ATTR_URL      = 2;
	private const ATTR_STYLE    = 3;
	private const ATTR_INDIRECT = 4;

	private const MAX_NORMALIZED = 64;
	private const LOWER          = 'abcdefghijklmnopqrstuvwxyz';
	private const UPPER          = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

	/**
	 * The only named character references `html_decode_byte_at()` decodes: browsers strip the
	 * characters they produce from a URL, so left encoded they would hide a scheme from
	 * `is_black_url()` ("ja&Tab;vascript:"). Case-sensitive and only with the closing ';', as in the
	 * HTML entity table: browsers decode neither "&tab;" nor "&Tab" (libinjection-go v0.3.7,
	 * GHSA-3xx6-w25q-cx8h).
	 */
	private const URL_STRIPPED_ENTITIES = array(
		'&Tab;'     => 9,
		'&NewLine;' => 10,
	);

	/** @var array{events: array<string, int>, tags: array<string, bool>, attrs: array<string, int>}|null */
	private static $names;

	/** @var string */
	private $s = '';

	/** @var int */
	private $len = 0;

	/** @var int */
	private $pos = 0;

	/** @var bool */
	private $is_close = false;

	/** @var string Name of the method that produces the next token. */
	private $state = 'state_eof';

	/** @var int Offset of the current token in the input. */
	private $token_start = 0;

	/** @var int */
	private $token_len = 0;

	/** @var int */
	private $token_type = 0;

	/**
	 * Whether the input contains cross-site scripting.
	 *
	 * Five HTML5 contexts are tried. The data state needs a '<' to produce any tag, so it is skipped
	 * without one; the four attribute value contexts can detect injection without it (`onerror=...`).
	 */
	public static function is_xss( string $input ): bool {
		// Exact prefilter. A verdict needs a doctype, a black tag or a comment token, and all three
		// come from the tag-open state, which is entered only after a '<'; or a black attribute
		// name followed at once by its value, and a value follows a name only after a '='
		// (state_before_attribute_value). Without either byte no token can match.
		if ( false === strpos( $input, '<' ) && false === strpos( $input, '=' ) ) {
			return false;
		}

		if ( false !== strpos( $input, '<' ) && self::run( $input, self::FLAGS_DATA ) ) {
			return true;
		}
		return self::run( $input, self::FLAGS_NO_QUOTE )
			|| self::run( $input, self::FLAGS_SINGLE_QUOTE )
			|| self::run( $input, self::FLAGS_DOUBLE_QUOTE )
			|| self::run( $input, self::FLAGS_BACK_QUOTE );
	}

	/**
	 * The HTML5 tokens of the input in the data state, one `TYPE,length,text` line each (the corpus' `html5` format).
	 *
	 * @return string[]
	 */
	public static function html5_tokens( string $input ): array {
		$h = new self();
		$h->init( $input, self::FLAGS_DATA );
		$out = array();
		while ( $h->next() ) {
			$out[] = ( isset( self::NAMES[ $h->token_type ] ) ? self::NAMES[ $h->token_type ] : '' ) . ',' . $h->token_len . ',' . substr( $h->s, $h->token_start, $h->token_len );
		}
		return $out;
	}

	private static function run( string $input, int $flags ): bool {
		$h = new self();
		$h->init( $input, $flags );

		$attr = self::ATTR_NONE;
		while ( $h->next() ) {
			if ( self::TYPE_ATTR_VALUE !== $h->token_type ) {
				$attr = self::ATTR_NONE;
			}
			$token = (string) substr( $h->s, $h->token_start, $h->token_len );

			switch ( $h->token_type ) {
				case self::TYPE_DOC_TYPE:
					return true;
				case self::TYPE_TAG_NAME_OPEN:
					if ( self::is_black_tag( $token ) ) {
						return true;
					}
					break;
				case self::TYPE_ATTR_NAME:
					$attr = self::is_black_attr( $token );
					break;
				case self::TYPE_ATTR_VALUE:
					if ( self::handle_attr_value( $token, $attr ) ) {
						return true;
					}
					$attr = self::ATTR_NONE;
					break;
				case self::TYPE_TAG_COMMENT:
					if ( self::handle_tag_comment( $token ) ) {
						return true;
					}
					break;
			}
		}
		return false;
	}

	/**
	 * The name lists, loaded once.
	 *
	 * @return array{events: array<string, int>, tags: array<string, bool>, attrs: array<string, int>}
	 */
	private static function names(): array {
		if ( null === self::$names ) {
			self::$names = require dirname( __DIR__, 4 ) . '/resources/libinjection/xss-names.php';
		}
		return self::$names;
	}

	/**
	 * An attribute value, judged by the kind of the attribute name before it.
	 *
	 * IE 6, 7 and 8 may hide a full script or other black tag inside an attribute value
	 * (HTML5 Security Cheatsheet, item 102).
	 */
	private static function handle_attr_value( string $token, int $attr ): bool {
		switch ( $attr ) {
			case self::ATTR_BLACK:
			case self::ATTR_STYLE:
				return true;
			case self::ATTR_URL:
				return self::is_black_url( $token );
			case self::ATTR_INDIRECT:
				// An attribute name is given in a value.
				return self::ATTR_BLACK === self::is_black_attr( $token );
		}
		return false;
	}

	/**
	 * Upper case, with the NUL bytes removed; null when more than 64 bytes are left (longer than any listed name).
	 */
	private static function normalize( string $s ): ?string {
		$t = false === strpos( $s, "\0" ) ? $s : str_replace( "\0", '', $s );
		if ( strlen( $t ) > self::MAX_NORMALIZED ) {
			return null;
		}
		return strtr( $t, self::LOWER, self::UPPER );
	}

	private static function is_black_tag( string $s ): bool {
		if ( strlen( $s ) < 3 ) {
			return false;
		}
		$normalized = self::normalize( $s );
		if ( null === $normalized ) {
			// Longer than any listed tag name: cannot match.
			return false;
		}
		$names = self::names();
		if ( isset( $names['tags'][ $normalized ] ) ) {
			return true;
		}
		// Anything SVG or XSL(T) related: a prefix match on the first three bytes.
		return strlen( $normalized ) >= 3 && in_array( substr( $normalized, 0, 3 ), array( 'SVG', 'XSL' ), true );
	}

	private static function is_black_attr( string $s ): int {
		$normalized = self::normalize( $s );
		if ( null === $normalized ) {
			return self::ATTR_NONE;
		}
		$n = strlen( $normalized );
		if ( $n < 2 ) {
			return self::ATTR_NONE;
		}
		$names = self::names();

		if ( $n >= 5 ) {
			if ( 'XMLNS' === $normalized || 'XLINK' === $normalized ) {
				return self::ATTR_BLACK;
			}
			// JavaScript on* event handlers.
			if ( 'ON' === substr( $normalized, 0, 2 ) && isset( $names['events'][ substr( $normalized, 2 ) ] ) ) {
				return $names['events'][ substr( $normalized, 2 ) ];
			}
		}

		return isset( $names['attrs'][ $normalized ] ) ? $names['attrs'][ $normalized ] : self::ATTR_NONE;
	}

	/**
	 * The code point and the number of bytes consumed of the HTML character reference at `$p`.
	 *
	 * @return array{0: int, 1: int}
	 */
	private static function html_decode_byte_at( string $b, int $p ): array {
		$length = strlen( $b ) - $p;
		if ( $length <= 0 ) {
			return array( -1, 0 );
		}
		$first = $b[ $p ];
		if ( '&' !== $first || $length < 2 ) {
			return array( ord( $first ), 1 );
		}
		if ( '#' !== $b[ $p + 1 ] || $length < 3 ) {
			// A named entity: only the ones browsers strip from a URL are decoded.
			foreach ( self::URL_STRIPPED_ENTITIES as $name => $value ) {
				if ( substr( $b, $p, strlen( $name ) ) === $name ) {
					return array( $value, strlen( $name ) );
				}
			}
			return array( 38, 1 );
		}

		$marker = $b[ $p + 2 ];
		if ( 'x' === $marker || 'X' === $marker ) {
			if ( $length < 4 ) {
				return array( 38, 1 );
			}
			$ch = self::hex_value( $b[ $p + 3 ] );
			if ( 256 === $ch ) {
				// The degenerate case '&#x?'.
				return array( 38, 1 );
			}
			$val = $ch;
			$i   = 4;
			while ( $i < $length ) {
				$c = $b[ $p + $i ];
				if ( ';' === $c ) {
					return array( $val, $i + 1 );
				}
				$ch = self::hex_value( $c );
				if ( 256 === $ch ) {
					return array( $val, $i );
				}
				$val = $val * 16 + $ch;
				if ( $val > 0x1000FF ) {
					return array( 38, 1 );
				}
				++$i;
			}
			return array( $val, $i );
		}

		$i  = 2;
		$ch = ord( $b[ $p + $i ] );
		if ( $ch < 48 || $ch > 57 ) {
			return array( 38, 1 );
		}
		$val = $ch - 48;
		++$i;
		while ( $i < $length ) {
			$ch = ord( $b[ $p + $i ] );
			if ( 59 === $ch ) {
				return array( $val, $i + 1 );
			}
			if ( $ch < 48 || $ch > 57 ) {
				return array( $val, $i );
			}
			$val = $val * 10 + ( $ch - 48 );
			if ( $val > 0x1000FF ) {
				return array( 38, 1 );
			}
			++$i;
		}
		return array( $val, $i );
	}

	/**
	 * The value of a hex digit, 256 for any other byte.
	 */
	private static function hex_value( string $c ): int {
		$o = ord( $c );
		if ( $o >= 48 && $o <= 57 ) {
			return $o - 48;
		}
		if ( $o >= 65 && $o <= 70 ) {
			return $o - 55;
		}
		if ( $o >= 97 && $o <= 102 ) {
			return $o - 87;
		}
		return 256;
	}

	/**
	 * Whether an HTML-encoded byte string starts with an upper-case string, case insensitively,
	 * ignoring leading white space and control characters and embedded NUL, TAB, LF and CR
	 * characters, which browsers strip anywhere in a URL. Only used for URL scheme prefixes
	 * (`is_black_url()`).
	 */
	private static function html_encode_starts_with( string $a, string $b ): bool {
		$first  = true;
		$pos    = 0;
		$length = strlen( $b );
		$ai     = 0;
		$alen   = strlen( $a );

		while ( $length > 0 ) {
			if ( $ai >= $alen ) {
				// The whole prefix is matched already.
				return true;
			}
			list( $cb, $consumed ) = self::html_decode_byte_at( $b, $pos );
			$pos                  += $consumed;
			$length               -= $consumed;

			if ( $first && $cb <= 32 ) {
				continue;
			}
			$first = false;

			if ( 0 === $cb || 9 === $cb || 10 === $cb || 13 === $cb ) {
				continue;
			}
			if ( $cb > 255 ) {
				// A reference above 0xFF is no ASCII letter; it is not truncated to 8 bits as C does
				// (&#330; is not 'J').
				return false;
			}
			if ( $cb >= 97 && $cb <= 122 ) {
				$cb -= 32;
			}
			if ( ord( $a[ $ai ] ) !== $cb ) {
				return false;
			}
			++$ai;
		}
		return $ai >= $alen;
	}

	private static function is_black_url( string $s ): bool {
		// Bytes of 32 and below, and of 127 and above, are skipped: not ASCII, and Opera sometimes uses UTF-8 white space.
		$start = 0;
		$total = strlen( $s );
		while ( $start < $total ) {
			$o = ord( $s[ $start ] );
			if ( $o > 32 && $o < 127 ) {
				break;
			}
			++$start;
		}
		$str = 0 === $start ? $s : (string) substr( $s, $start );

		foreach ( array( 'DATA', 'VIEW-SOURCE', 'VBSCRIPT', 'JAVA' ) as $url ) {
			if ( self::html_encode_starts_with( $url, $str ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a comment token triggers detection: the IE backtick terminator, IE conditional
	 * comments, XML namespace declarations, and the IE import and entity pseudo-tags.
	 */
	private static function handle_tag_comment( string $token ): bool {
		// IE uses "`" as a tag ending byte.
		if ( false !== strpos( $token, '`' ) ) {
			return true;
		}

		$length = strlen( $token );
		if ( $length >= 4 ) {
			// ASCII case fold: only 'I'/'i' fold to 'i', and so on.
			$c0 = ord( $token[0] ) | 0x20;
			$c1 = ord( $token[1] ) | 0x20;
			$c2 = ord( $token[2] ) | 0x20;
			if ( ( '[' === $token[0] && 105 === $c1 && 102 === $c2 ) || ( 120 === $c0 && 109 === $c1 && 108 === $c2 ) ) {
				return true;
			}
		}

		// The IE <?import pseudo-tag or an XML entity definition: the first six bytes once NUL bytes
		// are dropped, so an embedded NUL does not push the keyword out of a fixed window.
		if ( $length > 5 ) {
			$buf   = '';
			$taken = 0;
			for ( $i = 0; $i < $length && $taken < 6; $i++ ) {
				if ( "\0" !== $token[ $i ] ) {
					$buf .= $token[ $i ];
					++$taken;
				}
			}
			if ( 6 === strlen( $buf ) ) {
				$buf = strtr( $buf, self::LOWER, self::UPPER );
				if ( 'IMPORT' === $buf || 'ENTITY' === $buf ) {
					return true;
				}
			}
		}
		return false;
	}

	// ---------------------------------------------------------------------------------------------
	// The HTML5 tokenizer (html5.go).
	// ---------------------------------------------------------------------------------------------

	private function init( string $input, int $flags ): void {
		$this->s           = $input;
		$this->len         = strlen( $input );
		$this->pos         = 0;
		$this->is_close    = false;
		$this->token_start = 0;
		$this->token_len   = 0;
		$this->token_type  = 0;

		switch ( $flags ) {
			case self::FLAGS_DATA:
				$this->state = 'state_data';
				break;
			case self::FLAGS_NO_QUOTE:
				$this->state = 'state_before_attribute_name';
				break;
			case self::FLAGS_SINGLE_QUOTE:
				$this->state = 'state_attribute_value_single_quote';
				break;
			case self::FLAGS_DOUBLE_QUOTE:
				$this->state = 'state_attribute_value_double_quote';
				break;
			default:
				$this->state = 'state_attribute_value_back_quote';
		}
	}

	private function next(): bool {
		switch ( $this->state ) {
			case 'state_after_attribute_name':
				return $this->state_after_attribute_name();
			case 'state_after_attribute_value_quoted_state':
				return $this->state_after_attribute_value_quoted_state();
			case 'state_attribute_value_back_quote':
				return $this->state_attribute_value_back_quote();
			case 'state_attribute_value_double_quote':
				return $this->state_attribute_value_double_quote();
			case 'state_attribute_value_single_quote':
				return $this->state_attribute_value_single_quote();
			case 'state_before_attribute_name':
				return $this->state_before_attribute_name();
			case 'state_before_attribute_value':
				return $this->state_before_attribute_value();
			case 'state_data':
				return $this->state_data();
			case 'state_eof':
				return $this->state_eof();
			case 'state_self_closing_start_tag':
				return $this->state_self_closing_start_tag();
			case 'state_tag_name_close':
				return $this->state_tag_name_close();
			case 'state_tag_open':
				return $this->state_tag_open();
		}
		return false;
	}

	/**
	 * The first index of `$needle` at or after `$from`, or -1.
	 */
	private function index_of( string $needle, int $from ): int {
		if ( $from > $this->len ) {
			return -1;
		}
		$at = strpos( $this->s, $needle, $from );
		return false === $at ? -1 : $at;
	}

	private function is_white( string $ch ): bool {
		return "\n" === $ch || "\t" === $ch || "\v" === $ch || "\f" === $ch || "\r" === $ch || ' ' === $ch;
	}

	/**
	 * Moves past white space and NUL bytes; the next byte, or -1 at the end.
	 */
	private function skip_white(): int {
		while ( $this->pos < $this->len ) {
			$ch = ord( $this->s[ $this->pos ] );
			if ( 0 === $ch || 32 === $ch || 9 === $ch || 10 === $ch || 11 === $ch || 12 === $ch || 13 === $ch ) {
				++$this->pos;
			} else {
				return $ch;
			}
		}
		return -1;
	}

	private function token( int $start, int $length, int $type ): void {
		$this->token_start = $start;
		$this->token_len   = $length;
		$this->token_type  = $type;
	}

	private function state_eof(): bool {
		return false;
	}

	/**
	 * 12.2.4.44.
	 */
	private function state_bogus_comment(): bool {
		$index = $this->index_of( '>', $this->pos );
		if ( -1 === $index ) {
			$this->token( $this->pos, $this->len - $this->pos, self::TYPE_TAG_COMMENT );
			$this->pos   = $this->len;
			$this->state = 'state_eof';
		} else {
			$this->token( $this->pos, $index - $this->pos, self::TYPE_TAG_COMMENT );
			$this->pos   = $index + 1;
			$this->state = 'state_data';
		}
		return true;
	}

	/**
	 * 12.2.4.44 alternative: `<% ... %>` comments.
	 *
	 * The token length is relative to the cursor, and the byte after '%' is read at the start
	 * position plus the relative index: both as in libinjection-go.
	 */
	private function state_bogus_comment2(): bool {
		$pos = $this->pos;
		for ( ;; ) {
			$found = $this->index_of( '%', $pos );
			$index = -1 === $found ? -1 : $found - $pos;
			if ( -1 === $index || $pos + $index + 1 >= $this->len ) {
				$this->token( $this->pos, $this->len - $this->pos, self::TYPE_TAG_COMMENT );
				$this->pos   = $this->len;
				$this->state = 'state_eof';
				return true;
			}

			if ( '>' !== $this->s[ $this->pos + $index + 1 ] ) {
				$pos = $pos + $index + 1;
				continue;
			}

			// Ends in %>.
			$this->token( $this->pos, $index, self::TYPE_TAG_COMMENT );
			$this->pos   = $pos + $index + 2;
			$this->state = 'state_data';
			return true;
		}
	}

	/**
	 * 12.2.4.48 to 12.2.4.51: a comment ends at the end of the input, at `-->` or at `-!>`.
	 */
	private function state_comment(): bool {
		$pos = $this->pos;

		for ( ;; ) {
			$found = $this->index_of( '-', $pos );
			$index = -1 === $found ? -1 : $found - $pos;

			// Not found, or fewer than three characters left.
			if ( -1 === $index || $pos + $index + 3 > $this->len ) {
				$this->state = 'state_eof';
				$this->token( $this->pos, $this->len - $this->pos, self::TYPE_TAG_COMMENT );
				return true;
			}
			$offset = 1;

			// Skip all NUL bytes.
			while ( $pos + $index + $offset < $this->len && "\0" === $this->s[ $pos + $index + $offset ] ) {
				++$offset;
			}

			if ( $pos + $index + $offset === $this->len ) {
				$this->state = 'state_eof';
				$this->token( $this->pos, $this->len - $this->pos, self::TYPE_TAG_COMMENT );
				return true;
			}

			$ch = $this->s[ $pos + $index + $offset ];
			if ( '-' !== $ch && '!' !== $ch ) {
				$pos = $pos + $index + 1;
				continue;
			}
			++$offset;

			if ( $pos + $index + $offset === $this->len ) {
				$this->state = 'state_eof';
				$this->token( $this->pos, $this->len - $this->pos, self::TYPE_TAG_COMMENT );
				return true;
			}

			if ( '>' !== $this->s[ $pos + $index + $offset ] ) {
				$pos = $pos + $index + 1;
				continue;
			}
			++$offset;

			// Ends in --> or -!>.
			$this->token( $this->pos, $index + $pos - $this->pos, self::TYPE_TAG_COMMENT );
			$this->pos   = $pos + $index + $offset;
			$this->state = 'state_data';
			return true;
		}
	}

	private function state_cdata(): bool {
		$pos = $this->pos;

		for ( ;; ) {
			$found = $this->index_of( ']', $pos );
			$index = -1 === $found ? -1 : $found - $pos;

			// Not found, or fewer than three characters left (counted from the loop cursor).
			if ( -1 === $index || $pos + $index + 3 > $this->len ) {
				$this->state = 'state_eof';
				$this->token( $this->pos, $this->len - $this->pos, self::TYPE_DATA_TEXT );
				return true;
			}
			if ( ']' === $this->s[ $pos + $index + 1 ] && '>' === $this->s[ $pos + $index + 2 ] ) {
				$this->state = 'state_data';
				$this->token( $this->pos, $pos + $index - $this->pos, self::TYPE_DATA_TEXT );
				$this->pos = $pos + $index + 3;
				return true;
			}
			$pos = $pos + $index + 1;
		}
	}

	private function state_doctype(): bool {
		$index = $this->index_of( '>', $this->pos );
		if ( -1 === $index ) {
			$this->state = 'state_eof';
			$this->token( $this->pos, $this->len - $this->pos, self::TYPE_DOC_TYPE );
		} else {
			$this->state = 'state_data';
			$this->token( $this->pos, $index - $this->pos, self::TYPE_DOC_TYPE );
			$this->pos = $index + 1;
		}
		return true;
	}

	private function state_markup_declaration_open(): bool {
		$remaining = $this->len - $this->pos;
		if ( $remaining >= 7 && 'doctype' === strtr( (string) substr( $this->s, $this->pos, 7 ), self::UPPER, self::LOWER ) ) {
			return $this->state_doctype();
		}
		if ( $remaining >= 7 && '[CDATA[' === substr( $this->s, $this->pos, 7 ) ) {
			$this->pos += 7;
			return $this->state_cdata();
		}
		if ( $remaining >= 2 && '--' === substr( $this->s, $this->pos, 2 ) ) {
			$this->pos += 2;
			return $this->state_comment();
		}
		return $this->state_bogus_comment();
	}

	private function state_self_closing_start_tag(): bool {
		if ( $this->pos >= $this->len ) {
			return false;
		}

		if ( '>' === $this->s[ $this->pos ] ) {
			$this->token( $this->pos - 1, 2, self::TYPE_TAG_NAME_SELF );
			$this->state = 'state_data';
			++$this->pos;
			return true;
		}
		return $this->state_before_attribute_name();
	}

	private function state_tag_name_close(): bool {
		$this->is_close = false;
		$this->token( $this->pos, 1, self::TYPE_TAG_NAME_CLOSE );
		++$this->pos;
		$this->state = $this->pos < $this->len ? 'state_data' : 'state_eof';
		return true;
	}

	/**
	 * 12.2.4.10.
	 */
	private function state_tag_name(): bool {
		$pos = $this->pos;

		while ( $pos < $this->len ) {
			$ch = $this->s[ $pos ];

			if ( "\0" === $ch ) {
				// Non-standard: some old browsers allow and ignore NUL bytes in a tag name.
				++$pos;
			} elseif ( $this->is_white( $ch ) ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_TAG_NAME_OPEN );
				$this->pos   = $pos + 1;
				$this->state = 'state_before_attribute_name';
				return true;
			} elseif ( '/' === $ch ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_TAG_NAME_OPEN );
				$this->pos   = $pos + 1;
				$this->state = 'state_self_closing_start_tag';
				return true;
			} elseif ( '>' === $ch ) {
				if ( $this->is_close ) {
					$this->token( $this->pos, $pos - $this->pos, self::TYPE_TAG_CLOSE );
					$this->pos      = $pos + 1;
					$this->is_close = false;
					$this->state    = 'state_data';
				} else {
					$this->token( $this->pos, $pos - $this->pos, self::TYPE_TAG_NAME_OPEN );
					$this->pos   = $pos;
					$this->state = 'state_tag_name_close';
				}
				return true;
			} else {
				++$pos;
			}
		}

		$this->token( $this->pos, $this->len - $this->pos, self::TYPE_TAG_NAME_OPEN );
		$this->state = 'state_eof';
		return true;
	}

	/**
	 * 12.2.4.9.
	 */
	private function state_end_tag_open(): bool {
		if ( $this->pos >= $this->len ) {
			return false;
		}

		$ch = $this->s[ $this->pos ];
		if ( '>' === $ch ) {
			return $this->state_data();
		}
		if ( ( $ch >= 'a' && $ch <= 'z' ) || ( $ch >= 'A' && $ch <= 'Z' ) ) {
			return $this->state_tag_name();
		}

		$this->is_close = false;
		return $this->state_bogus_comment();
	}

	private function state_tag_open(): bool {
		if ( $this->pos >= $this->len ) {
			return false;
		}

		$ch = $this->s[ $this->pos ];
		if ( '!' === $ch ) {
			++$this->pos;
			return $this->state_markup_declaration_open();
		}
		if ( '/' === $ch ) {
			++$this->pos;
			$this->is_close = true;
			return $this->state_end_tag_open();
		}
		if ( '?' === $ch ) {
			++$this->pos;
			return $this->state_bogus_comment();
		}
		if ( '%' === $ch ) {
			// Not in the spec: the comment format of IE 9 and earlier and Safari before 4.0.3.
			++$this->pos;
			return $this->state_bogus_comment2();
		}
		if ( ( $ch >= 'a' && $ch <= 'z' ) || ( $ch >= 'A' && $ch <= 'Z' ) ) {
			return $this->state_tag_name();
		}
		if ( "\0" === $ch ) {
			// IE ignores NUL bytes.
			return $this->state_tag_name();
		}

		// A user mistake in setting the state.
		if ( 0 === $this->pos ) {
			return $this->state_data();
		}
		$this->token( $this->pos - 1, 1, self::TYPE_DATA_TEXT );
		$this->state = 'state_data';
		return true;
	}

	private function state_data(): bool {
		$index = $this->index_of( '<', $this->pos );
		if ( -1 === $index ) {
			$this->token( $this->pos, $this->len - $this->pos, self::TYPE_DATA_TEXT );
			$this->state = 'state_eof';
			if ( 0 === $this->token_len ) {
				return false;
			}
		} else {
			$this->token( $this->pos, $index - $this->pos, self::TYPE_DATA_TEXT );
			$this->pos   = $index + 1;
			$this->state = 'state_tag_open';
			if ( 0 === $this->token_len ) {
				return $this->state_tag_open();
			}
		}
		return true;
	}

	private function state_attribute_value_no_quote(): bool {
		$pos = $this->pos;

		while ( $pos < $this->len ) {
			$ch = $this->s[ $pos ];
			if ( $this->is_white( $ch ) ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_ATTR_VALUE );
				$this->pos   = $pos + 1;
				$this->state = 'state_before_attribute_name';
				return true;
			}
			if ( '>' === $ch ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_ATTR_VALUE );
				$this->pos   = $pos;
				$this->state = 'state_tag_name_close';
				return true;
			}
			++$pos;
		}

		$this->state = 'state_eof';
		$this->token( $this->pos, $this->len - $this->pos, self::TYPE_ATTR_VALUE );
		return true;
	}

	/**
	 * 12.2.4.37.
	 */
	private function state_before_attribute_value(): bool {
		$ch = $this->skip_white();

		if ( -1 === $ch ) {
			$this->state = 'state_eof';
			return false;
		}

		switch ( chr( $ch ) ) {
			case '"':
				return $this->state_attribute_value_double_quote();
			case "'":
				return $this->state_attribute_value_single_quote();
			case '`':
				// Non-standard, IE.
				return $this->state_attribute_value_back_quote();
			default:
				return $this->state_attribute_value_no_quote();
		}
	}

	private function state_after_attribute_name(): bool {
		$ch = $this->skip_white();

		switch ( $ch ) {
			case -1:
				return false;
			case 47:
				++$this->pos;
				return $this->state_self_closing_start_tag();
			case 61:
				++$this->pos;
				return $this->state_before_attribute_value();
			case 62:
				return $this->state_tag_name_close();
			default:
				return $this->state_attribute_name();
		}
	}

	private function state_attribute_name(): bool {
		$pos = $this->pos + 1;

		while ( $pos < $this->len ) {
			$ch = $this->s[ $pos ];
			if ( $this->is_white( $ch ) ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_ATTR_NAME );
				$this->state = 'state_after_attribute_name';
				$this->pos   = $pos + 1;
				return true;
			}
			if ( '/' === $ch ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_ATTR_NAME );
				$this->state = 'state_self_closing_start_tag';
				$this->pos   = $pos + 1;
				return true;
			}
			if ( '=' === $ch ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_ATTR_NAME );
				$this->state = 'state_before_attribute_value';
				$this->pos   = $pos + 1;
				return true;
			}
			if ( '>' === $ch ) {
				$this->token( $this->pos, $pos - $this->pos, self::TYPE_ATTR_NAME );
				$this->state = 'state_tag_name_close';
				$this->pos   = $pos;
				return true;
			}
			++$pos;
		}

		// The end of the input.
		$this->token( $this->pos, $this->len - $this->pos, self::TYPE_ATTR_NAME );
		$this->state = 'state_eof';
		$this->pos   = $this->len;
		return true;
	}

	private function state_before_attribute_name(): bool {
		// A loop, not a call back into the self-closing state, so a long run of '/' cannot recurse deeply.
		for ( ;; ) {
			$ch = $this->skip_white();

			if ( -1 === $ch ) {
				return false;
			}
			if ( 47 === $ch ) {
				++$this->pos;
				if ( $this->pos < $this->len && '>' !== $this->s[ $this->pos ] ) {
					continue;
				}
				return $this->state_self_closing_start_tag();
			}
			if ( 62 === $ch ) {
				$this->state = 'state_data';
				$this->token( $this->pos, 1, self::TYPE_TAG_NAME_CLOSE );
				++$this->pos;
				return true;
			}
			return $this->state_attribute_name();
		}
	}

	/**
	 * 12.2.4.41.
	 */
	private function state_after_attribute_value_quoted_state(): bool {
		if ( $this->pos >= $this->len ) {
			return false;
		}

		$ch = $this->s[ $this->pos ];
		if ( $this->is_white( $ch ) ) {
			++$this->pos;
			return $this->state_before_attribute_name();
		}
		if ( '/' === $ch ) {
			++$this->pos;
			return $this->state_self_closing_start_tag();
		}
		if ( '>' === $ch ) {
			$this->token( $this->pos, 1, self::TYPE_TAG_NAME_CLOSE );
			++$this->pos;
			$this->state = 'state_data';
			return true;
		}
		return $this->state_before_attribute_name();
	}

	private function state_attribute_value_quote( string $ch ): bool {
		// Skip the opening quote in the normal case; at offset 0 the state was entered by the caller's
		// choice (an input of `'><foo` gives a zero-length attribute name).
		if ( $this->pos > 0 ) {
			++$this->pos;
		}

		$index = $this->index_of( $ch, $this->pos );
		if ( -1 === $index ) {
			$this->token( $this->pos, $this->len - $this->pos, self::TYPE_ATTR_VALUE );
			$this->state = 'state_eof';
		} else {
			$this->token( $this->pos, $index - $this->pos, self::TYPE_ATTR_VALUE );
			$this->state = 'state_after_attribute_value_quoted_state';
			$this->pos  += $this->token_len + 1;
		}
		return true;
	}

	private function state_attribute_value_single_quote(): bool {
		return $this->state_attribute_value_quote( "'" );
	}

	private function state_attribute_value_double_quote(): bool {
		return $this->state_attribute_value_quote( '"' );
	}

	private function state_attribute_value_back_quote(): bool {
		return $this->state_attribute_value_quote( '`' );
	}
}
