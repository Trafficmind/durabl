<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * Local, container-less state of the installation's connection health — the
 * advisory flags the platform reports back over the heartbeat (`suspicious`,
 * `domain_conflict`), the minimum plugin version the panel supports, plus the
 * last successful sync time. It lives in Access/ so
 * it sits alongside {@see InstallationTokenState} (the credential) and
 * {@see FeaturesState} (the entitlements), each owning its own option keys and
 * pure reads/writes.
 *
 * This class owns these option keys and every read/write of them; producing
 * the values is elsewhere:
 *   - the flags are reconciled from a heartbeat response body via
 *     {@see self::ingest_flags()} (driven by {@see \Durabl\Plugin\Plugin::handle_heartbeat()});
 *   - {@see self::touch_last_sync()} is stamped by the same heartbeat path;
 *   - {@see self::touch_connected_at()} is stamped by the connect;
 *   - the account email comes from the connect and the heartbeat;
 *   - the minimum version comes from the heartbeat alone, via
 *     {@see self::ingest_min_version()} (the `flags_changed` webhook does not carry it);
 *   - the composed connection-status read-model (the `state` enum for the admin
 *     UI) lives in {@see \Durabl\Plugin\Service\TrafficmindService::status()},
 *     which reads these flags together with {@see InstallationTokenState}.
 */
final class InstallationState {

	/**
	 * A DNS/ownership conflict the panel flagged for this install.
	 * **Network-scoped** ({@see NetworkOptions}) — an installation-level flag the
	 * heartbeat writes back, not a statement about one blog.
	 */
	public const OPTION_DOMAIN_CONFLICT = DURABL_PREFIX . 'domain_conflict';

	/** The panel flagged this install as suspicious. Network-scoped, as above. */
	public const OPTION_SUSPICIOUS = DURABL_PREFIX . 'suspicious';

	/**
	 * Unix timestamp of the last successful heartbeat. **Network-scoped** like its
	 * two neighbours: it is written from the same heartbeat response and read from
	 * the same connection-status payload ({@see \Durabl\Plugin\Service\TrafficmindService::status()}),
	 * so a per-blog copy would render "never synced" beside "connected" on every
	 * subsite of a connected network.
	 */
	public const OPTION_LAST_SYNC = DURABL_PREFIX . 'last_sync';

	/**
	 * Unix timestamp of the last successful connect or reconnect. Network-scoped and
	 * born there, so it is outside the copy-up inventory. It exists for one question:
	 * how long an installation has gone without its first sync. That first heartbeat is
	 * queued on WP-Cron, so on a host whose cron never fires `last_sync` stays empty for
	 * good, and "never synced" alone cannot tell that apart from "connected a minute ago".
	 */
	public const OPTION_CONNECTED_AT = DURABL_PREFIX . 'connected_at';

	/**
	 * Email of the connected Trafficmind account, shown to the network administrator.
	 * Network-scoped and born there, like `connected_at`.
	 */
	public const OPTION_ACCOUNT_EMAIL = DURABL_PREFIX . 'account_email';

	/**
	 * The oldest plugin version the panel supports (`min_version`), as
	 * MAJOR.MINOR.PATCH. Network-scoped and born there, like `connected_at`.
	 */
	public const OPTION_MIN_VERSION = DURABL_PREFIX . 'min_version';

	public static function domain_conflict(): bool {
		return '' !== (string) NetworkOptions::get( self::OPTION_DOMAIN_CONFLICT, '' );
	}

	public static function suspicious(): bool {
		return '' !== (string) NetworkOptions::get( self::OPTION_SUSPICIOUS, '' );
	}

	/** The panel's minimum plugin version, or `''` while it set none. */
	public static function min_version(): string {
		return (string) NetworkOptions::get( self::OPTION_MIN_VERSION, '' );
	}

	/**
	 * Store the heartbeat's `min_version`. Only a present string replaces the stored
	 * value: an older panel omits it, and `''` means the panel sets no minimum. Not
	 * part of {@see self::ingest_flags()}, which the `flags_changed` webhook also
	 * drives without this field.
	 *
	 * @param array<string, mixed> $response Unwrapped heartbeat response resource.
	 */
	public static function ingest_min_version( array $response ): void {
		if ( ! array_key_exists( 'min_version', $response ) || ! is_string( $response['min_version'] ) ) {
			return;
		}

		$min = $response['min_version'];
		if ( '' !== $min && 1 !== preg_match( '/^\d+\.\d+\.\d+$/', $min ) ) {
			return;
		}

		if ( '' === $min ) {
			NetworkOptions::delete( self::OPTION_MIN_VERSION );
		} elseif ( self::min_version() !== $min ) {
			NetworkOptions::update( self::OPTION_MIN_VERSION, $min, false );
		}
	}

	/**
	 * UTC ISO-8601 time of the last successful heartbeat, or null if never synced.
	 */
	public static function last_sync(): ?string {
		$ts = self::timestamp( self::OPTION_LAST_SYNC );

		return $ts > 0 ? gmdate( 'c', $ts ) : null;
	}

	/**
	 * Seconds since the last successful heartbeat or, while none has succeeded since
	 * the current connection was made, since that connection; null when neither is
	 * known. Measured by the server, so a client with a skewed clock reads the same age.
	 */
	public static function sync_age(): ?int {
		$since = max( self::timestamp( self::OPTION_LAST_SYNC ), self::timestamp( self::OPTION_CONNECTED_AT ) );

		return $since > 0 ? max( 0, time() - $since ) : null;
	}

	/**
	 * Whether no heartbeat has succeeded since the current connection was made. A
	 * reconnect keeps the `last_sync` of the connection it replaced, which says
	 * nothing about the new token.
	 */
	public static function awaiting_first_sync(): bool {
		$connected_at = self::timestamp( self::OPTION_CONNECTED_AT );

		return $connected_at > 0 && $connected_at > self::timestamp( self::OPTION_LAST_SYNC );
	}

	/**
	 * Stamp last_sync to now. Called after a successful heartbeat.
	 */
	public static function touch_last_sync(): void {
		NetworkOptions::update( self::OPTION_LAST_SYNC, time(), true );
	}

	/**
	 * Stamp connected_at to now. Called once the connect stored a credential.
	 */
	public static function touch_connected_at(): void {
		NetworkOptions::update( self::OPTION_CONNECTED_AT, time(), false );
	}

	public static function account_email(): string {
		return (string) NetworkOptions::get( self::OPTION_ACCOUNT_EMAIL, '' );
	}

	/**
	 * Store the email from the connect answer. An empty one drops the stored email,
	 * so a reconnect to another account never shows the previous one.
	 */
	public static function store_account_email( string $email ): void {
		$email = sanitize_email( $email );
		if ( '' === $email ) {
			NetworkOptions::delete( self::OPTION_ACCOUNT_EMAIL );
			return;
		}

		if ( self::account_email() !== $email ) {
			NetworkOptions::update( self::OPTION_ACCOUNT_EMAIL, $email, false );
		}
	}

	/**
	 * Take the email from a heartbeat response. Absent means the panel could not
	 * read it, so the stored one stays.
	 *
	 * @param array<string, mixed> $response Unwrapped heartbeat response resource.
	 */
	public static function ingest_account_email( array $response ): void {
		$email = $response['account_email'] ?? null;
		if ( is_string( $email ) && '' !== sanitize_email( $email ) ) {
			self::store_account_email( $email );
		}
	}

	/**
	 * Reconcile the suspicious/domain_conflict flags to a heartbeat response body.
	 *
	 * A successful heartbeat response is the authoritative current snapshot:
	 * missing or falsy fields clear previously stored flags. The nested `license`
	 * object on the same response is a separate concern
	 * ({@see LicenseSnapshot::ingest()}), ingested by the heartbeat path alongside
	 * this call, not from here.
	 *
	 * @param array<string, mixed> $response Unwrapped heartbeat response resource.
	 */
	public static function ingest_flags( array $response ): void {
		self::set_flag( self::OPTION_SUSPICIOUS, ! empty( $response['suspicious'] ) );
		self::set_flag( self::OPTION_DOMAIN_CONFLICT, ! empty( $response['domain_conflict'] ) );
	}

	/**
	 * Clear all flags, both timestamps, the account email and the minimum version.
	 * Called on explicit disconnect/revoke.
	 */
	public static function clear(): void {
		// purge(): this one is the explicit disconnect, so it must outlive the next
		// version bump's copy-up. reset_flags() and set_flag() below stay on delete() —
		// the heartbeat rewrites those every hour anyway.
		NetworkOptions::purge( self::OPTION_DOMAIN_CONFLICT );
		NetworkOptions::purge( self::OPTION_SUSPICIOUS );
		NetworkOptions::purge( self::OPTION_LAST_SYNC );
		NetworkOptions::purge( self::OPTION_CONNECTED_AT );
		NetworkOptions::purge( self::OPTION_ACCOUNT_EMAIL );
		NetworkOptions::delete( self::OPTION_MIN_VERSION );
	}

	/**
	 * Reset advisory flags on a fresh connect. last_sync belongs to heartbeat.
	 */
	public static function reset_flags(): void {
		NetworkOptions::delete( self::OPTION_DOMAIN_CONFLICT );
		NetworkOptions::delete( self::OPTION_SUSPICIOUS );
	}

	private static function timestamp( string $option ): int {
		return (int) NetworkOptions::get( $option, 0 );
	}

	/**
	 * Both flags this drives are network-scoped. Autoloaded — the admin notice
	 * layer reads them on every page load.
	 */
	private static function set_flag( string $option, bool $on ): void {
		$current = '' !== (string) NetworkOptions::get( $option, '' );
		if ( $on === $current ) {
			return;
		}

		if ( $on ) {
			NetworkOptions::update( $option, '1', true );
			return;
		}

		NetworkOptions::delete( $option );
	}
}
