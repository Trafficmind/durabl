<?php

namespace Durabl\Plugin\Lifecycle;

defined( 'ABSPATH' ) || exit;

/**
 * What the site events of WordPress before 5.1 mean, for the fallbacks behind the three
 * site-lifecycle hooks WordPress 5.1 introduced (`wp_initialize_site`,
 * `wp_uninitialize_site`, `wp_update_site`).
 *
 * Before 5.1 the closest events carry less than their successors do, and each gap is
 * closed here rather than in the handlers, so the handlers behind both releases stay
 * one implementation:
 *
 *  - `wpmu_new_blog` fires once `wpmu_create_blog()` has installed the blog's tables
 *    and restored the context — the moment `wp_initialize_site` at priority 20 stands
 *    for. Nothing to translate.
 *  - `delete_blog` fires from `wpmu_delete_blog()` **before** core decides whether
 *    the blog is really deleted: `$drop` is the caller's wish, which core then
 *    overrules for the main site, the network's root blog, a blog it cannot read and
 *    an unreliable uploads path, and without `$drop` the blog is only flagged
 *    `deleted` and keeps its row. {@see self::deletion_drops()} replays those checks.
 *  - Nothing carries a renamed row. {@see \Durabl\Plugin\Plugin::handle_legacy_site_cache_cleaned()}
 *    reads it off `clean_site_cache`, whose `WP_Site` argument is the row **before**
 *    the write: `update_blog_details()` primes the site cache with `get_site()` before
 *    it writes, and `clean_blog_cache()` reads that cached entry before it deletes it.
 */
final class LegacySiteEvents {

	/**
	 * Whether `wpmu_delete_blog( $blog_id, $drop )` on WordPress before 5.1 will drop
	 * the blog — the only case `wp_uninitialize_site` stands for.
	 *
	 * Ported from `wpmu_delete_blog()` in WordPress 4.9.34 (`wp-admin/includes/ms.php`; 4.7.38 runs the same checks),
	 * the checks between `do_action( 'delete_blog' )` and the `DROP TABLE` loop. They
	 * are the same checks 5.1+ runs before it calls `wp_delete_site()`, so a blog this
	 * answers true for is a blog a current release would fire `wp_uninitialize_site`
	 * for. Read inside the hook, i.e. switched into the blog being deleted: the
	 * `upload_path` option is that blog's, as it is in core.
	 *
	 * @param int  $blog_id The blog `delete_blog` names.
	 * @param bool $drop    Its `$drop` argument — the caller's wish, not core's answer.
	 */
	public static function deletion_drops( int $blog_id, bool $drop ): bool {
		if ( ! $drop || $blog_id <= 0 ) {
			return false;
		}

		// If a full blog object is not available, do not destroy anything.
		$blog = get_site( $blog_id );
		if ( ! (bool) $blog ) {
			return false;
		}

		// Don't destroy the initial, main, or root blog.
		$network = get_network();
		if ( 1 === $blog_id || is_main_site( $blog_id ) ) {
			return false;
		}
		if ( null !== $network && $blog->path === $network->path && $blog->domain === $network->domain ) {
			return false;
		}

		// If ms_files_rewriting is enabled and upload_path is empty, wp_upload_dir is not reliable.
		$upload_path = trim( (string) get_option( 'upload_path' ) );

		return ! ( (bool) get_site_option( 'ms_files_rewriting' ) && '' === $upload_path );
	}
}
