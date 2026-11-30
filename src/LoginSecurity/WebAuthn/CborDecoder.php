<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * The CBOR (RFC 8949) subset WebAuthn actually uses, read from bytes an attacker chose.
 *
 * **A decoder, not a parser library.** Everything outside CTAP2's canonical form is
 * refused rather than tolerated: indefinite lengths, non-shortest length heads, tags,
 * floats, and duplicate map keys. None of it can appear in an attestation object or a
 * COSE key from a conforming authenticator, and each is a way to hand two different
 * readers two different values out of one byte string.
 *
 * **Four bounds, because the input arrives before any of it is trusted.** A length field
 * is 64 bits wide, so a two-byte header can claim a four-gigabyte string and a five-byte
 * one can nest deeper than the stack: every collection is checked against what is
 * actually left in the buffer, and the totals below cap the work one payload can ask for.
 *
 * Map keys come back as PHP array keys, so a text key spelling an integer is refused —
 * PHP would coerce `"1"` to `1` and let a second value take the first one's place.
 */
final class CborDecoder {

	/** Largest payload accepted at all. */
	public const MAX_INPUT_BYTES = 262144;

	/** Largest number of entries one array or map may declare. */
	public const MAX_COLLECTION_ITEMS = 1024;

	/** Deepest nesting accepted — a COSE key is 2, an attestation object 2. */
	public const MAX_DEPTH = 32;

	/** Largest number of items one payload may decode to, nesting included. */
	public const MAX_TOTAL_ITEMS = 4096;

	/** @var string */
	private $data;

	/** @var int */
	private $length;

	/** @var int */
	private $offset = 0;

	/** @var int */
	private $items = 0;

	private function __construct( string $data ) {
		$this->data   = $data;
		$this->length = strlen( $data );
	}

	/**
	 * Decode one payload that must be exactly one item.
	 *
	 * Trailing bytes are an error rather than an ignored remainder: a caller that stored
	 * what it decoded would otherwise persist a value it never read.
	 *
	 * @return mixed
	 * @throws WebAuthnException When the input is malformed, non-canonical or oversized.
	 */
	public static function decode( string $data ) {
		$decoder = new self( self::bounded( $data ) );
		$value   = $decoder->read_item( 1 );

		if ( $decoder->offset !== $decoder->length ) {
			throw new WebAuthnException( 'cbor: trailing bytes after the top-level item' );
		}

		return $value;
	}

	/**
	 * Decode the item starting at `$start` and report where it ended.
	 *
	 * Authenticator data embeds a COSE key with no length in front of it, so the only way
	 * to find what follows the key is to decode it and ask how far the reader got.
	 *
	 * @return array{value: mixed, end: int}
	 * @throws WebAuthnException When the input is malformed, non-canonical or oversized.
	 */
	public static function decode_prefix( string $data, int $start ): array {
		if ( $start < 0 || $start > strlen( $data ) ) {
			throw new WebAuthnException( 'cbor: start offset outside the buffer' );
		}

		$decoder         = new self( self::bounded( $data ) );
		$decoder->offset = $start;
		$value           = $decoder->read_item( 1 );

		return array(
			'value' => $value,
			'end'   => $decoder->offset,
		);
	}

	private static function bounded( string $data ): string {
		if ( strlen( $data ) > self::MAX_INPUT_BYTES ) {
			throw new WebAuthnException( 'cbor: payload larger than the accepted maximum' );
		}

		return $data;
	}

	/**
	 * One item, and whatever it contains.
	 *
	 * @return mixed
	 * @throws WebAuthnException
	 */
	private function read_item( int $depth ) {
		if ( $depth > self::MAX_DEPTH ) {
			throw new WebAuthnException( 'cbor: nesting deeper than the accepted maximum' );
		}

		++$this->items;

		if ( $this->items > self::MAX_TOTAL_ITEMS ) {
			throw new WebAuthnException( 'cbor: more items than the accepted maximum' );
		}

		$initial = ord( $this->take( 1 ) );
		$major   = $initial >> 5;
		$minor   = $initial & 0x1f;

		switch ( $major ) {
			case 0:
				return $this->read_argument( $minor );

			case 1:
				// `read_argument()` caps the argument at PHP_INT_MAX, and -1 - PHP_INT_MAX
				// is exactly PHP_INT_MIN, so every value it can return maps exactly.
				return -1 - $this->read_argument( $minor );

			case 2:
				return $this->take( $this->read_length( $minor ) );

			case 3:
				$text = $this->take( $this->read_length( $minor ) );

				if ( 1 !== preg_match( '//u', $text ) ) {
					throw new WebAuthnException( 'cbor: text string is not valid UTF-8' );
				}

				return $text;

			case 4:
				return $this->read_array( $this->read_length( $minor ), $depth );

			case 5:
				return $this->read_map( $this->read_length( $minor ), $depth );

			case 7:
				return $this->read_simple( $minor );
		}

		// Every other major type is handled above, so this is major type 6: a value
		// wrapped in a tag, which nothing in a WebAuthn payload carries.
		throw new WebAuthnException( 'cbor: tagged values are not supported' );
	}

	/**
	 * The head's argument, in the shortest form that can express it.
	 *
	 * The shortest-form rule is what makes one value have one encoding: without it
	 * `0x18 0x01` and `0x01` are both "1", and two payloads that differ byte for byte
	 * decode to the same key — which is how a canonical-form check is defeated.
	 *
	 * @throws WebAuthnException
	 */
	private function read_argument( int $minor ): int {
		if ( $minor < 24 ) {
			return $minor;
		}

		switch ( $minor ) {
			case 24:
				$value = ord( $this->take( 1 ) );
				$floor = 24;
				break;

			case 25:
				$value = self::unpack_uint( 'n', $this->take( 2 ) );
				$floor = 256;
				break;

			case 26:
				$value = self::unpack_uint( 'N', $this->take( 4 ) );
				$floor = 65536;
				break;

			case 27:
				$bytes = $this->take( 8 );
				$high  = self::unpack_uint( 'N', (string) substr( $bytes, 0, 4 ) );
				$low   = self::unpack_uint( 'N', (string) substr( $bytes, 4, 4 ) );

				// PHP integers are signed, so the top bit is not ours to use — and no
				// length this decoder accepts comes anywhere near it.
				if ( $high > 0x7fffffff ) {
					throw new WebAuthnException( 'cbor: argument outside the PHP integer range' );
				}

				$value = ( $high << 32 ) | $low;
				$floor = 4294967296;
				break;

			default:
				// 28-30 are reserved; 31 is the indefinite length this decoder refuses.
				throw new WebAuthnException( 'cbor: reserved or indefinite length' );
		}

		if ( $value < $floor ) {
			throw new WebAuthnException( 'cbor: argument not in its shortest form' );
		}

		return $value;
	}

	/** A length that must also fit in what is left of the buffer. */
	private function read_length( int $minor ): int {
		$length = $this->read_argument( $minor );

		if ( $length > $this->length - $this->offset ) {
			throw new WebAuthnException( 'cbor: declared length exceeds the remaining input' );
		}

		return $length;
	}

	/**
	 * A definite-length array.
	 *
	 * @return array<int, mixed>
	 * @throws WebAuthnException
	 */
	private function read_array( int $count, int $depth ): array {
		$this->guard_collection( $count );

		$items = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$items[] = $this->read_item( $depth + 1 );
		}

		return $items;
	}

	/**
	 * A definite-length map with unique, non-colliding keys.
	 *
	 * @return array<int|string, mixed>
	 * @throws WebAuthnException
	 */
	private function read_map( int $count, int $depth ): array {
		$this->guard_collection( $count );

		$map = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$key = $this->read_item( $depth + 1 );

			if ( ! is_int( $key ) && ! is_string( $key ) ) {
				throw new WebAuthnException( 'cbor: map key is neither an integer nor a string' );
			}

			// PHP folds "1" into 1, so a text key spelling an integer could take an
			// integer key's place — and the duplicate check below would never see it.
			if ( is_string( $key ) && 1 === preg_match( '/\A(0|-?[1-9][0-9]*)\z/', $key ) ) {
				throw new WebAuthnException( 'cbor: text map key spelling an integer' );
			}

			if ( array_key_exists( $key, $map ) ) {
				throw new WebAuthnException( 'cbor: duplicate map key' );
			}

			$map[ $key ] = $this->read_item( $depth + 1 );
		}

		return $map;
	}

	/** A collection's declared size, before any of its items are read. */
	private function guard_collection( int $count ): void {
		if ( $count > self::MAX_COLLECTION_ITEMS ) {
			throw new WebAuthnException( 'cbor: collection larger than the accepted maximum' );
		}

		// Each item is at least one byte, so a collection claiming more than the buffer
		// holds is refused here instead of after allocating for it.
		if ( $count > $this->length - $this->offset ) {
			throw new WebAuthnException( 'cbor: collection larger than the remaining input' );
		}
	}

	/**
	 * The three simple values that appear in extension maps. Floats (25-27) and the
	 * remaining simple values carry no meaning here and are refused.
	 *
	 * @return bool|null
	 * @throws WebAuthnException
	 */
	private function read_simple( int $minor ) {
		switch ( $minor ) {
			case 20:
				return false;

			case 21:
				return true;

			case 22:
				return null;
		}

		// The rest of major type 7 is the floats and the undefined value, none of which
		// appears in an attestation object or a COSE key.
		throw new WebAuthnException( 'cbor: unsupported simple value or float' );
	}

	/**
	 * The next `$count` bytes, or a refusal.
	 *
	 * @throws WebAuthnException
	 */
	private function take( int $count ): string {
		if ( $count < 0 || $count > $this->length - $this->offset ) {
			throw new WebAuthnException( 'cbor: input ended before the item did' );
		}

		$bytes         = (string) substr( $this->data, $this->offset, $count );
		$this->offset += $count;

		return $bytes;
	}

	/**
	 * The big-endian unsigned integer that `$format` (`n` or `N`) reads off `$bytes`.
	 *
	 * @throws WebAuthnException When `$bytes` is shorter than the format.
	 */
	private static function unpack_uint( string $format, string $bytes ): int {
		$unpacked = unpack( $format, $bytes );

		if ( false === $unpacked ) {
			throw new WebAuthnException( 'cbor: truncated integer' );
		}

		return (int) $unpacked[1];
	}
}
