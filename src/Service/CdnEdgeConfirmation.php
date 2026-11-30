<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\CdnFilesRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Moves pushed files from `uploaded` to `synced` once the edge serves them.
 *
 * An SFTP upload puts the bytes on the storage; the data centers pick them up only on
 * their next refresh. Pointing a public URL at the object before that is a 404 for every
 * visitor routed through a data center still behind, so the URL rewriter serves only
 * `synced` files and this class decides when a file is. The answer is the storage
 * descriptor's `synced_dc` (`GET /cdn/storage`): once **every** data center reports
 * `status: true` and a `refreshed_at` later than a file's upload, that file is confirmed.
 * A data center still refreshing, a list that is empty, malformed or missing, or a date
 * that does not parse confirms nothing — the file stays on the origin, which is the safe
 * side.
 *
 * The check runs from a one-shot event the push books when it finishes
 * ({@see self::schedule()}), re-booked while files still wait, and from the open CDN
 * tab's status poll and the auto-sync tick ({@see self::maybe_confirm()}), throttled to
 * one panel read per {@see self::CHECK_INTERVAL}.
 */
class CdnEdgeConfirmation {

	/** Delay before the first check after a push: data centers take minutes to refresh. */
	public const FIRST_CHECK_DELAY = 2 * MINUTE_IN_SECONDS;

	/** Delay between event-driven checks while files still wait. */
	public const RETRY_DELAY = 5 * MINUTE_IN_SECONDS;

	/** At most one panel read this often from the poll and the tick. */
	private const CHECK_INTERVAL = MINUTE_IN_SECONDS;

	/**
	 * How long a refresh request stands before the check asks for another. Every data
	 * center idle with a refresh older than the oldest waiting upload means the request
	 * the push sent was lost; asking on every check would restart a refresh in progress.
	 */
	private const REFRESH_INTERVAL = 15 * MINUTE_IN_SECONDS;

	/** Site transient throttling {@see self::maybe_confirm()}. */
	private const CHECKED_TRANSIENT = DURABL_PREFIX . 'cdn_confirm_checked';

	/** Site transient recording the last refresh request. */
	private const REFRESH_TRANSIENT = DURABL_PREFIX . 'cdn_refresh_requested';

	/** @var CdnFilesRepository */
	private $files;
	/** @var CdnService */
	private $cdn;
	/** @var CdnSettingsService */
	private $settings;

	public function __construct( CdnFilesRepository $files, CdnService $cdn, CdnSettingsService $settings ) {
		$this->files    = $files;
		$this->cdn      = $cdn;
		$this->settings = $settings;
	}

	/** Book the event-driven check, unless one is already booked. */
	public static function schedule( int $delay ): void {
		if ( false === wp_next_scheduled( CronRegistry::CDN_CONFIRM ) ) {
			wp_schedule_single_event( time() + $delay, CronRegistry::CDN_CONFIRM );
		}
	}

	/**
	 * Ask the data centers to refresh from the storage, and remember when, so the check
	 * does not ask again while that refresh runs. Best-effort, like the call itself.
	 */
	public function request_refresh(): void {
		set_site_transient( self::REFRESH_TRANSIENT, time(), self::REFRESH_INTERVAL );
		$this->cdn->refresh_storage();
	}

	/** The event: check, and book the next one while files still wait. */
	public function handle_event(): void {
		if ( $this->confirm() ) {
			self::schedule( self::RETRY_DELAY );
		}
	}

	/**
	 * Check, at most once per {@see self::CHECK_INTERVAL} — the open tab polls every few
	 * seconds and each check reads the panel.
	 */
	public function maybe_confirm(): void {
		if ( false !== get_site_transient( self::CHECKED_TRANSIENT ) ) {
			return;
		}
		set_site_transient( self::CHECKED_TRANSIENT, 1, self::CHECK_INTERVAL );

		try {
			$this->confirm();
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'Durabl CDN: the edge confirmation check failed.', array( 'error' => $e->getMessage() ) );
		}
	}

	/**
	 * Confirm what the edge has picked up.
	 *
	 * @return bool Whether files still wait and a later check can confirm them.
	 */
	public function confirm(): bool {
		$oldest = $this->files->oldest_uploaded_at();
		if ( null === $oldest ) {
			$this->settings->links_ready();
			return false;
		}

		// No storage to ask, or no entitlement to ask with: nothing a later check could
		// learn either. The next push books the event again.
		if ( ! CdnService::available() || ! $this->cdn->has_storage() ) {
			return false;
		}

		$storage = $this->cdn->storage();
		if ( ! is_array( $storage ) ) {
			return true;
		}

		$refreshed = self::refreshed_since( $storage['synced_dc'] ?? null );
		if ( null === $refreshed ) {
			return true;
		}

		$this->files->confirm_uploaded_before( gmdate( 'Y-m-d H:i:s', $refreshed ) );

		$oldest = $this->files->oldest_uploaded_at();
		if ( null === $oldest ) {
			$this->settings->links_ready();
			return false;
		}

		// Every data center is idle, yet none refreshed after this upload: the request
		// the push sent did not reach them. Ask again, once per window.
		$uploaded = strtotime( $oldest . ' UTC' );
		if ( false !== $uploaded && $refreshed <= $uploaded && false === get_site_transient( self::REFRESH_TRANSIENT ) ) {
			$this->request_refresh();
		}

		return true;
	}

	/**
	 * The moment every data center had refreshed by, or null when that cannot be said:
	 * the earliest `refreshed_at` of a `synced_dc` list whose every entry reports
	 * `status: true`. An empty or malformed list, an entry still refreshing and a date
	 * that does not parse all answer null.
	 *
	 * @param mixed $synced_dc
	 */
	public static function refreshed_since( $synced_dc ): ?int {
		if ( ! is_array( $synced_dc ) || array() === $synced_dc ) {
			return null;
		}

		$earliest = null;
		foreach ( $synced_dc as $dc ) {
			if ( ! is_array( $dc ) || true !== ( $dc['status'] ?? null ) || ! is_string( $dc['refreshed_at'] ?? null ) ) {
				return null;
			}

			// The panel is Go and may send nine fractional digits, which PHP 7 refuses.
			$at = strtotime( (string) preg_replace( '/(\.\d{6})\d+/', '$1', trim( $dc['refreshed_at'] ) ) );
			if ( false === $at || $at <= 0 ) {
				return null;
			}

			$earliest = null === $earliest ? $at : min( $earliest, $at );
		}

		return $earliest;
	}
}
