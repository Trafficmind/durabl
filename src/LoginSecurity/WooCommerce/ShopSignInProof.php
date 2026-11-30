<?php

namespace Durabl\Plugin\LoginSecurity\WooCommerce;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\LoginSecurity\WebAuthn\Base64Url;
use Durabl\Plugin\LoginSecurity\WebAuthn\WebAuthnException;

defined( 'ABSPATH' ) || exit;

/**
 * Carries verified CAPTCHA and second-factor verdicts to WooCommerce's login submit.
 *
 * HMAC-signed, account/address-bound and single-use, with a 120-second lifetime — except the
 * reCAPTCHA pass handed to the code step ({@see self::CODE_STEP_TTL}), and a proof promoted
 * from it is capped at 120 seconds again.
 * `peek()` leaves a proof live for wrong-code and resend requests; `finalize()` reuses it
 * without a new factor, or consumes it before promotion at the original deadline.
 * `redeem()` spends it once and shares the verdict across this request's sign-in checks.
 */
final class ShopSignInProof {

	/** The field the login form posts the proof in. */
	public const FIELD = 'durabl_shop_proof';

	/** Seconds a proof stays valid. */
	public const TTL = 120;

	/**
	 * Seconds the reCAPTCHA pass handed to the code step stays valid: long enough to fetch
	 * an emailed code, since a visitor who passed only by the emailed verification link
	 * cannot pass again at the code. The code step's own window, `LoginChallenge::TOKEN_TTL`.
	 */
	public const CODE_STEP_TTL = 600;

	private const TRANSIENT_PREFIX = DURABL_PREFIX . 'shop_proof_';

	/** Bytes of the proof's id. */
	private const RANDOM_BYTES = 32;

	/**
	 * Accounts whose reCAPTCHA check passed in this request's pre-check: user id → whether
	 * Google gave the pass (`true`) or a carried proof did (`false`).
	 *
	 * @var array<int, bool>
	 */
	private static $recaptcha = array();

	/**
	 * Proofs redeemed in this request: user id → what the proof carried, or null.
	 *
	 * @var array<int, array{factor: bool, recaptcha: bool}|null>
	 */
	private static $redeemed = array();

	/**
	 * Records that the pre-check's reCAPTCHA check passed for this account.
	 *
	 * @param bool $fresh Whether Google gave the pass, rather than a proof the form carried.
	 */
	public static function note_recaptcha( int $user_id, bool $fresh = true ): void {
		self::$recaptcha[ $user_id ] = $fresh || ! empty( self::$recaptcha[ $user_id ] );
	}

	/** Whether {@see self::note_recaptcha()} recorded this account in this request. */
	public static function recaptcha_noted( int $user_id ): bool {
		return isset( self::$recaptcha[ $user_id ] );
	}

	/** Whether this request's pass for the account was Google's own. */
	public static function recaptcha_fresh( int $user_id ): bool {
		return ! empty( self::$recaptcha[ $user_id ] );
	}

	/**
	 * Mint a proof for this account and this client address.
	 *
	 * @param bool $factor    Whether a second-factor code was accepted.
	 * @param bool $recaptcha Whether the reCAPTCHA check passed.
	 * @param int  $ttl       Seconds it stays valid.
	 */
	public static function mint( int $user_id, bool $factor, bool $recaptcha, int $ttl = self::TTL ): string {
		return self::mint_until( $user_id, $factor, $recaptcha, time() + $ttl );
	}

	/** Mint without exceeding an existing proof's deadline. */
	private static function mint_until( int $user_id, bool $factor, bool $recaptcha, int $expiry ): string {
		$id = Base64Url::encode( random_bytes( self::RANDOM_BYTES ) );

		$payload = array(
			'i' => $id,
			'u' => $user_id,
			'a' => self::address(),
			'f' => $factor ? 1 : 0,
			'r' => $recaptcha ? 1 : 0,
			'e' => $expiry,
		);

		set_transient( self::transient_key( $id ), 1, max( 1, $expiry - time() ) );

		$body = Base64Url::encode( (string) wp_json_encode( $payload ) );

		return $body . '.' . self::sign( $body );
	}

	/**
	 * Finalize admitted checks without extending or duplicating a carried CAPTCHA pass.
	 * A verified factor consumes its source before replacing it at the same deadline, or
	 * {@see self::TTL} from now if that is sooner.
	 *
	 * @return string|null Null when the carried proof is expired, spent or invalid.
	 */
	public static function finalize( int $user_id, bool $factor ): ?string {
		$recaptcha = self::recaptcha_noted( $user_id );

		if ( ! $recaptcha || self::recaptcha_fresh( $user_id ) ) {
			return self::mint( $user_id, $factor, $recaptcha );
		}

		$proof   = self::posted();
		$payload = self::verified( $proof, $user_id );

		if ( null === $payload || empty( $payload['r'] ) || false === get_transient( self::transient_key( $payload['i'] ) ) ) {
			return null;
		}

		if ( ! $factor ) {
			return $proof;
		}

		if ( ! delete_transient( self::transient_key( $payload['i'] ) ) ) {
			return null;
		}

		return self::mint_until( $user_id, true, true, min( (int) $payload['e'], time() + self::TTL ) );
	}

	/**
	 * The proof the login form posted for `$user`, spent on first use and remembered for
	 * the rest of the request. The caller has established that this is a shop login
	 * submission, whose nonce WooCommerce's own test verified.
	 *
	 * @return array{factor: bool, recaptcha: bool}|null Null for no proof, or one that is
	 *         forged, expired, spent, or minted for another account or address.
	 */
	public static function redeem( \WP_User $user ): ?array {
		if ( ! array_key_exists( $user->ID, self::$redeemed ) ) {
			self::$redeemed[ $user->ID ] = self::consume( self::posted(), $user->ID );
		}

		return self::$redeemed[ $user->ID ];
	}

	/**
	 * The proof a pre-check posted for `$user`, verified and **left unspent**: the pre-check
	 * sequence carries it until the submit (see the class doc).
	 *
	 * @return array{factor: bool, recaptcha: bool}|null
	 */
	public static function peek( \WP_User $user ): ?array {
		$payload = self::verified( self::posted(), $user->ID );

		if ( null === $payload || false === get_transient( self::transient_key( $payload['i'] ) ) ) {
			return null;
		}

		return self::claims( $payload );
	}

	/**
	 * Verify `$proof` for `$user_id` and this client address, and spend it.
	 *
	 * @return array{factor: bool, recaptcha: bool}|null
	 */
	public static function consume( string $proof, int $user_id ): ?array {
		$payload = self::verified( $proof, $user_id );

		// The one-shot half: the delete both spends the proof and answers whether it was
		// still live, so two concurrent submits cannot both pass.
		if ( null === $payload || ! delete_transient( self::transient_key( $payload['i'] ) ) ) {
			return null;
		}

		return self::claims( $payload );
	}

	/** The posted proof, or `''`. */
	private static function posted(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified against its signature before anything is read from it; the caller established the form it belongs to.
		$posted = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : '';

		return (string) $posted;
	}

	/**
	 * The payload of a proof whose signature, account, address and expiry hold — not yet
	 * checked for being live.
	 *
	 * @return array{i: string, u: int|string, a: string, e: int|string, f?: mixed, r?: mixed}|null
	 */
	private static function verified( string $proof, int $user_id ): ?array {
		$parts = explode( '.', $proof, 3 );

		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] || ! hash_equals( self::sign( $parts[0] ), $parts[1] ) ) {
			return null;
		}

		try {
			$payload = json_decode( Base64Url::decode( $parts[0] ), true, 3 );
		} catch ( WebAuthnException $e ) {
			return null;
		}

		if ( ! is_array( $payload ) || ! isset( $payload['i'], $payload['u'], $payload['a'], $payload['e'] ) || ! is_string( $payload['i'] ) || ! is_string( $payload['a'] ) ) {
			return null;
		}

		if ( (int) $payload['u'] !== $user_id || (int) $payload['e'] <= time() || ! hash_equals( self::address(), $payload['a'] ) ) {
			return null;
		}

		return $payload;
	}

	/**
	 * What a verified payload proves.
	 *
	 * @param array<string, mixed> $payload
	 * @return array{factor: bool, recaptcha: bool}
	 */
	private static function claims( array $payload ): array {
		return array(
			'factor'    => ! empty( $payload['f'] ),
			'recaptcha' => ! empty( $payload['r'] ),
		);
	}

	/** Test seam: forget this request's notes and redemptions. */
	public static function reset(): void {
		self::$recaptcha = array();
		self::$redeemed  = array();
	}

	/** A keyed hash of the client address: the proof is bound to it without carrying it into the page. */
	private static function address(): string {
		return substr( hash_hmac( 'sha256', Request::instance()->get_ip(), self::key() ), 0, 32 );
	}

	private static function sign( string $body ): string {
		return Base64Url::encode( hash_hmac( 'sha256', $body, self::key(), true ) );
	}

	/** `wp_salt( 'auth' )` under its own label, so no other signature of the plugin verifies as a proof. */
	private static function key(): string {
		return hash_hmac( 'sha256', 'durabl-shop-sign-in-proof', wp_salt( 'auth' ) );
	}

	private static function transient_key( string $id ): string {
		// Hashed: a transient name is a `wp_options` key with a length limit.
		return self::TRANSIENT_PREFIX . md5( $id );
	}
}
