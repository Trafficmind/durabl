<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * Base64url (RFC 4648 §5) — how every WebAuthn value crosses the wire.
 *
 * Decoding is **strict**: padding, whitespace, `+`/`/` and any other stray character are
 * refused rather than ignored. `base64_decode()`'s lenient mode would accept several
 * spellings of one value, and the challenge comparison downstream is a byte equality —
 * two spellings of the same challenge would compare unequal, while two spellings of a
 * credential ID would hash to two different rows.
 */
final class Base64Url {

	/** Longest input decode accepts, in characters — four times our largest payload. */
	private const MAX_INPUT_CHARS = 1048576;

	public static function encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the wire format of every WebAuthn binary field, not obfuscation.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/**
	 * Decode one canonical, unpadded base64url value.
	 *
	 * @throws WebAuthnException When the input is not canonical, unpadded base64url.
	 */
	public static function decode( string $value ): string {
		$length = strlen( $value );

		if ( 0 === $length || $length > self::MAX_INPUT_CHARS ) {
			throw new WebAuthnException( 'base64url: empty or oversized input' );
		}

		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/', $value ) ) {
			throw new WebAuthnException( 'base64url: input outside the alphabet' );
		}

		// A base64 quantum is 4 characters carrying 3 bytes; 1 left over encodes nothing.
		if ( 1 === $length % 4 ) {
			throw new WebAuthnException( 'base64url: truncated final quantum' );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- as above.
		$decoded = base64_decode( strtr( $value, '-_', '+/' ), true );

		if ( ! is_string( $decoded ) ) {
			throw new WebAuthnException( 'base64url: input rejected by the decoder' );
		}

		// A final quantum may carry unused low bits, and two spellings would then decode
		// to the same bytes. Re-encoding is the cheapest way to demand the canonical one.
		if ( ! hash_equals( self::encode( $decoded ), $value ) ) {
			throw new WebAuthnException( 'base64url: non-canonical encoding' );
		}

		return $decoded;
	}
}
