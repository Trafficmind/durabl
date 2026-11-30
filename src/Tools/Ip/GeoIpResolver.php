<?php

namespace Durabl\Plugin\Tools\Ip;

use Durabl\Plugin\Installer\GeoIpDatabaseInstaller;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves an IP address to an ISO 3166-1 alpha-2 country code using the
 * bundled GeoIP database, or '' when the database is unavailable or the IP is
 * not found.
 *
 * Wraps {@see GeoIpDatabaseInstaller::reader()} so callers (e.g.
 * {@see \Durabl\Plugin\Http\Request}) depend on this Tools leaf rather
 * than reaching into the installer infrastructure.
 */
class GeoIpResolver {

	public static function country_for( string $ip ): string {
		if ( ! ConsentService::granted( ConsentService::AGREEMENT_GEO_IP ) ) {
			return '';
		}

		if ( '' === $ip ) {
			return '';
		}

		$reader = GeoIpDatabaseInstaller::reader();
		if ( null === $reader ) {
			return '';
		}

		try {
			$data = $reader->get( $ip );
			return isset( $data['country']['iso_code'] ) ? (string) $data['country']['iso_code'] : '';
		} catch ( \Exception $e ) {
			return '';
		}
	}
}
