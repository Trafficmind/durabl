<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Conditional download of the platform's DB-IP ASN Lite MMDB (namespace
 * /plugin/v1), used for the ASN breakdown in the traffic reports. The route is
 * public (the file is CC-BY redistributable), so the request carries no
 * installation token and works before the site is connected.
 *
 * The validator is `Last-Modified`, as in {@see GeoIpConnection}: the platform
 * streams the file straight from disk and answers `If-Modified-Since` only — it
 * sends no ETag.
 */
class AsnConnection extends AbstractConnection {

	/**
	 * Download the ASN MMDB; a 304 surfaces as a null body.
	 *
	 * @param ?string $last_modified `Last-Modified` stored for the installed file,
	 *                               echoed back verbatim.
	 * @return array{body:?string, last_modified:string}
	 */
	public function download_asn_db( ?string $last_modified = null ): array {
		$headers = array();
		if ( null !== $last_modified && '' !== $last_modified ) {
			$headers['If-Modified-Since'] = $last_modified;
		}

		// Public endpoint — no installation token required (works while disconnected).
		$meta         = $this->client->request_raw_with_meta( 'GET', '/geoip/asn', array(), false, $headers );
		$resp_headers = $meta['headers'];

		// A 304 carries no validator of its own upstream, so the one we asked with
		// stays authoritative.
		$response_last_modified = (string) ( $resp_headers['last-modified'] ?? $last_modified ?? '' );

		return array(
			'body'          => $meta['body'],
			'last_modified' => $response_last_modified,
		);
	}
}
