<?php

namespace Durabl\Plugin\Access;

use Durabl\Plugin\Api\ApiError;

defined( 'ABSPATH' ) || exit;

/**
 * Local, container-less state of the installation credential: the stored
 * installation token and the reconnect flag that tracks whether the platform
 * has rejected it. It lives in Access/ so {@see AccessGate} composes tier 1
 * (`connected()`) from same-layer state instead of reaching down into the
 * transport ({@see \Durabl\Plugin\Client\ApiClient}) — the same shape as
 * {@see DomainState} and {@see FeaturesState}.
 *
 * Static so it works from bootstrap contexts (WafKernel, Admin localization,
 * firewalls). It owns the two option keys and every pure read/write of them; the
 * transport policy that maintains the flag — deciding when a response means the
 * token was rejected — stays in {@see \Durabl\Plugin\Client\ApiClient::inspect_connection_status()},
 * which calls {@see self::mark_reconnect_required()} / {@see self::clear_reconnect_required()}
 * here, and the credential lifecycle (mint on connect, drop on revoke) stays in
 * {@see \Durabl\Plugin\Service\TrafficmindService}, which writes through
 * {@see self::store()} / {@see self::clear()}.
 */
final class InstallationTokenState {

	/**
	 * Outbound auth credential. Stored option only, no env/constant override:
	 * the token is issued per-installation. Single source of truth for the key.
	 *
	 * **Network-scoped** ({@see NetworkOptions}): one installation is one credential,
	 * so a subsite must not be able to hold — or mint — a second one.
	 */
	public const OPTION_TOKEN = DURABL_PREFIX . 'installation_token';

	/**
	 * Set when the platform rejected the stored token and a reconnect is due.
	 * Network-scoped, like the token it is paired with.
	 */
	public const OPTION_RECONNECT_REQUIRED = DURABL_PREFIX . 'reconnect_required';

	/**
	 * A hash of the home URL of the installation the token was issued to, written with
	 * it. A copy of the site (a staging clone of the database) carries the token but not
	 * the address, which is how {@see self::issued_here()} tells the two apart.
	 *
	 * A hash and not the URL itself: the tools that clone a site rewrite every
	 * occurrence of the old address in the database to the new one, and a stored URL
	 * would be rewritten with them. Network-scoped, like the token it is paired with.
	 */
	public const OPTION_HOME_HASH = DURABL_PREFIX . 'installation_token_home';

	/**
	 * The raw stored installation token, or `''` when none. Read by the transport
	 * layer to build the `Authorization: Bearer` header; every "is this site
	 * connected" gate goes through {@see self::has_token()} / {@see AccessGate::connected()}.
	 */
	public static function token(): string {
		return (string) NetworkOptions::get( self::OPTION_TOKEN, '' );
	}

	/**
	 * Whether a usable installation token is stored — the single source of truth
	 * for "is this site connected". {@see AccessGate::connected()} delegates here.
	 */
	public static function has_token(): bool {
		return '' !== self::token();
	}

	/**
	 * Persist the installation token minted at connect time. The only writer of
	 * {@see self::OPTION_TOKEN}; called by
	 * {@see \Durabl\Plugin\Service\TrafficmindService::complete_connection()}.
	 */
	public static function store( string $token ): void {
		// Autoloaded: every request asks whether this install is connected
		// ({@see AccessGate::connected()}), so the read must not cost a query.
		NetworkOptions::update( self::OPTION_TOKEN, $token, true );
	}

	/**
	 * Record that the stored token was issued to this site's current address. Called
	 * right after {@see self::store()} by
	 * {@see \Durabl\Plugin\Service\TrafficmindService::complete_connection()}, and on
	 * an administrator's confirmation by
	 * {@see \Durabl\Plugin\Admin\ConnectionAddressHealthCheck::maybe_record_address()}.
	 *
	 * Not dropped on disconnect: it is read only while a token is stored, and the next
	 * connect overwrites it.
	 */
	public static function store_home_url(): void {
		// Not autoloaded: only the uninstall, the Site Health test, the five
		// ownership-guarded routes ({@see self::require_connection_owner()}) and the
		// connection status read it.
		NetworkOptions::update( self::OPTION_HOME_HASH, self::home_hash( self::current_home_url() ), false );
	}

	/**
	 * Drop the stored token on disconnect/revoke, back to the pre-connection
	 * state. Called by {@see \Durabl\Plugin\Service\TrafficmindService::forget_credentials()}.
	 */
	public static function clear(): void {
		// purge(), not delete(): a user-initiated disconnect must survive the next
		// version bump, which re-runs the network copy-up ({@see NetworkOptions::purge()}).
		NetworkOptions::purge( self::OPTION_TOKEN );
	}

	/**
	 * Whether this site is the installation the token was issued to. False on a copy
	 * of the site that runs under another address with the same database: there the
	 * token, the CDN storage and the domain link all belong to the original, so the
	 * uninstall must not release them ({@see \Durabl\Plugin\Lifecycle\Uninstaller}).
	 *
	 * The scheme is ignored, so a move to HTTPS is not a copy. A token stored before
	 * the address was recorded answers true, as it did before.
	 */
	public static function issued_here(): bool {
		$issued_to = NetworkOptions::get( self::OPTION_HOME_HASH, '' );

		return ! is_string( $issued_to ) || '' === $issued_to
			|| hash_equals( $issued_to, self::home_hash( self::current_home_url() ) );
	}

	/**
	 * Whether this site may be a copy of the installation the token was issued to: it
	 * runs under another address ({@see self::issued_here()}), or the panel flagged a
	 * domain conflict, which a copy raises, while no address is recorded to tell a copy
	 * apart ({@see self::address_recorded()}). The uninstall releases nothing upstream
	 * then: the token, the seat, the domain link and the CDN storage would all be the
	 * original's.
	 *
	 * Uninstall only. It lets a site with no recorded address through, so it must not
	 * guard an interactive action: those use {@see self::ownership_unproven()}, which
	 * the `may_be_copy` status flag reports too.
	 */
	public static function may_be_copy(): bool {
		return ! self::issued_here()
			|| ( InstallationState::domain_conflict() && ! self::address_recorded() );
	}

	/**
	 * Whether a connected installation cannot prove that its current address owns
	 * the stored connection — the one decision behind the protected operations
	 * ({@see self::require_connection_owner()}) and the `may_be_copy` status flag.
	 * An unknown or malformed address is not proof of ownership.
	 * The refusal applies on every supported WordPress version; explicit confirmation
	 * records the address of an original installation or a site that has moved.
	 */
	public static function ownership_unproven(): bool {
		return self::has_token() && ( ! self::address_recorded() || ! self::issued_here() );
	}

	/**
	 * Route condition protecting operations that release or replace shared resources.
	 * Authentication and network capability remain the route's separate conditions.
	 *
	 * @param string $code The operation's stable precondition error code.
	 * @return callable(): (true|\WP_Error)
	 */
	public static function require_connection_owner( string $code ): callable {
		return static function () use ( $code ) {
			return self::ownership_unproven()
				? ApiError::precondition(
					$code,
					__( 'This site may be a copy of the connected site. Deactivate Durabl on the copy, or confirm the connection address in Durabl Settings if the original site has moved.', 'durabl' )
				)
				: true;
		};
	}

	/**
	 * Whether a valid SHA-256 address hash is on record. Missing or malformed values
	 * require explicit confirmation before destructive connection actions are allowed.
	 */
	public static function address_recorded(): bool {
		$issued_to = NetworkOptions::get( self::OPTION_HOME_HASH, '' );

		return is_string( $issued_to ) && 1 === preg_match( '/\A[a-f0-9]{64}\z/', $issued_to );
	}

	/**
	 * The home URL the connect pushes to the panel: the network's on multisite, the
	 * same value as {@see \Durabl\Plugin\Service\InstallationMetadataService::gather()}.
	 */
	private static function current_home_url(): string {
		return is_multisite() ? network_home_url() : home_url();
	}

	/** The hash of this site's address, as {@see self::store_home_url()} records it. */
	public static function current_address_hash(): string {
		return self::home_hash( self::current_home_url() );
	}

	/** The address without its scheme, lowercased and without a trailing slash, hashed. */
	private static function home_hash( string $url ): string {
		return hash( 'sha256', rtrim( strtolower( (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', trim( $url ) ) ), '/' ) );
	}

	/**
	 * Whether the stored token was rejected by the platform and a reconnect is
	 * required. Reads only the persisted flag.
	 */
	public static function reconnect_required(): bool {
		return '' !== (string) NetworkOptions::get( self::OPTION_RECONNECT_REQUIRED, '' );
	}

	/**
	 * Raise the reconnect flag. Idempotent — only writes when not already set.
	 *
	 * While it is set, {@see FeaturesState} reads every entitlement as absent, so paid
	 * features stop without the stored set being touched: a 401 caused by a panel
	 * incident must not switch local state off ({@see FeaturesState::FEATURES_REVOKED_HOOK}),
	 * and the first accepted response restores access at once.
	 */
	public static function mark_reconnect_required(): void {
		if ( ! self::reconnect_required() ) {
			NetworkOptions::update( self::OPTION_RECONNECT_REQUIRED, '1', true );
		}
	}

	/**
	 * Clear the reconnect flag after a successful reconnect, disconnect, or
	 * authenticated self-healing response. Idempotent.
	 */
	public static function clear_reconnect_required(): void {
		if ( self::reconnect_required() ) {
			NetworkOptions::purge( self::OPTION_RECONNECT_REQUIRED );
		}
	}
}
