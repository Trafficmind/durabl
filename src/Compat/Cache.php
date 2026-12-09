<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * Object cache functions, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call. Under an object cache drop-in that does not define one
 * of them, core's own wp-includes/cache-compat.php does.
 */
final class Cache {

	/**
	 * Core's wp_cache_get_multiple() (5.5).
	 *
	 * @param array<int|string> $keys  Cache keys.
	 * @param string            $group Cache group.
	 * @param bool              $force Whether to bypass the local cache.
	 * @return array<int|string, mixed> Values keyed by key; false for a miss.
	 */
	public static function get_multiple( $keys, $group = '', $force = false ) {
		return wp_cache_get_multiple( ...func_get_args() );
	}

	/**
	 * Core's wp_cache_set_multiple() (6.0).
	 *
	 * @param array<int|string, mixed> $data   Values keyed by cache key.
	 * @param string                   $group  Cache group.
	 * @param int                      $expire Seconds until expiry; 0 for none.
	 * @return bool[] Result per key.
	 */
	public static function set_multiple( array $data, $group = '', $expire = 0 ) {
		return wp_cache_set_multiple( ...func_get_args() );
	}

	/**
	 * Core's wp_cache_supports() (6.1): an object cache that does not declare a feature
	 * does not have it.
	 *
	 * @param string $feature Feature name (`flush_group`, `get_multiple`, …).
	 * @return bool
	 */
	public static function supports( $feature ) {
		return wp_cache_supports( $feature );
	}

	/**
	 * Core's wp_cache_flush_group() (6.1). As in core, ask supports( 'flush_group' ) first.
	 *
	 * @param string $group Cache group to flush.
	 * @return bool Whether the group was flushed.
	 */
	public static function flush_group( $group ) {
		return wp_cache_flush_group( $group );
	}
}
