<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\CdnStorageLapseState;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Cron\CdnAutoSync;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\VisitorLockout\PageCachePurger;

defined( 'ABSPATH' ) || exit;

/**
 * What the plugin does once the CDN storage lapses: the subscription lost its `cdn`
 * capability ({@see FeaturesState::FEATURES_REVOKED_HOOK}) or the panel reported the
 * storage `grace` or `deleted` ({@see CdnStorageLapseState::CHANGED_HOOK}).
 *
 * Switching rewriting off is not enough: a page cache keeps answering with the stored
 * copy, CDN links included, so visitors keep requesting files from a host that is about
 * to go away. This service empties the page caches of every blog once per lapse, and the
 * edge cache too when the installation may use it. The link rewriting itself is already
 * off ({@see FeatureTransitionService}).
 *
 * **Once per transition.** {@see self::OPTION_PURGED_AT} is claimed before the purge and
 * dropped by `active` or by the capability coming back, so the webhook, the heartbeat and
 * the revoke announcement describing the same lapse purge once, and the next lapse purges
 * again. Purge failures are logged and never stop the caller.
 *
 * **Silent panel.** The same purge runs once when the links stop because the panel has not
 * answered for {@see CdnStorageLapseState::SILENCE_LIMIT}, with its own marker
 * ({@see self::OPTION_SILENCE_PURGED_AT}) that the next successful heartbeat drops.
 *
 * **Restore after renewal.** Before {@see FeatureTransitionService} switches the CDN off for a
 * lost capability it calls {@see self::remember_for_restore()}. When the capability comes back
 * ({@see self::handle_granted()}) or the panel reports `active`, {@see self::restore_after_grant()}
 * binds the storage again, switches delivery (and link replacement, when it was on) back on and
 * starts the first sync. Any manual change of the CDN settings calls
 * {@see self::forget_restore_point()}, so only what the plugin itself switched off comes back.
 * The restore point is **network-scoped**, like the CDN flags it describes. A failed storage
 * call keeps it, and the hourly heartbeat retries.
 */
class CdnLapseService {

	/** Unix time of the purge done for the current lapse. **Network-scoped**, autoload `no`. */
	public const OPTION_PURGED_AT = DURABL_PREFIX . 'cdn_lapse_purged_at';

	/**
	 * Unix time of the purge done because the panel went silent
	 * ({@see CdnStorageLapseState::panel_silent()}). Separate from {@see self::OPTION_PURGED_AT}:
	 * the next successful heartbeat drops it, whatever the lapse state. **Network-scoped**,
	 * autoload `no`.
	 */
	public const OPTION_SILENCE_PURGED_AT = DURABL_PREFIX . 'cdn_silence_purged_at';

	/**
	 * What the CDN looked like when the plugin switched it off for a lost capability:
	 * `{enabled, replace_links, saved_at}`. **Network-scoped**, autoload `no`.
	 */
	public const OPTION_RESTORE = DURABL_PREFIX . 'cdn_restore_on_grant';

	/** @var CachingService */
	private $caching;
	/** @var RemoteZoneService */
	private $remote;
	/** @var CdnService */
	private $storage;
	/** @var CdnSettingsService */
	private $settings;
	/** @var CdnAutoSync */
	private $auto_sync;

	public function __construct(
		CachingService $caching,
		RemoteZoneService $remote,
		CdnService $storage,
		CdnSettingsService $settings,
		CdnAutoSync $auto_sync
	) {
		$this->caching   = $caching;
		$this->remote    = $remote;
		$this->storage   = $storage;
		$this->settings  = $settings;
		$this->auto_sync = $auto_sync;
	}

	/**
	 * Record that the CDN was on, just before the plugin switches it off for a lost
	 * capability. Not called for a manual change or for the safety switch-off on a grant.
	 */
	public static function remember_for_restore( bool $replace_links ): void {
		NetworkOptions::update(
			self::OPTION_RESTORE,
			array(
				'enabled'       => true,
				'replace_links' => $replace_links,
				'saved_at'      => time(),
			),
			false
		);
	}

	/** An administrator changed the CDN settings: nothing is restored automatically any more. */
	public static function forget_restore_point(): void {
		NetworkOptions::delete( self::OPTION_RESTORE );
		NetworkOptions::delete( CdnSettingsService::OPTION_LINKS_PENDING );
	}

	/**
	 * Purge on `grace` or `deleted`, re-arm on `active`.
	 *
	 * @param mixed $state    The new state, `''` when cleared.
	 * @param mixed $previous The previous state.
	 */
	public function handle_state_changed( $state = '', $previous = '' ): void {
		unset( $previous );

		if ( CdnStorageLapseState::ACTIVE === $state ) {
			$this->forget_purge();
			$this->restore_after_grant();
		} elseif ( CdnStorageLapseState::GRACE === $state || CdnStorageLapseState::DELETED === $state ) {
			$this->purge_once();
		}
	}

	/**
	 * Purge when the subscription lost the CDN capability.
	 *
	 * @param string[] $lost Capability keys the subscription no longer holds.
	 */
	public function handle_revoked( array $lost ): void {
		if ( in_array( FeaturesState::CDN, $lost, true ) ) {
			$this->purge_once();
		}
	}

	/**
	 * Re-arm the purge when the CDN capability is back.
	 *
	 * @param string[] $gained Capability keys the subscription holds again.
	 */
	public function handle_granted( array $gained ): void {
		if ( in_array( FeaturesState::CDN, $gained, true ) ) {
			$this->forget_purge();
			$this->restore_after_grant();
		}
	}

	/**
	 * Switch the CDN back on after a renewal, when the plugin was the one that switched it
	 * off. Runs only with a restore point and the capability; also called by the heartbeat
	 * as the retry of a restore that failed. Idempotent: the restore point is the guard, and
	 * it is read again under the lock.
	 */
	public function restore_after_grant(): void {
		if ( ! is_array( NetworkOptions::get( self::OPTION_RESTORE, false ) ) || ! AccessGate::feature( FeaturesState::CDN ) ) {
			return;
		}

		try {
			NamedLock::with_network(
				'cdn_restore',
				5,
				function (): void {
					$saved = NetworkOptions::get( self::OPTION_RESTORE, false );
					if ( is_array( $saved ) ) {
						$this->restore( $saved );
					}
				}
			);
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The CDN could not be restored after the renewal: ' . $e->getMessage() );
		}
	}

	/**
	 * Bind the storage, switch the CDN back on and start the first sync.
	 *
	 * @param array<string, mixed> $saved The restore point.
	 */
	private function restore( array $saved ): void {
		$storage = $this->storage->enable_storage();
		if ( ! is_array( $storage ) ) {
			// Keep the restore point: the next heartbeat tries again.
			Logger::log_warning( 'The CDN storage could not be bound after the renewal; the restore is retried.' );

			return;
		}

		$this->settings->set_enabled( true );

		$defer = false;
		if ( ! empty( $saved['replace_links'] ) ) {
			$result = $this->settings->set_link_replacement( true );
			$defer  = is_wp_error( $result );
		}

		$this->start_initial_sync();

		self::forget_restore_point();
		if ( $defer ) {
			// Refused until the first sync reached the edge: {@see CdnSettingsService::links_ready()}
			// switches it on when it does. Set after the forget above, which clears the marker.
			NetworkOptions::update( CdnSettingsService::OPTION_LINKS_PENDING, time(), false );
		}
		$this->forget_purge();
		CdnStorageLapseState::clear();
	}

	/**
	 * The one place that starts the first upload after a restore: a scan and a push
	 * that run whether or not auto-sync is on. A failure to arm it is logged; the
	 * restore itself has succeeded.
	 */
	private function start_initial_sync(): void {
		try {
			$this->auto_sync->start_initial_sync();
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The first CDN synchronisation could not be started after the renewal.', array( 'error' => $e->getMessage() ) );
		}
	}

	/** Whether the purge for the current silence of the panel has been done. */
	public static function silence_purged(): bool {
		return false !== NetworkOptions::get( self::OPTION_SILENCE_PURGED_AT, false );
	}

	/**
	 * Empty the caches once per silence of the panel: the CDN links stopped
	 * ({@see CdnStorageLapseState::SILENT_HOOK}), and cached pages still carry them.
	 */
	public function handle_panel_silent(): void {
		$this->purge_once( self::OPTION_SILENCE_PURGED_AT );
	}

	/** A heartbeat succeeded: the next silence of the panel purges again. */
	public static function forget_silence_purge(): void {
		if ( self::silence_purged() ) {
			NetworkOptions::delete( self::OPTION_SILENCE_PURGED_AT );
		}
	}

	private function forget_purge(): void {
		NetworkOptions::delete( self::OPTION_PURGED_AT );
	}

	/**
	 * Empty the page cache of every blog, or of the one site on a single-site install. The one
	 * purge a CDN state change makes, also used when files on the storage changed outside the
	 * plugin ({@see CdnRemoteChangesService}).
	 */
	public static function purge_page_caches(): void {
		$visited = NetworkSites::each_blog(
			static function (): void {
				PageCachePurger::purge();
			},
			'cdn_lapse_purge'
		);
		if ( null === $visited ) {
			PageCachePurger::purge();
		}
	}

	private function purge_once( string $claim = self::OPTION_PURGED_AT ): void {
		// Claim first: a second signal for the same lapse, even a concurrent one, must not purge again.
		if ( ! NetworkOptions::add( $claim, time(), false ) ) {
			return;
		}

		try {
			self::purge_page_caches();

			if ( AccessGate::feature( FeaturesState::CACHING ) && null !== $this->remote->zone_id() ) {
				$result = $this->caching->purge( CachingService::PURGE_TYPE_ALL, '', array() );
				if ( null === $result || is_wp_error( $result ) ) {
					Logger::log_warning( 'The edge cache could not be purged after the CDN storage lapsed.' );
				}
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The caches could not be purged after the CDN storage lapsed: ' . $e->getMessage() );
		}
	}
}
