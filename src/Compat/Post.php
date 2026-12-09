<?php

namespace Durabl\Plugin\Compat;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * Post visibility checks, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call with the caller's arguments forwarded as given.
 */
final class Post {

	/**
	 * Core's is_post_status_viewable() (5.7).
	 *
	 * @param string|\stdClass $post_status Post status name or object.
	 * @return bool
	 */
	public static function is_status_viewable( $post_status ) {
		return is_post_status_viewable( $post_status );
	}

	/**
	 * Core's is_post_publicly_viewable() (5.7).
	 *
	 * @param int|\WP_Post|null $post Post ID or object. Defaults to the global post.
	 * @return bool
	 */
	public static function is_publicly_viewable( $post = null ) {
		return is_post_publicly_viewable( ...func_get_args() );
	}
}
