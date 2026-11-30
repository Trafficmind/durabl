<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The platform's crawler IP ranges (namespace /plugin/v1): the MMDB the edge
 * verifies crawlers against, and the crawler codes it holds ranges for, which a
 * MaxMind reader cannot list. Both routes are public — the ranges are the
 * vendors' own published lists — so neither request carries the installation
 * token, and both work before the site is connected.
 *
 * The database's validator is `Last-Modified`, as for `/geoip/country`: the
 * platform streams the file straight from disk and sends no ETag.
 */
class CrawlerIpsConnection extends AbstractConnection {

	/**
	 * Download the crawler IP MMDB; a 304 surfaces as a null body.
	 *
	 * @param ?string $last_modified `Last-Modified` stored for the installed file,
	 *                               echoed back verbatim.
	 * @return array{body:?string, last_modified:string}
	 */
	public function download_database( ?string $last_modified = null ): array {
		$headers = array();
		if ( null !== $last_modified && '' !== $last_modified ) {
			$headers['If-Modified-Since'] = $last_modified;
		}

		$meta = $this->client->request_raw_with_meta( 'GET', '/crawler-ips/database', array(), false, $headers );

		return array(
			'body'          => $meta['body'],
			'last_modified' => (string) ( $meta['headers']['last-modified'] ?? $last_modified ?? '' ),
		);
	}

	/**
	 * The crawler codes the served database holds ranges for, with that
	 * database's build epoch. Shapes are checked by the caller.
	 *
	 * @return array<string, mixed>
	 */
	public function get_verified_codes(): array {
		return $this->resource( $this->client->get( '/crawler-ips/codes', array(), false ) );
	}
}
