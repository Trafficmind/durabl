<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * Network functions, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call with the caller's arguments forwarded as given.
 */
final class Network {

	/**
	 * Core's get_main_site_id() (4.9).
	 *
	 * @param int|null $network_id The network whose main site to get; null for the current one.
	 * @return int The ID of the main site, or 0 for a network that does not exist.
	 */
	public static function main_site_id( $network_id = null ) {
		return get_main_site_id( ...func_get_args() );
	}
}
