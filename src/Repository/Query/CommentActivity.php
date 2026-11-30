<?php

namespace Durabl\Plugin\Repository\Query;

defined( 'ABSPATH' ) || exit;

// One aggregate on the request path, read once per page view: `get_comments()` would spend
// up to three statements on it (ids, the objects, their meta) without an object cache.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * When a post's discussion last changed — what the Cache headers old-age multiplier
 * (`CacheHeaders\CacheHeaders`) measures a post's age from, beside its own modification.
 */
class CommentActivity {

	/**
	 * The GMT date of the newest approved comment on `$post_id`, or null when there is
	 * none. One statement, served by core's `comment_post_ID` index.
	 */
	public static function latest_approved_gmt( int $post_id ): ?string {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$date = $wpdb->get_var(
			Sql::prepare(
				"SELECT MAX(`comment_date_gmt`) FROM %i WHERE `comment_post_ID` = %d AND `comment_approved` = '1'",
				$wpdb->comments,
				$post_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return is_string( $date ) && '' !== $date ? $date : null;
	}
}

// phpcs:enable
