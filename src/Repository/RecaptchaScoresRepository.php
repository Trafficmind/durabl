<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\RecaptchaScore;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TableMaintenance;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * The reCAPTCHA score counters. One table per installation (`base_prefix`), so every row
 * carries the network it was counted on, and every read and reset names it; the age
 * purge stays installation-wide, one cutoff for every row.
 */
class RecaptchaScoresRepository {

	/**
	 * Count one scored submission. Atomic: concurrent submissions landing on the same
	 * counter each add their own hit.
	 */
	public function increment( string $day, string $form, int $bucket ): bool {
		global $wpdb;

		// Runs inside a sign-in: a failed write must not print over the login form.
		$suppress = $wpdb->suppress_errors();
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$written = $wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`network_id`, `day`, `form`, `bucket`, `hits`) VALUES (%d, %s, %s, %d, 1) ON DUPLICATE KEY UPDATE `hits` = `hits` + 1',
				RecaptchaScore::table(),
				get_current_network_id(),
				$day,
				$form,
				$bucket
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->suppress_errors( $suppress );

		if ( false === $written ) {
			self::log_failure( 'Insert' );
			return false;
		}

		return true;
	}

	/**
	 * This network's hits per score bucket, every stored day and form summed. `null` when
	 * the query failed.
	 *
	 * @return array<int, int>|null Hits keyed by bucket; a bucket with none is absent.
	 */
	public function hits_by_bucket(): ?array {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `bucket`, SUM(`hits`) AS `hits` FROM %i WHERE `network_id` = %d GROUP BY `bucket`',
				RecaptchaScore::table(),
				get_current_network_id()
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		// get_results() answers [] for a refused statement too.
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Histogram' );
			return null;
		}

		$hits = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$hits[ (int) $row['bucket'] ] = (int) $row['hits'];
		}

		return $hits;
	}

	/**
	 * Delete this network's counters. `null` when the statement failed, which is logged.
	 */
	public function delete_for_network(): ?int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$deleted = $wpdb->query(
			Sql::prepare( 'DELETE FROM %i WHERE `network_id` = %d', RecaptchaScore::table(), get_current_network_id() )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( false === $deleted ) {
			self::log_failure( 'Reset' );
			return null;
		}

		return (int) $deleted;
	}

	/**
	 * Delete up to `$limit` counters of days before `$cutoff_day` (UTC), every network's.
	 * `null` when the statement failed, which is logged.
	 */
	public function delete_older_than( string $cutoff_day, int $limit ): ?int {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$deleted = $wpdb->query(
			Sql::prepare( 'DELETE FROM %i WHERE `day` < %s LIMIT %d', RecaptchaScore::table(), $cutoff_day, max( 1, $limit ) )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		if ( false === $deleted ) {
			self::log_failure( 'Age retention' );
			return null;
		}

		return (int) $deleted;
	}

	/**
	 * Logs a refused statement with the server's reason, which no caller can recover.
	 *
	 * @param string $what What failed, as the sentence's subject.
	 */
	private static function log_failure( string $what ): void {
		global $wpdb;

		Logger::log_error(
			'[recaptcha_scores] ' . $what . ' query failed.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
