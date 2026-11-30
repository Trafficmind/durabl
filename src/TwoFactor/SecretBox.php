<?php

namespace Durabl\Plugin\TwoFactor;

use Durabl\Plugin\Compat\Str;

defined( 'ABSPATH' ) || exit;

/**
 * At-rest encryption of TOTP secrets, keyed by `wp_salt( 'auth' )`.
 *
 * That salt comes from `AUTH_KEY`/`AUTH_SALT` in `wp-config.php`, or from the database
 * when they are not defined there — then a database dump exposes the key as well.
 * Rotating the salts makes stored secrets unreadable: {@see self::open()} returns null
 * and only backup codes still sign the user in.
 *
 * The `sodium_*` functions come from ext-sodium where PHP has it, from the copy of
 * paragonie/sodium_compat WordPress bundles since 5.2, and otherwise from the
 * plugin's own (composer.json), so a secret is sealed on every supported
 * WordPress and PHP. Its global functions and constants keep their names
 * through the release build's prefixing — the byte comparison in release.sh
 * proves that for this file. A secret stored with the `plain:` marker by a build
 * that ran without any of them still opens.
 */
class SecretBox {

	private const PREFIX_SODIUM = 'v1:';
	private const PREFIX_PLAIN  = 'plain:';

	public static function seal( string $plaintext ): string {
		if ( ! self::available() ) {
			return self::PREFIX_PLAIN . $plaintext;
		}

		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );

		return self::PREFIX_SODIUM . base64_encode( $nonce . sodium_crypto_secretbox( $plaintext, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	public static function open( string $sealed ): ?string {
		if ( Str::starts_with( $sealed, self::PREFIX_PLAIN ) ) {
			return (string) substr( $sealed, strlen( self::PREFIX_PLAIN ) );
		}

		if ( ! Str::starts_with( $sealed, self::PREFIX_SODIUM ) || ! self::available() ) {
			return null;
		}

		$raw = base64_decode( (string) substr( $sealed, strlen( self::PREFIX_SODIUM ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}

		$plain = sodium_crypto_secretbox_open(
			(string) substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);

		return is_string( $plain ) ? $plain : null;
	}

	private static function available(): bool {
		return function_exists( 'sodium_crypto_secretbox' ) && defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' );
	}

	private static function key(): string {
		return sodium_crypto_generichash( 'durabl-2fa|' . wp_salt( 'auth' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
