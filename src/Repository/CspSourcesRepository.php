<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\CspSource;
use Durabl\Plugin\Model\CspSourcePage;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TableMaintenance;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

/**
 * What CSP (Content Security Policy) learning mode collected: sources per reported
 * directive and the pages that reported them. Every statement is bounded to the current
 * network: the policy is the network's, and so is what it learned.
 *
 * A write adds only what a read found missing; the duplicate-key clause only absorbs a
 * row another report stored between that read and the write.
 */
class CspSourcesRepository {

	/**
	 * The stored sources among `$pairs`, keyed `directive` → `source` → id. One read for
	 * the whole batch.
	 *
	 * @param list<array{0: string, 1: string}> $pairs `[ directive, source ]` each.
	 * @return array<string, array<string, int>>|null Null when the read failed.
	 */
	public function source_ids( array $pairs ): ?array {
		global $wpdb;

		if ( array() === $pairs ) {
			return array();
		}

		$values = array( CspSource::table(), get_current_network_id() );
		foreach ( $pairs as $pair ) {
			$values[] = $pair[0];
			$values[] = $pair[1];
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `directive`, `source` FROM %i WHERE `network_id` = %d AND ( '
					. implode( ' OR ', array_fill( 0, count( $pairs ), '( `directive` = %s AND `source` = %s )' ) )
					. ' )',
				...$values
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Source lookup' );
			return null;
		}

		$ids = array();
		foreach ( $rows as $row ) {
			$ids[ (string) $row['directive'] ][ (string) $row['source'] ] = (int) $row['id'];
		}

		return $ids;
	}

	/**
	 * Store the sources a lookup found missing, in one statement.
	 *
	 * @param list<array{0: string, 1: string}> $pairs `[ directive, source ]` each.
	 */
	public function insert_sources( array $pairs ): bool {
		global $wpdb;

		if ( array() === $pairs ) {
			return true;
		}

		$network = get_current_network_id();
		$now     = current_time( 'mysql', true );
		$values  = array( CspSource::table() );
		foreach ( $pairs as $pair ) {
			array_push( $values, $network, $pair[0], $pair[1], $now );
		}

		$inserted = $wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`network_id`, `directive`, `source`, `created_at`) VALUES '
					. implode( ', ', array_fill( 0, count( $pairs ), '(%d, %s, %s, %s)' ) )
					. ' ON DUPLICATE KEY UPDATE `id` = `id`',
				...$values
			)
		);
		if ( false === $inserted ) {
			self::log_failure( 'Source insert' );
			return false;
		}

		return true;
	}

	/**
	 * The stored pages among `$pairs`, keyed source id → page → true. One read for the
	 * whole batch.
	 *
	 * @param list<array{0: int, 1: string}> $pairs `[ source id, page ]` each.
	 * @return array<int, array<string, true>>|null Null when the read failed.
	 */
	public function stored_pages( array $pairs ): ?array {
		global $wpdb;

		if ( array() === $pairs ) {
			return array();
		}

		$values = array( CspSourcePage::table(), get_current_network_id() );
		foreach ( $pairs as $pair ) {
			$values[] = $pair[0];
			$values[] = $pair[1];
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `source_id`, `page` FROM %i WHERE `network_id` = %d AND ( '
					. implode( ' OR ', array_fill( 0, count( $pairs ), '( `source_id` = %d AND `page` = %s )' ) )
					. ' )',
				...$values
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Page lookup' );
			return null;
		}

		$stored = array();
		foreach ( $rows as $row ) {
			$stored[ (int) $row['source_id'] ][ (string) $row['page'] ] = true;
		}

		return $stored;
	}

	/**
	 * Store the pages a lookup found missing, in one statement.
	 *
	 * @param list<array{0: int, 1: string}> $pairs `[ source id, page ]` each.
	 */
	public function insert_pages( array $pairs ): bool {
		global $wpdb;

		if ( array() === $pairs ) {
			return true;
		}

		$network = get_current_network_id();
		$now     = current_time( 'mysql', true );
		$values  = array( CspSourcePage::table() );
		foreach ( $pairs as $pair ) {
			array_push( $values, $network, $pair[0], $pair[1], $now );
		}

		$inserted = $wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`network_id`, `source_id`, `page`, `created_at`) VALUES '
					. implode( ', ', array_fill( 0, count( $pairs ), '(%d, %d, %s, %s)' ) )
					. ' ON DUPLICATE KEY UPDATE `id` = `id`',
				...$values
			)
		);
		if ( false === $inserted ) {
			self::log_failure( 'Page insert' );
			return false;
		}

		return true;
	}

	/**
	 * The network's sources in all and per reported directive, for the session limits.
	 *
	 * @return array{total: int, directives: array<string, int>}|null Null when the read failed.
	 */
	public function source_counts(): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `directive`, COUNT(*) AS `sources` FROM %i WHERE `network_id` = %d GROUP BY `directive`',
				CspSource::table(),
				get_current_network_id()
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Source count' );
			return null;
		}

		$counts = array(
			'total'      => 0,
			'directives' => array(),
		);
		foreach ( $rows as $row ) {
			$counts['directives'][ (string) $row['directive'] ] = (int) $row['sources'];
			$counts['total']                                   += (int) $row['sources'];
		}

		return $counts;
	}

	/**
	 * The number of pages stored per source; a source without pages is absent.
	 *
	 * @param int[] $source_ids
	 * @return array<int, int>|null Null when the read failed.
	 */
	public function page_counts( array $source_ids ): ?array {
		global $wpdb;

		$source_ids = array_values( array_unique( array_map( 'intval', $source_ids ) ) );
		if ( array() === $source_ids ) {
			return array();
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `source_id`, COUNT(*) AS `pages` FROM %i WHERE `network_id` = %d AND `source_id` IN ('
					. implode( ',', array_fill( 0, count( $source_ids ), '%d' ) )
					. ') GROUP BY `source_id`',
				CspSourcePage::table(),
				get_current_network_id(),
				...$source_ids
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Page count' );
			return null;
		}

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row['source_id'] ] = (int) $row['pages'];
		}

		return $counts;
	}

	/**
	 * Every source of the network, oldest first.
	 *
	 * @return CspSource[]|null Null when the read failed.
	 */
	public function all(): ?array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `directive`, `source`, `dismissed`, `created_at` FROM %i WHERE `network_id` = %d ORDER BY `id`',
				CspSource::table(),
				get_current_network_id()
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Listing' );
			return null;
		}

		return array_map( array( CspSource::class, 'from_row' ), $rows );
	}

	/**
	 * Every page stored for the given sources, in path order per source.
	 *
	 * @param int[] $source_ids
	 * @return CspSourcePage[]|null Null when the read failed.
	 */
	public function pages( array $source_ids ): ?array {
		global $wpdb;

		$source_ids = array_values( array_unique( array_map( 'intval', $source_ids ) ) );
		if ( array() === $source_ids ) {
			return array();
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `source_id`, `page`, `created_at` FROM %i WHERE `network_id` = %d AND `source_id` IN ('
					. implode( ',', array_fill( 0, count( $source_ids ), '%d' ) )
					. ') ORDER BY `source_id`, `page`',
				CspSourcePage::table(),
				get_current_network_id(),
				...$source_ids
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Page listing' );
			return null;
		}

		return array_map( array( CspSourcePage::class, 'from_row' ), $rows );
	}

	/**
	 * The first `$limit` pages of each source, in path order: one statement whose parts
	 * each read at most `$limit` index entries, however many pages a source has.
	 *
	 * @param int[] $source_ids
	 * @return array<int, string[]>|null Source id → pages; null when the read failed.
	 */
	public function first_pages( array $source_ids, int $limit ): ?array {
		global $wpdb;

		$source_ids = array_values( array_unique( array_map( 'intval', $source_ids ) ) );
		if ( array() === $source_ids || $limit < 1 ) {
			return array();
		}

		$network = get_current_network_id();
		$values  = array();
		foreach ( $source_ids as $source_id ) {
			array_push( $values, CspSourcePage::table(), $network, $source_id, $limit );
		}

		$rows = $wpdb->get_results(
			Sql::prepare(
				implode(
					' UNION ALL ',
					array_fill( 0, count( $source_ids ), '(SELECT `source_id`, `page` FROM %i WHERE `network_id` = %d AND `source_id` = %d ORDER BY `page` LIMIT %d)' )
				),
				...$values
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			self::log_failure( 'Page listing' );
			return null;
		}

		$pages = array();
		foreach ( $rows as $row ) {
			$pages[ (int) $row['source_id'] ][] = (string) $row['page'];
		}

		return $pages;
	}

	/**
	 * Mark sources of the network dismissed, or clear the mark.
	 *
	 * @param int[] $ids
	 */
	public function set_dismissed( array $ids, bool $dismissed ): bool {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( array() === $ids ) {
			return true;
		}

		$updated = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `dismissed` = %d WHERE `network_id` = %d AND `id` IN ('
					. implode( ',', array_fill( 0, count( $ids ), '%d' ) )
					. ')',
				CspSource::table(),
				$dismissed ? 1 : 0,
				get_current_network_id(),
				...$ids
			)
		);
		if ( false === $updated ) {
			self::log_failure( 'Dismiss' );
			return false;
		}

		return true;
	}

	/**
	 * Whether the network holds any learning row, source or page: one indexed probe of
	 * each table, so the nightly purge leaves a network that never learned alone. A
	 * refused read answers true, so the purge still runs.
	 */
	public function has_rows(): bool {
		global $wpdb;

		$network = get_current_network_id();
		$found   = $wpdb->get_var(
			Sql::prepare(
				'SELECT EXISTS( SELECT 1 FROM %i WHERE `network_id` = %d ) OR EXISTS( SELECT 1 FROM %i WHERE `network_id` = %d )',
				CspSource::table(),
				$network,
				CspSourcePage::table(),
				$network
			)
		);
		if ( null === $found ) {
			self::log_failure( 'Lookup' );
			return true;
		}

		return '0' !== (string) $found;
	}

	/**
	 * Remove everything the network's learning sessions collected: its pages first, so a
	 * failure in between leaves no page without its source.
	 */
	public function delete_all(): bool {
		global $wpdb;

		$network = get_current_network_id();

		foreach ( array( CspSourcePage::table(), CspSource::table() ) as $table ) {
			if ( false === $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `network_id` = %d', $table, $network ) ) ) {
				self::log_failure( 'Delete' );
				return false;
			}
		}

		return true;
	}

	private static function log_failure( string $what ): void {
		global $wpdb;

		Logger::log_error(
			'[csp_learning] ' . $what . ' query failed.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
