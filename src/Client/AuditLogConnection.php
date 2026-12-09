<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * The audit log history the platform keeps for an installation whose live subscription
 * grants {@see \Durabl\Plugin\Access\FeaturesState::AUDIT_LOG_HISTORY}: two years of
 * the records this site keeps for its retention period
 * ({@see \Durabl\Plugin\Service\ActionLogsService::retention_days()}). The panel
 * answers 403 without that capability.
 */
class AuditLogConnection extends AbstractConnection {

	/**
	 * Stores a batch of at most 100 records: `POST /plugin/v1/audit-log`. A record sent
	 * again is stored once (its `source` and `id` name it). The panel takes a record's
	 * JSON of at most 32 KiB as received, which
	 * {@see \Durabl\Plugin\Service\ActionLogsShipper} guarantees, measured the way the
	 * body is encoded (`ApiClient` sends JSON with `JSON_UNESCAPED_UNICODE`).
	 *
	 * @param array<int, array{source: string, id: int, created_at: string, categories: string[], search: string, record: array<string, mixed>}> $records
	 */
	public function push( array $records ): void {
		$this->client->post( '/audit-log', array( 'records' => $records ) );
	}

	/**
	 * One page of the stored records, newest first: `GET /plugin/v1/audit-log`. Each
	 * item is `{source, id, record}`, `record` as this site sent it. `from` and `to`
	 * (RFC 3339) are required. Pages are linked by cursor: `$cursor` is the
	 * `next_cursor` of the page before, `null` for the newest page; the panel counts
	 * no total. A read the panel finds too broad for its limits is a 400.
	 *
	 * @param array{from: string, to: string, category?: string, search?: string, source?: string} $filters
	 * @return array{items: array<int, array<string, mixed>>, next_cursor: ?string}
	 */
	public function events( array $filters, ?string $cursor, int $limit ): array {
		$query = $filters + array(
			'limit'  => $limit,
			'cursor' => $cursor,
		);

		$response = $this->client->get(
			'/audit-log',
			array_filter(
				$query,
				static function ( $value ): bool {
					return null !== $value && '' !== $value;
				}
			)
		);

		$payload = $response['payload'] ?? null;
		if ( ! is_array( $payload ) || ! is_array( $payload['items'] ?? null ) ) {
			throw new ApiException( 'Trafficmind answered an audit log page without its items.', 502 );
		}

		$next = $payload['next_cursor'] ?? null;

		return array(
			'items'       => array_values( $payload['items'] ),
			'next_cursor' => is_string( $next ) && '' !== $next ? $next : null,
		);
	}
}
