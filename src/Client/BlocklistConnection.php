<?php

namespace Durabl\Plugin\Client;

use Durabl\Plugin\Access\AccessGate;

defined( 'ABSPATH' ) || exit;

/**
 * WAF blocklist calls (namespace /plugin/v1): the authoritative second-stage IP and
 * domain blacklist checks (definitive verdict for a local prefix-snapshot
 * candidate hit) plus the raw IP/domain snapshot downloads the installers keep
 * in sync locally.
 */
class BlocklistConnection extends AbstractConnection {

	/**
	 * Seconds a visitor request may wait for the IP verdict before failing open. The
	 * check runs inside the visitor's request, so the shared client ceiling
	 * ({@see ApiClient::TIMEOUT_SECONDS}) would let a slow panel hold a PHP worker
	 * for half a minute.
	 */
	public const CHECK_IP_TIMEOUT_SECONDS = 2;

	/**
	 * Seconds a cron tick waits for an IP blacklist snapshot. The panel charges
	 * every download against the installation's quota and keeps the charge once
	 * its own upstream fetch (bounded at two minutes) succeeds, whether or not we
	 * are still listening, so this outlasts that fetch plus the transfer: a cut-off
	 * download is a quota unit spent on nothing, and without the
	 * `threat_intel_daily` capability the window it comes out of is 30 days long.
	 */
	public const SNAPSHOT_TIMEOUT_SECONDS = 180;

	/**
	 * The client the IP blacklist calls go through — the one place that picks the
	 * credential for them. A connected installation keeps its installation token,
	 * so the panel applies its account's policy; one without an account presents
	 * the installation's restricted key ({@see RestrictedKeyApiClient}). Every
	 * other call in the plugin keeps the account client, so the restricted key
	 * never reaches another route.
	 */
	public static function ip_blacklist_client(): ApiClient {
		return AccessGate::connected() ? new ApiClient() : new RestrictedKeyApiClient( RestrictedKeyApiClient::CONSUMER_IP_BLACKLIST );
	}

	/**
	 * Authoritative blacklist check. Used by IpBlacklistFirewall as the
	 * second-stage lookup when the local binary snapshot reports a
	 * candidate hit (the binary is a coarse prefix filter — definitive
	 * decision lives on the platform side).
	 *
	 * Fires `POST /plugin/v1/check-ip-blacklist` with `{ "ips": [...] }`. The
	 * current caller passes a single IP per request but the endpoint is
	 * shaped for batch lookups so we can pool calls later. Goes through
	 * request() rather than post() for the per-call timeout
	 * ({@see self::CHECK_IP_TIMEOUT_SECONDS}).
	 *
	 * @param string[] $ips
	 * @return array<string, mixed>
	 */
	public function check_ip_blacklist( array $ips ): array {
		$response = $this->client->request( 'POST', '/check-ip-blacklist', array( 'ips' => array_values( $ips ) ), array(), true, self::CHECK_IP_TIMEOUT_SECONDS );
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * The shared brute-force category of one IP: the same route as
	 * {@see self::check_ip_blacklist()}, asked for `shared_bruteforce_only`, with the
	 * same per-call timeout. That mode answers the category alone and is charged to
	 * the panel's shared brute-force budget, never the IP blacklist's, so a sign-in
	 * attack cannot use up this site's blacklist checks. The panel answers it only
	 * to an account installation, so the caller passes the account client.
	 *
	 * @return array<string, mixed>
	 */
	public function check_shared_bruteforce( string $ip ): array {
		$response = $this->client->request(
			'POST',
			'/check-ip-blacklist',
			array(
				'ips'                    => array( $ip ),
				'shared_bruteforce_only' => true,
			),
			array(),
			true,
			self::CHECK_IP_TIMEOUT_SECONDS
		);
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	/**
	 * Authoritative domain-blacklist check. Used by DomainBlocklistConfirmCheck
	 * as the second-stage lookup when the local prefix-hash snapshot reports a
	 * candidate hit (the snapshot is a coarse prefix filter — prefix collisions
	 * are possible, so the definitive verdict lives on the platform side,
	 * exactly as check_ip_blacklist() does for IPs).
	 *
	 * Fires `POST /plugin/v1/check-domain-blacklist` with `{ "urls": [...] }`. Bare
	 * domains are accepted — the panel extracts and de-duplicates the host
	 * itself (max 50 entries per request). Returns the per-domain verdict list
	 * lifted from `payload.resource`: each entry is
	 * `{ domain, isBlacked, severity, categories:[{id,name,score,severity_label}] }`.
	 *
	 * @param string[] $urls
	 * @return array<int,array<string,mixed>>
	 */
	public function check_domain_blacklist( array $urls ): array {
		$response = $this->client->post( '/check-domain-blacklist', array( 'urls' => array_values( $urls ) ) );
		$resource = $response['payload']['resource'] ?? array();

		return is_array( $resource ) ? $resource : array();
	}

	public function download_snapshot_ip_v4( ?int $if_modified_since = null ): ?string {
		return $this->client->request_raw( 'GET', '/download-snapshot/v4', array(), true, self::conditional_headers( $if_modified_since ), self::SNAPSHOT_TIMEOUT_SECONDS, false );
	}

	public function download_snapshot_ip_v6( ?int $if_modified_since = null ): ?string {
		return $this->client->request_raw( 'GET', '/download-snapshot/v6', array(), true, self::conditional_headers( $if_modified_since ), self::SNAPSHOT_TIMEOUT_SECONDS, false );
	}

	/**
	 * Download the local domain-hash blocklist. The route is authenticated and
	 * returns a raw prefix-hash blob plus ETag/prefix-width metadata.
	 *
	 * @return array{body:?string, etag:string, prefix_bytes:int}
	 */
	public function download_domain_blocklist( ?string $etag = null ): array {
		$headers = array();
		if ( null !== $etag && '' !== $etag ) {
			$headers['If-None-Match'] = '"' . trim( $etag, '"' ) . '"';
		}

		$meta         = $this->client->request_raw_with_meta( 'GET', '/domain-blocklist/hashes.bin', array(), true, $headers );
		$resp_headers = $meta['headers'];

		// The request's ETag stands in only for a 304, which describes the snapshot
		// already held; a new body without one has none, or the installer would keep
		// an ETag that names other bytes.
		$response_etag = (string) ( $resp_headers['etag'] ?? ( null === $meta['body'] ? $etag : null ) ?? '' );
		$prefix_bytes  = (int) ( $resp_headers['x-hash-prefix-bytes'] ?? 0 );

		return array(
			'body'         => $meta['body'],
			'etag'         => $response_etag,
			'prefix_bytes' => $prefix_bytes,
		);
	}

	/**
	 * Builds conditional headers.
	 *
	 * @return array<string, string>
	 */
	private static function conditional_headers( ?int $if_modified_since ): array {
		if ( null === $if_modified_since || $if_modified_since <= 0 ) {
			return array();
		}
		return array( 'If-Modified-Since' => gmdate( 'D, d M Y H:i:s', $if_modified_since ) . ' GMT' );
	}
}
