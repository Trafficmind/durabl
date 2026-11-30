<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Service\LocalPipelineSites;

defined( 'ABSPATH' ) || exit;

/**
 * The installation's state for notifications (spec "Site states"), decided for the network:
 *
 * - `S1` — no Trafficmind account connected: no owner channel, local data;
 * - `S2` — connected, no host served by the edge: the owner through the panel, local data;
 * - `S3` — at least one host served by the edge ({@see LocalPipelineSites}, the one read model of that question).
 *
 * A mixed network is S3, and {@see self::edge_only()} tells it apart where the local firewall still matters.
 */
class SiteState {

	public const S1 = EventCatalogue::STATE_S1;
	public const S2 = EventCatalogue::STATE_S2;
	public const S3 = EventCatalogue::STATE_S3;

	/** @var LocalPipelineSites */
	private $pipeline;

	public function __construct( LocalPipelineSites $pipeline ) {
		$this->pipeline = $pipeline;
	}

	public function current(): string {
		if ( ! AccessGate::connected() ) {
			return self::S1;
		}

		return $this->pipeline->coverage()['edge'] > 0 ? self::S3 : self::S2;
	}

	/** Every host is served by the edge: no local firewall runs anywhere on the network. */
	public function edge_only(): bool {
		return AccessGate::connected()
			&& LocalPipelineSites::PROTECTION_EDGE === LocalPipelineSites::protection( $this->pipeline->coverage() );
	}
}
