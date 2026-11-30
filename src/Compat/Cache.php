<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Object cache functions newer than WordPress 4.7.
 *
 * Each method calls core's function where it exists and otherwise runs the body
 * wp-includes/cache-compat.php has in WordPress 6.8 — what core itself runs under
 * an object cache drop-in that does not define the function.
 */
final class Cache {

	/**
	 * WordPress 5.5's wp_cache_get_multiple().
	 *
	 * @param array<int|string> $keys  Cache keys.
	 * @param string            $group Cache group.
	 * @param bool              $force Whether to bypass the local cache.
	 * @return array<int|string, mixed> Values keyed by key; false for a miss.
	 */
	public static function get_multiple( $keys, $group = '', $force = false ) {
		if ( function_exists( 'wp_cache_get_multiple' ) ) {
			return wp_cache_get_multiple( ...func_get_args() );
		}

		$values = array();

		foreach ( $keys as $key ) {
			$values[ $key ] = wp_cache_get( $key, $group, $force );
		}

		return $values;
	}

	/**
	 * WordPress 6.0's wp_cache_set_multiple().
	 *
	 * @param array<int|string, mixed> $data   Values keyed by cache key.
	 * @param string                   $group  Cache group.
	 * @param int                      $expire Seconds until expiry; 0 for none.
	 * @return bool[] Result per key.
	 */
	public static function set_multiple( array $data, $group = '', $expire = 0 ) {
		if ( function_exists( 'wp_cache_set_multiple' ) ) {
			return wp_cache_set_multiple( ...func_get_args() );
		}

		$values = array();

		foreach ( $data as $key => $value ) {
			$values[ $key ] = wp_cache_set( $key, $value, $group, $expire );
		}

		return $values;
	}

	/**
	 * WordPress 6.1's wp_cache_supports(): an object cache that does not declare a
	 * feature does not have it.
	 *
	 * @param string $feature Feature name (`flush_group`, `get_multiple`, …).
	 * @return bool
	 */
	public static function supports( $feature ) {
		if ( function_exists( 'wp_cache_supports' ) ) {
			return wp_cache_supports( $feature );
		}

		return false;
	}

	/**
	 * WordPress 6.1's wp_cache_flush_group().
	 *
	 * As in core, ask supports( 'flush_group' ) first: without the feature this
	 * reports a _doing_it_wrong() notice and flushes nothing.
	 *
	 * @param string $group Cache group to flush.
	 * @return bool Whether the group was flushed.
	 */
	public static function flush_group( $group ) {
		global $wp_object_cache;

		if ( function_exists( 'wp_cache_flush_group' ) ) {
			return wp_cache_flush_group( $group );
		}

		if ( ! self::supports( 'flush_group' ) ) {
			// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- _doing_it_wrong() message exactly as core passes it.
			_doing_it_wrong(
				'wp_cache_flush_group',
				__( 'Your object cache implementation does not support flushing individual groups.', 'durabl' ),
				'6.1.0'
			);
			// phpcs:enable

			return false;
		}

		return $wp_object_cache->flush_group( $group );
	}
}
