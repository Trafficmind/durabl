<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\AccessGate;

defined( 'ABSPATH' ) || exit;

/**
 * The round trip from probes in visitor countries to this blog's own server and
 * to the edge, `GET /plugin/v1/wordpress/site-latency`.
 *
 * The measurement needs no account, so **the credential is chosen per call**
 * ({@see self::transport()}), like the performance benchmark's:
 *
 * | Installation state | Credential sent                                                              |
 * |--------------------|------------------------------------------------------------------------------|
 * | connected          | the installation token (the injected account client)                         |
 * | not connected      | the restricted key ({@see RestrictedKeyApiClient}, consumer `site_latency`)  |
 *
 * An installation measures the hosts it reports as its own. A key proves no host,
 * so the panel measures only a host the key holds a valid Performance host
 * verification for ({@see \Durabl\Plugin\Service\PerformanceHostVerification}); the
 * caller verifies first ({@see \Durabl\Plugin\Service\SiteLatencyService}). A key's 401
 * goes to the key's own state, never to the account's reconnect flag.
 */
class SiteLatencyConnection extends AbstractConnection {

	/**
	 * Read the round trip from a probe in each country to `$host` and to the
	 * nearest edge.
	 *
	 * Fires `GET /plugin/v1/wordpress/site-latency?host=…&countries=CA,DE` and
	 * returns `{provider, host, pending, countries}`. The panel refuses a host the
	 * installation does not report as its own, and for a restricted key a host the
	 * key holds no valid host verification of (409 `host_not_verified`). A value it has not measured yet is
	 * `pending` and measured in the background; the caller asks again. For a host
	 * behind the edge the panel pings the origin address from the zone's records.
	 *
	 * With `$refresh` the panel measures the host again past its cache, at most
	 * once per ten minutes; the fresh values read as `pending` until they land.
	 *
	 * @param string[] $countries ISO 3166-1 alpha-2 codes.
	 * @return array<string, mixed>
	 */
	public function site_latency( string $host, array $countries, bool $refresh = false ): array {
		$query = array(
			'host'      => $host,
			'countries' => implode( ',', $countries ),
		);
		if ( $refresh ) {
			$query['refresh'] = 'true';
		}

		$response = $this->transport()->get( '/wordpress/site-latency', $query );

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * The client one call goes through, chosen when the call is made: the injected
	 * account client while the installation is connected, otherwise a restricted
	 * key client built for this call ({@see RestrictedKeyApiClient}).
	 */
	protected function transport(): ApiClient {
		return AccessGate::connected() ? $this->client : new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_SITE_LATENCY );
	}
}
