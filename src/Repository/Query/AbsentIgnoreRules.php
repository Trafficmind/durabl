<?php

namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\Model\ScanIssue;

defined( 'ABSPATH' ) || exit;

/**
 * The ignore rules held by a file's absence, read in id order so the scan-close
 * pass ({@see \Durabl\Plugin\Service\ScanIgnoreRuleService::prune_absent_rules()})
 * can check each path without loading every ignored row.
 */
class AbsentIgnoreRules {

	/**
	 * Up to `$limit` `ignored` rows anchored on `$anchor` with an id above `$after_id`.
	 *
	 * @return array<int, string> Row id => the path the rule waits on (`''` when the
	 *                            context names none).
	 */
	public static function page( string $anchor, int $after_id, int $limit ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `context` FROM %i WHERE `status` = %s AND `ignore_file_sha256` = %s AND `id` > %d ORDER BY `id` LIMIT %d',
				ScanIssue::table(),
				ScanIssue::STATUS_IGNORED,
				$anchor,
				$after_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$paths = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$context = json_decode( (string) ( $row['context'] ?? '' ), true );
			$path    = is_array( $context ) && is_string( $context['real_file'] ?? null ) ? $context['real_file'] : '';

			$paths[ (int) $row['id'] ] = $path;
		}

		return $paths;
	}
}
