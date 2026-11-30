<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\PlatformConnection;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Reports the network's blogs to the panel in chunks.
 *
 * One **run** walks every blog once, stamping each chunk with the same
 * generation; its final chunk carries `last_chunk`, which is what authorises the
 * panel to drop the blogs the run did not report. Nothing else deletes them, so a
 * run that never finishes costs a stale row, never a missing site.
 *
 * A run is **resumable across ticks**, which is why its cursor and generation are
 * persisted rather than held in a loop: a network of thousands of blogs cannot be
 * reported inside one WP-Cron tick, and a partial run must continue where it
 * stopped instead of restarting (and never reaching the end). Only that
 * requirement makes the state worth having — the cursor is a `blog_id`
 * ({@see NetworkSitesInventory}), so resuming needs nothing else.
 *
 * The body runs under {@see \Durabl\Plugin\Cron\NetworkJobGuard} with **no
 * suppression window**: the subject is the network, so two blogs must not send
 * concurrently, but a *sequential* second tick is useful — it continues the run
 * this one left unfinished instead of waiting for tomorrow.
 */
class NetworkSitesSyncService {

	/** Recurring tick. Booked on every blog; the body deduplicates network-wide. */
	public const SYNC_HOOK = DURABL_PREFIX . 'network_sites_sync';

	/**
	 * Run state — `{generation, cursor, started_at}` — or absent when no run is in
	 * flight. Network-scoped: it describes one run for the whole network, and the
	 * blog that continues it is rarely the one that started it.
	 *
	 * Deliberately outside {@see \Durabl\Plugin\Lifecycle\NetworkOptionsMigrator::keys()},
	 * like {@see \Durabl\Plugin\Cron\NetworkJobGuard}'s markers: that list is the
	 * inventory of options that *moved* from per-blog to network scope, and this one
	 * never existed per blog — there is nothing to copy up. Teardown still reaches it,
	 * since the uninstall sweeps `sitemeta` by the plugin's key prefix.
	 */
	public const OPTION_STATE = DURABL_PREFIX . 'network_sites_sync_state';

	/**
	 * Chunks per tick. The cap is on the *tick*, not the run: a small network
	 * finishes in one chunk, and a large one continues on the next tick rather
	 * than holding a cron worker open for its whole walk.
	 */
	private const MAX_CHUNKS_PER_TICK = 5;

	/** Wall-clock budget per tick, whichever bound is reached first. */
	private const TIME_BUDGET_SECONDS = 10;

	/**
	 * When an unfinished run is abandoned and a new generation started. A run this
	 * old is not resumable in any useful sense — the composition it began reporting
	 * has moved on, and its `last_chunk` would close over blogs read a day apart.
	 */
	private const STALE_RUN_SECONDS = DAY_IN_SECONDS;

	/** @var NetworkSitesInventory */
	private $inventory;
	/** @var PlatformConnection */
	private $platform;

	public function __construct(
		NetworkSitesInventory $inventory,
		PlatformConnection $platform
	) {
		$this->inventory = $inventory;
		$this->platform  = $platform;
	}

	/**
	 * Send as much of the current run as this tick's budget allows.
	 *
	 * Single-site has no blogs to report; a disconnected install has nowhere to
	 * report them. Both leave the state untouched — a site that reconnects
	 * continues the run it had rather than losing the cursor.
	 */
	public function run(): void {
		// has_credentials() is the transport's own view of AccessGate::connected(),
		// which is what the heartbeat gates on too — asked through the connection so
		// this service never reaches into Access/ for a fact the client already owns.
		if ( ! is_multisite() || ! $this->platform->has_credentials() ) {
			return;
		}

		$state    = $this->current_run();
		$deadline = time() + self::TIME_BUDGET_SECONDS;

		for ( $chunk = 0; $chunk < self::MAX_CHUNKS_PER_TICK; $chunk++ ) {
			$sites = $this->inventory->page( $state['cursor'], NetworkSitesInventory::PAGE_SIZE );
			// A short page is the end of the walk — including the empty one a network
			// whose blog count is an exact multiple of the page size produces.
			$last = count( $sites ) < NetworkSitesInventory::PAGE_SIZE;

			try {
				$this->platform->sync_network_sites( $state['generation'], $last, $sites );
			} catch ( ApiException $e ) {
				$this->handle_failure( $e );

				return;
			}

			if ( $last ) {
				// The run closed: the next one starts from a fresh generation, so nothing
				// is left for a later tick to resume.
				NetworkOptions::delete( self::OPTION_STATE );

				return;
			}

			$state['cursor'] = (int) $sites[ count( $sites ) - 1 ]['blog_id'];
			NetworkOptions::update( self::OPTION_STATE, $state );

			if ( time() >= $deadline ) {
				return;
			}
		}
	}

	/** Book the recurring tick if it is not already scheduled. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::SYNC_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::SYNC_HOOK );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::SYNC_HOOK );
	}

	/**
	 * The run to continue, or a fresh one.
	 *
	 * The generation is the start time in seconds. It only has to be larger than
	 * the previous run's — the panel refuses a chunk stamped below what it already
	 * stored — and a clock that moved backwards is handled there, not here: that
	 * chunk is refused, {@see self::handle_failure()} drops the state, and the next
	 * tick starts a run whose generation the panel accepts.
	 *
	 * @return array{generation:int, cursor:int, started_at:int}
	 */
	private function current_run(): array {
		$stored = NetworkOptions::get( self::OPTION_STATE, array() );
		$now    = time();

		if ( is_array( $stored ) && ! empty( $stored['generation'] ) ) {
			$started = (int) ( $stored['started_at'] ?? 0 );

			if ( $started > 0 && $now - $started < self::STALE_RUN_SECONDS ) {
				return array(
					'generation' => (int) $stored['generation'],
					'cursor'     => (int) ( $stored['cursor'] ?? 0 ),
					'started_at' => $started,
				);
			}
		}

		$fresh = array(
			'generation' => $now,
			'cursor'     => 0,
			'started_at' => $now,
		);
		NetworkOptions::update( self::OPTION_STATE, $fresh );

		return $fresh;
	}

	/**
	 * Decide what a refused chunk means for the run.
	 *
	 * A `409` is the panel saying this run cannot be applied at all — the
	 * generation was overtaken, or the installation no longer counts as a network.
	 * Retrying the same cursor would be refused identically, so the state goes and
	 * the next tick starts a new run.
	 *
	 * Everything else (transport failure, `5xx`, a rate limit) is transient: the
	 * state stays, and the next tick resends the same chunk. That is safe because
	 * the panel's upsert is idempotent and the sweep only fires on `last_chunk`.
	 */
	private function handle_failure( ApiException $e ): void {
		$context = array(
			'status'  => $e->status,
			'message' => $e->getMessage(),
		);

		if ( 409 === $e->status ) {
			NetworkOptions::delete( self::OPTION_STATE );
			Logger::log_warning( 'Durabl: network sites sync refused; starting a new run.', $context );

			return;
		}

		Logger::log_warning( 'Durabl: network sites sync postponed.', $context );
	}
}
