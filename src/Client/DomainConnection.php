<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Zone/domain lifecycle calls (namespace /plugin/v1): registering and verifying a
 * domain and reading the authoritative zone state. `get_zone()` is the shared
 * zone-resource read other domain callers (SSL, AI) depend on. The domain's
 * enabled/disabled status is
 * panel-governed (subscription-driven) — the plugin never toggles it, so there
 * is deliberately no disable/enable call here.
 */
class DomainConnection extends AbstractConnection {

	/**
	 * Connect the site's domain to the platform via `POST /connect-domain`:
	 * registers (or idempotently binds) the domain and links it to this
	 * installation upstream. No DNS method is sent — the panel defaults to
	 * quick-scan. ApiException propagates so the service decides what to surface.
	 *
	 * `$network_hosts` are the network's other hosts, sent so that scan covers
	 * them too: its wordlist knows `www` and `mail`, but nothing knows a network's
	 * own names, and a name it fails to import is a site that stops resolving the
	 * moment the nameservers are delegated. Empty on single-site, and omitted
	 * rather than sent empty — the field is optional upstream.
	 *
	 * @param string[] $network_hosts
	 * @return array<string, mixed> The zone resource, plus `zone_created`: whether this
	 *                              connect created the zone (the panel answered 201).
	 */
	public function connect_domain( string $domain, array $network_hosts = array() ): array {
		$body = array( 'name' => $domain );

		if ( ! empty( $network_hosts ) ) {
			$body['network_hosts'] = array_values( $network_hosts );
		}

		$response = $this->client->request_with_status( 'POST', '/connect-domain', $body );

		// The status is the one signal of a created zone: the panel answers 201 on its
		// create path and 200 when it binds a zone that already existed, with the same
		// body either way (`records` is sent only when a created zone also has network
		// hosts to report, and is omitted when empty, so it cannot tell the two apart).
		return array( 'zone_created' => 201 === $response['status'] ) + $this->resource( $this->payload( $response['data'] ) );
	}

	/**
	 * Unlink this installation's connected domain upstream via
	 * `POST /disconnect-domain`. The antagonist of {@see self::connect_domain()}:
	 * the panel clears the installation's connected-domain link but never deletes
	 * the domain or its zone — the association is resolved from the request's
	 * installation token, so no body is sent. Idempotent. ApiException propagates
	 * so the (best-effort) caller decides whether to swallow it.
	 */
	public function disconnect_domain(): void {
		$this->client->post( '/disconnect-domain', array() );
	}

	/**
	 * Ask the platform (`POST /verify-domain`) to verify `$domain` routes
	 * here: it fetches `$verify_path` on `$domain` (host-pinned, SSRF-guarded)
	 * and checks the token matches. A non-verifying result is normal
	 * (`{ verified: false, reason }`); ApiException propagates on transport errors.
	 *
	 * @return array{verified?: bool, reason?: string}
	 */
	public function verify_domain( string $domain, string $verify_path, string $token ): array {
		$response = $this->client->post(
			'/verify-domain',
			array(
				'name'        => $domain,
				'verify_path' => $verify_path,
				'token'       => $token,
			)
		);

		return $this->resource( $this->payload( $response ) );
	}

	/**
	 * Authoritative zone state from the platform — `domain_name`,
	 * `dns_method`, `markdown_enabled` and any other fields the panel
	 * exposes for the bound zone.
	 *
	 * Fires `GET /plugin/v1/zone/{zone_id}` and unwraps `payload.resource`.
	 * Returns the resource verbatim; callers project the fields they need.
	 * ApiException propagates.
	 *
	 * @param int|null $timeout Seconds; a caller on an interactive page passes a short one.
	 * @return array<string, mixed>
	 */
	public function get_zone( string $zone_id, ?int $timeout = null ): array {
		if ( null === $timeout ) {
			return $this->zone_get( $this->zone_path( $zone_id ) );
		}

		$response = $this->client->request( 'GET', $this->zone_path( $zone_id ), null, array(), true, $timeout );
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}
}
