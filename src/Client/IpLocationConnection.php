<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The panel's IP location lookup (`POST /plugin/v1/wordpress/ip-location`): the city, the
 * region and the coordinates of up to {@see self::MAX_IPS} addresses in one request.
 *
 * Only {@see \Durabl\Plugin\Service\IpLocationService} calls it, while an email is being
 * prepared and the country detection consent is granted; it holds the consent, the cache and
 * the back-off. An address the panel has no answer for is simply missing from `items`.
 */
class IpLocationConnection extends AbstractConnection {

	/** The addresses one request may carry; the panel refuses a longer list. */
	public const MAX_IPS = 20;

	/** Short: the lookup runs in a background send that must not stall for a city name. */
	public const TIMEOUT_SECONDS = 4;

	/**
	 * Look the addresses up. ApiException propagates, and a 2xx that is not the expected shape
	 * is thrown with status 0.
	 *
	 * @param string[] $ips At most {@see self::MAX_IPS} addresses.
	 * @return array<int, array<string, mixed>> The answered items, `{ip, country, region, city, latitude_e4, longitude_e4}`.
	 */
	public function locate( array $ips ): array {
		$response = $this->client->request( 'POST', '/wordpress/ip-location', array( 'ips' => array_values( $ips ) ), array(), true, self::TIMEOUT_SECONDS );
		$resource = $this->resource( $response );

		if ( ! array_key_exists( 'items', $resource ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API returned an unexpected IP location shape.' );
		}
		// The panel's empty answer is a nil Go slice.
		if ( null === $resource['items'] ) {
			return array();
		}
		if ( ! is_array( $resource['items'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ApiException( 'Trafficmind API returned an unexpected IP location shape.' );
		}

		return array_values( array_filter( $resource['items'], 'is_array' ) );
	}
}
