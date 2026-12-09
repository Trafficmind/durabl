<?php

namespace Durabl\Plugin\Compat;

use WP_Post;

defined( 'ABSPATH' ) || exit;

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The parameters state core's signature; the arguments are forwarded as the caller gave them.

/**
 * Block detection functions, called through the names the plugin has always used.
 *
 * Every function here is in core from before the supported minimum (WordPress 6.2), so
 * each method is a direct call with the caller's arguments forwarded as given.
 */
final class Blocks {

	/**
	 * Core's has_blocks() (5.0).
	 *
	 * @param int|string|WP_Post|null $post Post content, ID or object. Defaults to the global post.
	 * @return bool Whether the content holds any block.
	 */
	public static function has_any( $post = null ) {
		return has_blocks( ...func_get_args() );
	}

	/**
	 * Core's has_block() (5.0).
	 *
	 * @param string                  $block_name Block name, with or without the `core/` namespace.
	 * @param int|string|WP_Post|null $post       Post content, ID or object. Defaults to the global post.
	 * @return bool Whether the content holds that block.
	 */
	public static function has( $block_name, $post = null ) {
		return has_block( ...func_get_args() );
	}
}
