<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PwnedPasswordsConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a password appears in a known data breach — the lookup behind "Block
 * compromised passwords" ({@see \Durabl\Plugin\LoginSecurity\CompromisedPasswordGuard}).
 *
 * The Have I Been Pwned range model (k-anonymity): the password is hashed with
 * SHA-1 here, **only the first five hex characters** go to the panel
 * ({@see PwnedPasswordsConnection::pwned_password_range()}), and the remaining 35 are
 * matched against the bucket that comes back. The panel caches buckets by prefix,
 * so a repeated password — or any other one in the same bucket — costs no
 * upstream call.
 *
 * **No account is needed, but then consent is.** A connected site asks with its
 * installation token; a site without one asks with its restricted key
 * ({@see RestrictedKeyRegistration}), registered on first need, and only once an
 * administrator has granted "Breached password check"
 * ({@see ConsentService::AGREEMENT_BREACHED_PASSWORDS}, {@see self::lookup_permitted()}):
 * without it nothing is registered or sent. The lookup is only reached by an account
 * that just proved its password (a sign-in) or is setting one, never by an anonymous
 * visitor.
 *
 * **Unknown is not compromised.** No usable key, a timeout, a panel error or a
 * malformed answer is `null`, and the caller lets the password through: a breach
 * check that refuses saves whenever the network does is a lockout, not a control.
 * {@see self::last_failure()} says why, so a caller that remembers a clean answer
 * (the sign-in check) can back off instead of asking again on every sign-in.
 */
class CompromisedPasswordService {

	/** Seconds the lookup may add to a password save before it is given up. */
	public const TIMEOUT_SECONDS = 5;

	/**
	 * Seconds a sign-in may wait for the lookup. Shorter than a save's: every sign-in
	 * due a lookup waits in the same request, and a slow panel would hold a PHP worker
	 * for each of them until the first failure pauses the check.
	 */
	public const SIGN_IN_TIMEOUT_SECONDS = 3;

	/** Why the lookup is unknown: the key's registration has not been answered yet. */
	public const FAILURE_KEY_PENDING = 'key_pending';

	/** Why the lookup is unknown: the platform refused this site's key. */
	public const FAILURE_KEY_REJECTED = 'key_rejected';

	/** Why the lookup is unknown: no account, and "Breached password check" is not granted. */
	public const FAILURE_NOT_CONSENTED = 'not_consented';

	/** @var PwnedPasswordsConnection */
	private $platform;

	/** @var RestrictedKeyRegistration */
	private $key;

	/**
	 * Buckets fetched in this request, by prefix: a profile save can reach the
	 * guard through more than one hook.
	 *
	 * @var array<string, array<string, int>>
	 */
	private $buckets = array();

	/**
	 * Why the last lookup was unknown, null after one that was answered.
	 *
	 * @var array{reason: string, retry_after: int|null}|null
	 */
	private $last_failure;

	public function __construct( PwnedPasswordsConnection $platform, RestrictedKeyRegistration $key ) {
		$this->platform = $platform;
		$this->key      = $key;
	}

	/**
	 * Whether this password was seen in a known breach.
	 *
	 * @param string $password The plaintext, as submitted.
	 * @param int    $timeout  Seconds the panel may take to answer.
	 * @return bool|null True when the password was seen in a breach, false when it
	 *                   was not, null when that could not be established.
	 */
	public function is_compromised(
		#[\SensitiveParameter]
		string $password,
		int $timeout = self::TIMEOUT_SECONDS
	): ?bool {
		$this->last_failure = null;

		if ( '' === $password ) {
			return null;
		}

		$hash   = strtoupper( sha1( $password ) );
		$prefix = substr( $hash, 0, 5 );
		$suffix = (string) substr( $hash, 5 );
		unset( $password, $hash );

		$bucket = $this->bucket( $prefix, $timeout );
		if ( null === $bucket ) {
			return null;
		}

		return ( $bucket[ $suffix ] ?? 0 ) > 0;
	}

	/**
	 * Why the last {@see self::is_compromised()} answered null: `not_consented` (a site
	 * without an account and without the consent), `key_pending` or
	 * `key_rejected` (a site without an account whose key is not usable),
	 * `upstream_unavailable`, `rate_limited` (a 429, with its `Retry-After` in
	 * seconds when it carried one), `status_<n>` or `malformed`. Null when the last
	 * lookup was answered, or was skipped for an empty password.
	 *
	 * @return array{reason: string, retry_after: int|null}|null
	 */
	public function last_failure(): ?array {
		return $this->last_failure;
	}

	/**
	 * Whether the lookup may ask the platform at all: always on a connected site, and on
	 * a site without an account only with "Breached password check" granted. Read on
	 * every call, so a grant or a revocation applies to the next password.
	 */
	public static function lookup_permitted(): bool {
		return AccessGate::connected() || ConsentService::granted( ConsentService::AGREEMENT_BREACHED_PASSWORDS );
	}

	/**
	 * The bucket for a prefix, fetched once per request; null when it cannot be had.
	 *
	 * @return array<string, int>|null
	 */
	private function bucket( string $prefix, int $timeout ): ?array {
		if ( isset( $this->buckets[ $prefix ] ) ) {
			return $this->buckets[ $prefix ];
		}

		$unusable = $this->unusable_credential( $timeout );
		if ( null !== $unusable ) {
			Logger::log_debug( 'Compromised password check skipped: the site has no usable credential.', array( 'reason' => $unusable ) );
			$this->fail( $unusable );
			return null;
		}

		try {
			$bucket = $this->platform->pwned_password_range( $prefix, $timeout );
		} catch ( ApiException $e ) {
			Logger::log_warning(
				'Compromised password check unavailable; the check was skipped.',
				array( 'reason' => $e->is_upstream_unavailable() ? 'upstream_unavailable' : 'status_' . $e->status )
			);
			if ( 429 === $e->status ) {
				$this->fail( 'rate_limited', $e->retry_after );
				return null;
			}
			$this->fail( $e->is_upstream_unavailable() ? 'upstream_unavailable' : 'status_' . $e->status );
			return null;
		}

		// The range API pads every bucket, so an empty one is an answer that could not
		// be read, not a clean one: read as clean it would vouch for any password.
		if ( array() === $bucket ) {
			Logger::log_warning( 'Compromised password check unavailable; the check was skipped.', array( 'reason' => 'malformed' ) );
			$this->fail( 'malformed' );
			return null;
		}

		$this->buckets[ $prefix ] = $bucket;

		return $bucket;
	}

	/**
	 * The failure reason when no credential can be presented, null when one can. A
	 * connected site has its token; one without an account and without the consent
	 * registers nothing and sends nothing; one with the consent registers its restricted
	 * key now when it has no answered registration ({@see RestrictedKeyRegistration::ensure()},
	 * at most one attempt a minute). The registration and the lookup are each held to
	 * the timeout, so the first check on a site without an account can take up to
	 * twice as long; once the key is registered, a check is one request again.
	 */
	private function unusable_credential( int $timeout ): ?string {
		if ( AccessGate::connected() ) {
			return $this->platform->has_credentials() ? null : self::FAILURE_KEY_PENDING;
		}

		if ( ! ConsentService::granted( ConsentService::AGREEMENT_BREACHED_PASSWORDS ) ) {
			return self::FAILURE_NOT_CONSENTED;
		}

		$state = $this->key->ensure( $timeout );
		if ( RestrictedKeyRegistration::READY === $state ) {
			return $this->platform->has_credentials() ? null : self::FAILURE_KEY_PENDING;
		}

		return RestrictedKeyRegistration::REJECTED === $state ? self::FAILURE_KEY_REJECTED : self::FAILURE_KEY_PENDING;
	}

	/**
	 * Records why the lookup is unknown.
	 */
	private function fail( string $reason, ?int $retry_after = null ): void {
		$this->last_failure = array(
			'reason'      => $reason,
			'retry_after' => $retry_after,
		);
	}
}
