<?php

namespace Durabl\Plugin\LoginSecurity;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\LoginSecurity\WebAuthn\Base64Url;
use Durabl\Plugin\Repository\Query\TransientMarker;

defined( 'ABSPATH' ) || exit;

/**
 * The state a WebAuthn ceremony needs between its two requests: which challenge was
 * issued, under which relying party, on which blog, for which account, and until when.
 *
 * **Signed, stateless until it succeeds, and single-use.** The signature is what lets the
 * token travel through the browser without a server-side row per in-flight ceremony — a
 * client cannot mint one, so a forged challenge cannot be replayed into a credential. So
 * {@see self::issue()} writes nothing at all, and neither does {@see self::verify()}: a
 * ceremony that is started and abandoned, or finished with an assertion that does not
 * verify, leaves no row behind. That matters because the sign-in half is public and, on a
 * shared IP, unthrottled (`Api\RestThrottle::SHARED_SKIP`) — a row per `begin` would be a
 * table anyone relaying through a CDN could grow. (A refused finish is logged by the
 * service, rate-limited per address; that throttle's counter is the one write it costs.)
 *
 * A signed token stays valid until it expires, so the challenge it carries could be
 * answered twice; {@see self::spend()} is the half that fixes that. The caller spends the
 * token **after** the assertion or attestation has verified and before acting on it, and a
 * spend that finds the token already spent is the refusal: a ceremony succeeds once. The
 * spend is one atomic insert-if-absent, never a read followed by a write — a read first has
 * a window two concurrent finishes both pass, which is exactly the replay this exists to
 * stop. Only a successful ceremony therefore writes, and it writes one marker that expires
 * with the token.
 *
 * With a persistent object cache the marker lives in that cache alone, so it is single-use
 * only if the cache is shared by every web node and does not evict the marker within the
 * token's TTL; otherwise a captured assertion can be replayed within the TTL.
 *
 * The token names the blog that issued it, matching the ceremony: both halves are requests
 * to the same blog — the screen or login page that started the ceremony finishes it — and
 * the spent marker is per blog, so a token carried to another blog must be refused there
 * rather than spent a second time.
 */
final class PasskeyTokens {

	public const CEREMONY_REGISTRATION = 'registration';

	public const CEREMONY_LOGIN = 'login';

	/**
	 * Registration is a person naming a device and confirming on it; sign-in is one tap.
	 * Both are short enough that a stolen token outlives nothing useful.
	 */
	private const TTL = array(
		self::CEREMONY_REGISTRATION => 600,
		self::CEREMONY_LOGIN        => 120,
	);

	/**
	 * Network-scoped, and deliberately outside `NetworkOptionsMigrator::keys()`: it is
	 * born network-scoped, so there is nothing to copy up, and nothing but a ceremony
	 * reads it, so priming it would cost a row on every request. The uninstall's `sitemeta`
	 * sweep still reaches it — that goes by the plugin's key prefix, not by that list.
	 */
	private const OPTION_SECRET = DURABL_PREFIX . 'passkey_token_secret';

	/**
	 * The spent marker's name: a transient name on the database path, so core's
	 * `delete_expired_transients()` and the uninstall's `_transient_durabl_%` sweep
	 * both reach it, and a cache key on the object-cache path.
	 */
	private const SPENT_PREFIX = DURABL_PREFIX . 'passkey_spent_';

	/** The object-cache group the spent markers live in when a persistent cache is active. */
	private const CACHE_GROUP = DURABL_PREFIX . 'passkey_spent';

	/** Bytes of challenge and of ceremony id. 32 is what the specification recommends. */
	private const RANDOM_BYTES = 32;

	/**
	 * Start a ceremony: mint its challenge and hand back the signed token carrying it.
	 * Writes nothing — see the class docblock.
	 *
	 * @param int    $user_id     The account a registration is for; `0` for a sign-in, which
	 *                            does not know the account until the assertion names it.
	 * @param string $user_handle Base64url user handle the browser is about to bake into
	 *                            the credential — registration only, `''` for a sign-in.
	 *                            Carried so the finish can refuse a credential minted
	 *                            against a handle the account no longer has: a handle is
	 *                            written into the authenticator and never rewritten, so one
	 *                            that changed mid-ceremony yields a passkey that can never
	 *                            sign in. Not a secret — the browser was handed it in the
	 *                            same response.
	 * @return array{token: string, challenge: string} The challenge is base64url, as the
	 *                                                 browser will echo it back.
	 */
	public static function issue( string $ceremony, string $rp_id, int $user_id = 0, string $user_handle = '' ): array {
		$challenge = Base64Url::encode( random_bytes( self::RANDOM_BYTES ) );
		$id        = Base64Url::encode( random_bytes( self::RANDOM_BYTES ) );
		$ttl       = self::TTL[ $ceremony ] ?? self::TTL[ self::CEREMONY_LOGIN ];

		$payload = array(
			'c' => $ceremony,
			'i' => $id,
			'r' => $rp_id,
			'h' => $challenge,
			'u' => $user_id,
			'k' => $user_handle,
			'b' => get_current_blog_id(),
			'e' => time() + $ttl,
		);

		$body = Base64Url::encode( (string) wp_json_encode( $payload ) );

		return array(
			'token'     => $body . '.' . self::sign( $body ),
			'challenge' => $challenge,
		);
	}

	/**
	 * Check a ceremony's token and hand back what it carried. **Does not spend it**: the
	 * caller verifies the assertion or attestation against what this returns and only
	 * then calls {@see self::spend()} with it.
	 *
	 * @return array{ceremony: string, rp_id: string, challenge: string, user_id: int, user_handle: string, id: string, expires: int}|null
	 *         Null for a token that is forged, expired, for another ceremony or another
	 *         blog — the caller cannot tell those apart, and neither may the browser.
	 */
	public static function verify( string $token, string $ceremony ): ?array {
		$parts = explode( '.', $token, 3 );

		if ( 2 !== count( $parts ) || '' === $parts[0] || '' === $parts[1] ) {
			return null;
		}

		if ( ! hash_equals( self::sign( $parts[0] ), $parts[1] ) ) {
			return null;
		}

		try {
			$payload = json_decode( Base64Url::decode( $parts[0] ), true, 3 );
		} catch ( WebAuthn\WebAuthnException $e ) {
			return null;
		}

		if ( ! is_array( $payload ) ) {
			return null;
		}

		foreach ( array( 'c', 'i', 'r', 'h' ) as $field ) {
			if ( ! isset( $payload[ $field ] ) || ! is_string( $payload[ $field ] ) || '' === $payload[ $field ] ) {
				return null;
			}
		}

		if ( ! hash_equals( $ceremony, $payload['c'] ) || ! isset( $payload['e'] ) || (int) $payload['e'] < time() ) {
			return null;
		}

		// Absent on a token minted before the field existed, which is refused rather than
		// read as this blog's: the spent marker is per blog, so a token honoured on any
		// blog could be spent once on each of them.
		if ( ! isset( $payload['b'] ) || get_current_blog_id() !== (int) $payload['b'] ) {
			return null;
		}

		return array(
			'ceremony'    => $payload['c'],
			'rp_id'       => $payload['r'],
			'challenge'   => $payload['h'],
			'user_id'     => isset( $payload['u'] ) ? (int) $payload['u'] : 0,
			// Absent on a sign-in, and on a registration token minted before this field
			// existed — the caller treats an empty handle as a ceremony it cannot finish.
			'user_handle' => isset( $payload['k'] ) && is_string( $payload['k'] ) ? $payload['k'] : '',
			'id'          => $payload['i'],
			'expires'     => (int) $payload['e'],
		);
	}

	/**
	 * Spend a verified ceremony: true for exactly one caller per token, false for every
	 * other — a replay, a concurrent second finish, or a token that expired while it was
	 * being verified. Call it only once the assertion or attestation has verified, and
	 * treat false as the replay it is.
	 *
	 * The marker lives as long as the token could still verify, and no longer.
	 *
	 * @param array{id: string, expires: int} $ceremony What {@see self::verify()} returned.
	 */
	public static function spend( array $ceremony ): bool {
		$id      = isset( $ceremony['id'] ) && is_string( $ceremony['id'] ) ? $ceremony['id'] : '';
		$expires = isset( $ceremony['expires'] ) ? (int) $ceremony['expires'] : 0;
		$now     = time();

		if ( '' === $id || $expires < $now ) {
			return false;
		}

		// Hashed because a transient name is a `wp_options` key with a length limit, and
		// the id is 43 characters of base64url before the prefix is added.
		$key = self::SPENT_PREFIX . md5( $id );

		// `wp_cache_add()` is an add-if-absent in every persistent backend (memcached
		// `add`, Redis `SET NX`), so it answers which of two concurrent spends was first.
		// The `+ 1` keeps a marker alive through the token's last valid second.
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, 1, self::CACHE_GROUP, $expires - $now + 1 );
		}

		// The database half: both rows of a transient in one `INSERT IGNORE`.
		return TransientMarker::insert_once( $key, $expires );
	}

	private static function sign( string $body ): string {
		return Base64Url::encode( hash_hmac( 'sha256', $body, self::secret(), true ) );
	}

	/**
	 * The signing key, minted on first use.
	 *
	 * Through {@see NetworkOptions::claim()} rather than a bare insert: `wp_sitemeta` has
	 * no unique index, so two ceremonies started at once on a fresh install would each read
	 * their own mint back — one signing the token, the other refusing it.
	 */
	private static function secret(): string {
		$stored = (string) NetworkOptions::get( self::OPTION_SECRET, '' );

		if ( '' !== $stored ) {
			return $stored;
		}

		$minted = wp_generate_password( 64, false );
		$secret = (string) NetworkOptions::claim( self::OPTION_SECRET, $minted, false )['value'];

		// A row holding an empty string is stored, so claim() leaves it alone and hands it
		// back — a key of no use to either half. Nothing was signed with it; replace it.
		if ( '' === $secret ) {
			NetworkOptions::update( self::OPTION_SECRET, $minted, false );

			return $minted;
		}

		return $secret;
	}
}
