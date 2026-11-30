<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\PendingMessage;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Repository\Query\TableMaintenance;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

/**
 * The queue behind {@see \Durabl\Plugin\Notifications\MessageSender}. Every statement is
 * bounded to the current network: a message's links point at the network that queued it.
 */
class PendingMessagesRepository {

	/**
	 * Whether the message was stored.
	 *
	 * @param array<string, mixed> $payload What the message kind needs to build the email.
	 */
	public function insert( string $kind, int $user_id, array $payload ): bool {
		global $wpdb;

		$now      = current_time( 'mysql', true );
		$inserted = $wpdb->query(
			Sql::prepare(
				'INSERT INTO %i (`network_id`, `kind`, `user_id`, `payload`, `status`, `available_at`, `created_at`) VALUES (%d, %s, %d, %s, %s, %s, %s)',
				PendingMessage::table(),
				get_current_network_id(),
				$kind,
				$user_id,
				(string) wp_json_encode( $payload ),
				PendingMessage::STATUS_PENDING,
				$now,
				$now
			)
		);

		if ( false === $inserted ) {
			self::log_failure( 'Insert' );
			return false;
		}

		return true;
	}

	/** Whether anything is due or was left mid-send. One indexed read, the idle tick's only cost. */
	public function has_work(): bool {
		global $wpdb;

		$found = $wpdb->get_var(
			Sql::prepare(
				'SELECT 1 FROM %i WHERE `network_id` = %d AND ( `status` = %s OR ( `status` = %s AND `available_at` <= %s ) ) LIMIT 1',
				PendingMessage::table(),
				get_current_network_id(),
				PendingMessage::STATUS_SENDING,
				PendingMessage::STATUS_PENDING,
				current_time( 'mysql', true )
			)
		);

		return null !== $found;
	}

	/**
	 * Messages a run claimed but never finished — the process died mid-send. Only the
	 * sender holding the network lock may ask, so every one of them is stale.
	 *
	 * @return PendingMessage[]
	 */
	public function interrupted(): array {
		return $this->select_where_status( PendingMessage::STATUS_SENDING, PHP_INT_MAX );
	}

	/**
	 * Take up to `$limit` due messages: each is marked `sending` with one more attempt
	 * counted before it is sent, so a message that kills the process still runs out of
	 * attempts. Each row is claimed only while still `pending`, so a run going ahead without
	 * the lock never sends what another run already took.
	 *
	 * @return list<PendingMessage>
	 */
	public function claim_due( int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `kind`, `user_id`, `payload`, `attempts` FROM %i WHERE `network_id` = %d AND `status` = %s AND `available_at` <= %s ORDER BY `id` LIMIT %d',
				PendingMessage::table(),
				get_current_network_id(),
				PendingMessage::STATUS_PENDING,
				current_time( 'mysql', true ),
				max( 1, $limit )
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Claim' );
			return array();
		}
		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		$claimed = array();
		foreach ( array_map( array( PendingMessage::class, 'from_row' ), $rows ) as $message ) {
			$updated = $wpdb->query(
				Sql::prepare(
					'UPDATE %i SET `status` = %s, `attempts` = `attempts` + 1 WHERE `id` = %d AND `status` = %s',
					PendingMessage::table(),
					PendingMessage::STATUS_SENDING,
					$message->id,
					PendingMessage::STATUS_PENDING
				)
			);
			if ( false === $updated ) {
				self::log_failure( 'Claim' );
				continue;
			}
			if ( 1 !== $updated ) {
				continue;
			}

			++$message->attempts;
			$claimed[] = $message;
		}

		return $claimed;
	}

	/**
	 * Put claimed messages back unsent, with the attempt the claim counted taken back.
	 *
	 * @param int[] $ids
	 */
	public function release( array $ids ): void {
		global $wpdb;

		$ids = array_map( 'intval', $ids );
		if ( array() === $ids ) {
			return;
		}

		$released = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `status` = %s, `attempts` = `attempts` - 1 WHERE `status` = %s AND `attempts` > 0 AND `id` IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				PendingMessage::table(),
				PendingMessage::STATUS_PENDING,
				PendingMessage::STATUS_SENDING,
				...$ids
			)
		);
		if ( false === $released ) {
			self::log_failure( 'Release' );
		}
	}

	public function delete( int $id ): void {
		global $wpdb;

		if ( false === $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `id` = %d', PendingMessage::table(), $id ) ) ) {
			self::log_failure( 'Delete' );
		}
	}

	/**
	 * Drop every message queued for a deleted account, on every network: the account is
	 * the installation's. The number removed, or null when the statement failed.
	 */
	public function delete_for_user( int $user_id ): ?int {
		global $wpdb;

		$deleted = $wpdb->query( Sql::prepare( 'DELETE FROM %i WHERE `user_id` = %d', PendingMessage::table(), $user_id ) );
		if ( false === $deleted ) {
			self::log_failure( 'Account delete' );

			return null;
		}

		return (int) $deleted;
	}

	/** Put the message back in the queue, due at `$available_at` (UTC, `Y-m-d H:i:s`). */
	public function retry( int $id, string $available_at, string $error ): void {
		$this->set_status( $id, PendingMessage::STATUS_PENDING, $available_at, $error );
	}

	/** Give up on the message. It stays until {@see self::purge_failed()} reaches it. */
	public function fail( int $id, string $error ): void {
		$this->set_status( $id, PendingMessage::STATUS_FAILED, current_time( 'mysql', true ), $error );
	}

	/** Drop the messages given up on before `$before` (UTC, `Y-m-d H:i:s`). */
	public function purge_failed( string $before ): void {
		global $wpdb;

		$purged = $wpdb->query(
			Sql::prepare(
				'DELETE FROM %i WHERE `network_id` = %d AND `status` = %s AND `available_at` < %s',
				PendingMessage::table(),
				get_current_network_id(),
				PendingMessage::STATUS_FAILED,
				$before
			)
		);
		if ( false === $purged ) {
			self::log_failure( 'Purge' );
		}
	}

	private function set_status( int $id, string $status, string $available_at, string $error ): void {
		global $wpdb;

		$updated = $wpdb->query(
			Sql::prepare(
				'UPDATE %i SET `status` = %s, `available_at` = %s, `error` = %s WHERE `id` = %d',
				PendingMessage::table(),
				$status,
				$available_at,
				$error,
				$id
			)
		);
		if ( false === $updated ) {
			self::log_failure( 'Update' );
		}
	}

	/**
	 * This network's rows in one status, oldest first.
	 *
	 * @return PendingMessage[]
	 */
	private function select_where_status( string $status, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `id`, `kind`, `user_id`, `payload`, `attempts` FROM %i WHERE `network_id` = %d AND `status` = %s ORDER BY `id` LIMIT %d',
				PendingMessage::table(),
				get_current_network_id(),
				$status,
				$limit
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			self::log_failure( 'Listing' );
			return array();
		}

		return is_array( $rows ) ? array_map( array( PendingMessage::class, 'from_row' ), $rows ) : array();
	}

	private static function log_failure( string $what ): void {
		global $wpdb;

		Logger::log_error(
			'[pending_messages] ' . $what . ' query failed.',
			array( 'error' => TableMaintenance::redact( (string) $wpdb->last_error ) )
		);
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
