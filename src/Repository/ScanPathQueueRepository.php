<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\ScanPathQueueItem;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

/**
 * The pending-path queue's state machine, as conditional SQL.
 *
 * Every transition is one statement whose WHERE clause is the transition's
 * precondition; the caller learns whether it happened from the affected-row
 * count, or — for a claim — by reading back the rows carrying its token. Worker
 * ticks are additionally serialised by a network lock, but no transition relies
 * on it: a lost race changes zero rows instead of the wrong row.
 *
 * Invariants the statements encode:
 * - a row is deleted only by clean completion (claimed, own token, dirty = 0);
 * - `dirty` is cleared only on a transition into `pending`, never by the poll
 *   claim or the move to `awaiting` — a change seen while a row was out is not lost;
 * - nothing here deletes by attempt count: a retry returns the row to `pending`.
 *
 * Times are passed in by the caller (UTC epoch seconds) and written as UTC
 * DATETIME, so one clock decides every comparison.
 */
class ScanPathQueueRepository {

	/** Paths per enqueue statement. */
	public const BATCH_SIZE = 500;

	/** Codes `last_error` may hold; anything else is stored as `other`. */
	public const ERROR_CODES = array(
		'read_failed',
		'parent_unverifiable',
		'signatures_unavailable',
		'scan_deadline',
		'remote_transient',
		'remote_deadline',
		'db_error',
		'other',
	);

	/**
	 * Adds paths, or records a change for paths already queued: an absent path
	 * becomes `pending`; a pending one keeps its row but loses any backoff; a
	 * claimed or awaiting one is marked dirty so it is read again after the
	 * current processing ends. One multi-row statement per BATCH_SIZE paths.
	 *
	 * @param string[] $rel_paths Paths already validated by ScanPathPolicy.
	 * @return bool False when any statement failed.
	 */
	public function enqueue( array $rel_paths, string $source, int $now ): bool {
		global $wpdb;

		$ok  = true;
		$at  = $this->datetime( $now );
		$all = array_values( array_unique( array_map( 'strval', $rel_paths ) ) );
		foreach ( array_chunk( $all, self::BATCH_SIZE ) as $chunk ) {
			$rows   = array();
			$values = array( ScanPathQueueItem::table() );
			foreach ( $chunk as $rel_path ) {
				$rows[] = "(%s, %s, %s, 'pending', %s, %s, %s)";
				array_push( $values, $rel_path, md5( $rel_path ), $source, $at, $at, $at );
			}
			$sql = 'INSERT INTO %i (`rel_path`, `rel_path_hash`, `source`, `status`, `available_at`, `created_at`, `updated_at`) VALUES '
				. implode( ', ', $rows )
				. ' ON DUPLICATE KEY UPDATE'
				. " `dirty` = IF(`status` IN ('claimed', 'awaiting'), 1, `dirty`),"
				. " `available_at` = IF(`status` = 'pending', LEAST(`available_at`, VALUES(`available_at`)), `available_at`),"
				. ' `updated_at` = VALUES(`updated_at`)';

			if ( false === $wpdb->query( Sql::prepare( $sql, $values ) ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Claims up to $limit due pending rows for analysis under a fresh token.
	 * Clearing `dirty` here is correct: the row was pending, so the version about
	 * to be read is the current one.
	 *
	 * @return ScanPathQueueItem[] The rows this call now owns.
	 */
	public function claim_pending( int $limit, int $now, int $lease_seconds ): array {
		global $wpdb;

		$table = ScanPathQueueItem::table();
		$ids   = $wpdb->get_col(
			Sql::prepare(
				"SELECT `id` FROM %i WHERE `status` = 'pending' AND `available_at` <= %s ORDER BY `available_at`, `id` LIMIT %d",
				$table,
				$this->datetime( $now ),
				$limit
			)
		);
		if ( empty( $ids ) ) {
			return array();
		}

		$token = $this->new_token();
		$wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'claimed', `phase` = 'analyze', `claim_token` = %s, `lease_until` = %s, `attempts` = `attempts` + 1, `dirty` = 0, `updated_at` = %s"
				. ' WHERE `id` IN (' . $this->id_placeholders( $ids ) . ") AND `status` = 'pending'",
				array_merge(
					array( $table, $token, $this->datetime( $now + $lease_seconds ), $this->datetime( $now ) ),
					array_map( 'intval', $ids )
				)
			)
		);
		return $this->owned_by( $token );
	}

	/**
	 * Claims up to $limit awaiting rows whose poll is due. `dirty` is not in the
	 * SET list: a change recorded while the row was awaiting survives the claim.
	 *
	 * @return ScanPathQueueItem[]
	 */
	public function claim_polls( int $limit, int $now, int $lease_seconds ): array {
		global $wpdb;

		$table = ScanPathQueueItem::table();
		$due   = $this->datetime( $now );
		$ids   = $wpdb->get_col(
			Sql::prepare(
				"SELECT `id` FROM %i WHERE `status` = 'awaiting' AND `next_poll_at` <= %s ORDER BY `next_poll_at`, `id` LIMIT %d",
				$table,
				$due,
				$limit
			)
		);
		if ( empty( $ids ) ) {
			return array();
		}

		$token = $this->new_token();
		$wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'claimed', `phase` = 'poll', `claim_token` = %s, `lease_until` = %s, `updated_at` = %s"
				. ' WHERE `id` IN (' . $this->id_placeholders( $ids ) . ") AND `status` = 'awaiting' AND `next_poll_at` <= %s",
				array_merge(
					array( $table, $token, $this->datetime( $now + $lease_seconds ), $due ),
					array_map( 'intval', $ids ),
					array( $due )
				)
			)
		);
		return $this->owned_by( $token );
	}

	/**
	 * Confirms the claim is still ours and extends it; false means another
	 * owner (or recovery) took the row and our result must be discarded.
	 */
	public function refresh_lease( int $id, string $token, int $now, int $lease_seconds ): bool {
		global $wpdb;

		$table   = ScanPathQueueItem::table();
		$updated = $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `lease_until` = %s WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s",
				$table,
				$this->datetime( $now + $lease_seconds ),
				$id,
				$token
			)
		);
		if ( false === $updated ) {
			return false;
		}
		if ( 1 === (int) $updated ) {
			return true;
		}
		// MySQL reports *changed* rows, not matched ones: a refresh in the same second
		// as the claim writes the lease it already holds and answers 0. Only a row
		// that no longer carries our claim means the claim was lost.
		return null !== $wpdb->get_var(
			Sql::prepare(
				"SELECT `id` FROM %i WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s",
				$table,
				$id,
				$token
			)
		);
	}

	/**
	 * Clean completion: deletes a claimed, not-dirty row we own. Only call with a
	 * confirmed terminal outcome.
	 */
	public function complete_clean( int $id, string $token ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			Sql::prepare(
				"DELETE FROM %i WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s AND `dirty` = 0",
				ScanPathQueueItem::table(),
				$id,
				$token
			)
		);
	}

	/**
	 * Dirty completion: the path changed while we held it, so instead of deleting
	 * the row it goes back to `pending`, due now, to be read again.
	 */
	public function complete_dirty( int $id, string $token, int $now ): bool {
		global $wpdb;

		$at = $this->datetime( $now );
		return 1 === (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'pending', `dirty` = 0, `claim_token` = NULL, `lease_until` = NULL, `phase` = NULL, `analysis_sha256` = NULL, `analysis_md5` = NULL, `submitted_at` = NULL, `next_poll_at` = NULL, `available_at` = %s, `updated_at` = %s"
				. " WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s AND `dirty` = 1",
				ScanPathQueueItem::table(),
				$at,
				$at,
				$id,
				$token
			)
		);
	}

	/**
	 * Finishes a claimed row with a confirmed outcome: clean completion, or —
	 * when that changes nothing because the row is dirty — dirty completion.
	 *
	 * @return string `deleted`, `requeued`, or `lost` (the claim is no longer ours).
	 */
	public function complete( int $id, string $token, int $now ): string {
		if ( $this->complete_clean( $id, $token ) ) {
			return 'deleted';
		}
		return $this->complete_dirty( $id, $token, $now ) ? 'requeued' : 'lost';
	}

	/**
	 * Hands a submitted row over to remote polling; the claim is released while
	 * the server works. `dirty` is left as it is.
	 */
	public function to_awaiting( int $id, string $token, string $analysis_sha256, int $submitted_at, int $next_poll_at, string $analysis_md5 ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'awaiting', `phase` = NULL, `analysis_sha256` = %s, `analysis_md5` = %s, `submitted_at` = %s, `next_poll_at` = %s, `claim_token` = NULL, `lease_until` = NULL"
				. " WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s",
				ScanPathQueueItem::table(),
				$analysis_sha256,
				$analysis_md5,
				$this->datetime( $submitted_at ),
				$this->datetime( $next_poll_at ),
				$id,
				$token
			)
		);
	}

	/** Returns a polled row that is still pending server-side to `awaiting`. */
	public function poll_backoff( int $id, string $token, int $next_poll_at ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'awaiting', `phase` = NULL, `next_poll_at` = %s, `attempts` = `attempts` + 1, `claim_token` = NULL, `lease_until` = NULL"
				. " WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s",
				ScanPathQueueItem::table(),
				$this->datetime( $next_poll_at ),
				$id,
				$token
			)
		);
	}

	/**
	 * Any non-verdict outcome: back to `pending` after a backoff, counting the
	 * retry and recording a short code. The row is never deleted here.
	 *
	 * A dirty row is due now instead: the failure concerns the version that was
	 * read, and the change recorded meanwhile must not wait out its backoff.
	 * `available_at` is assigned before `dirty` is cleared — MySQL evaluates a
	 * SET list left to right, so the IF() still sees the flag.
	 */
	public function retry( int $id, string $token, string $error_code, int $available_at, int $now ): bool {
		global $wpdb;

		return 1 === (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'pending', `available_at` = IF(`dirty` = 1, %s, %s), `claim_token` = NULL, `lease_until` = NULL, `phase` = NULL, `analysis_sha256` = NULL, `analysis_md5` = NULL, `submitted_at` = NULL, `next_poll_at` = NULL, `dirty` = 0, `retry_count` = `retry_count` + 1, `last_error` = %s, `updated_at` = %s"
				. " WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s",
				ScanPathQueueItem::table(),
				$this->datetime( $now ),
				$this->datetime( $available_at ),
				$this->error_code( $error_code ),
				$this->datetime( $now ),
				$id,
				$token
			)
		);
	}

	/** Returns a claimed row the tick did not get to, due now and uncounted. */
	public function release_unstarted( int $id, string $token, int $now ): bool {
		global $wpdb;

		$at = $this->datetime( $now );
		return 1 === (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'pending', `claim_token` = NULL, `lease_until` = NULL, `phase` = NULL, `analysis_sha256` = NULL, `analysis_md5` = NULL, `submitted_at` = NULL, `next_poll_at` = NULL, `dirty` = 0, `available_at` = %s, `updated_at` = %s"
				. " WHERE `id` = %d AND `status` = 'claimed' AND `claim_token` = %s",
				ScanPathQueueItem::table(),
				$at,
				$at,
				$id,
				$token
			)
		);
	}

	/**
	 * Returns rows whose lease expired — a worker that died holding them — to
	 * `pending`. Call only while holding the worker lock.
	 *
	 * @return int Rows recovered.
	 */
	public function recover_stale( int $now ): int {
		global $wpdb;

		$at = $this->datetime( $now );
		return (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'pending', `claim_token` = NULL, `lease_until` = NULL, `phase` = NULL, `analysis_sha256` = NULL, `analysis_md5` = NULL, `submitted_at` = NULL, `next_poll_at` = NULL, `dirty` = 0, `available_at` = %s, `updated_at` = %s"
				. " WHERE `status` = 'claimed' AND `lease_until` < %s",
				ScanPathQueueItem::table(),
				$at,
				$at,
				$at
			)
		);
	}

	/**
	 * The remote gate closed: every awaiting row goes back to `pending` to be
	 * analysed locally.
	 *
	 * @return int Rows moved.
	 */
	public function awaiting_to_pending( int $now ): int {
		global $wpdb;

		$at = $this->datetime( $now );
		return (int) $wpdb->query(
			Sql::prepare(
				"UPDATE %i SET `status` = 'pending', `analysis_sha256` = NULL, `analysis_md5` = NULL, `submitted_at` = NULL, `next_poll_at` = NULL, `dirty` = 0, `available_at` = %s, `updated_at` = %s"
				. " WHERE `status` = 'awaiting'",
				ScanPathQueueItem::table(),
				$at,
				$at
			)
		);
	}

	/**
	 * The cause a set of pending rows backs off for is gone: they are due now.
	 *
	 * Only `pending` rows whose last failure carries $error_code and whose backoff
	 * has not run out yet move. The whole backoff is reset with them —
	 * `retry_count` back to 0 and `last_error` cleared — so a row that fails again
	 * starts from the first delay instead of the 6 h cap, and the status counts
	 * stop reporting a wait that no longer applies. `retry_count` counts every
	 * failure while `last_error` names only the latest, so earlier failures of
	 * other causes are reset too; that is accepted — the cost is a row retried
	 * sooner, at most once per wake. The row is never deleted here.
	 *
	 * @return int Rows made due.
	 */
	public function wake( string $error_code, int $now ): int {
		global $wpdb;

		$at = $this->datetime( $now );
		return (int) $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `available_at` = %s, `retry_count` = 0, `last_error` = NULL, `updated_at` = %s'
				. " WHERE `status` = 'pending' AND `available_at` > %s AND `last_error` = %s",
				ScanPathQueueItem::table(),
				$at,
				$at,
				$at,
				$this->error_code( $error_code )
			)
		);
	}

	/**
	 * Whether any row {@see self::wake()} would move is waiting: `pending`, still
	 * backing off, its last failure $error_code. A read on the same index range,
	 * so asking it every tick costs nothing while no row waits.
	 */
	public function has_backing_off( string $error_code, int $now ): bool {
		global $wpdb;

		return null !== $wpdb->get_var(
			Sql::prepare(
				"SELECT `id` FROM %i WHERE `status` = 'pending' AND `available_at` > %s AND `last_error` = %s LIMIT 1",
				ScanPathQueueItem::table(),
				$this->datetime( $now ),
				$this->error_code( $error_code )
			)
		);
	}

	/**
	 * The earliest moment a row needs the worker: a pending row's `available_at`, an
	 * awaiting row's `next_poll_at`, or a claimed row's `lease_until` (stale recovery).
	 * Null for an empty queue. Each part is one index seek.
	 */
	public function next_due_at(): ?int {
		global $wpdb;

		$parts = array(
			array( 'pending', 'available_at' ),
			array( 'awaiting', 'next_poll_at' ),
			array( 'claimed', 'lease_until' ),
		);

		$earliest = null;
		foreach ( $parts as $part ) {
			$value = $wpdb->get_var(
				Sql::prepare(
					'SELECT MIN(%i) FROM %i WHERE `status` = %s',
					$part[1],
					ScanPathQueueItem::table(),
					$part[0]
				)
			);
			$at    = is_string( $value ) ? strtotime( $value . ' UTC' ) : false;
			if ( false !== $at && ( null === $earliest || $at < $earliest ) ) {
				$earliest = $at;
			}
		}

		return $earliest;
	}

	/** Whether a pending row is due or an awaiting row's poll is due. */
	public function has_due( int $now ): bool {
		global $wpdb;

		$at = $this->datetime( $now );
		return null !== $wpdb->get_var(
			Sql::prepare(
				"SELECT `id` FROM %i WHERE ( `status` = 'pending' AND `available_at` <= %s ) OR ( `status` = 'awaiting' AND `next_poll_at` <= %s ) LIMIT 1",
				ScanPathQueueItem::table(),
				$at,
				$at
			)
		);
	}

	/**
	 * Rows carrying a claim token.
	 *
	 * @return ScanPathQueueItem[]
	 */
	private function owned_by( string $token ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare( 'SELECT * FROM %i WHERE `claim_token` = %s ORDER BY `id`', ScanPathQueueItem::table(), $token ),
			ARRAY_A
		);
		return array_map( array( ScanPathQueueItem::class, 'from_row' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One `%d` placeholder per id for an `IN (…)`; the caller binds the ids themselves.
	 *
	 * @param array<int,mixed> $ids
	 * @phpstan-return literal-string
	 */
	private function id_placeholders( array $ids ): string {
		return implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
	}

	private function error_code( string $code ): string {
		return in_array( $code, self::ERROR_CODES, true ) ? $code : 'other';
	}

	private function datetime( int $epoch ): string {
		return gmdate( 'Y-m-d H:i:s', $epoch );
	}

	private function new_token(): string {
		return bin2hex( random_bytes( 16 ) );
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
