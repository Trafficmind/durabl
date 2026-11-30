<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * The attestation object a registration returns — and only in the one shape this plugin
 * asks for.
 *
 * Registration requests `attestation: 'none'`, so a conforming browser answers with
 * `fmt: 'none'` and an empty statement, and **that is enforced rather than assumed**. An
 * attestation statement is a signed claim about the authenticator's make and model; a
 * relying party that accepts one without verifying it has taken on the appearance of a
 * check it is not performing, and the certificate chains behind the other formats are a
 * parsing surface with no reader here. A browser that answers with `packed` or `tpm` to a
 * `none` request is refused instead of half-read.
 *
 * What is actually used is the authenticator data inside it; the object is just the
 * envelope.
 */
final class AttestationObject {

	/** Largest attestation object accepted — generous for `none`, far below any chain. */
	private const MAX_INPUT_BYTES = 16384;

	/** @var AuthenticatorData */
	private $authenticator_data;

	private function __construct( AuthenticatorData $authenticator_data ) {
		$this->authenticator_data = $authenticator_data;
	}

	/**
	 * Read the envelope and the authenticator data inside it.
	 *
	 * @throws WebAuthnException When the envelope is malformed or carries an attestation
	 *                           statement this plugin did not ask for.
	 */
	public static function parse( string $bytes ): self {
		if ( '' === $bytes || strlen( $bytes ) > self::MAX_INPUT_BYTES ) {
			throw new WebAuthnException( 'attestation: empty or oversized object' );
		}

		$map = CborDecoder::decode( $bytes );

		if ( ! is_array( $map ) || 3 !== count( $map ) ) {
			throw new WebAuthnException( 'attestation: object is not a three-entry map' );
		}

		if ( ! isset( $map['fmt'], $map['authData'], $map['attStmt'] ) ) {
			throw new WebAuthnException( 'attestation: object is missing one of fmt, authData or attStmt' );
		}

		if ( 'none' !== $map['fmt'] ) {
			throw new WebAuthnException( 'attestation: statement format is not the requested "none"' );
		}

		if ( ! is_array( $map['attStmt'] ) || array() !== $map['attStmt'] ) {
			throw new WebAuthnException( 'attestation: statement is not empty' );
		}

		if ( ! is_string( $map['authData'] ) ) {
			throw new WebAuthnException( 'attestation: authenticator data is not a byte string' );
		}

		return new self( AuthenticatorData::for_registration( $map['authData'] ) );
	}

	public function authenticator_data(): AuthenticatorData {
		return $this->authenticator_data;
	}
}
