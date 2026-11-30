<?php

namespace Durabl\Plugin\QuickActions;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Service\CachingService;
use Durabl\Plugin\Service\RemoteZoneService;

defined( 'ABSPATH' ) || exit;

/**
 * Purges everything the edge holds for the bound zone — the Caching page's "Purge
 * everything", with the same two conditions: the Caching entitlement and a linked domain.
 */
class PurgeEdgeCache implements QuickAction {

	public const KEY = 'purge_edge_cache';

	/** @var CachingService */
	private $caching;

	/** @var RemoteZoneService */
	private $remote;

	public function __construct( CachingService $caching, RemoteZoneService $remote ) {
		$this->caching = $caching;
		$this->remote  = $remote;
	}

	public function key(): string {
		return self::KEY;
	}

	/**
	 * Purge the whole zone.
	 *
	 * @param array<string, mixed> $args  Unused.
	 * @param \WP_User             $actor Unused.
	 * @return array{status: string, report: array<string, mixed>}|\WP_Error
	 */
	public function run( array $args, \WP_User $actor ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed
		if ( ! AccessGate::feature( FeaturesState::CACHING ) ) {
			return ApiError::entitlement( 'quick_action_caching_required', __( 'Purging the edge cache needs a subscription that includes Caching', 'durabl' ), FeaturesState::CACHING );
		}

		$zone = $this->remote->zone_or_error();
		if ( is_wp_error( $zone ) ) {
			return $zone;
		}

		$result = $this->caching->purge( CachingService::PURGE_TYPE_ALL, '', array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( null === $result ) {
			// The service has logged the cause.
			return ApiError::upstream( 'quick_action_purge_failed' );
		}

		return array(
			'status' => ActionJournal::STATUS_SUCCESS,
			'report' => array(),
		);
	}
}
