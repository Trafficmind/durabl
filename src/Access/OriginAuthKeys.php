<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\OriginAuth;
use Durabl\Plugin\Waf\OriginLock;

defined( 'ABSPATH' ) || exit;

/**
 * The zone's TM-Origin-Auth keys, delivered by the heartbeat
 * (`origin_auth_keys`). Stored as kid => unpadded base64url key.
 *
 * Network-scoped: one installation, one connected zone. Autoloaded because the
 * origin lock reads it on every request.
 */
final class OriginAuthKeys {

	public const OPTION = DURABL_PREFIX . 'origin_auth_keys';

	/**
	 * A pending request for the panel to resend the set, `{at, pending}`. Not in
	 * the bulk prime: only a refused request and the heartbeat read it.
	 */
	public const REFRESH_OPTION = DURABL_PREFIX . 'origin_auth_keys_refresh';

	/** How often the set may be asked for again; a forged header can trigger it. */
	public const REFRESH_INTERVAL = 10 * MINUTE_IN_SECONDS;

	private const MAX_KEYS = 4;

	/**
	 * Key ids the plugin holds, reported back as `origin_auth_kids` — or none while
	 * a refresh is pending. The panel sends the set only when the kids differ, so
	 * reporting the same kid it holds would never bring a secret reissued under that
	 * kid; reporting none always brings the set, and the keys held here stay in use
	 * until it arrives.
	 *
	 * @return string[]
	 */
	public static function kids(): array {
		if ( ! empty( self::refresh_state()['pending'] ) ) {
			return array();
		}

		return array_map( 'strval', array_keys( self::stored() ) );
	}

	/**
	 * Ask for the set on the next heartbeat. False when one was asked for within
	 * {@see self::REFRESH_INTERVAL}, so the caller does not hurry the heartbeat again.
	 */
	public static function request_refresh(): bool {
		$now = time();
		if ( (int) ( self::refresh_state()['at'] ?? 0 ) > $now - self::REFRESH_INTERVAL ) {
			return false;
		}

		NetworkOptions::update(
			self::REFRESH_OPTION,
			array(
				'at'      => $now,
				'pending' => true,
			),
			false
		);

		return true;
	}

	/**
	 * A heartbeat started at `$sent_at` was answered: a refresh asked for before it
	 * went into its kids, so it is no longer pending. One asked for later is kept.
	 */
	public static function refresh_answered( int $sent_at ): void {
		$state = self::refresh_state();
		if ( empty( $state['pending'] ) || (int) ( $state['at'] ?? 0 ) > $sent_at ) {
			return;
		}

		$state['pending'] = false;
		NetworkOptions::update( self::REFRESH_OPTION, $state, false );
	}

	/**
	 * Usable keys, kid => raw 32 bytes.
	 *
	 * @return array<string, string>
	 */
	public static function keys(): array {
		$keys = array();
		foreach ( self::stored() as $kid => $encoded ) {
			$raw = OriginAuth::decode_key( (string) $encoded );
			if ( null !== $raw ) {
				$keys[ (string) $kid ] = $raw;
			}
		}

		return $keys;
	}

	/**
	 * Replace the set with the one in a heartbeat response. A missing field means
	 * "unchanged" and an empty list "no keys any more" (the panel withdrew them);
	 * a malformed one is ignored, so it can never wipe working keys.
	 *
	 * @param mixed $value The response's `origin_auth_keys`.
	 */
	public static function ingest( $value ): void {
		if ( ! is_array( $value ) ) {
			return;
		}

		if ( array() === $value ) {
			self::clear();
			return;
		}

		if ( count( $value ) > self::MAX_KEYS ) {
			Logger::log_warning( 'Durabl: heartbeat carried more origin auth keys than this plugin accepts; keeping the current set.', array( 'count' => count( $value ) ) );
			return;
		}

		$keys = array();
		foreach ( array_values( $value ) as $index => $entry ) {
			$kid = is_array( $entry ) ? ( $entry['kid'] ?? null ) : null;
			$key = is_array( $entry ) ? ( $entry['key'] ?? null ) : null;

			if ( ! is_string( $kid ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,16}$/', $kid ) || ! is_string( $key ) || null === OriginAuth::decode_key( $key ) ) {
				// Never the entry itself: a swapped kid and key would log the secret.
				Logger::log_warning( 'Durabl: heartbeat carried a malformed origin auth key; keeping the current set.', array( 'index' => $index ) );
				return;
			}

			$keys[ $kid ] = $key;
		}

		NetworkOptions::update( self::OPTION, $keys, true );
	}

	/**
	 * Drop the keys: disconnect, unlink, another zone, or withdrawn by the panel.
	 * The origin lock was checked against these keys, so it goes off with them and
	 * must be switched on again, and checked again, for whatever comes next.
	 */
	public static function clear(): void {
		NetworkOptions::purge( self::OPTION );
		NetworkOptions::delete( self::REFRESH_OPTION );
		OriginLock::set_enabled( false );
	}

	/**
	 * The raw refresh request, `{at, pending}`, or none.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function refresh_state(): array {
		$state = NetworkOptions::get( self::REFRESH_OPTION, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * The raw option, kid => encoded key.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function stored(): array {
		$stored = NetworkOptions::get( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}
}
