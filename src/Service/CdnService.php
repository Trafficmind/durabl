<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\CdnStorageLapseState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\InstallationTokenState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\CdnConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Thin proxy over {@see CdnConnection} for the CDN screens.
 *
 * The CDN storage belongs to the **installation**, not to a zone: the panel
 * resolves it from the installation token, and it is served from its own system
 * host whether or not a domain is connected. So the gate is "connected and
 * entitled to the CDN" ({@see self::available()}), never the domain gate
 * ({@see AccessGate::domain_linked()}).
 *
 * Every remote method answers null when that gate is closed or the panel could not
 * be reached, and the panel's own 4xx refusal as a `WP_Error`; the controller maps
 * null to 409 (not available) or 502 (upstream failed) and returns the refusal as
 * is. The error mapping is {@see RemoteZoneService::guard()}'s, which does not
 * depend on a zone. A caller that writes local state after a remote call does so
 * only for an array — never for null or a refusal.
 */
class CdnService {

	/** @var CdnConnection */
	private $connection;
	/** @var RemoteZoneService */
	private $remote;
	/** @var CdnSettingsService */
	private $settings;

	public function __construct( CdnConnection $connection, RemoteZoneService $remote, CdnSettingsService $settings ) {
		$this->connection = $connection;
		$this->remote     = $remote;
		$this->settings   = $settings;
	}

	/**
	 * Whether this installation may use the CDN at all: connected to an account
	 * and holding the `cdn` capability. No zone is involved.
	 */
	public static function available(): bool {
		return AccessGate::connected() && AccessGate::feature( FeaturesState::CDN );
	}

	/**
	 * The `409` answer for a closed {@see self::available()} gate, null while it is
	 * open. The controller answers a null result with it before calling the outage a
	 * 502.
	 */
	public static function unavailable_error(): ?\WP_Error {
		if ( self::available() ) {
			return null;
		}

		return ApiError::precondition(
			'cdn_not_available',
			__( 'The CDN is not available for this installation. Connect it to Trafficmind with a plan that includes the CDN.', 'durabl' )
		);
	}

	/**
	 * Aggregated CDN statistics over `$period`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function statistics( string $period ) {
		return $this->call(
			'cdn:statistics',
			function () use ( $period ) {
				return $this->connection->get_cdn_statistics( $period );
			}
		);
	}

	/**
	 * A page of CDN event-log rows (`{ data, totalCount }`) for the Events tab,
	 * filtered and paginated by `$query`. The panel scopes the log to the
	 * installation's own storage, so no storage id is sent.
	 *
	 * @param array<string, mixed> $query
	 * @return array{data: array<int, array<string, mixed>>, totalCount: int}|\WP_Error|null
	 */
	public function events( array $query ) {
		return $this->call(
			'cdn:events',
			function () use ( $query ) {
				return $this->connection->get_cdn_events( $query );
			}
		);
	}

	/**
	 * The installation's storage descriptor — SFTP credentials (`cdn_user`),
	 * per-data-center sync status (`synced_dc`) and the delivery `host` — for the
	 * Control tab. The panel is the source of truth for the credentials, so a fetch
	 * also re-syncs the locally stored SFTP credentials and delivery host
	 * ({@see CdnSettingsService::save_credentials()}) when they have drifted. Returns
	 * null when no storage is provisioned locally, the gate is closed, or the panel
	 * could not be reached, and the panel's 4xx refusal (a 404 included) as a
	 * `WP_Error` — nothing is synced then.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function storage() {
		if ( ! $this->has_storage() ) {
			return null;
		}

		$storage = $this->call(
			'cdn:storage',
			function () {
				return $this->connection->get_cdn_storage();
			}
		);

		if ( is_array( $storage ) && is_array( $storage['cdn_user'] ?? null ) ) {
			$this->settings->save_credentials(
				array_merge( $storage['cdn_user'], array( 'host' => $storage['host'] ?? '' ) )
			);
		}

		// A descriptor without the field comes from a panel that predates custom
		// hosts: it says nothing about one, so the stored state is left alone.
		if ( is_array( $storage ) && array_key_exists( 'custom_host', $storage ) ) {
			$this->settings->save_custom_host( is_array( $storage['custom_host'] ) ? $storage['custom_host'] : null );
		}

		return $storage;
	}

	/**
	 * Re-read the storage descriptor so the stored custom host status follows the
	 * panel without an admin visit — called from the hourly heartbeat. The panel
	 * moves the status on its own (DNS re-checks, certificate issuance, a host that
	 * falls back to `pending_dns`), and only an `active` host is used for asset
	 * links ({@see CdnSettingsService::storage_host()}). A no-op, with no request,
	 * while no custom host is stored. Failures are left to {@see self::storage()}'s
	 * own handling: the stored state stays as it is.
	 */
	public function refresh_custom_host(): void {
		if ( '' === $this->settings->custom_host() ) {
			return;
		}

		$this->storage();
	}

	/**
	 * Register `$label` under the site's domain as the storage's custom host
	 * (`PUT /cdn/storage/custom-host`; the panel picks the domain) and mirror the
	 * answer locally ({@see CdnSettingsService::save_custom_host()}).
	 * Returns the `custom_host` resource, null when no storage is provisioned, the
	 * gate is closed or the panel could not be reached, or the panel's 4xx refusal
	 * (an invalid host, a host another storage uses) as a `WP_Error` — nothing is
	 * stored then.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function set_custom_host( string $label ) {
		if ( ! $this->has_storage() ) {
			return null;
		}

		$custom_host = $this->call(
			'cdn:custom-host:set',
			function () use ( $label ) {
				return $this->connection->set_custom_host( $label );
			}
		);

		if ( is_array( $custom_host ) ) {
			$this->settings->save_custom_host( $custom_host );
		}

		return $custom_host;
	}

	/**
	 * Check the custom host's CNAME record now, or retry a failed certificate
	 * issuance (`POST /cdn/storage/custom-host/verify`), and mirror the answer
	 * locally. Same answers as {@see self::set_custom_host()}; a 404 refusal means
	 * no custom host is registered.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function verify_custom_host() {
		if ( ! $this->has_storage() ) {
			return null;
		}

		$custom_host = $this->call(
			'cdn:custom-host:verify',
			function () {
				return $this->connection->verify_custom_host();
			}
		);

		if ( is_array( $custom_host ) ) {
			$this->settings->save_custom_host( $custom_host );
		}

		return $custom_host;
	}

	/**
	 * Remove the storage's custom host (`DELETE /cdn/storage/custom-host`) and drop
	 * it locally, so asset links go back to the system host. The delete is not gated
	 * on the `cdn` capability upstream, so, like {@see self::delete_storage()}, it
	 * only needs a connection. Idempotent upstream. Null when not connected or the
	 * panel could not be reached, the panel's 4xx refusal as a `WP_Error`; the
	 * stored custom host is kept on either, since it may still be registered.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function delete_custom_host() {
		if ( ! AccessGate::connected() ) {
			return null;
		}

		$result = $this->remote->guard(
			'cdn:custom-host:delete',
			function () {
				return $this->connection->delete_custom_host();
			}
		);

		if ( is_array( $result ) ) {
			$this->settings->save_custom_host( null );
		}

		return $result;
	}

	/**
	 * Issue SFTP credentials for the installation's storage. On success they are
	 * persisted into the local storage option
	 * ({@see CdnSettingsService::save_credentials()}) so the background sync uses
	 * them. Returns the credential resource, null when no storage is provisioned,
	 * the gate is closed or the panel could not be reached, or the panel's 4xx
	 * refusal as a `WP_Error` — nothing is persisted then.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function generate_credentials() {
		if ( ! $this->has_storage() ) {
			return null;
		}

		$credentials = $this->call(
			'cdn:credentials:generate',
			function () {
				return $this->connection->create_cdn_user();
			}
		);

		if ( is_array( $credentials ) ) {
			$this->settings->save_credentials( $credentials );
		}

		return $credentials;
	}

	/**
	 * Revoke `$username` and reissue the SFTP credentials (the Control-tab
	 * "Refresh" action). Same answers and persistence as
	 * {@see self::generate_credentials()}.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function refresh_credentials( string $username ) {
		if ( ! $this->has_storage() || '' === $username ) {
			return null;
		}

		$credentials = $this->call(
			'cdn:credentials:refresh',
			function () use ( $username ) {
				return $this->connection->revoke_cdn_user( $username );
			}
		);

		if ( is_array( $credentials ) ) {
			$this->settings->save_credentials( $credentials );
		}

		return $credentials;
	}

	/** Whether a storage is provisioned locally (a stored storage id). */
	public function has_storage(): bool {
		return '' !== (string) ( $this->settings->get_storage()['storage_id'] ?? '' );
	}

	/**
	 * Enable CDN delivery: make sure the installation has a live storage and store
	 * it locally. The panel holds at most one live storage per installation, so the
	 * steps are, in order:
	 *
	 *   1. `GET /cdn/storage` — a live storage exists (delivery was switched off,
	 *      which keeps it, or a previous enable lost its answer): store it and reuse it;
	 *   2. on 404, `POST /cdn/storage/restore` — reattach the most recently
	 *      soft-deleted storage, files intact: store it;
	 *   3. on 404 again, `POST /cdn/storage` — a brand-new, empty storage: store it.
	 *
	 * Whichever step answers, the file table is kept only when it describes that
	 * very storage ({@see CdnSettingsService::bind_file_table()}): a restore of the
	 * storage it was synced to pushes only the delta, while a fresh storage, an older
	 * one, or a live one whose create answer was lost resets it so the next sync
	 * uploads everything.
	 *
	 * A 409 on the restore or the create means a live storage appeared meanwhile;
	 * it is read again and reused. Any other failure aborts with nothing persisted:
	 * null for a closed gate, a transport failure or a panel 5xx, and the panel's
	 * 4xx refusal as its own `WP_Error`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function enable_storage() {
		if ( ! self::available() ) {
			return null;
		}

		$found = $this->attempt(
			'cdn:get-storage',
			function () {
				return $this->connection->get_cdn_storage();
			},
			array( 404 )
		);
		if ( 404 !== $found ) {
			return $this->adopt( $found );
		}

		$restored = $this->attempt(
			'cdn:restore-storage',
			function () {
				return $this->connection->restore_storage();
			},
			array( 404, 409 )
		);
		if ( 409 === $restored ) {
			return $this->reread();
		}
		if ( 404 !== $restored ) {
			return $this->adopt( $restored );
		}

		$created = $this->attempt(
			'cdn:create-storage',
			function () {
				return $this->connection->create_storage( $this->storage_name() );
			},
			array( 409 )
		);
		// A status is answered only for an expected one, and 409 is the only one here.
		if ( is_int( $created ) ) {
			return $this->reread();
		}
		if ( ! is_array( $created ) ) {
			return $created;
		}

		// A brand-new storage id never matches the one the table describes, so this
		// resets the table and turns link replacement off.
		return $this->adopt( $created );
	}

	/**
	 * Delete the installation's storage (`DELETE /cdn/storage`), then drop the local
	 * descriptor — the Control tab's "Delete storage", never the delivery switch, which
	 * only stops the rewriting and keeps the storage for the next enable. The panel only
	 * soft-deletes the storage and keeps its files for the purge window, so the **file
	 * table is kept** — an enable within that window restores the storage and pushes
	 * only the delta. The delete is not gated on the `cdn` capability upstream, so it
	 * only needs a connection.
	 *
	 * Refused on a copy of the site ({@see InstallationTokenState::may_be_copy()}): the
	 * token resolves to the original's storage, and deleting it would stop delivery on
	 * the original.
	 *
	 * Null when not connected or the panel could not be reached, the panel's 4xx
	 * refusal as a `WP_Error`; the local descriptor is left as it is on either,
	 * since the storage may still be live.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function delete_storage() {
		if ( ! AccessGate::connected() ) {
			return null;
		}
		if ( InstallationTokenState::may_be_copy() ) {
			return self::copy_refusal();
		}

		$result = $this->remote->guard(
			'cdn:delete-storage',
			function () {
				return $this->connection->delete_storage();
			}
		);

		if ( is_array( $result ) ) {
			$this->settings->clear_storage();
		}

		return $result;
	}

	/**
	 * Release the installation's storage as part of full plugin removal. Runs while
	 * the token is still stored, before the panel disconnect
	 * ({@see \Durabl\Plugin\Lifecycle\Uninstaller::run()}). Sent whether or not a
	 * descriptor is stored locally — the delete is idempotent upstream, and a storage
	 * whose create answer was lost has no local descriptor. Best-effort: the panel
	 * also releases the storage when the installation is revoked. A no-op when not
	 * connected or on a copy of the site.
	 */
	public function delete_storage_for_uninstall(): void {
		$this->delete_storage();
	}

	/**
	 * The refusal of an action that would remove objects from, or delete, a storage this
	 * site only shares as a copy of the connected site.
	 */
	public static function copy_refusal(): \WP_Error {
		return ApiError::precondition(
			'cdn_storage_of_original',
			__( 'This site may be a copy of another connected site, so its CDN storage belongs to the original. Nothing was deleted.', 'durabl' )
		);
	}

	/**
	 * Push the storage's files to the edges — called once a sync push has drained.
	 * Fires `POST /cdn/storage/refresh`. Null when no storage is provisioned or the
	 * gate is closed; an upstream failure is null or the panel's refusal (the sync
	 * already finished locally, so the caller ignores the result).
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function refresh_storage() {
		if ( ! $this->has_storage() ) {
			return null;
		}

		return $this->call(
			'cdn:refresh-storage',
			function () {
				return $this->connection->refresh_storage();
			}
		);
	}

	/**
	 * Ask the panel to delete `$keys` (at most 100) from the storage: `POST /cdn/storage/files/purge`.
	 * The array carries `job_id` and `status`; 202 means accepted, not deleted
	 * ({@see self::purge_job_status()}).
	 *
	 * Gated on the connection only, never on the `cdn` capability or the delivery flag: removing
	 * an infected object must work for a lapsed subscription and a switched-off CDN too. Null
	 * while not connected. A panel refusal is a `WP_Error` carrying its HTTP `status`; a panel 5xx
	 * or an unreachable panel is the 502 one.
	 *
	 * @param string[] $keys
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function purge_objects( array $keys ) {
		if ( ! AccessGate::connected() ) {
			return null;
		}

		return $this->remote->read(
			'cdn:purge-objects',
			function () use ( $keys ) {
				return $this->connection->purge_files( $keys );
			}
		);
	}

	/**
	 * The state of a deletion job from {@see self::purge_objects()}: `GET /cdn/storage/files/purge/:job_id`.
	 * Same gate and answers as `purge_objects()`.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	public function purge_job_status( string $job_id ) {
		if ( ! AccessGate::connected() ) {
			return null;
		}

		return $this->remote->read(
			'cdn:purge-job',
			function () use ( $job_id ) {
				return $this->connection->purge_job( $job_id );
			}
		);
	}

	/**
	 * Gated remote call: null while {@see self::available()} is closed, otherwise
	 * `$call` inside {@see RemoteZoneService::guard()}'s error envelope.
	 *
	 * @template T
	 * @param callable():T $call
	 * @return T|\WP_Error|null
	 */
	private function call( string $context, callable $call ) {
		if ( ! self::available() ) {
			return null;
		}

		return $this->remote->guard( $context, $call );
	}

	/**
	 * One step of {@see self::enable_storage()}: `$call`'s result, the HTTP status
	 * when the panel answered one of `$expected` (the step's own branch, not a
	 * failure), or the abort answer otherwise — the panel's 4xx refusal as a
	 * `WP_Error`, null for a transport failure, a panel 5xx or any other
	 * `Throwable`. Only an unexpected failure is logged.
	 *
	 * @template T
	 * @param callable():T $call
	 * @param int[]        $expected
	 * @return T|int|\WP_Error|null
	 */
	private function attempt( string $context, callable $call, array $expected ) {
		try {
			return $call();
		} catch ( ApiException $e ) {
			if ( in_array( $e->status, $expected, true ) ) {
				return $e->status;
			}
			Logger::log_error(
				'CDN: enabling the storage failed.',
				array(
					'context' => $context,
					'http'    => $e->status,
					'message' => $e->getMessage(),
				)
			);
			return $e->is_upstream_unavailable()
				? null
				: ApiError::from_upstream( $e, 'upstream_failed', null, array( 'action' => $context ) );
		} catch ( \Throwable $e ) {
			Logger::log_error(
				'CDN: enabling the storage failed.',
				array(
					'context'   => $context,
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return null;
		}
	}

	/**
	 * The live storage a 409 reported: read it again and reuse it. Any failure of
	 * that read, a 404 included, aborts the enable.
	 *
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private function reread() {
		return $this->adopt(
			$this->attempt(
				'cdn:get-storage',
				function () {
					return $this->connection->get_cdn_storage();
				},
				array()
			)
		);
	}

	/**
	 * Store a storage the panel answered with and return it; pass any other answer
	 * of {@see self::attempt()} through unchanged.
	 *
	 * @param array<string, mixed>|int|\WP_Error|null $result
	 * @return array<string, mixed>|\WP_Error|null
	 */
	private function adopt( $result ) {
		if ( is_int( $result ) ) {
			return null;
		}
		if ( is_array( $result ) ) {
			$previous = (string) ( $this->settings->get_storage()['storage_id'] ?? '' );
			$bound    = $this->settings->save_storage( $result );
			$this->settings->bind_file_table( $bound );
			// A `deleted` state, or any state of another storage, is stale once a storage is bound
			// and must not keep the links off until the next heartbeat. A `grace` state of the same
			// storage is still true: the panel says so, and the deletion notice stays.
			if ( CdnStorageLapseState::DELETED === CdnStorageLapseState::state() || $previous !== $bound ) {
				CdnStorageLapseState::clear();
			}
		}

		return $result;
	}

	/**
	 * Storage name sent on create: the installation's plugin-instance id. The panel
	 * keys the storage off the installation, so this is only a label.
	 */
	private function storage_name(): string {
		return (string) NetworkOptions::get( TrafficmindService::OPTION_PLUGIN_INSTANCE_ID, '' );
	}
}
