<?php

namespace Durabl\Plugin\VisitorLockout;

defined( 'ABSPATH' ) || exit;

/**
 * Empties the page caches a WordPress site commonly runs, when the lockout is
 * switched on. A page cache answers from a stored copy before WordPress (and so
 * the lockout) runs, so without this a cached page kept reaching visitors for as
 * long as the copy lived.
 *
 * Best-effort and blind: each cache plugin is asked through its own public function
 * or action, only when it is there, and a failure stops nothing. Another cache can
 * listen to {@see self::PURGE_HOOK}.
 */
final class PageCachePurger {

	/** Fired after the known caches were asked, for any other page cache to empty itself. */
	public const PURGE_HOOK = 'durabl_visitor_lockout_purge_page_cache';

	/** Functions taking no argument, by the plugin that defines them. */
	private const FUNCTIONS = array(
		'wp_cache_clear_cache',         // WP Super Cache.
		'w3tc_flush_all',               // W3 Total Cache.
		'rocket_clean_domain',          // WP Rocket.
		'wpfc_clear_all_cache',         // WP Fastest Cache.
		'sg_cachepress_purge_cache',    // SiteGround Speed Optimizer.
		'wpo_cache_flush',              // WP-Optimize.
	);

	/** Actions a cache plugin empties itself on. */
	private const ACTIONS = array(
		'litespeed_purge_all',                 // LiteSpeed Cache.
		'cache_enabler_clear_complete_cache',  // Cache Enabler.
		'breeze_clear_all_cache',              // Breeze.
		'wphb_clear_page_cache',               // Hummingbird.
		'rt_nginx_helper_purge_all',           // Nginx Helper.
	);

	public static function purge(): void {
		foreach ( self::FUNCTIONS as $function ) {
			if ( function_exists( $function ) ) {
				try {
					$function();
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- one cache failing must not stop the others.
				}
			}
		}
		foreach ( self::ACTIONS as $action ) {
			if ( has_action( $action ) ) {
				try {
					do_action( $action ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- another plugin's hook.
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- as above.
				}
			}
		}
		do_action( self::PURGE_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}
}
