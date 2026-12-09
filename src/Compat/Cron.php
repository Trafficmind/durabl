<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * WP-Cron functions, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call with the caller's arguments forwarded as given.
 */
final class Cron {

	/**
	 * Core's wp_doing_cron() (4.8).
	 *
	 * @return bool Whether the current request is a WordPress cron request.
	 */
	public static function doing_cron() {
		return wp_doing_cron();
	}

	/**
	 * Core's wp_unschedule_hook() (4.9).
	 *
	 * @param string $hook     Action hook whose events to unschedule.
	 * @param bool   $wp_error Whether to return a WP_Error on failure.
	 * @return int|false|\WP_Error The number of events unscheduled (0 when there were none),
	 *                             or false/WP_Error when a `pre_unschedule_hook` callback refused.
	 */
	public static function unschedule_hook( $hook, $wp_error = false ) {
		return $wp_error ? wp_unschedule_hook( $hook, true ) : wp_unschedule_hook( $hook );
	}

	/**
	 * Core's wp_get_scheduled_event() (5.1).
	 *
	 * @param string       $hook      Action hook of the event.
	 * @param list<mixed>  $args      The event's arguments.
	 * @param int|null     $timestamp The event's time; null for the next one.
	 * @return object|false The event, or false if there is none.
	 */
	public static function get_scheduled_event( $hook, $args = array(), $timestamp = null ) {
		return wp_get_scheduled_event( ...func_get_args() );
	}

	/**
	 * Core's wp_get_ready_cron_jobs() (5.1).
	 *
	 * @return array<int, array<string, mixed>> Due events, keyed by timestamp.
	 */
	public static function get_ready_cron_jobs() {
		return wp_get_ready_cron_jobs();
	}

	/**
	 * Core's _wp_cron() (5.7): spawns WP-Cron if an event is due. The plugin calls it
	 * directly from a request it is about to end (Waf\OriginLock).
	 *
	 * @return int|false Number of spawned events, or false if a spawn failed.
	 */
	public static function spawn_due_events() {
		return _wp_cron();
	}
}
