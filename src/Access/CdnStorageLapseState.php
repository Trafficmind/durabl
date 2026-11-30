<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Local, container-less state of the CDN storage lifecycle the panel reports after the
 * subscription lost its `cdn` capability: `grace` (the storage still exists and will be
 * deleted on `delete_at`), `deleted`, or `active` (the capability came back).
 *
 * Two panel channels feed the one option, and both end in {@see self::apply()}: the
 * `cdn.storage_state_changed` webhook ({@see \Durabl\Plugin\Service\WebhookService}) and
 * the `cdn_storage` field of the heartbeat response ({@see self::ingest_heartbeat()}), the
 * fallback for a lost webhook. The heartbeat field is absent when there is no lapse, so an
 * absent field clears the state; a present but malformed one changes nothing, because a
 * fault must never read as the end of a lapse.
 *
 * This class only stores. What a transition does (the one cache purge) is
 * {@see \Durabl\Plugin\Service\CdnLapseService}, attached to {@see self::CHANGED_HOOK};
 * what the administrator sees is {@see \Durabl\Plugin\Admin\CdnStorageLapseNotice}.
 *
 * Static, like its siblings, so it works before the container exists.
 */
final class CdnStorageLapseState {

	/**
	 * `{ state, delete_at, received_at }`. **Network-scoped** ({@see NetworkOptions}): the
	 * storage belongs to the installation, not to a blog. Autoload `no`: read by the admin
	 * notice and the heartbeat only.
	 */
	public const OPTION = DURABL_PREFIX . 'cdn_storage_lapse';

	public const GRACE   = 'grace';
	public const ACTIVE  = 'active';
	public const DELETED = 'deleted';

	/** The accepted `state` values; anything else is refused. */
	public const STATES = array( self::GRACE, self::ACTIVE, self::DELETED );

	/**
	 * Fired after the stored state changed. Payload: `string $state` (the new one, `''` when
	 * the state was cleared) and `string $previous` (`''` when there was none). Not fired when
	 * only `delete_at` moved.
	 */
	public const CHANGED_HOOK = DURABL_PREFIX . 'cdn_storage_lapse_changed';

	/**
	 * How long the plugin may go without a successful heartbeat before it stops pointing
	 * pages at the CDN storage. Both lapse channels can fail for good (outbound requests
	 * blocked, WP-Cron not running), and the panel switches the storage host off when the
	 * 7-day grace period ends whether or not the site heard about it. Three days keeps a
	 * wide margin below that grace period.
	 */
	public const SILENCE_LIMIT = 3 * DAY_IN_SECONDS;

	/**
	 * Fired on `shutdown` of a request that skipped the CDN links because the panel has
	 * been silent for longer than {@see self::SILENCE_LIMIT}. No payload.
	 */
	public const SILENT_HOOK = DURABL_PREFIX . 'cdn_panel_silent';

	/** The furthest a `delete_at` may lie from now, in either direction. */
	private const MAX_DISTANCE = 400 * DAY_IN_SECONDS;

	/**
	 * Validate a `{state, delete_at}` payload. `null` when `state` is not in
	 * {@see self::STATES}; `delete_at` that is not an ISO 8601 date within 400 days of now
	 * becomes `null`. Unknown keys are dropped.
	 *
	 * @param array<string, mixed> $data
	 * @return array{state: string, delete_at: string|null}|null
	 */
	public static function normalize( array $data ): ?array {
		$state = $data['state'] ?? null;
		if ( ! is_string( $state ) || ! in_array( $state, self::STATES, true ) ) {
			return null;
		}

		return array(
			'state'     => $state,
			'delete_at' => self::normalize_date( $data['delete_at'] ?? null ),
		);
	}

	/**
	 * Store a validated payload. Returns false (and stores nothing) for an invalid one.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function apply( array $data ): bool {
		$clean = self::normalize( $data );
		if ( null === $clean ) {
			return false;
		}

		$previous = self::state();
		NetworkOptions::update(
			self::OPTION,
			array(
				'state'       => $clean['state'],
				'delete_at'   => $clean['delete_at'],
				'received_at' => time(),
			),
			false
		);

		if ( $previous !== $clean['state'] ) {
			do_action( self::CHANGED_HOOK, $clean['state'], $previous ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}

		return true;
	}

	/**
	 * Apply the heartbeat response's `cdn_storage` field: absent or `null` clears the state,
	 * a valid object is stored, anything else keeps what is stored.
	 *
	 * @param array<string, mixed> $response Unwrapped heartbeat response resource.
	 */
	public static function ingest_heartbeat( array $response ): void {
		$field = $response['cdn_storage'] ?? null;
		if ( null === $field ) {
			self::clear();
			return;
		}

		if ( is_array( $field ) ) {
			self::apply( $field );
		}
	}

	public static function clear(): void {
		$previous = self::state();
		if ( '' === $previous && false === NetworkOptions::get( self::OPTION, false ) ) {
			return;
		}

		NetworkOptions::delete( self::OPTION );
		if ( '' !== $previous ) {
			do_action( self::CHANGED_HOOK, '', $previous ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
		}
	}

	/** The stored state, or `''` when none. */
	public static function state(): string {
		$stored = NetworkOptions::get( self::OPTION, array() );
		$state  = is_array( $stored ) && isset( $stored['state'] ) ? (string) $stored['state'] : '';

		return in_array( $state, self::STATES, true ) ? $state : '';
	}

	/**
	 * Whether the panel has been silent for longer than {@see self::SILENCE_LIMIT}: no
	 * successful heartbeat, and no connect, within that time. Only the heartbeat counts,
	 * because it is the one channel that reconciles the lapse state in full. Silent too
	 * when neither time is known: nothing shows the panel ever answered.
	 */
	public static function panel_silent(): bool {
		$age = InstallationState::sync_age();

		return null === $age || $age > self::SILENCE_LIMIT;
	}

	/** The stored deletion time as a Unix timestamp, or null when unknown. */
	public static function delete_at(): ?int {
		$stored = NetworkOptions::get( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! is_string( $stored['delete_at'] ?? null ) ) {
			return null;
		}
		$timestamp = strtotime( $stored['delete_at'] );

		return false === $timestamp ? null : $timestamp;
	}

	/** The stored deletion time exactly as normalised, or null. */
	public static function delete_at_iso(): ?string {
		$stored = NetworkOptions::get( self::OPTION, array() );

		return is_array( $stored ) && is_string( $stored['delete_at'] ?? null ) ? $stored['delete_at'] : null;
	}

	/**
	 * A strict ISO 8601 date within the allowed distance, as UTC; otherwise null.
	 *
	 * @param mixed $value
	 */
	private static function normalize_date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return null;
		}

		try {
			$timestamp = ( new \DateTimeImmutable( $value ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return null;
		}

		if ( abs( $timestamp - time() ) > self::MAX_DISTANCE ) {
			return null;
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}
}
