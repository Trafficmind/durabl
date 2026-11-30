<?php

namespace Durabl\Plugin\Notifications\Events\Reports;

use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Report\FirewallActivityReport;
use Durabl\Plugin\Notifications\Report\WeeklyTrafficReport;

defined( 'ABSPATH' ) || exit;

/**
 * The figures of the scheduled reports, from this installation's own tables or,
 * where a report reads them, the panel's analytics.
 *
 * Each answer is the event's own `data` fields ({@see EventCatalogue::data_contract()}): one
 * typed set of figures both copies of the email are worded from (spec D2). A source that
 * cannot be read throws, so the sender tries the period again.
 */
final class LocalReportDataProvider implements ReportDataProvider {

	/** @var FirewallActivityReport */
	private $firewall;

	/** @var WeeklyTrafficReport */
	private $traffic;

	public function __construct( FirewallActivityReport $firewall, WeeklyTrafficReport $traffic ) {
		$this->firewall = $firewall;
		$this->traffic  = $traffic;
	}

	public function report_data( string $event_id, ReportPeriod $period ): ?array {
		if ( EventCatalogue::REPORT_FIREWALL === $event_id ) {
			$previous = $period->previous();

			return $this->firewall->summary( $period->start_ts(), $period->end_ts(), $previous->start_ts(), $previous->end_ts() );
		}
		if ( EventCatalogue::REPORT_TRAFFIC === $event_id ) {
			$previous = $period->previous();

			return $this->traffic->summary( $period->start_ts(), $period->end_ts(), $previous->start_ts(), $previous->end_ts() );
		}

		return null;
	}
}
