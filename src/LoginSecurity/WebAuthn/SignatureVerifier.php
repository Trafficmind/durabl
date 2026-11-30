<?php

namespace Durabl\Plugin\LoginSecurity\WebAuthn;

defined( 'ABSPATH' ) || exit;

/**
 * The one operation the whole ceremony rests on: does this key's holder vouch for these
 * bytes?
 *
 * Both supported algorithms digest with SHA-256, and both hand OpenSSL a signature in the
 * encoding it already expects — ES256 arrives DER-encoded from the authenticator, so
 * unlike a JWS there is no raw `r‖s` pair to repack.
 *
 * `openssl_verify()` answers `1`, `0` or `-1`, and **only `1` is a verification**. The
 * `-1` case (a signature OpenSSL could not even parse) has to be told apart from `0`
 * explicitly, because every falsy-check spelling of this call treats "I could not tell"
 * as "not signed" — which is the right answer here, but by accident, and the same
 * spelling elsewhere is how a verifier comes to accept one.
 */
final class SignatureVerifier {

	/** Comfortably above an RSA-4096 signature; a DER ECDSA one is ~72 bytes. */
	private const MAX_SIGNATURE_BYTES = 1024;

	/**
	 * Whether this key signed these bytes.
	 *
	 * @param string $signed_data The bytes the authenticator signed: authenticator data
	 *                            followed by the SHA-256 of `clientDataJSON`.
	 * @throws WebAuthnException When OpenSSL is unavailable or the signature is absurd.
	 */
	public static function verify( CoseKey $key, string $signed_data, string $signature ): bool {
		if ( ! function_exists( 'openssl_verify' ) ) {
			throw new WebAuthnException( 'signature: the OpenSSL extension is not available' );
		}

		if ( '' === $signature || strlen( $signature ) > self::MAX_SIGNATURE_BYTES ) {
			throw new WebAuthnException( 'signature: empty or oversized' );
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a signature OpenSSL cannot parse is an answer, not a condition to report.
		$result = @openssl_verify( $signed_data, $signature, $key->pem(), OPENSSL_ALGO_SHA256 );

		return 1 === $result;
	}

	/**
	 * The bytes a WebAuthn signature covers.
	 *
	 * Written once, here, because the pair is the binding: the authenticator's own data
	 * plus a digest of what the browser said about the ceremony. Signing either half
	 * alone would leave the other free to be swapped.
	 */
	public static function signed_data( string $authenticator_data, string $client_data_json ): string {
		return $authenticator_data . hash( 'sha256', $client_data_json, true );
	}
}
