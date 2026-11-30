<?php
namespace Durabl\Plugin\Waf\OWASP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * The body processor the edge's Coraza has selected for a request when the CRS rules start:
 * the value of `REQBODY_PROCESSOR`. It is a statement about the edge, nothing more: which
 * body the plugin parses and which it hides from a rule is decided elsewhere
 * ({@see RequestVariables}, `RequestArgs::classify_body()`), and this class must never
 * influence that.
 *
 * The edge decides in three steps, and the last that selects something wins
 * (`go-web-server` `internal/service/waf_directives.go`, `waf_body_classifier.go`,
 * `waf_service.go`, and Coraza's `AddRequestHeader`):
 *
 * 1. Coraza reads the header: a value starting with `application/x-www-form-urlencoded` is
 *    `URLENCODED`, one starting with `multipart/form-data` is `MULTIPART`.
 * 2. Rules 200000, 200001, 200006 and 200007 match the whole lower-cased header by prefix or
 *    pattern: `XML`, `JSON`, `JSON` (`application/<a-z0-9.->+json`) and `URLENCODED`.
 * 3. For a request with a body that is not content-encoded, the edge's own classifier
 *    selects a processor, and rules 200008 to 200011 apply it: from the first value of the
 *    declared type (`declaredBodyProcessor`: a prefix list, and any `application/*+json`), or,
 *    when the type selects none, from the first 512 bytes (`classifyBodyContent`): `JSON` for
 *    a document starting with `{` or `[`, `XML` for markup, `URLENCODED` for text with no type
 *    declared at all, `RAW` for text with any other type, none for a binary body.
 *    `MULTIPART` is never written this way. The content-based choice is applied only where
 *    the zone's body inspection is on (`bodyInspectionEnabledFor`) and the body policy
 *    enforces; in record mode, or with body inspection off, such a body is not written to the
 *    main transaction. This class mirrors body inspection on in the enforcing mode, the one
 *    that is switched on.
 *
 * The CRS initialization helpers run after these ({@see InitializationHelpers}).
 */
final class BodyProcessor {

	/** The bytes of the body the edge's classifier reads. */
	const PEEK_BYTES = 512;

	/** Media type prefix => processor, in the order of `requestBodyProcessorPrefixes`. */
	const DECLARED_PREFIXES = array(
		'application/x-www-form-urlencoded' => 'URLENCODED',
		'multipart/form-data'               => 'MULTIPART',
		'application/json'                  => 'JSON',
		'application/xml'                   => 'XML',
		'application/soap+xml'              => 'XML',
		'text/xml'                          => 'XML',
	);

	/** Signatures of a binary body, matched at offset 0 of the peek. */
	const MAGIC_PREFIXES = array( "\x89PNG", "\xFF\xD8\xFF", "PK\x03\x04", "\x1F\x8B", "\x28\xB5\x2F\xFD", "7z\xBC\xAF\x27\x1C", "\x00asm" );

	/**
	 * The processor the edge selects for this request.
	 *
	 * @param string $content_type     The request's Content-Type header value.
	 * @param string $content_encoding The request's Content-Encoding header value.
	 * @param string $raw_body         The request body as the plugin read it.
	 * @return string `URLENCODED`, `MULTIPART`, `JSON`, `XML`, `RAW`, or `''` for none.
	 */
	public static function select( string $content_type, string $content_encoding, string $raw_body ): string {
		$header    = strtolower( $content_type );
		$value     = trim( $header );
		$processor = '';

		if ( 0 === strpos( $value, 'application/x-www-form-urlencoded' ) ) {
			$processor = 'URLENCODED';
		} elseif ( 0 === strpos( $value, 'multipart/form-data' ) ) {
			$processor = 'MULTIPART';
		}
		if ( 1 === preg_match( '~^(?:application(?:/soap\+|/)|text/)xml~', $header ) ) {
			$processor = 'XML';
		}
		if ( 0 === strpos( $header, 'application/json' ) || 1 === preg_match( '~^application/[a-z0-9.-]+[+]json~', $header ) ) {
			$processor = 'JSON';
		}
		if ( 0 === strpos( $header, 'application/x-www-form-urlencoded' ) ) {
			$processor = 'URLENCODED';
		}

		if ( '' !== $raw_body && ! self::is_encoded( $content_encoding ) ) {
			$chosen = self::from_body( $content_type, $raw_body );
			if ( '' !== $chosen && 'MULTIPART' !== $chosen ) {
				$processor = $chosen;
			}
		}

		return $processor;
	}

	/**
	 * The edge's classifier: the processor the declared type selects, else the one the
	 * content does.
	 */
	private static function from_body( string $content_type, string $raw_body ): string {
		$media    = self::media_type( $content_type );
		$declared = self::declared( $media );
		if ( '' !== $declared ) {
			return $declared;
		}

		$peek = (string) substr( $raw_body, 0, self::PEEK_BYTES );
		if ( self::has_magic( $peek ) ) {
			return '';
		}

		$window = 0 === strpos( $peek, "\xEF\xBB\xBF" ) ? (string) substr( $peek, 3 ) : $peek;
		$window = ltrim( $window, " \t\n\r" );
		if ( '' !== $window ) {
			$first = $window[0];
			if ( '{' === $first || '[' === $first ) {
				return 'JSON';
			}
			if ( '<' === $first && strlen( $window ) > 1 && self::is_xml_start( (string) substr( $window, 1 ) ) ) {
				return 'XML';
			}
		}
		if ( ! self::is_text( $window ) ) {
			return '';
		}

		return '' === $media ? 'URLENCODED' : 'RAW';
	}

	/** The first Content-Type value cut at `;` or `,`, trimmed and lower-cased. */
	private static function media_type( string $content_type ): string {
		$cut = strcspn( $content_type, ';,' );

		return strtolower( trim( (string) substr( $content_type, 0, $cut ) ) );
	}

	private static function declared( string $media ): string {
		foreach ( self::DECLARED_PREFIXES as $prefix => $processor ) {
			if ( 0 === strpos( $media, $prefix ) ) {
				return $processor;
			}
		}

		return 0 === strpos( $media, 'application/' ) && '+json' === substr( $media, -5 ) ? 'JSON' : '';
	}

	/** Whether any listed coding is not `identity`. */
	private static function is_encoded( string $content_encoding ): bool {
		foreach ( explode( ',', $content_encoding ) as $coding ) {
			$coding = strtolower( trim( $coding ) );
			if ( '' !== $coding && 'identity' !== $coding ) {
				return true;
			}
		}

		return false;
	}

	private static function has_magic( string $peek ): bool {
		foreach ( self::MAGIC_PREFIXES as $magic ) {
			if ( 0 === strpos( $peek, $magic ) ) {
				return true;
			}
		}
		$length = strlen( $peek );
		if ( $length >= 8 && 'ftyp' === substr( $peek, 4, 4 ) ) {
			$unpacked = unpack( 'N', $peek );
			$size     = false === $unpacked ? 0 : (int) $unpacked[1];
			if ( 0 === $size % 4 && $size >= 8 && $size <= self::PEEK_BYTES ) {
				return true;
			}
		}
		if ( 0 === strpos( $peek, 'GIF87a' ) || 0 === strpos( $peek, 'GIF89a' ) || 0 === strpos( $peek, '%PDF-' ) ) {
			return true;
		}
		if ( 0 === strpos( $peek, 'BZh' ) ) {
			return $length >= 10 && $peek[3] >= '1' && $peek[3] <= '9' && '1AY&SY' === substr( $peek, 4, 6 );
		}
		if ( 0 === strpos( $peek, 'RIFF' ) ) {
			return $length >= 12 && 4 === strlen( (string) preg_replace( '/[^ 0-9A-Za-z]/', '', (string) substr( $peek, 8, 4 ) ) );
		}

		return false;
	}

	private static function is_xml_start( string $rest ): bool {
		return 1 === preg_match( '/^(?:[!_:A-Za-z]|\?xml)/', $rest );
	}

	/**
	 * Valid UTF-8 with no NUL or C0 control but tab, line feed, carriage return and form feed;
	 * a sequence cut off by the end of the window is accepted.
	 */
	private static function is_text( string $window ): bool {
		$length = strlen( $window );
		for ( $i = 0; $i < $length; ) {
			$byte = ord( $window[ $i ] );
			if ( $byte < 0x20 && ! in_array( $byte, array( 0x09, 0x0A, 0x0D, 0x0C ), true ) ) {
				return false;
			}
			if ( $byte < 0x80 ) {
				++$i;
				continue;
			}
			if ( $byte < 0xC2 || $byte > 0xF4 ) {
				return false;
			}
			$size = $byte < 0xE0 ? 2 : ( $byte < 0xF0 ? 3 : 4 );
			if ( $i + $size > $length ) {
				return self::is_utf8_prefix( (string) substr( $window, $i ) );
			}
			if ( 1 !== preg_match( '//u', (string) substr( $window, $i, $size ) ) ) {
				return false;
			}
			$i += $size;
		}

		return true;
	}

	/** Whether the bytes are the start of a valid multi-byte sequence. */
	private static function is_utf8_prefix( string $bytes ): bool {
		$lead = ord( $bytes[0] );
		$low  = 0x80;
		$high = 0xBF;
		if ( 0xE0 === $lead ) {
			$low = 0xA0;
		} elseif ( 0xED === $lead ) {
			$high = 0x9F;
		} elseif ( 0xF0 === $lead ) {
			$low = 0x90;
		} elseif ( 0xF4 === $lead ) {
			$high = 0x8F;
		}
		for ( $i = 1, $count = strlen( $bytes ); $i < $count; $i++ ) {
			$byte = ord( $bytes[ $i ] );
			if ( $byte < ( 1 === $i ? $low : 0x80 ) || $byte > ( 1 === $i ? $high : 0xBF ) ) {
				return false;
			}
		}

		return true;
	}
}
