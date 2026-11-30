<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * SSL/TLS endpoints proxied per zone, under `/plugin/v1/zones/{zone_id}/ssl-tls/*`.
 * Drive the plugin's "SSL/TLS" page: encryption mode, HTTPS toggles, TLS
 * version and the served-over-SSL distribution.
 * ApiException propagates so the controller can map it to a WP_Error / HTTP
 * status.
 */
class SslConnection extends AbstractConnection {

	/**
	 * Change the zone's SSL/TLS encryption mode.
	 * Fires `PUT /zones/{zone_id}/ssl-tls/encryption-mode` with `{ mode }`
	 * ("" | "flexible" | "full" | "full_strict").
	 *
	 * @return array<string, mixed>
	 */
	public function update_ssl_encryption_mode( string $zone_id, string $mode ): array {
		$response = $this->client->put(
			'/zones/' . rawurlencode( $zone_id ) . '/ssl-tls/encryption-mode',
			array( 'mode' => $mode )
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Toggle "Always Use HTTPS" for the zone.
	 * Fires `PUT /zones/{zone_id}/ssl-tls/force-http` with `{ enabled }`.
	 *
	 * @return array<string, mixed>
	 */
	public function update_force_https( string $zone_id, bool $enabled ): array {
		$response = $this->client->put(
			'/zones/' . rawurlencode( $zone_id ) . '/ssl-tls/force-http',
			array( 'enabled' => $enabled )
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Set the minimum negotiated TLS version.
	 * Fires `PUT /zones/{zone_id}/ssl-tls/minimum-tls-version` with
	 * `{ version }` ("TLSv1.0".."TLSv1.3").
	 *
	 * @return array<string, mixed>
	 */
	public function update_minimum_tls_version( string $zone_id, string $version ): array {
		$response = $this->client->put(
			'/zones/' . rawurlencode( $zone_id ) . '/ssl-tls/minimum-tls-version',
			array( 'version' => $version )
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Toggle TLS 1.3 support for the zone.
	 * Fires `PUT /zones/{zone_id}/ssl-tls/tls-version-13` with `{ enabled }`.
	 *
	 * @return array<string, mixed>
	 */
	public function update_tls_1_3( string $zone_id, bool $enabled ): array {
		$response = $this->client->put(
			'/zones/' . rawurlencode( $zone_id ) . '/ssl-tls/tls-version-13',
			array( 'enabled' => $enabled )
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Toggle automatic HTTPS rewrites (mixed-content fix) for the zone.
	 * Fires `PUT /zones/{zone_id}/ssl-tls/automatic-https-rewrites` with
	 * `{ enabled }`.
	 *
	 * @return array<string, mixed>
	 */
	public function update_automatic_https_rewrites( string $zone_id, bool $enabled ): array {
		$response = $this->client->put(
			'/zones/' . rawurlencode( $zone_id ) . '/ssl-tls/automatic-https-rewrites',
			array( 'enabled' => $enabled )
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * TLS-version distribution of traffic served by the Trafficmind edge for the
	 * zone over `$period` (e.g. "24h"). Fires
	 * `GET /zones/{zone_id}/ssl-tls/served-over-ssl?period=...` and unwraps the
	 * `payload.resource` list: `[{ name, value, total_requests }]`.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_served_over_ssl( string $zone_id, string $period ): array {
		$response = $this->client->get(
			'/zones/' . rawurlencode( $zone_id ) . '/ssl-tls/served-over-ssl',
			array( 'period' => $period )
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}
}
