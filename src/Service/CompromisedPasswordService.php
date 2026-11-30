<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Whether a password appears in a known data breach — the lookup behind "Block
 * compromised passwords" ({@see \Durabl\Plugin\LoginSecurity\CompromisedPasswordGuard}).
 *
 * The Have I Been Pwned range model (k-anonymity): the password is hashed with
 * SHA-1 here, **only the first five hex characters** go to the panel
 * ({@see PlatformConnection::pwned_password_range()}), and the remaining 35 are
 * matched against the bucket that comes back. The panel caches buckets by prefix,
 * so a repeated password — or any other one in the same bucket — costs no
 * upstream call.
 *
 * **Unknown is not compromised.** No connection, a timeout, a panel error or a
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

	/** @var PlatformConnection */
	private $platform;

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

	public function __construct( PlatformConnection $platform ) {
		$this->platform = $platform;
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
	 * Why the last {@see self::is_compromised()} answered null: `not_connected`,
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
	 * The bucket for a prefix, fetched once per request; null when it cannot be had.
	 *
	 * @return array<string, int>|null
	 */
	private function bucket( string $prefix, int $timeout ): ?array {
		if ( isset( $this->buckets[ $prefix ] ) ) {
			return $this->buckets[ $prefix ];
		}

		if ( ! $this->platform->has_credentials() ) {
			Logger::log_debug( 'Compromised password check skipped: the site is not connected.' );
			$this->fail( 'not_connected' );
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
	 * Records why the lookup is unknown.
	 */
	private function fail( string $reason, ?int $retry_after = null ): void {
		$this->last_failure = array(
			'reason'      => $reason,
			'retry_after' => $retry_after,
		);
	}
}
