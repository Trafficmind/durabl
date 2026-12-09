<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Scanner\SignatureDetailsGate;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * Storage for incremental findings: one row per logical identity. Which state a
 * row may move to is IncrementalFindingsService's decision; every write here is
 * scoped to `active` rows where the transition requires it, so a resolved row is
 * never resolved twice or flagged as unmonitored.
 */
class ScanIncrementalFindingsRepository {

	/** Rows per chunked read or delete. */
	public const CHUNK = 500;

	/** Columns a caller may write, with their formats. */
	private const COLUMNS = array(
		'identity_hash'     => '%s',
		'rel_path'          => '%s',
		'rel_path_hash'     => '%s',
		'type'              => '%s',
		'severity'          => '%s',
		'status'            => '%s',
		'resolution'        => '%s',
		'monitored'         => '%d',
		'engine'            => '%s',
		'content_sha256'    => '%s',
		'short_message'     => '%s',
		'long_message'      => '%s',
		'context'           => '%s',
		'detected_at'       => '%s',
		'last_confirmed_at' => '%s',
		'resolved_at'       => '%s',
		'created_at'        => '%s',
		'updated_at'        => '%s',
	);

	public function find( int $id ): ?ScanIncrementalFinding {
		global $wpdb;

		$row = $wpdb->get_row(
			Sql::prepare( 'SELECT * FROM %i WHERE `id` = %d', ScanIncrementalFinding::table(), $id ),
			ARRAY_A
		);
		return is_array( $row ) ? ScanIncrementalFinding::from_row( $row ) : null;
	}

	public function find_by_identity( string $identity_hash ): ?ScanIncrementalFinding {
		global $wpdb;

		$row = $wpdb->get_row(
			Sql::prepare( 'SELECT * FROM %i WHERE `identity_hash` = %s', ScanIncrementalFinding::table(), $identity_hash ),
			ARRAY_A
		);
		return is_array( $row ) ? ScanIncrementalFinding::from_row( $row ) : null;
	}

	/**
	 * Inserts a row.
	 *
	 * @param array<string,mixed> $fields Whitelisted columns only.
	 */
	public function insert( array $fields ): bool {
		global $wpdb;

		$fields = $this->columns( $this->without_catalogue_message( $fields ) );
		return false !== $wpdb->insert( ScanIncrementalFinding::table(), $fields, $this->formats( $fields ) );
	}

	/**
	 * Updates one row by id.
	 *
	 * @param array<string,mixed> $fields Whitelisted columns only.
	 */
	public function update( int $id, array $fields ): bool {
		global $wpdb;

		$fields = $this->columns( $this->without_catalogue_message( $fields ) );
		return false !== $wpdb->update( ScanIncrementalFinding::table(), $fields, array( 'id' => $id ), $this->formats( $fields ), array( '%d' ) );
	}

	/**
	 * Resolves every active finding on a path.
	 *
	 * @return int|null Rows resolved; null when the statement failed.
	 */
	public function resolve_by_path( string $rel_path_hash, string $resolution, string $now ): ?int {
		global $wpdb;

		$result = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'resolved', `resolution` = %s, `resolved_at` = %s, `updated_at` = %s WHERE `rel_path_hash` = %s AND `status` = 'active'",
				ScanIncrementalFinding::table(),
				$resolution,
				$now,
				$now,
				$rel_path_hash
			)
		);
		return false === $result ? null : (int) $result;
	}

	/**
	 * Flags whether the active findings on a path are still inside the monitoring scope.
	 *
	 * @return int|null Rows changed; null when the statement failed.
	 */
	public function set_monitored_by_path( string $rel_path_hash, bool $monitored, string $now ): ?int {
		global $wpdb;

		$result = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `monitored` = %d, `updated_at` = %s WHERE `rel_path_hash` = %s AND `status` = 'active' AND `monitored` <> %d",
				ScanIncrementalFinding::table(),
				$monitored ? 1 : 0,
				$now,
				$rel_path_hash,
				$monitored ? 1 : 0
			)
		);
		return false === $result ? null : (int) $result;
	}

	/**
	 * Active rows, most severe first, capped at $limit. The list reads leave out
	 * `long_message` (the widest column) with `$with_message` false and take it for the
	 * rows they show through {@see self::long_messages()}.
	 *
	 * @return ScanIncrementalFinding[]
	 */
	public function active( int $limit, bool $with_message = true ): array {
		global $wpdb;

		$columns = $with_message
			? '*'
			: '`id`, `identity_hash`, `rel_path`, `rel_path_hash`, `type`, `severity`, `status`, `resolution`, `monitored`, `engine`, `content_sha256`, `short_message`, `context`, `detected_at`, `last_confirmed_at`, `resolved_at`';
		$rows    = $wpdb->get_results(
			Sql::prepare(
				'SELECT ' . $columns . " FROM %i WHERE `status` = 'active' ORDER BY FIELD(`severity`, 'critical', 'high', 'medium', 'low'), `detected_at` DESC, `id` DESC LIMIT %d",
				ScanIncrementalFinding::table(),
				max( 1, $limit )
			),
			ARRAY_A
		);
		return array_map( array( ScanIncrementalFinding::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The `long_message` of the given rows.
	 *
	 * @param int[] $ids
	 * @return array<int,string> id => message
	 */
	public function long_messages( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `long_message` FROM %i WHERE `id` IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				...array_merge( array( ScanIncrementalFinding::table() ), $ids )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (string) ( $row['long_message'] ?? '' );
		}
		return $out;
	}

	/**
	 * Paths of active rows after an id, for chunked re-verification.
	 *
	 * @return array<int,string> id => rel_path
	 */
	public function active_paths_after( int $after_id, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				"SELECT `id`, `rel_path` FROM %i WHERE `status` = 'active' AND `id` > %d ORDER BY `id` LIMIT %d",
				ScanIncrementalFinding::table(),
				$after_id,
				max( 1, $limit )
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['rel_path'];
		}
		return $out;
	}

	/**
	 * Active row counts: all, and those outside the monitoring scope.
	 *
	 * @return array{active:int,unmonitored:int}
	 */
	public function active_counts(): array {
		global $wpdb;

		$row = $wpdb->get_row(
			Sql::prepare(
				"SELECT COUNT(*) AS `active`, COALESCE(SUM(`monitored` = 0), 0) AS `unmonitored` FROM %i WHERE `status` = 'active'",
				ScanIncrementalFinding::table()
			),
			ARRAY_A
		);
		return array(
			'active'      => (int) ( $row['active'] ?? 0 ),
			'unmonitored' => (int) ( $row['unmonitored'] ?? 0 ),
		);
	}

	/**
	 * Deletes up to CHUNK resolved rows resolved before $cutoff. Active rows are
	 * never deleted here.
	 *
	 * @return int|null Rows deleted; null when the statement failed.
	 */
	public function delete_resolved_before( string $cutoff ): ?int {
		global $wpdb;

		$result = $wpdb->query(
			Sql::prepare(
				"DELETE FROM %i WHERE `status` = 'resolved' AND `resolved_at` < %s ORDER BY `resolved_at` LIMIT %d",
				ScanIncrementalFinding::table(),
				$cutoff,
				self::CHUNK
			)
		);
		return false === $result ? null : (int) $result;
	}

	/**
	 * The whitelisted subset of $fields.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<key-of<self::COLUMNS>,mixed>
	 */
	private function columns( array $fields ): array {
		return array_intersect_key( $fields, self::COLUMNS );
	}

	/**
	 * $fields with an empty `long_message` when their `context` (JSON, as stored) names a
	 * catalogue signature: such a finding is stored without its text, which is rebuilt on
	 * output ({@see SignatureDetailsGate::stored_message()}). A write that sets `long_message`
	 * carries the finding's `context` with it, as the one writer
	 * ({@see \Durabl\Plugin\Service\IncrementalFindingsService::record_malicious()}) does.
	 *
	 * @param array<string,mixed> $fields
	 * @return array<string,mixed>
	 */
	private function without_catalogue_message( array $fields ): array {
		if ( ! array_key_exists( 'long_message', $fields ) || ! isset( $fields['context'] ) ) {
			return $fields;
		}

		$context = is_string( $fields['context'] ) ? json_decode( $fields['context'], true ) : $fields['context'];
		if ( null === SignatureDetailsGate::stored_message( '', is_array( $context ) ? $context : null ) ) {
			$fields['long_message'] = '';
		}

		return $fields;
	}

	/**
	 * Formats for $fields, in order; NULL values keep `%s` (wpdb writes them as NULL).
	 *
	 * @param array<key-of<self::COLUMNS>,mixed> $fields
	 * @return string[]
	 */
	private function formats( array $fields ): array {
		return array_map(
			/**
			 * The column's format.
			 *
			 * @param key-of<self::COLUMNS> $column
			 */
			static function ( string $column ): string {
				return self::COLUMNS[ $column ];
			},
			array_keys( $fields )
		);
	}

	/**
	 * Clears the stored `long_message` of every finding by a catalogue signature (a context
	 * naming a `signature_id`, the administrator's own patterns excepted), once on the update
	 * that stopped storing signature descriptions. Their text is rebuilt on output
	 * ({@see \Durabl\Plugin\Scanner\SignatureDetailsGate}), so nothing shown changes.
	 *
	 * @return bool Whether the statement ran.
	 */
	public function clear_catalogue_signature_messages(): bool {
		global $wpdb;

		$result = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `long_message` = '' WHERE `context` LIKE %s AND `context` NOT LIKE %s",
				ScanIncrementalFinding::table(),
				'%' . $wpdb->esc_like( '"signature_id":' ) . '%',
				'%' . $wpdb->esc_like( '"signature_src":"user"' ) . '%'
			)
		);

		return false !== $result;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
