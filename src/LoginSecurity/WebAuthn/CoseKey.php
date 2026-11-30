<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * A COSE_Key (RFC 8152) as an authenticator hands it over, turned into something
 * `openssl_verify()` will accept.
 *
 * **Two algorithms, and no more.** ES256 and RS256 are what
 * `pubKeyCredParams` offers, so they are what may come back; every platform
 * authenticator in use signs with the first. Widening this list means widening that
 * offer, in that order.
 *
 * **The stored key must be the canonical encoding of itself.** `parse()` rebuilds the
 * CTAP2 canonical bytes for the key it just read and refuses anything that does not
 * match them byte for byte. That is what makes the column safe to store raw: the bytes
 * that verified at registration are the only bytes that can decode to this key, so the
 * re-parse at every sign-in cannot be steered somewhere else by a second spelling — and
 * it subsumes the per-entry type checks, since a coordinate sent as a text string, an
 * extra map entry or a reordered map all produce different bytes.
 */
final class CoseKey {

	/** ECDSA over P-256 with SHA-256. */
	public const ALG_ES256 = -7;

	/** RSASSA-PKCS1-v1_5 with SHA-256. */
	public const ALG_RS256 = -257;

	/** Widest COSE key the two supported algorithms can produce (RSA-4096). */
	private const MAX_INPUT_BYTES = 529;

	/** RSA moduli outside this range are refused: too small to trust, too large to be real. */
	private const MIN_RSA_MODULUS_BITS = 2048;

	private const MAX_RSA_MODULUS_BITS = 4096;

	/**
	 * DER prefix of a P-256 SubjectPublicKeyInfo, up to the uncompressed point.
	 *
	 * Constant because every field in it is: SEQUENCE { SEQUENCE { id-ecPublicKey,
	 * prime256v1 }, BIT STRING (66 bytes, 0 unused) } — only the 64 coordinate bytes
	 * after the `04` marker change.
	 */
	private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d03010703420004';

	/** @var string */
	private $pem;

	/** @var int */
	private $algorithm;

	private function __construct( string $pem, int $algorithm ) {
		$this->pem       = $pem;
		$this->algorithm = $algorithm;
	}

	/**
	 * Read a COSE key and turn it into a key OpenSSL will verify with.
	 *
	 * @throws WebAuthnException When the key is malformed, non-canonical, unsupported or
	 *                           rejected by OpenSSL.
	 */
	public static function parse( string $cose ): self {
		if ( ! function_exists( 'openssl_pkey_get_public' ) ) {
			throw new WebAuthnException( 'cose: the OpenSSL extension is not available' );
		}

		if ( '' === $cose || strlen( $cose ) > self::MAX_INPUT_BYTES ) {
			throw new WebAuthnException( 'cose: empty or oversized key' );
		}

		$map = CborDecoder::decode( $cose );

		if ( ! is_array( $map ) || ! isset( $map[1], $map[3] ) || ! is_int( $map[1] ) || ! is_int( $map[3] ) ) {
			throw new WebAuthnException( 'cose: key is not a map carrying kty and alg' );
		}

		$key_type  = $map[1];
		$algorithm = $map[3];

		if ( 2 === $key_type && self::ALG_ES256 === $algorithm ) {
			$parsed = self::from_ec2( $map );
		} elseif ( 3 === $key_type && self::ALG_RS256 === $algorithm ) {
			$parsed = self::from_rsa( $map );
		} else {
			throw new WebAuthnException( esc_html( "cose: unsupported key type {$key_type} / algorithm {$algorithm}" ) );
		}

		if ( ! hash_equals( $parsed['canonical'], $cose ) ) {
			throw new WebAuthnException( 'cose: key is not in its canonical encoding' );
		}

		return new self( self::pem_encode( $parsed['der'] ), $algorithm );
	}

	/** PEM SubjectPublicKeyInfo, the form `openssl_verify()` takes. */
	public function pem(): string {
		return $this->pem;
	}

	/** The COSE algorithm identifier this key was registered under. */
	public function algorithm(): int {
		return $this->algorithm;
	}

	/**
	 * The P-256 half.
	 *
	 * @param array<int|string, mixed> $map
	 * @return array{der: string, canonical: string}
	 * @throws WebAuthnException
	 */
	private static function from_ec2( array $map ): array {
		if (
			5 !== count( $map )
			|| ! isset( $map[-1], $map[-2], $map[-3] )
			|| 1 !== $map[-1]
			|| ! is_string( $map[-2] ) || 32 !== strlen( $map[-2] )
			|| ! is_string( $map[-3] ) || 32 !== strlen( $map[-3] )
		) {
			throw new WebAuthnException( 'cose: EC2 key is not a P-256 key with two 32-byte coordinates' );
		}

		$x = $map[-2];
		$y = $map[-3];

		$der = self::hex( self::P256_SPKI_PREFIX ) . $x . $y;

		// map(5) { 1: 2, 3: -7, -1: 1, -2: bstr(32) x, -3: bstr(32) y }, keys in the
		// order CTAP2's canonical form puts them in.
		$canonical = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20" . $x . "\x22\x58\x20" . $y;

		$bits = self::assert_openssl_accepts( self::pem_encode( $der ), OPENSSL_KEYTYPE_EC );

		if ( 256 !== $bits ) {
			throw new WebAuthnException( 'cose: EC key is not 256 bits wide' );
		}

		return array(
			'der'       => $der,
			'canonical' => $canonical,
		);
	}

	/**
	 * The RSA half.
	 *
	 * @param array<int|string, mixed> $map
	 * @return array{der: string, canonical: string}
	 * @throws WebAuthnException
	 */
	private static function from_rsa( array $map ): array {
		if (
			4 !== count( $map )
			|| ! isset( $map[-1], $map[-2] )
			|| ! is_string( $map[-1] ) || ! is_string( $map[-2] )
		) {
			throw new WebAuthnException( 'cose: RSA key does not carry a modulus and an exponent' );
		}

		$modulus  = $map[-1];
		$exponent = $map[-2];

		self::assert_rsa_components( $modulus, $exponent );

		$der = self::sequence(
			self::sequence( self::hex( '06092a864886f70d010101' ) . "\x05\x00" )
			. self::bit_string( self::sequence( self::integer( $modulus ) . self::integer( $exponent ) ) )
		);

		// map(4) { 1: 3, 3: -257, -1: bstr n, -2: bstr e } — -257 is a two-byte argument.
		$canonical = "\xa4\x01\x03\x03\x39\x01\x00\x20" . self::byte_string( $modulus )
			. "\x21" . self::byte_string( $exponent );

		$bits = self::assert_openssl_accepts( self::pem_encode( $der ), OPENSSL_KEYTYPE_RSA );

		if ( $bits < self::MIN_RSA_MODULUS_BITS || $bits > self::MAX_RSA_MODULUS_BITS ) {
			throw new WebAuthnException( esc_html( "cose: RSA modulus of {$bits} bits outside the accepted range" ) );
		}

		return array(
			'der'       => $der,
			'canonical' => $canonical,
		);
	}

	/**
	 * Bounds an RSA key must meet before OpenSSL is asked about it.
	 *
	 * The components are unsigned big-endian integers, so a leading zero byte is already
	 * a non-canonical encoding; an even modulus or an even exponent is not an RSA key at
	 * all, and an exponent below 3 makes the signature scheme trivially forgeable.
	 *
	 * @throws WebAuthnException
	 */
	private static function assert_rsa_components( string $modulus, string $exponent ): void {
		$modulus_length  = strlen( $modulus );
		$exponent_length = strlen( $exponent );

		if (
			$modulus_length < 1 || $modulus_length > 512 || "\x00" === $modulus[0]
			|| 0 === ( ord( $modulus[ $modulus_length - 1 ] ) & 1 )
		) {
			throw new WebAuthnException( 'cose: RSA modulus is malformed' );
		}

		if (
			$exponent_length < 1 || $exponent_length > 4 || "\x00" === $exponent[0]
			|| 0 === ( ord( $exponent[ $exponent_length - 1 ] ) & 1 )
			|| ( 1 === $exponent_length && ord( $exponent[0] ) < 3 )
		) {
			throw new WebAuthnException( 'cose: RSA exponent is malformed' );
		}
	}

	/**
	 * Hand the built DER to OpenSSL and report the key width it read.
	 *
	 * This is the check that the bytes above really describe a key — the coordinates of a
	 * point that is on the curve, a modulus OpenSSL will use — rather than merely being
	 * the right length.
	 *
	 * @return int Key size in bits.
	 * @throws WebAuthnException
	 */
	private static function assert_openssl_accepts( string $pem, int $expected_type ): int {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a rejected key is the answer this asks for, not a condition to report.
		$key = @openssl_pkey_get_public( $pem );

		if ( false === $key ) {
			throw new WebAuthnException( 'cose: OpenSSL rejected the reconstructed key' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as above.
		$details = @openssl_pkey_get_details( $key );

		if ( ! is_array( $details ) || ! isset( $details['type'], $details['bits'] ) || $details['type'] !== $expected_type ) {
			throw new WebAuthnException( 'cose: reconstructed key is not of the expected type' );
		}

		return (int) $details['bits'];
	}

	private static function pem_encode( string $der ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM is base64 by definition, not obfuscation.
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	private static function hex( string $hex ): string {
		return (string) hex2bin( $hex );
	}

	private static function sequence( string $payload ): string {
		return "\x30" . self::der_length( strlen( $payload ) ) . $payload;
	}

	private static function bit_string( string $payload ): string {
		return "\x03" . self::der_length( strlen( $payload ) + 1 ) . "\x00" . $payload;
	}

	/** DER INTEGER from an unsigned big-endian value: no leading zeros, never negative. */
	private static function integer( string $value ): string {
		$value = ltrim( $value, "\x00" );

		if ( '' === $value ) {
			$value = "\x00";
		}

		if ( 0 !== ( ord( $value[0] ) & 0x80 ) ) {
			$value = "\x00" . $value;
		}

		return "\x02" . self::der_length( strlen( $value ) ) . $value;
	}

	private static function der_length( int $length ): string {
		if ( $length < 0x80 ) {
			return chr( $length );
		}

		$bytes = '';

		while ( $length > 0 ) {
			$bytes    = chr( $length & 0xff ) . $bytes;
			$length >>= 8;
		}

		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}

	/** A CBOR byte string in the shortest length form, for the canonical comparison. */
	private static function byte_string( string $value ): string {
		$length = strlen( $value );

		if ( $length < 24 ) {
			return chr( 0x40 | $length ) . $value;
		}

		if ( $length < 256 ) {
			return "\x58" . chr( $length ) . $value;
		}

		if ( $length < 65536 ) {
			return "\x59" . pack( 'n', $length ) . $value;
		}

		throw new WebAuthnException( 'cose: component too large to encode' );
	}
}
