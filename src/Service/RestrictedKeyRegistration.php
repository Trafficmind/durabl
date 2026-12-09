<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Access\RestrictedKey;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\RestrictedKeyApiClient;
use Durabl\Plugin\Client\RestrictedKeyConnection;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * The one implementation of the restricted key's registration
 * ({@see RestrictedKey}): mint the key on first use, then
 * `POST /plugin/v1/restricted-keys` with the key as the bearer credential and the
 * public instance ID as the whole body ({@see RestrictedKeyConnection}).
 *
 * Every attempt runs under one network lock ({@see self::LOCK_NAME}), so one key
 * and one registration come out of any number of blogs and callers, and re-reads
 * the registration state and the 429 pause past the request cache inside it. A
 * success records the registration and fires {@see self::REGISTERED_HOOK}; a 401
 * or 409 refuses the key for good, for every consumer (it is kept, never
 * replaced) — the only refusal that is, since a 401 on a consumer's own routes
 * only hands the key back ({@see RestrictedKey::refused()}); a 429 pauses every
 * attempt for its `Retry-After` ({@see self::PAUSE_TRANSIENT}, an hour without
 * one, a day at most) and fires {@see self::PAUSED_HOOK}; any other failure is logged with its status and exception
 * class only. It books no cron event and reads no consent: deciding whether and
 * when to register is the caller's.
 *
 * Two entry points: {@see self::attempt()} for a background planner (fail-fast
 * lock) and {@see self::ensure()} for an administrator's request (at most one
 * attempt a minute, a short lock wait).
 */
class RestrictedKeyRegistration {

	/** Fired after a registration was recorded. */
	public const REGISTERED_HOOK = DURABL_PREFIX . 'restricted_key_registered';

	/** Fired when a 429 set the pause, with the seconds until it ends. */
	public const PAUSED_HOOK = DURABL_PREFIX . 'restricted_key_paused';

	/** Network-wide pause after a 429; its value is the time the pause ends. */
	public const PAUSE_TRANSIENT = DURABL_PREFIX . 'restricted_key_register_pause';

	/** Network-wide marker of the last {@see self::ensure()} attempt, limiting those to one per minute. */
	public const ATTEMPT_TRANSIENT = DURABL_PREFIX . 'restricted_key_attempt';

	/** The key is registered. */
	public const READY = 'ready';

	/** The key's registration has not been answered yet. */
	public const PENDING = 'pending';

	/** The panel refused the key. */
	public const REJECTED = 'rejected';

	/** The attempt recorded a registration. */
	public const OUTCOME_REGISTERED = 'registered';

	/** The panel refused the key. */
	public const OUTCOME_REJECTED = 'rejected';

	/** The panel's limits answered 429; `pause` holds the seconds to wait. */
	public const OUTCOME_PAUSED = 'paused';

	/** The request failed otherwise; a later attempt may succeed. */
	public const OUTCOME_FAILED = 'failed';

	/** Nothing was sent: another registration held the lock, which may still fail. */
	public const OUTCOME_BUSY = 'busy';

	/** Nothing was sent: the key already answered, a pause was set, no key could be had, or the database takes no locks. */
	public const OUTCOME_SKIPPED = 'skipped';

	/** Serialises every registration of the installation's key. */
	private const LOCK_NAME = DURABL_PREFIX . 'restricted_key_register';

	/** Seconds {@see self::ensure()} waits for a registration already running elsewhere. */
	private const LOCK_WAIT_SECONDS = 5;

	/** Pause after a 429 that carried no usable `Retry-After`. */
	private const DEFAULT_PAUSE_SECONDS = HOUR_IN_SECONDS;

	/** Longest pause honoured: the panel's registration window. */
	private const MAX_PAUSE_SECONDS = DAY_IN_SECONDS;

	/**
	 * One registration attempt for a background caller. Fail-fast on the network
	 * lock: a registration already running elsewhere answers
	 * {@see self::OUTCOME_BUSY}, since it may fail and leave the caller's retry to it.
	 *
	 * @return array{outcome: string, pause: int} `pause` is the seconds a
	 *         {@see self::OUTCOME_PAUSED} outcome waits, and `0` otherwise.
	 */
	public static function attempt(): array {
		$lock = NamedLock::attempt_network(
			self::LOCK_NAME,
			0,
			static function (): array {
				return self::register_locked();
			}
		);

		if ( $lock->busy() ) {
			return self::outcome( self::OUTCOME_BUSY );
		}
		$outcome = $lock->result();

		return is_array( $outcome ) ? $outcome : self::outcome( self::OUTCOME_SKIPPED );
	}

	/**
	 * Where the key stands, registering it first when it has no answered
	 * registration and neither a pause nor an attempt in the last minute holds the
	 * request back. Waits briefly for a registration running elsewhere.
	 *
	 * @param int $timeout Seconds the registration request may take, and at most the
	 *                     lock wait; a caller inside a sign-in or a password save
	 *                     passes its own short budget.
	 * @return string {@see self::READY}, {@see self::PENDING} or {@see self::REJECTED}.
	 */
	public function ensure( int $timeout = ApiClient::TIMEOUT_SECONDS ): string {
		$state = $this->state();
		if ( self::PENDING !== $state ) {
			return $state;
		}
		if ( self::paused() || false !== get_site_transient( self::ATTEMPT_TRANSIENT ) ) {
			return self::PENDING;
		}

		$ran = NamedLock::with_network(
			self::LOCK_NAME,
			min( self::LOCK_WAIT_SECONDS, $timeout ),
			static function () use ( $timeout ): bool {
				// Another request may have attempted while this one waited for the lock.
				NetworkOptions::forget_site_transient( self::ATTEMPT_TRANSIENT );
				if ( false !== get_site_transient( self::ATTEMPT_TRANSIENT ) ) {
					return true;
				}
				self::register_locked( true, $timeout );
				return true;
			}
		);
		if ( null === $ran ) {
			return self::PENDING;
		}

		NetworkOptions::flush_cache( RestrictedKey::OPTION_REGISTRATION );
		return $this->state();
	}

	/**
	 * Where the key stands, without registering it.
	 *
	 * @return string {@see self::READY}, {@see self::PENDING} or {@see self::REJECTED}.
	 */
	public function state(): string {
		if ( RestrictedKey::usable() ) {
			return self::READY;
		}
		return RestrictedKey::rejected() ? self::REJECTED : self::PENDING;
	}

	/** Whether a 429 pause holds every attempt back. */
	public static function paused(): bool {
		return false !== get_site_transient( self::PAUSE_TRANSIENT );
	}

	/** When the current 429 pause ends, or `0` while none holds. */
	public static function paused_until(): int {
		$until = get_site_transient( self::PAUSE_TRANSIENT );
		return is_numeric( $until ) && (int) $until > time() ? (int) $until : 0;
	}

	/**
	 * The registration, run under the lock. The state and the pause are re-read past
	 * the request cache: another request may have registered the key, or been paused,
	 * since this one read them.
	 *
	 * @return array{outcome: string, pause: int}
	 */
	private static function register_locked( bool $throttled = false, int $timeout = ApiClient::TIMEOUT_SECONDS ): array {
		NetworkOptions::flush_cache( RestrictedKey::OPTION_REGISTRATION );
		NetworkOptions::forget_site_transient( self::PAUSE_TRANSIENT );
		if ( '' !== RestrictedKey::state() || self::paused() ) {
			return self::outcome( self::OUTCOME_SKIPPED );
		}

		if ( $throttled ) {
			set_site_transient( self::ATTEMPT_TRANSIENT, time(), MINUTE_IN_SECONDS );
		}

		$key = RestrictedKey::ensure_key();
		if ( '' === $key ) {
			Logger::log_error( 'Restricted key registration: no key could be generated or stored; registration does not run.' );
			return self::outcome( self::OUTCOME_SKIPPED );
		}

		try {
			$result = ( new RestrictedKeyConnection( new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_REGISTRATION ) ) )
				->register( TrafficmindService::plugin_instance_id(), $timeout );
		} catch ( \Throwable $e ) {
			return self::handle_failure( $e );
		}

		if ( '' === $result['registration_id'] ) {
			return self::handle_failure( new ApiException( 'Restricted key registration answered without a registration.' ) );
		}

		RestrictedKey::mark_registered( $result['registration_id'] );
		Logger::log_info( 'Restricted key registration: registered.', array( 'status' => $result['status'] ) );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
		do_action( self::REGISTERED_HOOK );

		return self::outcome( self::OUTCOME_REGISTERED );
	}

	/**
	 * Map a failed registration to its outcome: a refusal, a pause or a failure.
	 *
	 * @return array{outcome: string, pause: int}
	 */
	private static function handle_failure( \Throwable $e ): array {
		$status = $e instanceof ApiException ? $e->status : 0;

		if ( 401 === $status || 409 === $status ) {
			RestrictedKey::mark_rejected();
			Logger::log_warning( 'Restricted key registration: the service refused this installation\'s key; it is not replaced automatically.', array( 'status' => $status ) );
			return self::outcome( self::OUTCOME_REJECTED );
		}

		if ( 429 === $status ) {
			$retry_after = $e instanceof ApiException && null !== $e->retry_after && $e->retry_after > 0 ? $e->retry_after : self::DEFAULT_PAUSE_SECONDS;
			$pause       = min( $retry_after, self::MAX_PAUSE_SECONDS );
			set_site_transient( self::PAUSE_TRANSIENT, time() + $pause, $pause );
			Logger::log_info( 'Restricted key registration: refused by the service limits; next attempt after the pause.', array( 'status' => 429 ) );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
			do_action( self::PAUSED_HOOK, $pause );
			return self::outcome( self::OUTCOME_PAUSED, $pause );
		}

		// The exception text stays out: it can carry a body snippet and a URL.
		Logger::log_warning(
			'Restricted key registration: request failed.',
			array(
				'status'    => $status,
				'exception' => get_class( $e ),
			)
		);
		return self::outcome( self::OUTCOME_FAILED );
	}

	/**
	 * One outcome with the seconds a pause waits.
	 *
	 * @return array{outcome: string, pause: int}
	 */
	private static function outcome( string $outcome, int $pause = 0 ): array {
		return array(
			'outcome' => $outcome,
			'pause'   => $pause,
		);
	}
}
