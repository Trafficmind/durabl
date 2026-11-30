<?php

namespace Durabl\Plugin\Client;

defined( 'ABSPATH' ) || exit;

/**
 * CDN endpoints under `/plugin/v1/cdn/*`. The storage belongs to the
 * **installation**, not to a zone: the panel resolves it from the installation
 * token, so no route carries a zone id or a storage id. The surface is the
 * aggregated statistics behind the CDN overview and activity blocks, the
 * Events-tab audit log (`cdn/events/logs`), the storage descriptor
 * (`cdn/storage`, carrying the SFTP credentials, the data-center sync status and
 * the delivery `host`) with its lifecycle calls, the storage's custom host
 * (`cdn/storage/custom-host`), and the SFTP credential mutations (`cdn/user`).
 * ApiException propagates; callers map it.
 *
 * The paths are not `/zones/…`, so {@see PanelScope} adds no caller scope to them.
 */
class CdnConnection extends AbstractConnection {

	/**
	 * Aggregated CDN statistics over `$period`.
	 * Fires `GET /plugin/v1/cdn/statistics?period=…`.
	 *
	 * The controller forwards the platform payload verbatim; the frontend
	 * projects the fields it needs. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cdn_statistics( string $period ): array {
		return $this->zone_get( '/cdn/statistics', array( 'period' => $period ) );
	}

	/**
	 * A page of CDN event-log rows for the installation's storage.
	 * Fires `GET /plugin/v1/cdn/events/logs?…`.
	 *
	 * Mirrors the platform request 1:1 — the filters (`action_type`, `filename`),
	 * the `period` window (same enum as the statistics) and react-admin pagination (`_start`, `_end`, `_sort`, `_order`) query keys.
	 * There is no `storage_id`: the panel scopes the log to the installation's own
	 * storage. The paginated envelope (`payload.items` +
	 * `payload.pagination.total`) is normalised to `{ data, totalCount }`.
	 * ApiException propagates.
	 *
	 * `filename` is the panel's own spelling and is carried unchanged from the
	 * REST route: its decoder matches case-insensitively but not across an
	 * underscore, and an unknown query key is dropped without an error — so a
	 * `file_name` here fails open, returning an unfiltered page while the table
	 * claims a search was applied.
	 *
	 * @param array<string, mixed> $query
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}
	 */
	public function get_cdn_events( array $query ): array {
		return $this->get_paginated_list( '/cdn/events/logs', $query );
	}

	/**
	 * The installation's live storage descriptor: `id`, `name`, `files_count`,
	 * `bytes_total`, the refresh and purge dates, the SFTP credentials
	 * (`cdn_user`), the per-data-center sync status (`synced_dc`), the system
	 * delivery `host` and the `custom_host` resource (null when none is
	 * registered). Fires `GET /plugin/v1/cdn/storage`.
	 *
	 * A **404** means the installation has no live storage; it propagates as an
	 * `ApiException` like every other failure, so the caller can tell "none" from
	 * an outage by its status.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cdn_storage(): array {
		return $this->zone_get( '/cdn/storage' );
	}

	/**
	 * Create the installation's storage. Fires `POST /plugin/v1/cdn/storage` with
	 * the storage name (a label only). Answers 201 with the credential resource
	 * (`username`, `password`, `storage_id`, `sftp_host`, `sftp_port`, `host`); a
	 * **409** means a live storage already exists. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function create_storage( string $name ): array {
		return $this->resource( $this->client->post( '/cdn/storage', array( 'name' => $name ) ) );
	}

	/**
	 * Release the installation's storage. Fires `DELETE /plugin/v1/cdn/storage`.
	 * The panel soft-deletes it and keeps its files for the purge window, so a
	 * later {@see self::restore_storage()} brings it back intact. Idempotent:
	 * no storage is a success. The only CDN route the panel does not gate on the
	 * `cdn` capability, so a lapsed installation can still release its storage.
	 * ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function delete_storage(): array {
		return $this->payload( $this->client->delete( '/cdn/storage' ) );
	}

	/**
	 * Reattach the installation's most recently soft-deleted storage, files intact.
	 * Fires `POST /plugin/v1/cdn/storage/restore`. Answers the credential resource
	 * (with `host`); a **404** means nothing is restorable, a **409** that a live
	 * storage already exists. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function restore_storage(): array {
		return $this->resource( $this->client->post( '/cdn/storage/restore' ) );
	}

	/**
	 * Push the storage's files to the edges after a sync.
	 * Fires `POST /plugin/v1/cdn/storage/refresh`. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function refresh_storage(): array {
		return $this->payload( $this->client->post( '/cdn/storage/refresh' ) );
	}

	/**
	 * Ask the panel to delete objects from the installation's storage.
	 * Fires `POST /plugin/v1/cdn/storage/files/purge` with `{paths}` (1 to 100 storage-relative
	 * keys). Answers 202 `{job_id, status}`: the request is accepted, not carried out. Not gated
	 * on the `cdn` capability upstream, so a lapsed installation can still remove files. A
	 * **400** means the panel refused the paths, a **404** that the installation has no live
	 * storage. ApiException propagates.
	 *
	 * @param string[] $paths
	 * @return array<string, mixed>
	 */
	public function purge_files( array $paths ): array {
		return $this->resource( $this->client->post( '/cdn/storage/files/purge', array( 'paths' => array_values( $paths ) ) ) );
	}

	/**
	 * The state of one deletion job. Fires `GET /plugin/v1/cdn/storage/files/purge/{job_id}`.
	 * Answers `{job_id, status: pending|done|failed|cancelled, attempts, updated_at}`; a **404**
	 * means no such job for this installation (or no live storage). ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function purge_job( string $job_id ): array {
		return $this->resource( $this->client->get( '/cdn/storage/files/purge/' . rawurlencode( $job_id ) ) );
	}

	/**
	 * One page of the storage's file changes. Fires `GET /plugin/v1/cdn/storage/changes?cursor=&limit=`.
	 * Answers `{items: [{path, state: present|absent, size_bytes?, content_md5}], next_cursor, has_more}`:
	 * one item per path with its current state, in change order. An empty `$cursor` starts a
	 * reconcile walk (live files first); a page with no rows returns the request cursor. `$limit`
	 * is 1 to 1000. A **400** means the cursor is not valid, a **402** or **403** that the
	 * installation lacks the `cdn` capability. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function storage_changes( ?string $cursor, int $limit ): array {
		return $this->resource(
			$this->client->get(
				'/cdn/storage/changes',
				array_filter(
					array(
						'cursor' => $cursor,
						'limit'  => $limit,
					),
					static function ( $value ): bool {
						return null !== $value && '' !== $value;
					}
				)
			)
		);
	}

	/**
	 * Register `<$label>.<site domain>` as the storage's custom host; the panel
	 * picks the domain (the storage read's `custom_host_domain`). Fires
	 * `PUT /plugin/v1/cdn/storage/custom-host` with `{label}`. Answers the
	 * `custom_host` resource (`host`, `label`, `mode`, `cname_target`, `status`,
	 * `error_code`, `error`, `checked_at`, `expires_at`). The same host as the
	 * current one changes nothing; another host replaces it and starts as
	 * `pending_dns`. A **400** is a label or host the panel refuses, a **404** no
	 * live storage, a **409** a host another storage already uses. ApiException
	 * propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function set_custom_host( string $label ): array {
		return $this->resource( $this->client->put( '/cdn/storage/custom-host', array( 'label' => $label ) ) );
	}

	/**
	 * Check the custom host's CNAME record now, and retry a failed certificate
	 * issuance. Fires `POST /plugin/v1/cdn/storage/custom-host/verify`. Answers the
	 * `custom_host` resource; a **404** means no custom host is registered.
	 * ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function verify_custom_host(): array {
		return $this->resource( $this->client->post( '/cdn/storage/custom-host/verify' ) );
	}

	/**
	 * Remove the storage's custom host; links go back to the system host. Fires
	 * `DELETE /plugin/v1/cdn/storage/custom-host`. Idempotent: no custom host is a
	 * success. Not gated on the `cdn` capability upstream, so a lapsed installation
	 * can still turn it off. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function delete_custom_host(): array {
		return $this->payload( $this->client->delete( '/cdn/storage/custom-host' ) );
	}

	/**
	 * Issue SFTP credentials for the installation's storage.
	 * Fires `POST /plugin/v1/cdn/user` with no body. Answers 201 with the
	 * credential resource (`username`, `password`, `storage_id`, `sftp_host`,
	 * `sftp_port`, `host`). ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function create_cdn_user(): array {
		return $this->resource( $this->client->post( '/cdn/user' ) );
	}

	/**
	 * Revoke `$username` and reissue the storage's SFTP credentials.
	 * Fires `PUT /plugin/v1/cdn/user/revoke/{username}` with no body. Answers the
	 * refreshed credential resource; a 404 means the username is not this
	 * storage's. ApiException propagates.
	 *
	 * @return array<string, mixed>
	 */
	public function revoke_cdn_user( string $username ): array {
		return $this->resource( $this->client->put( '/cdn/user/revoke/' . rawurlencode( $username ) ) );
	}
}
