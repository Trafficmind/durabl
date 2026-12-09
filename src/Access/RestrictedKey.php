<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * The installation's restricted key: a credential this installation generates
 * itself and registers with the panel, with or without a Trafficmind account.
 * The single owner of the key and of its registration's state, as
 * {@see InstallationTokenState} is of the account token. It knows nothing of the
 * features that present it: the IP blacklist and performance without an account,
 * the notification recipient calls in every state (the bearer without an account,
 * the `restricted_key` proof beside the account token with one) and the VPN promo
 * codes always.
 *
 * **The key owns the notification recipient records** on the panel, with or without
 * an account: connecting, disconnecting and changing the account never move or delete
 * them, and they outlive the plugin's removal. A copy of the site carrying the same
 * key reaches the same records and can remove them; that is accepted and only
 * documented.
 *
 * **Network-scoped and born there**: one network is one installation, one key and
 * one registration, so a blog is never a second allowance. The registration state
 * ({@see self::OPTION_REGISTRATION}) is read on every request — the IP blacklist
 * firewall's gate reads {@see self::usable()} — so it is in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::prime_keys()} and
 * autoloaded on single-site. The key is not primed: it is read only when a request
 * goes out, so {@see self::usable()} decides from the state alone. That is only
 * sound while the two never part, so both are in
 * {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()}: a single site
 * converted into a network carries its key up with its state.
 *
 * The key is secret: it is never put into a REST answer, the admin bootstrap,
 * HTML, a URL or a log line, and it survives deactivation, so the registration
 * and its history upstream come back with it. Only uninstall removes it, and
 * nothing ever replaces it with another key. The panel retires a key nobody used
 * for 90 days; a 401 to the key, or a 409 `restricted_key_required` to the key
 * sent as proof, therefore hands the same key back to registration, which
 * reactivates it ({@see self::refused()}). Only a refusal of the registration
 * itself is final ({@see self::mark_rejected()}): a 401 on a feature's route
 * never is, so one feature's refusals cannot take the key from the other. A
 * feature that has to stop after repeated refusals keeps that state itself
 * ({@see IpBlacklistKeyRefusal}).
 */
class RestrictedKey {

	/** The key: {@see self::PREFIX} and 32 random bytes as 64 lowercase hex characters. */
	public const OPTION_KEY = DURABL_PREFIX . 'restricted_key';

	/**
	 * The registration's state: `{state, registration_id, at}`, where `state` is
	 * {@see self::STATE_REGISTERED} or {@see self::STATE_REJECTED}, and empty before
	 * the first registration answered and after a 401 handed the key back to
	 * registration.
	 */
	public const OPTION_REGISTRATION = DURABL_PREFIX . 'restricted_key_registration';

	public const STATE_REGISTERED = 'registered';
	public const STATE_REJECTED   = 'rejected';

	public const PREFIX = 'rk_';

	/**
	 * Single-site autoload of {@see self::OPTION_REGISTRATION}: read on every request,
	 * so it belongs in `alloptions` there, as the network prime holds it on multisite.
	 */
	public const REGISTRATION_AUTOLOAD = true;

	private const RANDOM_BYTES = 32;

	/** The stored key, or `''` when there is none or it is not well formed. */
	public static function key(): string {
		$key = NetworkOptions::get( self::OPTION_KEY, '' );
		return is_string( $key ) && self::well_formed( $key ) ? $key : '';
	}

	/**
	 * The key, minted on first use. `''` when no secure random value or no stored
	 * one can be had: registration then does not run, and nothing weaker stands in.
	 *
	 * Minted through {@see NetworkOptions::claim()}, so two first requests keep one
	 * key between them.
	 */
	public static function ensure_key(): string {
		$existing = self::key();
		if ( '' !== $existing ) {
			return $existing;
		}

		try {
			$minted = self::PREFIX . bin2hex( random_bytes( self::RANDOM_BYTES ) );
		} catch ( \Throwable $e ) {
			return '';
		}

		$claim = NetworkOptions::claim( self::OPTION_KEY, $minted, false );
		$key   = is_string( $claim['value'] ?? null ) ? $claim['value'] : '';

		return self::well_formed( $key ) ? $key : '';
	}

	/**
	 * Whether the panel registered the key and has not refused it since. Read on every
	 * request, so it reads the primed registration state and never the key: a state is
	 * written `registered` only after the key it names was sent, and only uninstall,
	 * which drops both, removes the key.
	 */
	public static function usable(): bool {
		return self::STATE_REGISTERED === self::state();
	}

	/** Whether the panel refused the key for good. */
	public static function rejected(): bool {
		return self::STATE_REJECTED === self::state();
	}

	/** The registration's state, or `''` before any answer. */
	public static function state(): string {
		$record = NetworkOptions::get( self::OPTION_REGISTRATION, array() );
		$state  = is_array( $record ) && isset( $record['state'] ) && is_string( $record['state'] ) ? $record['state'] : '';

		return in_array( $state, array( self::STATE_REGISTERED, self::STATE_REJECTED ), true ) ? $state : '';
	}

	/**
	 * When the current registration was recorded, or `0` while there is none. A
	 * client takes it before its request goes out, so a 401 answering a request
	 * sent under an earlier registration is told apart ({@see self::refused()}).
	 */
	public static function registered_at(): int {
		$record = NetworkOptions::get( self::OPTION_REGISTRATION, array() );
		if ( ! is_array( $record ) || self::STATE_REGISTERED !== ( $record['state'] ?? '' ) ) {
			return 0;
		}
		return (int) ( $record['at'] ?? 0 );
	}

	public static function mark_registered( string $registration_id ): void {
		NetworkOptions::update(
			self::OPTION_REGISTRATION,
			array(
				'state'           => self::STATE_REGISTERED,
				'registration_id' => $registration_id,
				'at'              => time(),
			),
			self::REGISTRATION_AUTOLOAD
		);
	}

	/**
	 * A route answered 401 to the key, on a request sent under the registration
	 * recorded at `$registered_at`. The panel refuses a key it retired for
	 * inactivity, and registering the same key again reactivates it, so the
	 * registration is dropped and the key handed back to it. Never final: whether
	 * repeated refusals stop a feature is that feature's decision.
	 *
	 * Ignored when there is no registration to drop (none yet, already handed
	 * back, already refused) or the answer belongs to an earlier registration.
	 * Decided on a fresh read: another request may have registered again since
	 * this one's copy was cached.
	 *
	 * @return bool Whether the key was handed back to registration.
	 */
	public static function refused( int $registered_at ): bool {
		NetworkOptions::flush_cache( self::OPTION_REGISTRATION );
		$record = NetworkOptions::get( self::OPTION_REGISTRATION, array() );
		if ( ! is_array( $record ) || self::STATE_REGISTERED !== ( $record['state'] ?? '' ) ) {
			return false;
		}
		if ( (int) ( $record['at'] ?? 0 ) !== $registered_at ) {
			return false;
		}

		NetworkOptions::update( self::OPTION_REGISTRATION, array(), self::REGISTRATION_AUTOLOAD );
		return true;
	}

	/**
	 * The panel refused the key's registration for good (the key is registered
	 * under another installation). The key is kept —
	 * minting another would be the replacement loop the panel's limits exist to
	 * stop — and stays refused until uninstall.
	 */
	public static function mark_rejected(): void {
		if ( self::rejected() ) {
			return;
		}
		NetworkOptions::update(
			self::OPTION_REGISTRATION,
			array(
				'state' => self::STATE_REJECTED,
				'at'    => time(),
			),
			self::REGISTRATION_AUTOLOAD
		);
	}

	private static function well_formed( string $key ): bool {
		return 1 === preg_match( '/^rk_[0-9a-f]{64}$/', $key );
	}
}
