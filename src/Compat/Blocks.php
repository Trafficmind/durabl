<?php

namespace Durabl\Plugin\Compat;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Block detection functions newer than WordPress 4.7.
 *
 * Each method calls core's function where it exists and otherwise runs core's own
 * body, copied from the release named in its docblock as WordPress 6.8 has it.
 */
final class Blocks {

	/**
	 * WordPress 5.0's has_blocks(), as in 6.8.
	 *
	 * @param int|string|WP_Post|null $post Post content, ID or object. Defaults to the global post.
	 * @return bool Whether the content holds any block.
	 */
	public static function has_any( $post = null ) {
		if ( function_exists( 'has_blocks' ) ) {
			return has_blocks( ...func_get_args() );
		}

		if ( ! is_string( $post ) ) {
			$wp_post = get_post( $post );

			if ( ! $wp_post instanceof WP_Post ) {
				return false;
			}

			$post = $wp_post->post_content;
		}

		return Str::contains( (string) $post, '<!-- wp:' );
	}

	/**
	 * WordPress 5.0's has_block(), as in 6.8.
	 *
	 * Changed: the content is read into a string of its own, and a post that does not
	 * resolve answers false. has_blocks() has already answered false for such a post,
	 * so the result is the same.
	 *
	 * @param string                  $block_name Block name, with or without the `core/` namespace.
	 * @param int|string|WP_Post|null $post       Post content, ID or object. Defaults to the global post.
	 * @return bool Whether the content holds that block.
	 */
	public static function has( $block_name, $post = null ) {
		if ( function_exists( 'has_block' ) ) {
			return has_block( ...func_get_args() );
		}

		if ( ! self::has_any( $post ) ) {
			return false;
		}

		if ( is_string( $post ) ) {
			$content = $post;
		} else {
			$wp_post = get_post( $post );
			if ( ! $wp_post instanceof WP_Post ) {
				return false;
			}
			$content = $wp_post->post_content;
		}

		/*
		 * Normalize block name to include namespace, if provided as non-namespaced.
		 * This matches behavior for WordPress 5.0.0 - 5.3.0 in matching blocks by
		 * their serialized names.
		 */
		if ( ! Str::contains( $block_name, '/' ) ) {
			$block_name = 'core/' . $block_name;
		}

		// Test for existence of block by its fully qualified name.
		$has_block = Str::contains( $content, '<!-- wp:' . $block_name . ' ' );

		if ( ! $has_block ) {
			/*
			 * If the given block name would serialize to a different name, test for
			 * existence by the serialized form.
			 */
			$serialized_block_name = self::strip_core_namespace( $block_name );
			if ( $serialized_block_name !== $block_name ) {
				$has_block = Str::contains( $content, '<!-- wp:' . $serialized_block_name . ' ' );
			}
		}

		return $has_block;
	}

	/**
	 * WordPress 5.3.1's strip_core_block_namespace(), as in 6.8.
	 *
	 * @param string|null $block_name Block name.
	 * @return string|null The name without a `core/` prefix.
	 */
	public static function strip_core_namespace( $block_name = null ) {
		if ( function_exists( 'strip_core_block_namespace' ) ) {
			return strip_core_block_namespace( ...func_get_args() );
		}

		if ( is_string( $block_name ) && Str::starts_with( $block_name, 'core/' ) ) {
			// The name is longer than the prefix it starts with, so the rest is a string.
			return (string) substr( $block_name, 5 );
		}

		return $block_name;
	}
}
