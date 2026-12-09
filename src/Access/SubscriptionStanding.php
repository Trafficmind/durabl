<?php

namespace Durabl\Plugin\Access;

defined( 'ABSPATH' ) || exit;

/**
 * What the connected account says about the subscription this site uses, beyond
 * its lifecycle: whether its end is scheduled (`cancel_at_period_end`) and whether
 * it is the account's own or came with another account's licence key (a
 * partner's, `source: key`). Two facts the licence object the heartbeat ingests
 * does not carry, so {@see SubscriptionState} cannot hold them.
 *
 * **Written only from the account view** ({@see LicenseSnapshot::ingest_account_view()}:
 * `GET /license/subscriptions`, this site's `is_current_site` entry), keyed to that
 * entry's `subscription_uuid`. The heartbeat never writes it; it drops it when the
 * licence it ingests names another subscription ({@see self::forget_unless()}), so a
 * switch made elsewhere cannot leave the standing of the previous plan behind. Until
 * the account view has been read once nothing is known, and every reader treats
 * unknown as "the account's own, renewing" — the state the offers and the Plugins
 * warning were written for.
 *
 * **A scheduled end is trusted for a day after the read** (`read_at`): the heartbeat's
 * licence does not carry `cancel_at_period_end`, so a subscription resumed in the
 * Trafficmind account rather than in Durabl would otherwise keep the Plugins warning
 * hidden while it renews, until Settings → General is opened again. Past that, the
 * end is unknown and the warning comes back. Whose subscription it is does not age:
 * that changes only with another subscription, which the heartbeat drops.
 *
 * Read by the Plugins-screen row ({@see \Durabl\Plugin\Admin\SubscriptionDeletionNotice})
 * and handed to the admin as `held_by_another_account` in the licence state — only
 * while the subscription is live —
 * ({@see \Durabl\Plugin\Service\LicenseService::state()}), so no screen needs the
 * account-wide request to know it. Nothing gates on it.
 *
 * **Network-scoped and born there** ({@see NetworkOptions}): billing is per
 * installation. Outside `NetworkOptionsMigrator::keys()` and the prime — read on the
 * Plugins screen and on an admin page build, never on the request path. Swept by the
 * uninstaller's prefix delete, and evicted from a persistent object cache by name
 * with the other born-network keys.
 */
class SubscriptionStanding {

	/** `{subscription_uuid: string, cancel_at_period_end: bool, owned: bool|null, read_at: int}`. */
	public const OPTION = DURABL_PREFIX . 'subscription_standing';

	/** How long a scheduled end read from the account view is believed, in seconds. */
	private const SCHEDULED_END_TRUSTED_FOR = 86400;

	/** The panel's canonical dashed id, as `LicenseService::UUID_PATTERN` reads it. */
	private const UUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/';

	/**
	 * Per-request memo of the normalised standing.
	 *
	 * @var array{subscription_uuid:string,cancel_at_period_end:bool,owned:bool|null,read_at:int}|null
	 */
	private static $cached;

	/** @var bool */
	private static $cache_loaded = false;

	/**
	 * The stored standing, or null when nothing is known.
	 *
	 * @return array{subscription_uuid:string,cancel_at_period_end:bool,owned:bool|null,read_at:int}|null
	 */
	public static function standing(): ?array {
		if ( ! self::$cache_loaded ) {
			$stored = NetworkOptions::get( self::OPTION, null );

			self::$cached       = is_array( $stored ) ? self::normalize( $stored ) : null;
			self::$cache_loaded = true;
		}

		return self::$cached;
	}

	/**
	 * Whether the subscription is known to end at its period end (Cancel was chosen),
	 * as the account view said within the last day.
	 */
	public static function cancel_scheduled(): bool {
		$standing = self::standing();

		return null !== $standing
			&& true === $standing['cancel_at_period_end']
			&& time() - $standing['read_at'] < self::SCHEDULED_END_TRUSTED_FOR;
	}

	/**
	 * Whether the subscription is known to belong to another account (a partner's key)
	 * and is still live ({@see SubscriptionState}). A lapsed key binding keeps its
	 * standing — the account view still lists it and the heartbeat names the same
	 * subscription — but nobody holds the plan any more, so the site may buy its own.
	 */
	public static function held_by_another_account(): bool {
		$standing     = self::standing();
		$subscription = SubscriptionState::subscription();

		return null !== $standing
			&& false === $standing['owned']
			&& null !== $subscription
			&& true === $subscription['is_live'];
	}

	/**
	 * Store this site's entry of the account view. An entry without a usable
	 * `subscription_uuid` says nothing that can be kept apart from another plan's,
	 * so it clears the store.
	 *
	 * @param array<string, mixed> $activation The `is_current_site` entry of `active_licenses`.
	 */
	public static function ingest( array $activation ): void {
		$standing = self::normalize( $activation );

		if ( null === $standing ) {
			self::clear();
			return;
		}

		$standing['read_at'] = time();

		NetworkOptions::update( self::OPTION, $standing, false );
		self::$cached       = $standing;
		self::$cache_loaded = true;
	}

	/**
	 * Drop the standing when the licence the heartbeat ingested names another
	 * subscription: it described the plan this site used before. A licence that
	 * names none keeps it — it cannot contradict it.
	 *
	 * @param mixed $subscription_uuid The licence object's `subscription_uuid`.
	 */
	public static function forget_unless( $subscription_uuid ): void {
		$standing = self::standing();

		if (
			null === $standing
			|| ! is_string( $subscription_uuid )
			|| 1 !== preg_match( self::UUID_PATTERN, $subscription_uuid )
		) {
			return;
		}

		if ( 0 !== strcasecmp( $standing['subscription_uuid'], $subscription_uuid ) ) {
			self::clear();
		}
	}

	/** Drop it because the panel says this site holds no seat (an ongoing sync). */
	public static function clear(): void {
		NetworkOptions::delete( self::OPTION );
		self::forget_cache();
	}

	/** Drop it because the user released the seat or disconnected ({@see LicenseSnapshot::purge()}). */
	public static function purge(): void {
		NetworkOptions::purge( self::OPTION );
		self::forget_cache();
	}

	/** Test seam: clears the per-request memo. */
	public static function reset_cache(): void {
		self::$cached       = null;
		self::$cache_loaded = false;
	}

	private static function forget_cache(): void {
		self::$cached       = null;
		self::$cache_loaded = true;
	}

	/**
	 * Validate on write and on read. `owned` is the account view's `source`
	 * (`subscription` for the account's own, `key` for another account's); any
	 * other value is unknown (`null`), which no reader takes for "another account's".
	 * `read_at` is 0 on an entry not yet stored, and on an option written before it
	 * existed: its scheduled end is then not believed.
	 *
	 * @param array<string, mixed> $value An account-view entry or the stored option.
	 * @return array{subscription_uuid:string,cancel_at_period_end:bool,owned:bool|null,read_at:int}|null
	 */
	private static function normalize( array $value ): ?array {
		$uuid = $value['subscription_uuid'] ?? null;

		if ( ! is_string( $uuid ) || 1 !== preg_match( self::UUID_PATTERN, $uuid ) ) {
			return null;
		}

		$owned = $value['owned'] ?? null;
		if ( array_key_exists( 'source', $value ) ) {
			$owned = self::owned_from_source( $value['source'] );
		}

		return array(
			'subscription_uuid'    => strtolower( $uuid ),
			'cancel_at_period_end' => true === ( $value['cancel_at_period_end'] ?? null ),
			'owned'                => is_bool( $owned ) ? $owned : null,
			'read_at'              => is_int( $value['read_at'] ?? null ) ? max( 0, $value['read_at'] ) : 0,
		);
	}

	/**
	 * The account view's `source`: the account's own subscription, another account's
	 * key, or unknown.
	 *
	 * @param mixed $source Raw `source`.
	 */
	private static function owned_from_source( $source ): ?bool {
		if ( 'subscription' === $source ) {
			return true;
		}

		return 'key' === $source ? false : null;
	}
}
