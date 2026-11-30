<?php

namespace Durabl\Plugin\Notifications\Events;

use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an event exists in the installation's current state (spec "Sending a site email": the dispatcher checks the
 * event is available before anything else; "Settings page": the page shows only the events available).
 *
 * - **hidden** — not released ({@see EventCatalogue::is_released()}: the contract's `released` flag; the source tree shows every
 *   event), not in this state ({@see EventCatalogue::states()}: SSL only in S3) or without the subscription the
 *   state needs ({@see EventCatalogue::subscription()}: IP address blocked in S3 without AI Bot Detection). Not shown,
 *   not sent.
 * - **locked** — shown inactive with the reason, not sent: the consent it needs is not given
 *   ({@see EventCatalogue::consent()}: Server IP blocklisted without the site reputation check).
 * - **available** — shown and sent under its switches.
 *
 * The state is read once per instance: a request asks about one state, not a new one per event.
 */
class EventAvailability {

	public const AVAILABLE = 'available';
	public const LOCKED    = 'locked';
	public const HIDDEN    = 'hidden';

	/** @var SiteState */
	private $site;

	/** @var string|null */
	private $state;

	public function __construct( SiteState $site ) {
		$this->site = $site;
	}

	/** One of {@see self::AVAILABLE}, {@see self::LOCKED}, {@see self::HIDDEN}. */
	public function of( string $id ): string {
		if ( ! EventCatalogue::is_released( $id ) ) {
			return self::HIDDEN;
		}
		if ( null === $this->state ) {
			$this->state = $this->site->current();
		}

		if ( ! in_array( $this->state, EventCatalogue::states( $id ), true ) ) {
			return self::HIDDEN;
		}
		$subscription = EventCatalogue::subscription( $id );
		if ( null !== $subscription && in_array( $this->state, $subscription['states'], true )
			&& ! FeaturesState::has_feature_current( $subscription['feature'] ) ) {
			return self::HIDDEN;
		}
		$consent = EventCatalogue::consent( $id );
		if ( null !== $consent && ! ConsentService::granted( $consent ) ) {
			return self::LOCKED;
		}

		return self::AVAILABLE;
	}

	/** Whether the event may be sent now. */
	public function sendable( string $id ): bool {
		return self::AVAILABLE === $this->of( $id );
	}
}
