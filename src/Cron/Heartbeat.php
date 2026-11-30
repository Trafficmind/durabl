<?php

namespace Durabl\Plugin\Cron;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Notifications\Events\EdgeNotificationSettings;
use Durabl\Plugin\Service\InstallationMetadataService;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Hourly heartbeat that tells the platform this installation is alive.
 *
 * The job is intentionally quiet and safe for WP-Cron: send() never logs and
 * never throws. It reports an outcome so the Plugin handler can decide what, if
 * anything, belongs in the plugin logs.
 */
class Heartbeat {

	/** Recurring hourly heartbeat tick. */
	public const HEARTBEAT_HOOK = DURABL_PREFIX . 'heartbeat';

	public const OUTCOME_SENT    = 'sent';
	public const OUTCOME_SKIPPED = 'skipped';

	/** Another blog in this network already pinged inside the current window. */
	public const OUTCOME_LEASED = 'leased';

	/** External rejection (HTTP/network). Expected, not a plugin fault — never logged. */
	public const OUTCOME_FAILED = 'failed';

	/** Unexpected exception inside the job — a plugin bug worth logging. */
	public const OUTCOME_ERROR = 'error';

	/**
	 * Network transient marking that a heartbeat already went out for this network in
	 * the current window. Public so {@see \Durabl\Plugin\Lifecycle\Uninstaller}
	 * can drop it by key — the `_site_transient_` prefix keeps it out of both the
	 * plain-transient teardown and the `durabl_%` option sweep.
	 */
	public const LEASE_TRANSIENT = DURABL_PREFIX . 'heartbeat_lease';

	/**
	 * The last send that reached for the panel: `{at, outcome, status}`, for the
	 * diagnostics report. Born network-scoped and read by nothing on the request path.
	 */
	public const OPTION_LAST_ATTEMPT = DURABL_PREFIX . 'heartbeat_last_attempt';

	/**
	 * How long one network-wide send suppresses the next. Under the hourly tick, so a
	 * blog whose cron fires slightly early still keeps the network on an hourly
	 * cadence rather than skipping to the hour after.
	 */
	private const LEASE_SECONDS = 50 * MINUTE_IN_SECONDS;

	/** The claim is a transient read plus a write. */
	private const LEASE_LOCK_TIMEOUT_SECONDS = 5;

	/** @var PlatformConnection */
	private $connection;
	/** @var InstallationMetadataService */
	private $metadata;
	/** @var EdgeNotificationSettings */
	private $notifications;

	public function __construct(
		PlatformConnection $connection,
		InstallationMetadataService $metadata,
		EdgeNotificationSettings $notifications
	) {
		$this->connection    = $connection;
		$this->metadata      = $metadata;
		$this->notifications = $notifications;
	}

	/**
	 * Book the hourly heartbeat tick. Idempotent.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::HEARTBEAT_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HEARTBEAT_HOOK );
		}
	}

	/**
	 * Clear the heartbeat tick.
	 */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::HEARTBEAT_HOOK );
	}

	/**
	 * Gather metadata and POST it under the stored installation token. The notification
	 * settings ride on the heartbeat only, not on the connect exchange that shares `gather()`.
	 *
	 * @return array{outcome:string, status:int, error:string, response:array<string, mixed>|null}
	 */
	public function send(): array {
		if ( ! $this->connection->has_credentials() ) {
			return $this->result( self::OUTCOME_SKIPPED );
		}

		if ( ! $this->claim_network_lease() ) {
			return $this->result( self::OUTCOME_LEASED );
		}

		try {
			$metadata                          = $this->metadata->gather();
			$metadata['notification_settings'] = $this->notifications->payload();

			$response = $this->connection->heartbeat( $metadata );
			return $this->result( self::OUTCOME_SENT, 0, '', $response );
		} catch ( ApiException $e ) {
			return $this->result( self::OUTCOME_FAILED, $e->status, $e->getMessage() );
		} catch ( \Throwable $e ) {
			return $this->result( self::OUTCOME_ERROR, 0, $e->getMessage() );
		}
	}

	/**
	 * Claim this network's heartbeat window, so a network sends one ping per hour
	 * instead of one per blog.
	 *
	 * The tick is booked per blog — WP-Cron only runs on requests the blog itself
	 * receives, so pinning it to the main site would freeze a whole network's
	 * entitlements whenever that site is the one nobody visits. Every blog therefore
	 * keeps its own tick and they compete for one network-wide lease here.
	 *
	 * This is a **load** guard, not a correctness one: since the payload is the
	 * network's identity ({@see InstallationMetadataService::gather()}), a duplicate
	 * ping writes exactly what the previous one did. That is what makes every failure
	 * mode here benign, and why the un-serialised fallback below sends rather than
	 * skips — a missed window costs an hour of stale entitlements, an extra ping costs
	 * one request.
	 *
	 * No-op on single-site, where the one blog *is* the network.
	 */
	private function claim_network_lease(): bool {
		if ( ! is_multisite() ) {
			return true;
		}

		$claim = static function (): bool {
			if ( false !== get_site_transient( self::LEASE_TRANSIENT ) ) {
				return false;
			}

			set_site_transient( self::LEASE_TRANSIENT, time(), self::LEASE_SECONDS );

			return true;
		};

		// `?? $claim()`: a request that cannot take the lock claims unserialised (see
		// above — the worst case is one redundant, identical ping).
		return NamedLock::with_network( 'heartbeat_lease', self::LEASE_LOCK_TIMEOUT_SECONDS, $claim ) ?? $claim();
	}

	/**
	 * Drop the lease so the very next tick sends. Called where a fresh sync matters
	 * more than the cadence — right after a connect, whose one-off heartbeat would
	 * otherwise be swallowed by a window some other blog opened up to
	 * {@see self::LEASE_SECONDS} ago, leaving a just-connected network unsynced.
	 */
	public static function release_network_lease(): void {
		delete_site_transient( self::LEASE_TRANSIENT );
	}

	/**
	 * Build a normalized send outcome.
	 *
	 * @param array<string, mixed>|null $response Unwrapped heartbeat response body.
	 * @return array{outcome:string, status:int, error:string, response:array<string, mixed>|null}
	 */
	private function result( string $outcome, int $status = 0, string $error = '', ?array $response = null ): array {
		return array(
			'outcome'  => $outcome,
			'status'   => $status,
			'error'    => $error,
			'response' => $response,
		);
	}

	/**
	 * Remember how a send ended. Only a real attempt counts: a skipped tick (not
	 * connected) and a leased one (another blog sent) say nothing about the panel.
	 * The error text is not kept — it can carry a transport detail, and the HTTP
	 * status is what tells a refusal from an outage.
	 *
	 * @param array{outcome: string, status: int} $result What {@see self::send()} returned.
	 */
	public static function record_attempt( array $result ): void {
		if ( ! in_array( $result['outcome'], array( self::OUTCOME_SENT, self::OUTCOME_FAILED, self::OUTCOME_ERROR ), true ) ) {
			return;
		}

		NetworkOptions::update(
			self::OPTION_LAST_ATTEMPT,
			array(
				'at'      => time(),
				'outcome' => $result['outcome'],
				'status'  => (int) $result['status'],
			),
			false
		);
	}

	/**
	 * The last recorded attempt, or `null` before the first one.
	 *
	 * @return array{at: int, outcome: string, status: int}|null
	 */
	public static function last_attempt(): ?array {
		$attempt = NetworkOptions::get( self::OPTION_LAST_ATTEMPT, null );

		if ( ! is_array( $attempt ) || ! isset( $attempt['at'], $attempt['outcome'] ) ) {
			return null;
		}

		return array(
			'at'      => (int) $attempt['at'],
			'outcome' => (string) $attempt['outcome'],
			'status'  => (int) ( $attempt['status'] ?? 0 ),
		);
	}
}
