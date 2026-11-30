<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\EdgeCoverage;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Client\PanelScope;

defined( 'ABSPATH' ) || exit;

/** Crawl Control report routing; configuration continues to follow zone binding. */
final class CrawlReportSource {

	/** Report sources; mirrored by the frontend's `hooks/useCrawlReportSource.js`. */
	public const SOURCE_AUTO  = 'auto';
	public const SOURCE_LOCAL = 'local';
	public const SOURCE_EDGE  = 'edge';

	/** What a report request may name: a concrete source, or the current default. */
	public const REQUESTABLE = array( self::SOURCE_AUTO, self::SOURCE_LOCAL, self::SOURCE_EDGE );

	/** Network coverage beyond one source: some hosts proxied, or proxy coverage unknown. */
	public const STATE_MIXED      = 'mixed';
	public const STATE_INCOMPLETE = 'incomplete';

	/** @var RemoteZoneService */
	private $remote;

	public function __construct( RemoteZoneService $remote ) {
		$this->remote = $remote;
	}

	/**
	 * Coverage describes current routing, not the historical reach of retained measurements.
	 *
	 * @return array<string,mixed>
	 */
	public function describe(): array {
		$zone    = $this->remote->zone_id();
		$network = PanelScope::reads_network();
		$summary = $network ? EdgeCoverage::summary() : null;
		$state   = self::SOURCE_LOCAL;
		$sources = array( self::SOURCE_LOCAL );
		if ( $network ) {
			if ( null === $zone ) {
				// Nothing is proxied without a zone: all-local coverage is known, whatever the
				// index holds. The blog count is kept where the index can give it.
				if ( null !== $summary ) {
					$summary['edge'] = 0;
				}
			} elseif ( null === $summary || $summary['total'] < 1 ) {
				$state = self::STATE_INCOMPLETE;
			} elseif ( $summary['edge'] === $summary['total'] ) {
				$state = self::SOURCE_EDGE;
			} elseif ( $summary['edge'] > 0 ) {
				$state = self::STATE_MIXED;
			}
			if ( self::SOURCE_EDGE === $state ) {
				$sources = array( self::SOURCE_EDGE );
			} elseif ( null !== $zone && in_array( $state, array( self::STATE_MIXED, self::STATE_INCOMPLETE ), true ) ) {
				$sources[] = self::SOURCE_EDGE;
			}
		} elseif ( null !== $this->remote->analytics_zone_id() ) {
			$state   = self::SOURCE_EDGE;
			$sources = array( self::SOURCE_EDGE );
		}

		$collection = array( 'enabled' => LiveTrafficSettingsService::crawl_collection_enabled() );

		$coverage = array(
			'state'    => $state,
			'network'  => $network,
			'complete' => self::STATE_INCOMPLETE !== $state,
			'edge'     => $network && null !== $summary ? $summary['edge'] : null,
			'total'    => $network && null !== $summary ? $summary['total'] : null,
		);

		return array(
			'source'            => self::SOURCE_EDGE === $state ? self::SOURCE_EDGE : self::SOURCE_LOCAL,
			'available_sources' => $sources,
			'coverage'          => $coverage,
			'collection'        => $collection,
			// Include membership: equal counts can describe different hosts after a flip.
			'revision'          => hash( 'sha256', (string) wp_json_encode( array( $zone, $coverage, $collection, $network ? NetworkOptions::get( EdgeCoverage::OPTION, array() ) : null ) ) ),
		);
	}

	/**
	 * Reject stale or forged selections rather than answering another source under its label.
	 *
	 * @return string|\WP_Error
	 */
	public function resolve( string $requested = self::SOURCE_AUTO ) {
		$metadata = $this->describe();
		if ( '' === $requested || self::SOURCE_AUTO === $requested ) {
			return $metadata['source'];
		}
		if ( in_array( $requested, $metadata['available_sources'], true ) ) {
			return $requested;
		}

		return ApiError::precondition(
			'crawl_report_source_changed',
			__( 'The available Crawl Control report sources have changed. Refresh the report.', 'durabl' )
		);
	}
}
