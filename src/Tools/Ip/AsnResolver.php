<?php

namespace Durabl\Plugin\Tools\Ip;

use Durabl\Plugin\Installer\AsnDatabaseInstaller;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves an IP address to its ASN (autonomous system number) and owning
 * organization using the bundled DB-IP ASN Lite database, or the zero value
 * when the database is unavailable or the IP is not found.
 *
 * Wraps {@see AsnDatabaseInstaller::reader()} so callers (e.g.
 * {@see \Durabl\Plugin\Http\Request}) depend on this Tools leaf rather
 * than reaching into the installer infrastructure. Gated by the same
 * AGREEMENT_GEO_IP consent as {@see GeoIpResolver}: ASN, like country, is
 * derived from the visitor's IP.
 */
class AsnResolver {

	/**
	 * Resolves the ASN and owning organization for an IP address.
	 *
	 * @return array{asn:int, organization:string}
	 */
	public static function asn_for( string $ip ): array {
		$none = array(
			'asn'          => 0,
			'organization' => '',
		);

		if ( ! ConsentService::granted( ConsentService::AGREEMENT_GEO_IP ) ) {
			return $none;
		}

		if ( '' === $ip ) {
			return $none;
		}

		$reader = AsnDatabaseInstaller::reader();
		if ( null === $reader ) {
			return $none;
		}

		try {
			$data = $reader->get( $ip );
			return array(
				'asn'          => isset( $data['autonomous_system_number'] ) ? (int) $data['autonomous_system_number'] : 0,
				'organization' => isset( $data['autonomous_system_organization'] ) ? (string) $data['autonomous_system_organization'] : '',
			);
		} catch ( \Exception $e ) {
			return $none;
		}
	}
}
