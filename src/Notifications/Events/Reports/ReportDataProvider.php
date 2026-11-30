<?php

namespace Durabl\Plugin\Notifications\Events\Reports;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the figures of a scheduled report: the one seam between the sender
 * ({@see ReportSender}, which decides when a report is due and sends it) and whatever builds the numbers.
 *
 * Plug an implementation in by replacing the binding in `Plugin::init()`:
 * `$this->container->singleton( ReportDataProvider::class, … )`. It is resolved only when a report is due.
 */
interface ReportDataProvider {

	/**
	 * The figures of one report for one period.
	 *
	 * Return the fields of {@see \Durabl\Plugin\Notifications\Events\EventCatalogue::data_contract()} for `$event_id`
	 * **except** `frequency`, `period_start`, `period_end` and `report_url`, which the sender adds and which win over
	 * the same keys here: `blocked_total`, `top_rules`, `top_ips` for `report.firewall`; `requests`, `visitors`,
	 * `responses` for `report.traffic`. Source the numbers from the local tables or, at the edge, from the panel's
	 * analytics. It runs on the main site, from a cron tick: it may take a moment but must not echo or exit.
	 *
	 * @param string       $event_id `report.firewall` or `report.traffic`.
	 * @param ReportPeriod $period   The previous full period.
	 * @return array<string,mixed>|null The figures, or null when there is nothing to report: no mail, and the
	 *                                  period is not retried. A thrown error is logged and retried on the next tick.
	 */
	public function report_data( string $event_id, ReportPeriod $period ): ?array;
}
