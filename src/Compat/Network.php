<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Network functions newer than WordPress 4.7.
 */
final class Network {

	/**
	 * WordPress 4.9's get_main_site_id(), as in 6.8.
	 *
	 * Changed: before 4.9 `WP_Network::$site_id` is filled in for the current network
	 * alone (ms-load.php), and reads 0 for any other. In that case the main site is
	 * looked up the way 4.9's `WP_Network::get_main_site_id()` does it: the blog on the
	 * network's own domain and path.
	 *
	 * @param int|null $network_id The network whose main site to get; null for the current one.
	 * @return int The ID of the main site, or 0 for a network that does not exist.
	 */
	public static function main_site_id( $network_id = null ) {
		if ( function_exists( 'get_main_site_id' ) ) {
			return get_main_site_id( ...func_get_args() );
		}

		if ( ! is_multisite() ) {
			return get_current_blog_id();
		}

		$network = get_network( $network_id );
		if ( null === $network ) {
			return 0;
		}

		if ( 0 < (int) $network->site_id ) {
			return (int) $network->site_id;
		}

		$sites = get_sites(
			array(
				'fields'     => 'ids',
				'number'     => 1,
				'domain'     => $network->domain,
				'path'       => $network->path,
				'network_id' => $network->id,
			)
		);

		return empty( $sites ) ? 0 : (int) reset( $sites );
	}
}
