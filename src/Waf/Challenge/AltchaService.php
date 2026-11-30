<?php

namespace Durabl\Plugin\Waf\Challenge;

defined( 'ABSPATH' ) || exit;

class AltchaService {

	private const ALGORITHM  = 'SHA-256';
	private const MAX_NUMBER = 100000;
	private const EXPIRES_IN = 300; // seconds
	/** @var string */
	private $hmac_key;

	public function __construct( string $hmac_key ) {
		$this->hmac_key = $hmac_key;
	}

	/**
	 * A signed challenge for the ALTCHA widget.
	 *
	 * @return array{algorithm: string, challenge: string, maxNumber: int, salt: string, signature: string}
	 */
	public function create_challenge(): array {
		$salt      = bin2hex( random_bytes( 12 ) );
		$number    = random_int( 0, self::MAX_NUMBER );
		$salt_full = $salt . '?expires=' . ( time() + self::EXPIRES_IN );
		$challenge = hash( 'sha256', $salt_full . $number );
		$signature = hash_hmac( 'sha256', $challenge, $this->hmac_key );

		return array(
			'algorithm' => self::ALGORITHM,
			'challenge' => $challenge,
			'maxNumber' => self::MAX_NUMBER,
			'salt'      => $salt_full,
			'signature' => $signature,
		);
	}

	public function verify_solution( string $payload ): bool {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding altcha widget payload, not obfuscating code.
		$decoded = base64_decode( $payload, true );
		if ( false === $decoded ) {
			return false;
		}

		$data = json_decode( $decoded, true );
		if ( ! is_array( $data ) ) {
			return false;
		}

		$algorithm = $data['algorithm'] ?? '';
		$challenge = $data['challenge'] ?? '';
		$number    = $data['number'] ?? null;
		$salt      = $data['salt'] ?? '';
		$signature = $data['signature'] ?? '';

		if ( self::ALGORITHM !== $algorithm || ! is_int( $number ) || $number < 0 ) {
			return false;
		}

		if ( ! is_string( $challenge ) || ! is_string( $salt ) || ! is_string( $signature ) ) {
			return false;
		}

		if ( '' === $challenge || '' === $salt || '' === $signature ) {
			return false;
		}

		$query = (string) wp_parse_url( $salt, PHP_URL_QUERY );
		if ( '' !== $query ) {
			wp_parse_str( $query, $params );
			$expires = isset( $params['expires'] ) ? (int) $params['expires'] : 0;
			if ( $expires > 0 && time() > $expires ) {
				return false;
			}
		}

		$expected_challenge = hash( 'sha256', $salt . $number );
		if ( ! hash_equals( $expected_challenge, $challenge ) ) {
			return false;
		}

		$expected_signature = hash_hmac( 'sha256', $challenge, $this->hmac_key );

		if ( ! hash_equals( $expected_signature, $signature ) ) {
			return false;
		}

		// A solved challenge is single-use: without this, one solved PoW could be
		// replayed or shared across many clients until it expires. $challenge is
		// itself a sha256 hash of a fresh random salt, so it is already a safe,
		// fixed-length key — no need to hash it again.
		//
		// get_transient()+set_transient() here isn't atomic: two requests racing
		// on the exact same solved payload could both pass the check. Accepted —
		// the only outcome is one extra use of one already-solved PoW, which
		// grants no capability beyond what a normal solve already provides.
		$used_key = DURABL_PREFIX . 'altcha_used_' . $challenge;
		if ( false !== get_transient( $used_key ) ) {
			return false;
		}
		set_transient( $used_key, 1, self::EXPIRES_IN );

		return true;
	}
}
