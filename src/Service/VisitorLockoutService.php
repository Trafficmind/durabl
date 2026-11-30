<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Lifecycle\NetworkSites;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\VisitorLockout\LockoutSettings;
use Durabl\Plugin\VisitorLockout\PageCachePurger;

defined( 'ABSPATH' ) || exit;

/**
 * Tools → Visitor Lockout: reads and changes the lockout, and empties the caches
 * that would keep serving pages past it when it is switched on.
 */
class VisitorLockoutService {

	/** @var CachingService */
	private $caching;

	/** @var RemoteZoneService */
	private $remote;

	public function __construct( CachingService $caching, RemoteZoneService $remote ) {
		$this->caching = $caching;
		$this->remote  = $remote;
	}

	/**
	 * The switch, the message visitors are shown and when it last changed.
	 *
	 * @return array{enabled: bool, message: string, message_updated_at: ?string}
	 */
	public function get(): array {
		$updated = LockoutSettings::message_updated_at();
		return array(
			'enabled'            => LockoutSettings::enabled(),
			'message'            => LockoutSettings::message(),
			'message_updated_at' => null === $updated ? null : gmdate( 'c', $updated ),
		);
	}

	/**
	 * Change the switch, the message or both. Locking with a message that would show
	 * visitors nothing is refused, and nothing is written then.
	 *
	 * @param bool|null   $enabled
	 * @param string|null $message
	 * @return array{enabled: bool, message: string, message_updated_at: ?string}|\WP_Error
	 */
	public function update( ?bool $enabled, ?string $message ) {
		$was_enabled = LockoutSettings::enabled();
		$next        = null === $message ? LockoutSettings::message() : LockoutSettings::clean( $message );

		if ( ( null === $enabled ? $was_enabled : $enabled ) && LockoutSettings::is_blank( $next ) ) {
			return ApiError::validation( 'empty_lockout_message', __( 'Write a message for visitors before locking the website', 'durabl' ) );
		}

		if ( null !== $message && ! LockoutSettings::set_message( $next ) ) {
			Logger::log_error( 'The visitor lockout message could not be saved.' );
			return ApiError::internal( 'visitor_lockout_save_failed' );
		}
		if ( null !== $enabled && ! LockoutSettings::set_enabled( $enabled ) ) {
			Logger::log_error( 'The visitor lockout switch could not be saved.' );
			return ApiError::internal( 'visitor_lockout_save_failed' );
		}

		if ( true === $enabled && ! $was_enabled ) {
			$this->purge_caches();
		}

		return $this->get();
	}

	/**
	 * Empty the page caches and, on a site the edge caches, the edge: a copy kept in
	 * either is served without WordPress, so past the lockout. Best-effort — the
	 * lockout is on whatever a cache answers.
	 *
	 * The page caches are emptied inside every blog of the network: a cache plugin
	 * empties the pages of the blog it runs in (`rocket_clean_domain()` reads that
	 * blog's home URL, for one), while the switch is set from Network Admin, which is
	 * the main site. Past `wp_is_large_network()` only the current blog is emptied.
	 */
	private function purge_caches(): void {
		$visited = NetworkSites::each_blog(
			static function (): void {
				PageCachePurger::purge();
			},
			'visitor_lockout_purge'
		);
		if ( null === $visited ) {
			PageCachePurger::purge();
		}

		if ( ! AccessGate::feature( FeaturesState::CACHING ) || null === $this->remote->zone_id() ) {
			return;
		}
		$result = $this->caching->purge( CachingService::PURGE_TYPE_ALL, '', array() );
		if ( null === $result || is_wp_error( $result ) ) {
			Logger::log_warning( 'The edge cache could not be purged when the visitor lockout was switched on.' );
		}
	}
}
