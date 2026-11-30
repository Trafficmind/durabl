<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * ApexGuard VPN promo-code calls against the platform (namespace /plugin/v1).
 *
 * Installation-scoped and platform-neutral: no zone and no `/wordpress`
 * sub-prefix. Every call presents the installation's restricted key
 * ({@see RestrictedKeyApiClient}), connected or not: the code set belongs to the
 * key, and a 401 goes to the key's own state, never to the account's reconnect
 * flag. The injected account client is not used for the calls. Consumed by
 * {@see \Durabl\Plugin\Service\VpnPromoCodesService}, which owns the access
 * check and the payload normalisation.
 */
class VpnPromoCodesConnection extends AbstractConnection {

	/**
	 * Fires `GET /plugin/v1/vpn/promo-codes` and returns the unwrapped payload:
	 * `{ total, available, codes: [ { id, slot, label, status, revealed, code, redeem_url, redeemed_at } ] }`.
	 * ApiException propagates on transport / non-2xx failures.
	 *
	 * @return array<string, mixed>
	 */
	public function list(): array {
		return $this->resource( self::transport()->get( '/vpn/promo-codes' ) );
	}

	/**
	 * Fires `POST /plugin/v1/vpn/promo-codes/{id}/reveal`, which has the panel
	 * reveal the code at ApexGuard, and returns the unwrapped code object.
	 * `$id` is ApexGuard's code id from the list. ApiException propagates on
	 * transport / non-2xx failures.
	 *
	 * @return array<string, mixed>
	 */
	public function reveal( string $id ): array {
		return $this->resource( self::transport()->post( '/vpn/promo-codes/' . rawurlencode( $id ) . '/reveal' ) );
	}

	/**
	 * The client for one call, built per call: it takes the registration it sends
	 * under when it is built.
	 */
	private static function transport(): ApiClient {
		return new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_VPN );
	}
}
