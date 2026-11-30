<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

/**
 * Post visibility checks newer than WordPress 4.7.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it.
 */
final class Post {

	/**
	 * WordPress 5.7's is_post_status_viewable(), as in 6.8.
	 *
	 * @param string|\stdClass $post_status Post status name or object.
	 * @return bool
	 */
	public static function is_status_viewable( $post_status ) {
		if ( function_exists( 'is_post_status_viewable' ) ) {
			return is_post_status_viewable( $post_status );
		}

		if ( is_scalar( $post_status ) ) {
			$post_status = get_post_status_object( $post_status );

			if ( null === $post_status ) {
				return false;
			}
		}

		if (
			! is_object( $post_status ) ||
			$post_status->internal ||
			$post_status->protected
		) {
			return false;
		}

		$is_viewable = $post_status->publicly_queryable || ( $post_status->_builtin && $post_status->public );

		/** This filter is documented in wp-includes/post.php (WordPress 5.9+). */
		return true === apply_filters( 'is_post_status_viewable', $is_viewable, $post_status ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own hook.
	}

	/**
	 * WordPress 5.7's is_post_publicly_viewable(), as in 6.8.
	 *
	 * Changed: the post is checked to be a WP_Post rather than truthy, and a type or
	 * status that does not resolve answers false before the two viewable checks. Both
	 * of those answer false for `false` without running their filters, so the result
	 * is the same.
	 *
	 * @param int|\WP_Post|null $post Post ID or object. Defaults to the global post.
	 * @return bool
	 */
	public static function is_publicly_viewable( $post = null ) {
		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return is_post_publicly_viewable( ...func_get_args() );
		}

		$post = get_post( $post );

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		$post_type   = get_post_type( $post );
		$post_status = get_post_status( $post );
		if ( false === $post_type || false === $post_status ) {
			return false;
		}

		return is_post_type_viewable( $post_type ) && self::is_status_viewable( $post_status );
	}
}
