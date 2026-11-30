<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticator data: the fixed 37-byte header both ceremonies share, plus the attested
 * credential a registration carries.
 *
 * **Two entry points, because the two ceremonies are not equally exposed.**
 * {@see self::for_registration()} walks the whole structure and refuses trailing bytes —
 * the credential and the public key are read out of it and then *stored*, so anything the
 * reader skips is something the database would keep. {@see self::for_assertion()} reads
 * the header and stops: at sign-in every byte of this blob is covered by the signature
 * that is about to be verified against a key already on file, so bytes past the header
 * cannot be chosen by an attacker and parsing them would only add ways to fail a
 * legitimate sign-in.
 *
 * Flags are exposed rather than judged. Whether user verification is *required* is
 * policy, and policy lives above this namespace; what is enforced here is structure —
 * the reserved bits, and the backup rule that a credential cannot be backed up without
 * being eligible for it.
 */
final class AuthenticatorData {

	/** User was present (a touch, a button). */
	public const FLAG_UP = 0x01;

	/** User was verified (biometric, PIN, device unlock). */
	public const FLAG_UV = 0x04;

	/** Credential is eligible for backup (syncable). */
	public const FLAG_BE = 0x08;

	/** Credential is currently backed up. */
	public const FLAG_BS = 0x10;

	/** Attested credential data follows the header. */
	public const FLAG_AT = 0x40;

	/** Extension data follows. */
	public const FLAG_ED = 0x80;

	/** Bits 1 and 5 are reserved and must be zero. */
	private const FLAGS_RESERVED = 0x22;

	/** Bytes before any attested credential data: 32 hash + 1 flags + 4 counter. */
	private const HEADER_BYTES = 37;

	/** The AAGUID that opens attested credential data. */
	private const AAGUID_BYTES = 16;

	/** Widest credential ID the specification allows. */
	private const MAX_CREDENTIAL_ID_BYTES = 1023;

	/** @var string */
	private $rp_id_hash;

	/** @var int */
	private $flags;

	/** @var int */
	private $sign_count;

	/** @var string|null */
	private $credential_id;

	/** @var string|null */
	private $public_key_bytes;

	/** @var CoseKey|null */
	private $public_key;

	private function __construct(
		string $rp_id_hash,
		int $flags,
		int $sign_count,
		?string $credential_id = null,
		?string $public_key_bytes = null,
		?CoseKey $public_key = null
	) {
		$this->rp_id_hash       = $rp_id_hash;
		$this->flags            = $flags;
		$this->sign_count       = $sign_count;
		$this->credential_id    = $credential_id;
		$this->public_key_bytes = $public_key_bytes;
		$this->public_key       = $public_key;
	}

	/**
	 * The registration form: header, attested credential data, optional extensions, and
	 * nothing after them.
	 *
	 * @throws WebAuthnException When the structure is malformed or carries no credential.
	 */
	public static function for_registration( string $bytes ): self {
		$flags  = self::header_flags( $bytes );
		$length = strlen( $bytes );

		if ( 0 === ( $flags & self::FLAG_AT ) ) {
			throw new WebAuthnException( 'authenticator data: registration carries no attested credential' );
		}

		$offset = self::HEADER_BYTES + self::AAGUID_BYTES;

		if ( $length < $offset + 2 ) {
			throw new WebAuthnException( 'authenticator data: truncated before the credential length' );
		}

		$credential_length = self::unpack_uint( 'n', (string) substr( $bytes, $offset, 2 ) );
		$offset           += 2;

		if ( $credential_length < 1 || $credential_length > self::MAX_CREDENTIAL_ID_BYTES ) {
			throw new WebAuthnException( 'authenticator data: credential id length outside the accepted range' );
		}

		if ( $length < $offset + $credential_length ) {
			throw new WebAuthnException( 'authenticator data: truncated credential id' );
		}

		$credential_id = (string) substr( $bytes, $offset, $credential_length );
		$offset       += $credential_length;

		// The COSE key has no length in front of it, so where it ends is whatever the
		// decoder consumed — which is also what says where the extensions begin.
		$key_end          = CborDecoder::decode_prefix( $bytes, $offset )['end'];
		$public_key_bytes = (string) substr( $bytes, $offset, $key_end - $offset );
		$public_key       = CoseKey::parse( $public_key_bytes );

		if ( 0 !== ( $flags & self::FLAG_ED ) ) {
			$extensions_end = CborDecoder::decode_prefix( $bytes, $key_end )['end'];

			if ( $extensions_end !== $length ) {
				throw new WebAuthnException( 'authenticator data: trailing bytes after the extensions' );
			}
		} elseif ( $key_end !== $length ) {
			throw new WebAuthnException( 'authenticator data: trailing bytes after the public key' );
		}

		return new self(
			substr( $bytes, 0, 32 ),
			$flags,
			self::header_sign_count( $bytes ),
			$credential_id,
			$public_key_bytes,
			$public_key
		);
	}

	/**
	 * The assertion form: the header, and deliberately nothing past it.
	 *
	 * @throws WebAuthnException When the header is truncated or its flags are invalid.
	 */
	public static function for_assertion( string $bytes ): self {
		// header_flags() throws first when the header is short, so the hash is never cut.
		return new self( (string) substr( $bytes, 0, 32 ), self::header_flags( $bytes ), self::header_sign_count( $bytes ) );
	}

	/**
	 * Whether this data was produced for the given relying party.
	 *
	 * The hash is compared, never the id: the authenticator only ever sees the digest, so
	 * this is the one place the browser's claim about which site it signed for is checked.
	 */
	public function matches_rp_id( string $rp_id ): bool {
		return hash_equals( hash( 'sha256', $rp_id, true ), $this->rp_id_hash );
	}

	public function user_present(): bool {
		return 0 !== ( $this->flags & self::FLAG_UP );
	}

	public function user_verified(): bool {
		return 0 !== ( $this->flags & self::FLAG_UV );
	}

	public function backup_eligible(): bool {
		return 0 !== ( $this->flags & self::FLAG_BE );
	}

	public function sign_count(): int {
		return $this->sign_count;
	}

	/** Raw credential ID bytes — registration only. */
	public function credential_id(): ?string {
		return $this->credential_id;
	}

	/** The credential's COSE key bytes, exactly as they are stored — registration only. */
	public function public_key_bytes(): ?string {
		return $this->public_key_bytes;
	}

	/** The parsed key — registration only. */
	public function public_key(): ?CoseKey {
		return $this->public_key;
	}

	/**
	 * The flags byte, once the header is long enough to have one and its bits are legal.
	 *
	 * @throws WebAuthnException
	 */
	private static function header_flags( string $bytes ): int {
		if ( strlen( $bytes ) < self::HEADER_BYTES ) {
			throw new WebAuthnException( 'authenticator data: shorter than its fixed header' );
		}

		$flags = ord( $bytes[32] );

		if ( 0 !== ( $flags & self::FLAGS_RESERVED ) ) {
			throw new WebAuthnException( 'authenticator data: reserved flag bits are set' );
		}

		// A credential cannot be backed up unless it was eligible for backup; the pair is
		// how a synced passkey is told from a device-bound one, and only one order is real.
		if ( 0 !== ( $flags & self::FLAG_BS ) && 0 === ( $flags & self::FLAG_BE ) ) {
			throw new WebAuthnException( 'authenticator data: backed up without being backup eligible' );
		}

		return $flags;
	}

	private static function header_sign_count( string $bytes ): int {
		return self::unpack_uint( 'N', (string) substr( $bytes, 33, 4 ) );
	}

	/**
	 * The big-endian unsigned integer that `$format` (`n` or `N`) reads off `$bytes`.
	 *
	 * @throws WebAuthnException When `$bytes` is shorter than the format.
	 */
	private static function unpack_uint( string $format, string $bytes ): int {
		$unpacked = unpack( $format, $bytes );

		if ( false === $unpacked ) {
			throw new WebAuthnException( 'authenticator data: truncated integer' );
		}

		return (int) $unpacked[1];
	}
}
