<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

// The exceptions here carry reason codes inside the walk, never output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Find and replace inside PHP serialized values (Tools → Database, TM-3009) — by reading
 * the format, never by `unserialize()`.
 *
 * A replacement that changes a string's length breaks the `s:N:"…";` token around it, and
 * WordPress then reads the whole option or meta value as `false`. So the value is walked
 * token by token with a cursor (never cutting the tail off at each token, which is
 * quadratic on a large option), the replacement is applied inside each string **value**,
 * and `N` is written again as the new length in bytes. Array keys and property names are
 * copied as they are — a protected or private property's name carries `\0` bytes, and a
 * renamed key is a different value. A string that is itself serialized (stored twice) is
 * walked the same way. Nothing is ever instantiated, so an object of a class that is not
 * loaded, or one crafted to attack `unserialize()`, is only text here.
 *
 * Refused, so the caller leaves the cell as it is and reports it: a value that looks
 * serialized but does not read ({@see self::UNREADABLE}), the opaque `C:` format of a
 * class implementing `Serializable` ({@see self::CUSTOM}), and a value nested deeper or
 * holding more elements than the limits allow ({@see self::LIMITS}).
 *
 * @phpstan-type FirstMatch array{old_offset:int,old_length:int,new_offset:int,new_length:int,header:array{0:int,1:int}|null}
 */
final class SerializedText {

	public const UNREADABLE = 'serialized_unreadable';
	public const CUSTOM     = 'serialized_custom';
	public const LIMITS     = 'serialized_limits';

	/**
	 * Deepest nesting walked. The walk recurses: two calls per array or object level and four
	 * per serialized string inside a string, so the limit is what keeps the stack under
	 * Xdebug's default `max_nesting_level` of 256, above which Xdebug aborts the request.
	 * Xdebug 2 (the PHP 7.1 stand) applies it in every mode.
	 */
	public const MAX_DEPTH = 32;

	/** Most elements (array entries and properties together) walked in one value. */
	private const MAX_ELEMENTS = 200000;

	/** @var string */
	private $data;

	/** @var int */
	private $pos;

	/** @var int */
	private $end;

	/** @var string[] */
	private $out = array();

	/** @var int Bytes written to {@see self::$out}. */
	private $written = 0;

	/** @var int Elements walked so far, nested serialized strings included. */
	private $elements;

	/** @var int */
	private $count = 0;

	/**
	 * Where the first replacement landed, as {@see ReplacePattern::replace()} reports it.
	 *
	 * @var FirstMatch|null
	 */
	private $first;

	/** @var callable(string):(array{value:string,count:int,first:FirstMatch|null}|string) */
	private $replace;

	/**
	 * A walk over `$data` from `$start` to `$end`.
	 *
	 * @param callable(string): (array{value:string,count:int,first:FirstMatch|null}|string) $replace {@see ReplacePattern::replace()}.
	 */
	private function __construct( string $data, int $start, int $end, callable $replace, int $elements ) {
		$this->data     = $data;
		$this->pos      = $start;
		$this->end      = $end;
		$this->replace  = $replace;
		$this->elements = $elements;
	}

	/**
	 * Whether a value is serialized the way WordPress's `is_serialized()` decides it — plus
	 * the `C:` format, which WordPress does not recognise but which a replacement would
	 * still break.
	 */
	public static function looks_serialized( string $value ): bool {
		$value = trim( $value );
		if ( 'N;' === $value ) {
			return true;
		}
		if ( strlen( $value ) < 4 || ':' !== $value[1] ) {
			return false;
		}
		$last = substr( $value, -1 );
		if ( ';' !== $last && '}' !== $last ) {
			return false;
		}

		switch ( $value[0] ) {
			case 's':
				return '"' === substr( $value, -2, 1 ) && 1 === preg_match( '/^s:\d+:"/', $value );
			case 'a':
			case 'O':
			case 'E':
			case 'C':
				return 1 === preg_match( '/^' . $value[0] . ':\d+:/', $value );
			case 'b':
			case 'i':
			case 'd':
				return 1 === preg_match( '/^' . $value[0] . ':[0-9.E+-]+;$/', $value );
			default:
				return false;
		}
	}

	/**
	 * Apply `$replace` to every string value of a serialized value.
	 *
	 * @param callable(string): (array{value:string,count:int,first:FirstMatch|null}|string) $replace
	 *        {@see ReplacePattern::replace()}: a string in, its result out.
	 * @return array{value:string,count:int,first:FirstMatch|null}|string The new
	 *         value, or the reason the cell is left alone: one of this class's constants, or
	 *         the error `$replace` answered.
	 */
	public static function rewrite( string $value, callable $replace ) {
		$encoding = self::byte_mode();
		try {
			$elements = 0;

			return self::walk( $value, $replace, 0, $elements );
		} finally {
			if ( null !== $encoding ) {
				mb_internal_encoding( $encoding );
			}
		}
	}

	/**
	 * The walk itself, whitespace around the value kept as it is (WordPress trims it before
	 * unserializing). A serialized string inside it is walked with the depth and the element
	 * count carried on, so nesting through strings meets the same limits.
	 *
	 * @param callable(string): (array{value:string,count:int,first:FirstMatch|null}|string) $replace
	 * @param int $elements Elements walked so far; updated.
	 * @return array{value:string,count:int,first:FirstMatch|null}|string
	 */
	private static function walk( string $value, callable $replace, int $depth, int &$elements ) {
		$length = strlen( $value );
		$start  = $length - strlen( ltrim( $value ) );
		$end    = strlen( rtrim( $value ) );

		$walker = new self( $value, $start, $end, $replace, $elements );
		$walker->emit( (string) substr( $value, 0, $start ) );
		try {
			$walker->value( $depth );
		} catch ( SerializedRefusal $refusal ) {
			return $refusal->getMessage();
		} finally {
			$elements = $walker->elements;
		}
		if ( $walker->pos !== $end ) {
			return self::UNREADABLE;
		}
		$walker->emit( (string) substr( $value, $end ) );

		return array(
			'value' => implode( '', $walker->out ),
			'count' => $walker->count,
			'first' => $walker->first,
		);
	}

	/**
	 * One value at the cursor, copied or rewritten into the output.
	 *
	 * @throws SerializedRefusal When it does not read, or reaches a limit.
	 */
	private function value( int $depth ): void {
		if ( $depth > self::MAX_DEPTH ) {
			throw new SerializedRefusal( self::LIMITS );
		}
		if ( $this->pos + 1 >= $this->end ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}

		$type = $this->data[ $this->pos ];
		if ( 'N' === $type ) {
			$this->expect( 'N;' );
			$this->emit( 'N;' );
			return;
		}
		if ( ':' !== $this->data[ $this->pos + 1 ] ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}

		switch ( $type ) {
			case 's':
				$this->string_value( $depth );
				return;
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$this->scalar();
				return;
			case 'a':
				$this->collection( $depth, false );
				return;
			case 'O':
				$this->collection( $depth, true );
				return;
			case 'E':
				$this->emit( $this->string_token() );
				return;
			case 'C':
				throw new SerializedRefusal( self::CUSTOM );
			default:
				throw new SerializedRefusal( self::UNREADABLE );
		}
	}

	/**
	 * `b:`, `i:`, `d:`, `r:` and `R:` — everything up to the `;`, copied.
	 *
	 * @throws SerializedRefusal
	 */
	private function scalar(): void {
		$stop = strpos( $this->data, ';', $this->pos );
		if ( false === $stop || $stop >= $this->end ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}

		$body = (string) substr( $this->data, $this->pos + 2, $stop - $this->pos - 2 );
		$type = $this->data[ $this->pos ];
		$ok   = 'b' === $type ? ( '0' === $body || '1' === $body )
			: ( 'd' === $type ? 1 === preg_match( '/^(?:-?INF|NAN|[0-9.eE+-]+)$/', $body ) : 1 === preg_match( '/^-?\d+$/', $body ) );
		if ( ! $ok ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}

		$this->emit( (string) substr( $this->data, $this->pos, $stop + 1 - $this->pos ) );
		$this->pos = $stop + 1;
	}

	/**
	 * `a:n:{…}` and `O:len:"class":n:{…}` — keys and property names copied, values walked.
	 *
	 * @throws SerializedRefusal
	 */
	private function collection( int $depth, bool $is_object ): void {
		$head = $this->pos;
		if ( $is_object ) {
			$this->string_token( ':' );
		} else {
			$this->pos += 2;
		}
		$count = $this->number();
		$this->expect( ':{' );
		$this->emit( (string) substr( $this->data, $head, $this->pos - $head ) );

		$this->elements += $count;
		if ( $this->elements > self::MAX_ELEMENTS ) {
			throw new SerializedRefusal( self::LIMITS );
		}

		for ( $i = 0; $i < $count; $i++ ) {
			$this->key();
			$this->value( $depth + 1 );
		}

		$this->expect( '}' );
		$this->emit( '}' );
	}

	/**
	 * An array key or a property name (`i:` or `s:`), copied byte for byte. An object holds
	 * `i:` keys too: a class with `__serialize()` (PHP 7.4+, `ArrayObject` among them)
	 * writes the array it returns as the object's members.
	 *
	 * @throws SerializedRefusal
	 */
	private function key(): void {
		if ( $this->pos + 1 >= $this->end || ':' !== $this->data[ $this->pos + 1 ] ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}

		$type = $this->data[ $this->pos ];
		if ( 's' === $type ) {
			$this->emit( $this->string_token() );
			return;
		}
		if ( 'i' === $type ) {
			$this->scalar();
			return;
		}

		throw new SerializedRefusal( self::UNREADABLE );
	}

	/**
	 * A string value: its content rewritten, and its length written again.
	 *
	 * @throws SerializedRefusal
	 */
	private function string_value( int $depth ): void {
		$old_head   = $this->pos;
		$this->pos += 2;
		$length     = $this->number();
		$this->expect( ':"' );
		$start = $this->pos;
		if ( $start + $length + 2 > $this->end || '";' !== substr( $this->data, $start + $length, 2 ) ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}
		$content   = (string) substr( $this->data, $start, $length );
		$this->pos = $start + $length + 2;

		$result = $this->rewrite_content( $content, $depth );
		if ( 0 === $result['count'] ) {
			$this->emit( (string) substr( $this->data, $old_head, $this->pos - $old_head ) );
			return;
		}

		$header   = 's:' . strlen( $result['value'] ) . ':';
		$new_head = $this->written;
		$offset   = $new_head + strlen( $header ) + 1;
		$this->emit( $header . '"' . $result['value'] . '";' );
		$this->count += $result['count'];

		if ( null === $this->first && is_array( $result['first'] ) ) {
			$first = $result['first'];
			$inner = $first['header'];
			// The innermost length that changed is the one the preview marks.
			$marked = null !== $inner
				? array( $offset + $inner[0], $offset + $inner[1] )
				: ( strlen( $content ) !== strlen( $result['value'] ) ? array( $new_head, $new_head + strlen( $header ) ) : null );

			$this->first = array(
				'old_offset' => $start + $first['old_offset'],
				'old_length' => $first['old_length'],
				'new_offset' => $offset + $first['new_offset'],
				'new_length' => $first['new_length'],
				'header'     => $marked,
			);
		}
	}

	/**
	 * A string's content after the replacement: walked again when it is serialized itself,
	 * replaced as text otherwise.
	 *
	 * @return array{value:string,count:int,first:FirstMatch|null}
	 * @throws SerializedRefusal When the replacement refuses the content.
	 */
	private function rewrite_content( string $content, int $depth ): array {
		if ( self::looks_serialized( $content ) ) {
			if ( $depth + 1 > self::MAX_DEPTH ) {
				throw new SerializedRefusal( self::LIMITS );
			}
			++$this->elements;
			$nested = self::walk( $content, $this->replace, $depth + 1, $this->elements );
			if ( is_array( $nested ) ) {
				return $nested;
			}
			// Text that only looks serialized is text: nothing could unserialize it anyway.
			// An array or an object head that does not read is refused instead: replacing
			// inside it as text would break the lengths of whatever it does hold.
			if ( self::UNREADABLE !== $nested || 1 === preg_match( '/^\s*[aO]:/', $content ) ) {
				throw new SerializedRefusal( $nested );
			}
		}

		$result = call_user_func( $this->replace, $content );
		if ( ! is_array( $result ) ) {
			throw new SerializedRefusal( (string) $result );
		}

		return $result;
	}

	/**
	 * A `<letter>:len:"bytes"` token followed by `$tail` (`";` for a string, `:` before an
	 * object's member count), returned whole; the cursor moves past it.
	 *
	 * @throws SerializedRefusal
	 */
	private function string_token( string $tail = '";' ): string {
		$head       = $this->pos;
		$this->pos += 2;
		$length     = $this->number();
		$this->expect( ':"' );
		$close = $this->pos + $length;
		if ( $close + strlen( $tail ) + 1 > $this->end + 1 || '"' . substr( $tail, -1 ) !== substr( $this->data, $close, 2 ) ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}
		$this->pos = $close + 2;

		return (string) substr( $this->data, $head, $this->pos - $head );
	}

	/**
	 * Digits at the cursor.
	 *
	 * @throws SerializedRefusal
	 */
	private function number(): int {
		$digits = strspn( $this->data, '0123456789', $this->pos, min( 20, $this->end - $this->pos ) );
		if ( 0 === $digits ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}
		$number     = (int) substr( $this->data, $this->pos, $digits );
		$this->pos += $digits;

		return $number;
	}

	/**
	 * Literal bytes at the cursor.
	 *
	 * @throws SerializedRefusal
	 */
	private function expect( string $literal ): void {
		$length = strlen( $literal );
		if ( $this->pos + $length > $this->end || substr( $this->data, $this->pos, $length ) !== $literal ) {
			throw new SerializedRefusal( self::UNREADABLE );
		}
		$this->pos += $length;
	}

	private function emit( string $bytes ): void {
		$this->out[]    = $bytes;
		$this->written += strlen( $bytes );
	}

	/**
	 * Lengths are bytes. Where `mbstring.func_overload` makes `strlen()` and `substr()` count
	 * characters (PHP 7, removed in 8.0), count in `8bit` for the walk.
	 *
	 * @return string|null The encoding to put back, or null when nothing was changed.
	 */
	private static function byte_mode(): ?string {
		if ( ! function_exists( 'mb_internal_encoding' ) || 0 === ( 2 & (int) ini_get( 'mbstring.func_overload' ) ) ) { // phpcs:ignore PHPCompatibility.IniDirectives.RemovedIniDirectives.mbstring_func_overloadDeprecatedRemoved -- read only, for the PHP 7 servers that still have it
			return null;
		}
		$encoding = (string) mb_internal_encoding();
		mb_internal_encoding( '8bit' );

		return $encoding;
	}
}
