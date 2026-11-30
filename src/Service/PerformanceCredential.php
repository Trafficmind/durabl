<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\ApiException;

defined( 'ABSPATH' ) || exit;

/**
 * Whether the performance benchmark has a credential to call the panel with, and
 * the answer the screen gets when it has none.
 *
 * The model, in full ({@see \Durabl\Plugin\Client\PerformanceConnection} picks the
 * client to match):
 *
 * | Installation state                  | Credential           | {@see self::unavailable()}                 |
 * |-------------------------------------|----------------------|--------------------------------------------|
 * | connected                           | installation token   | `null` — the account answers for itself    |
 * | not connected, key registered       | restricted key       | `null`                                     |
 * | not connected, key not registered   | none yet             | registers it now, then `null` or the 409   |
 * | not connected, registration pending | none yet             | 409 `performance_activation_pending`       |
 * | not connected, key refused          | none                 | 409 `performance_key_rejected`             |
 *
 * The registration is started by an administrator's own use of the Performance
 * screen ({@see RestrictedKeyRegistration::ensure()}: at most one attempt a minute,
 * nothing in the background), never by a visitor or by the panel's host proof
 * callback.
 *
 * A 401 answering the key on a performance route hands the key back to registration
 * ({@see \Durabl\Plugin\Client\RestrictedKeyApiClient}) and is never final: the key
 * stays usable for the other consumers, the next request of the screen registers it
 * again, and only a refusal of the registration itself refuses the key
 * ({@see RestrictedKey::mark_rejected()}).
 */
class PerformanceCredential {

	/** The key's registration has not been answered yet. */
	public const CODE_PENDING = 'performance_activation_pending';

	/** The panel refused the key. */
	public const CODE_REJECTED = 'performance_key_rejected';

	/** @var RestrictedKeyRegistration */
	private $key;

	public function __construct( RestrictedKeyRegistration $key ) {
		$this->key = $key;
	}

	/**
	 * Null when a performance call may go out, registering the restricted key first
	 * when the installation has no account and the key has no registration yet; the
	 * 409 naming the key's state otherwise. Call it from an administrator's request
	 * only.
	 */
	public function unavailable(): ?\WP_Error {
		if ( AccessGate::connected() ) {
			return null;
		}

		return self::state_error( $this->key->ensure() );
	}

	/**
	 * The 409 of {@see self::unavailable()} when a call presented the restricted key
	 * and its 401 left the key unusable, and null otherwise (an account call, another
	 * status, or a key that is still registered). The client hands a refused key back
	 * before the exception arrives, so the state is re-read past the cache.
	 */
	public function refused( ApiException $e ): ?\WP_Error {
		if ( 401 !== $e->status || AccessGate::connected() ) {
			return null;
		}

		NetworkOptions::flush_cache( RestrictedKey::OPTION_REGISTRATION );
		return self::state_error( $this->key->state() );
	}

	/**
	 * Null for a usable key, and a 409 naming its state otherwise.
	 *
	 * @param string $state {@see RestrictedKeyRegistration::READY}, `PENDING` or `REJECTED`.
	 */
	private static function state_error( string $state ): ?\WP_Error {
		if ( RestrictedKeyRegistration::READY === $state ) {
			return null;
		}
		if ( RestrictedKeyRegistration::REJECTED === $state ) {
			return ApiError::precondition(
				self::CODE_REJECTED,
				__( 'Trafficmind refused this site\'s key, so performance tests cannot run. Connect a Trafficmind account to run them.', 'durabl' )
			);
		}

		return ApiError::precondition(
			self::CODE_PENDING,
			__( 'Performance testing is being activated for this site. Please try again in a few minutes.', 'durabl' )
		);
	}
}
