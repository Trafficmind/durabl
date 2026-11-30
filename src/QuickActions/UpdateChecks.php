<?php

namespace Durabl\Plugin\QuickActions;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a reinstall without core's own listeners on `upgrader_process_complete`.
 *
 * In wp-admin core hooks its version, plugin and theme checks and the language-pack
 * update there. A reinstall changes no version, so they would only send the site's
 * plugin and theme list to api.wordpress.org once per plugin and update translations
 * nobody asked for. Every other listener (the CDN's included) still runs.
 */
class UpdateChecks {

	private const HOOK = 'upgrader_process_complete';

	/**
	 * Callback, priority, accepted arguments — as `wp-admin/includes/admin-filters.php` adds
	 * them. `Class::method` has the same hook id as core's array form.
	 */
	private const LISTENERS = array(
		array( 'wp_version_check', 10, 0 ),
		array( 'wp_update_plugins', 10, 0 ),
		array( 'wp_update_themes', 10, 0 ),
		array( 'Language_Pack_Upgrader::async_upgrade', 20, 1 ),
	);

	/**
	 * Runs `$run` with the listeners off, and puts back the ones that were hooked.
	 *
	 * @template T
	 * @param callable(): T $run The reinstall.
	 * @return T What `$run` returns.
	 */
	public static function without( callable $run ) {
		$removed = array();
		foreach ( self::LISTENERS as $listener ) {
			if ( has_action( self::HOOK, $listener[0] ) === $listener[1] ) {
				remove_action( self::HOOK, $listener[0], $listener[1] );
				$removed[] = $listener;
			}
		}

		try {
			return $run();
		} finally {
			foreach ( $removed as $listener ) {
				add_action( self::HOOK, $listener[0], $listener[1], $listener[2] );
			}
		}
	}
}
