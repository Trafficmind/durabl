<?php

namespace Durabl\Plugin\Repository;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\Sql;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

/** Per-blog observations; expired or interrupted intervals never become historical policy. */
class RobotsSnapshotsRepository {

	public const MAX_SEGMENTS = 64;
	public const MAX_AGE_DAYS = 35;

	public static function table(): string {
		return Tables::name( Tables::ROBOTS_SNAPSHOTS );
	}

	/**
	 * The latest observation can name an old origin; callers must compare it strictly.
	 *
	 * @return array<string, mixed>|null
	 */
	public function latest(): ?array {
		global $wpdb;
		$row = $wpdb->get_row( Sql::prepare( 'SELECT * FROM %i WHERE ' . BlogScope::where() . ' ORDER BY `id` DESC LIMIT 1', self::table() ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Durabl: failed to read robots observations.' );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Caller holds the blog's snapshot lock. A failure closes applicability before insertion.
	 *
	 * @param array{outcome: string, http_status?: int, body?: string, source_url?: string, ttl?: int, content_type?: string} $result
	 */
	public function observe( string $origin, array $result, int $now ): void {
		global $wpdb;
		BlogScope::assert_owner( Tables::ROBOTS_SNAPSHOTS );
		$at       = gmdate( 'Y-m-d H:i:s', $now );
		$previous = $this->latest();
		$body     = (string) ( $result['body'] ?? '' );
		$hash     = 'fetched' === $result['outcome'] ? hash( 'sha256', $body ) : '';
		$until    = gmdate( 'Y-m-d H:i:s', $now + max( 0, min( 6 * HOUR_IN_SECONDS, (int) ( $result['ttl'] ?? 0 ) ) ) );
		$extend   = null !== $previous && 'fetched' === $result['outcome'] && 'fetched' === $previous['outcome']
			&& $previous['origin'] === $origin && ( $result['source_url'] ?? '' ) === $previous['source_url']
			&& $previous['body_sha256'] === $hash && $previous['valid_until'] > $at
			&& ( $previous['content_type'] ?? '' ) === ( $result['content_type'] ?? '' )
			&& $until > $at;
		if ( $extend ) {
			$this->checked_query(
				Sql::prepare( 'UPDATE %i SET `checked_at` = %s, `valid_until` = %s WHERE ' . BlogScope::where() . ' AND `id` = %d', self::table(), $at, $until, (int) $previous['id'] )
			);
			return;
		}
		$this->close_current( $now );
		$inserted = $wpdb->insert(
			self::table(),
			array(
				'blog_id'      => BlogScope::current(),
				'origin'       => $origin,
				'source_url'   => $result['source_url'] ?? '',
				'observed_at'  => $at,
				'checked_at'   => $at,
				'valid_from'   => $at,
				'valid_until'  => $until,
				'outcome'      => $result['outcome'],
				'http_status'  => $result['http_status'] ?? 0,
				'content_type' => $result['content_type'] ?? '',
				'body_sha256'  => $hash,
				'body'         => $body,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Durabl: failed to persist robots observation.' );
		}
	}

	public function close_current( int $now ): void {
		$this->checked_query(
			Sql::prepare( 'UPDATE %i SET `valid_until` = %s WHERE ' . BlogScope::where() . ' AND `valid_until` > %s', self::table(), gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $now ) )
		);
	}

	/** The most recent 64 segments bound bodies to 32 MiB, even under policy churn. */
	public function purge(): void {
		global $wpdb;
		$this->checked_query(
			Sql::prepare( 'DELETE FROM %i WHERE ' . BlogScope::where() . ' AND `checked_at` < %s ORDER BY `id` LIMIT 1000', self::table(), gmdate( 'Y-m-d H:i:s', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ) )
		);
		$id = $wpdb->get_var( Sql::prepare( 'SELECT `id` FROM %i WHERE ' . BlogScope::where() . ' ORDER BY `id` DESC LIMIT 1 OFFSET %d', self::table(), self::MAX_SEGMENTS ) );
		if ( '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Durabl: failed to bound robots history.' );
		}
		if ( null !== $id ) {
			$this->checked_query( Sql::prepare( 'DELETE FROM %i WHERE ' . BlogScope::where() . ' AND `id` <= %d ORDER BY `id` LIMIT 1000', self::table(), (int) $id ) );
		}
	}

	/**
	 * Run a prepared write.
	 *
	 * @param string|null $sql Prepared statement; null when preparing it failed.
	 * @throws \RuntimeException When the statement cannot be prepared or the write fails.
	 */
	private function checked_query( ?string $sql ): void {
		global $wpdb;
		if ( null === $sql || false === $wpdb->query( $sql ) ) {
			throw new \RuntimeException( 'Durabl: failed to update robots history.' );
		}
	}
}
