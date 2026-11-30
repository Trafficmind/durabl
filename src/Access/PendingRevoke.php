<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * A disconnect the panel did not confirm.
 *
 * The site is disconnected locally the moment the administrator asks, but the panel
 * still holds the installation token until its `/revoke` answers. When that call
 * fails, the token is kept here — and only here — so the same call can be repeated
 * ({@see \Durabl\Plugin\Service\TrafficmindService::retry_revoke()}). Nothing else
 * reads it: it is never an authentication credential for the connected state.
 *
 * The record carries the address hash of the site it was made on, so a copy of the
 * database under another address drops it instead of revoking the original's
 * connection. After {@see self::GIVE_UP_AFTER} the token is dropped and the record
 * stays as a notice only. Network-scoped, born so, evicted by name on uninstall.
 */
final class PendingRevoke {

	public const OPTION = DURABL_PREFIX . 'pending_revoke';

	/** How long the token is kept for retries. */
	public const GIVE_UP_AFTER = 3 * DAY_IN_SECONDS;

	/** The least time between two attempts. */
	public const RETRY_AFTER = 50 * MINUTE_IN_SECONDS;

	/**
	 * Keep the token of a disconnect the panel did not confirm. Called before the
	 * credential is forgotten, and only for a site that proves it owns the connection.
	 */
	public static function record( string $token ): void {
		if ( '' === $token ) {
			return;
		}

		self::write(
			array(
				'token'    => $token,
				'home'     => InstallationTokenState::current_address_hash(),
				'since'    => time(),
				'attempts' => 0,
				'last'     => 0,
				'gave_up'  => false,
			)
		);
	}

	/** Whether a disconnect is waiting for the panel's confirmation. */
	public static function pending(): bool {
		return null !== self::read();
	}

	/** Whether the token is still kept, so the call can be repeated. */
	public static function can_retry(): bool {
		$record = self::read();

		return null !== $record && ! $record['gave_up'] && '' !== $record['token'];
	}

	/** Whether the automatic retry is due. */
	public static function due(): bool {
		$record = self::read();

		return self::can_retry() && null !== $record && time() - $record['last'] >= self::RETRY_AFTER;
	}

	public static function token(): string {
		$record = self::read();

		return null === $record ? '' : $record['token'];
	}

	/** Whether this site is the one the record was made on. */
	public static function issued_here(): bool {
		$record = self::read();

		return null !== $record && hash_equals( $record['home'], InstallationTokenState::current_address_hash() );
	}

	/** Count an attempt that failed; past the deadline the token is dropped. */
	public static function note_failed_attempt(): void {
		$record = self::read();
		if ( null === $record ) {
			return;
		}

		++$record['attempts'];
		$record['last'] = time();
		if ( time() - $record['since'] >= self::GIVE_UP_AFTER ) {
			$record['token']   = '';
			$record['gave_up'] = true;
		}

		self::write( $record );
	}

	/** The panel confirmed, or a new connection made the old token moot. */
	public static function clear(): void {
		NetworkOptions::delete( self::OPTION );
	}

	/**
	 * Drop the notice of a disconnect given up on, at the administrator's word: once the
	 * token is gone nothing on the site can learn that support finished it on the panel.
	 * A record still holding its token is kept, so the retries are not cut short.
	 *
	 * @return bool False while the token is kept for a retry.
	 */
	public static function dismiss(): bool {
		if ( self::can_retry() ) {
			return false;
		}

		self::clear();
		return true;
	}

	/**
	 * What the connection status shows.
	 *
	 * @return array{pending:bool, can_retry:bool, gave_up:bool, since:?int, attempts:int}
	 */
	public static function summary(): array {
		$record = self::read();

		return array(
			'pending'   => null !== $record,
			'can_retry' => self::can_retry(),
			'gave_up'   => null !== $record && $record['gave_up'],
			'since'     => null === $record ? null : $record['since'],
			'attempts'  => null === $record ? 0 : $record['attempts'],
		);
	}

	/**
	 * The stored record, or null when no disconnect is waiting.
	 *
	 * @return array{token:string, home:string, since:int, attempts:int, last:int, gave_up:bool}|null
	 */
	private static function read(): ?array {
		$stored = NetworkOptions::get( self::OPTION, false );
		if ( ! is_array( $stored ) ) {
			return null;
		}

		return array(
			'token'    => is_string( $stored['token'] ?? null ) ? $stored['token'] : '',
			'home'     => is_string( $stored['home'] ?? null ) ? $stored['home'] : '',
			'since'    => (int) ( $stored['since'] ?? 0 ),
			'attempts' => (int) ( $stored['attempts'] ?? 0 ),
			'last'     => (int) ( $stored['last'] ?? 0 ),
			'gave_up'  => ! empty( $stored['gave_up'] ),
		);
	}

	/**
	 * Store the record. Not autoloaded: only the status read and the tick look at it.
	 *
	 * @param array{token:string, home:string, since:int, attempts:int, last:int, gave_up:bool} $record
	 */
	private static function write( array $record ): void {
		NetworkOptions::update( self::OPTION, $record, false );
	}
}
