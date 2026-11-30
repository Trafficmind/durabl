<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Vendor\PragmaRX\Google2FA\Google2FA;

defined( 'ABSPATH' ) || exit;

/**
 * RFC 6238 TOTP over `pragmarx/google2fa`: HMAC-SHA1, 6 digits, 30-second steps,
 * ±1 step of clock drift — what authenticator apps assume.
 */
class Totp {

	public const DIGITS = 6;

	/**
	 * Base32 characters: 160 bits, the key size RFC 4226 recommends.
	 */
	private const SECRET_LENGTH = 32;

	public static function generate_secret(): string {
		return self::engine()->generateSecretKey( self::SECRET_LENGTH );
	}

	/**
	 * The time step `$code` is valid for, or null. Only steps after `$after` count.
	 */
	public static function match_step( string $secret, string $code, int $after = 0 ): ?int {
		if ( 1 !== preg_match( '/^\d{' . self::DIGITS . '}$/', $code ) ) {
			return null;
		}

		try {
			$step = self::engine()->verifyKeyNewer( $secret, $code, $after );
		} catch ( \Exception $e ) {
			// A secret the library refuses can never match: a failed check.
			return null;
		}

		return is_int( $step ) ? $step : null;
	}

	/**
	 * The `otpauth://totp/…` URI the QR code encodes.
	 */
	public static function provisioning_uri( string $secret, string $issuer, string $account ): string {
		return self::engine()->getQRCodeUrl( $issuer, $account, $secret );
	}

	private static function engine(): Google2FA {
		return new Google2FA();
	}
}
