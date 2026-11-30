<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Client\RobotsSnapshotFetcher;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\RobotsSnapshotsRepository;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/** Background-only observation, independent of robots enforcement and report reads. */
class RobotsSnapshotService {

	public const CRON_HOOK = DURABL_PREFIX . 'robots_snapshot';

	/** A tick this soon after the last check is a duplicate, not the next hourly one. */
	private const RECHECK_AFTER = 30 * MINUTE_IN_SECONDS;

	/** @var RobotsSnapshotsRepository */
	private $snapshots;
	/** @var RobotsSnapshotFetcher */
	private $fetcher;

	public function __construct( RobotsSnapshotsRepository $snapshots, RobotsSnapshotFetcher $fetcher ) {
		$this->snapshots = $snapshots;
		$this->fetcher   = $fetcher;
	}

	public static function register_hooks(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run' ) );
		// Repair missing bookings even when the plugin version has not changed.
		add_action( 'init', array( __CLASS__, 'schedule' ), 11 );
	}

	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::CRON_HOOK );
	}

	public static function run(): void {
		try {
			NamedLock::with(
				'robots_snapshot',
				0,
				static function (): void {
					( new self( new RobotsSnapshotsRepository(), new RobotsSnapshotFetcher() ) )->refresh();
				}
			);
		} catch ( \Throwable $error ) {
			// No downloaded body, URL, resolver error or visitor metadata belongs in logs.
			Logger::log_warning( 'Durabl: robots snapshot refresh failed.' );
		}
	}

	/** The cron callback is the only production caller; GET reports never invoke it. */
	public function refresh(): void {
		$this->snapshots->purge();
		$origin = RobotsSnapshotFetcher::configured_origin();
		$latest = $this->snapshots->latest();
		if ( ! $this->collection_active() || '' === $origin ) {
			$this->snapshots->close_current( time() );
			return;
		}
		if ( null !== $latest && $latest['origin'] === $origin && self::is_duplicate_tick( $latest, time() ) ) {
			return;
		}
		// A renamed site must not retain the previous host's still-live policy.
		if ( null !== $latest && $latest['origin'] !== $origin ) {
			$this->snapshots->close_current( time() );
		}
		try {
			$result = $this->fetcher->fetch( $origin );
		} catch ( \Throwable $error ) {
			// Unexpected transport failures also terminate the previous policy's interval.
			$result = array(
				'outcome' => 'fetch_failed',
				'ttl'     => 0,
			);
		}
		// Consent or proxy state may have changed while the bounded HTTP fetch ran.
		if ( ! $this->collection_active() || RobotsSnapshotFetcher::configured_origin() !== $origin ) {
			$this->snapshots->close_current( time() );
			return;
		}
		$this->snapshots->observe( $origin, $result, time() );
		$this->snapshots->purge();
	}

	/**
	 * Skip only a duplicate tick (a cron lock handover, a double booking): one
	 * soon after the last check, while that snapshot outlives the next hourly
	 * tick. An hour-long gate measured from the end of the fetch skipped about
	 * every other regular tick — the next one runs on the original schedule —
	 * and a policy with a short max-age then lapsed into unknown hours.
	 *
	 * @param array<string,mixed> $latest
	 */
	private static function is_duplicate_tick( array $latest, int $now ): bool {
		$checked = strtotime( (string) ( $latest['checked_at'] ?? '' ) . ' UTC' );
		$until   = strtotime( (string) ( $latest['valid_until'] ?? '' ) . ' UTC' );

		return false !== $checked && false !== $until
			&& $checked > $now - self::RECHECK_AFTER
			&& $until > $now + HOUR_IN_SECONDS;
	}

	protected function collection_active(): bool {
		return LiveTrafficSettingsService::crawl_collection_enabled() && ! AccessGate::domain_proxied();
	}
}
