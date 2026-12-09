<?php

namespace Durabl\Plugin\Scanner\Notifications;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Notifications\Events\EventAvailability;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationDispatcher;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\MailerResult;
use Durabl\Plugin\Notifications\Report\ReportFacts;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Settings\ScanNotify;
use Durabl\Plugin\Service\OWASPSettingsService;
use Durabl\Plugin\Service\WafEnforcementService;

defined( 'ABSPATH' ) || exit;

/**
 * Bridges the scanner to the notification layer: it is the only subscriber to the
 * {@see SCAN_COMPLETE_HOOK} action fired by
 * {@see \Durabl\Plugin\Service\ScanRunService::close_run()} that sends a report, and the one
 * entry for a finding recorded outside a scan ({@see self::on_out_of_scan_finding()}, sent from
 * the one-shot {@see OUT_OF_SCAN_REPORT_HOOK} tick).
 *
 * The report is the `scan.new_issues` event
 * ({@see \Durabl\Plugin\Notifications\Events\EventCatalogue::SCAN_NEW_ISSUES}): its switch and
 * minimum severity are {@see EventSettings}, recipients and transport the global notification
 * settings. It is always sent **right after** the scan — there is no digest. It counts only the
 * findings it has **not announced before** at or above the minimum severity ({@see NewFindings},
 * spec D20; on the first scan every open finding is new), so a scan that finds nothing new sends
 * nothing.
 *
 * Core file changes (`core_file` findings) are left out of the report only while the
 * `scan.core_files` event is both sendable ({@see EventAvailability::sendable()}) and enabled
 * ({@see EventSettings::is_enabled()}): that event announces them, and one modified file is not
 * announced by two emails. While it is not sendable or is switched off, nothing else announces
 * them, so the report counts them like any other finding.
 *
 * Delivery, the alert limit, the template and the last-delivery status belong to
 * {@see NotificationDispatcher}; this class decides only whether the scan has something to
 * report and fills the event: the totals, what the report follows (`kind`) and up to
 * {@see self::ISSUE_ROWS} issue rows of structured facts, never a finding's sentence.
 */
class ScanNotificationDispatcher {

	/**
	 * Action fired once a scan run is closed, with `( int $run_id, string $status )`.
	 * The canonical owner of the hook name so producer and subscriber never drift.
	 */
	public const SCAN_COMPLETE_HOOK = 'durabl_scan_complete';

	/**
	 * One-shot tick that sends the report for a finding recorded outside a scan
	 * ({@see self::on_out_of_scan_finding()}), so the send never runs inside the password
	 * save that produced the finding. Booked in the **main site's** cron, whose traffic is
	 * the installation's, rather than in the cron of whichever blog served the save — an idle
	 * blog would never fire it. No arguments, so a pending event absorbs every later
	 * booking; cleared by hook name in {@see self::unschedule()}.
	 */
	public const OUT_OF_SCAN_REPORT_HOOK = DURABL_PREFIX . 'scan_notify_out_of_scan_report';

	/** The most issues one report lists. */
	private const ISSUE_ROWS = 25;

	/** The security headers a `security_header` row may name. */
	private const HEADERS = array( 'x-content-type-options', 'x-frame-options', 'referrer-policy', 'x-xss-protection', 'strict-transport-security' );

	/**
	 * The recurring digest tick this class used to book. It no longer exists; the name stays
	 * only so {@see self::unschedule()} removes an event an earlier build left booked.
	 */
	private const RETIRED_DIGEST_HOOK = DURABL_PREFIX . 'scan_notify_digest';

	/**
	 * Run statuses that count as "the scan ran to its natural end" — the only ones worth a
	 * report. A user-stopped (`stopped`) or failed run is not a completion and is ignored.
	 */
	private const FINISHED_STATUSES = array(
		ScanRun::STATUS_COMPLETE,
		ScanRun::STATUS_TIMED_OUT,
	);

	/** @var NotificationDispatcher */
	private $notifications;
	/** @var ScanSummaryBuilder */
	private $summaries;
	/** @var ScanRunsRepository */
	private $runs;
	/** @var NewFindings */
	private $findings;
	/** @var EventAvailability */
	private $availability;

	public function __construct(
		NotificationDispatcher $notifications,
		ScanSummaryBuilder $summaries,
		ScanRunsRepository $runs,
		NewFindings $findings,
		EventAvailability $availability
	) {
		$this->notifications = $notifications;
		$this->summaries     = $summaries;
		$this->runs          = $runs;
		$this->findings      = $findings;
		$this->availability  = $availability;
	}

	/**
	 * Clear the scanner's notification ticks. Called from
	 * {@see \Durabl\Plugin\Cron\CronRegistry::unschedule_all()} on deactivation/uninstall.
	 */
	public static function unschedule(): void {
		Cron::unschedule_hook( self::RETIRED_DIGEST_HOOK );
		Cron::unschedule_hook( self::OUT_OF_SCAN_REPORT_HOOK );
	}

	/**
	 * Whether a run closed with `$status` is reported by its own completion
	 * ({@see self::on_scan_complete()}). A stopped or failed run is not, so a finding
	 * added to it at close has to be reported the way an out-of-scan one is.
	 */
	public static function reports_completion( string $status ): bool {
		return in_array( $status, self::FINISHED_STATUSES, true );
	}

	/**
	 * Completion-hook subscriber: sends the run's report at once.
	 *
	 * A timed-out run that gives way to the retained complete run is not reported: it is
	 * deleted once it closes, and what it found is carried onto that run and reported from
	 * there ({@see \Durabl\Plugin\Service\ScanRunService::conclude_aborted_run()}).
	 */
	public function on_scan_complete( int $run_id, string $status ): void {
		if ( ! self::reports_completion( $status ) ) {
			return;
		}
		if ( ScanRun::STATUS_COMPLETE !== $status ) {
			$retained = $this->runs->latest_complete( $run_id );
			if ( null !== $retained && ScanStatus::holds_retained( (int) $retained->id ) ) {
				return;
			}
		}
		if ( ! EventSettings::is_enabled( EventCatalogue::SCAN_NEW_ISSUES ) ) {
			return;
		}

		$this->dispatch_run( $run_id );
	}

	/**
	 * A finding was added outside a scan — a weak password caught as it was set
	 * ({@see \Durabl\Plugin\Service\WeakPasswordFindingService}), the findings an aborted run
	 * carried onto the retained one ({@see \Durabl\Plugin\Service\ScanRunService::keep_aborted_run()}),
	 * or a malicious file background monitoring detected
	 * ({@see \Durabl\Plugin\Service\TargetedScanService}, run 0: the finding belongs to no run,
	 * and the report counts it beside the retained run's own). Reported the way a scan's own
	 * result is: off, or the finding below the minimum severity → nothing.
	 *
	 * Nothing is sent from here: this runs inside a password save, so the send waits for the
	 * main site's next cron run ({@see self::send_out_of_scan_report()}). One event is booked
	 * at a time, so a burst of findings is one report; **no cooldown beyond that** — the
	 * notification layer's alert limit is the only throttle.
	 */
	public function on_out_of_scan_finding( int $run_id, string $severity ): void {
		if ( ! EventSettings::is_enabled( EventCatalogue::SCAN_NEW_ISSUES )
			|| ! ScanNotify::passes_threshold( array( $severity => 1 ), $this->min_severity() ) ) {
			return;
		}

		ScanSites::within(
			ScanSites::main_site_id(),
			static function (): void {
				if ( false === wp_next_scheduled( self::OUT_OF_SCAN_REPORT_HOOK ) ) {
					wp_schedule_single_event( time(), self::OUT_OF_SCAN_REPORT_HOOK );
				}
			}
		);
	}

	/**
	 * {@see self::OUT_OF_SCAN_REPORT_HOOK}: send the retained run's summary — the run the
	 * finding joined ({@see ScanRunsRepository::latest_closed()}, which a stopped run can be),
	 * or the background findings alone when no run exists. Read now rather than when the
	 * report was booked, so it carries every finding added since. A summary below the minimum
	 * severity, or an event switched off meanwhile, sends nothing.
	 */
	public function send_out_of_scan_report(): void {
		if ( ! EventSettings::is_enabled( EventCatalogue::SCAN_NEW_ISSUES ) ) {
			return;
		}

		// No run yet is still reportable: background monitoring detects before a first scan.
		$run = $this->runs->latest_closed();

		$this->dispatch_run( null !== $run ? (int) $run->id : 0, true );
	}

	/**
	 * Build the summary of the findings not announced yet at or above the minimum severity, render
	 * the report and hand it to the notification layer. Returns the delivery outcome, or null when
	 * nothing was attempted (run gone, nothing new to report, or the layer held it back).
	 *
	 * The open findings at or above the minimum severity are remembered as announced after a send that
	 * went out, and also when there is nothing new (so a finding that closed and comes back is new
	 * again); a send that failed or was held back leaves the memory, and the next report announces the
	 * same findings. A finding below the minimum was not announced, so it is not remembered.
	 */
	private function dispatch_run( int $run_id, bool $out_of_scan = false ): ?MailerResult {
		// Run 0 is the background findings alone (a report with no scan behind it).
		$summary = $run_id > 0 ? $this->summaries->for_run( $run_id ) : $this->summaries->for_monitoring();
		if ( null === $summary ) {
			return null;
		}

		$min = $this->min_severity();
		// Only what the threshold lets through is remembered: a finding below it was not announced, so
		// lowering the threshold later still reports it.
		$open = array_filter(
			$this->findings->open( $run_id, null, $this->excluded_type() ),
			static function ( string $severity ) use ( $min ): bool {
				return ScanNotify::passes_threshold( array( $severity => 1 ), $min );
			}
		);
		$new  = NewFindings::fresh( NewFindings::SCOPE_ISSUES, $open );
		if ( array() === $new ) {
			NewFindings::remember( NewFindings::SCOPE_ISSUES, $open );

			return null;
		}
		$summary = $summary->with_counts( NewFindings::counts( $new ) );
		$data    = $summary->to_array();
		$data    = array_slice( $data, 0, 3, true )
			+ array( 'kind' => self::kind( $out_of_scan, $run_id ) )
			+ array_slice( $data, 3, 1, true );
		$issues  = $this->issue_rows( $this->findings->fresh_issue_rows( $run_id, $new, $this->excluded_type(), self::ISSUE_ROWS ) );
		if ( array() !== $issues ) {
			$data['issues'] = $issues;
		}
		$data['report_url'] = $summary->report_url;

		// The email is rendered and sent from the installation's own site — otherwise the same
		// report would go out in a different language, to a different list, depending on which
		// blog's tick closed the run.
		$result = ScanSites::within(
			ScanSites::main_site_id(),
			function () use ( $data ): ?MailerResult {
				return $this->notifications->dispatch( new NotificationEvent( EventCatalogue::SCAN_NEW_ISSUES, $data ) );
			}
		);
		if ( null !== $result && $result->is_sent() ) {
			NewFindings::remember( NewFindings::SCOPE_ISSUES, $open );
		}

		return $result;
	}

	/**
	 * The finding type the report leaves out: `core_file` while `scan.core_files` is both sendable
	 * and enabled, so the same file is not announced twice; none otherwise, since nothing else would
	 * announce a core file change.
	 */
	private function excluded_type(): ?string {
		return $this->availability->sendable( EventCatalogue::SCAN_CORE_FILES )
			&& EventSettings::is_enabled( EventCatalogue::SCAN_CORE_FILES )
			? CheckFinding::TYPE_CORE_FILE
			: null;
	}

	/**
	 * The minimum severity a report must reach: the `scan.new_issues` event's parameter.
	 */
	private function min_severity(): string {
		return ScanNotify::normalize_severity( (string) ( EventSettings::params( EventCatalogue::SCAN_NEW_ISSUES )['min_severity'] ?? '' ) );
	}

	/**
	 * What the report follows: a completed scan, findings added after the last scan, or background
	 * monitoring's findings with no scan behind them (run `0`).
	 */
	private static function kind( bool $out_of_scan, int $run_id ): string {
		if ( ! $out_of_scan ) {
			return 'scan';
		}

		return $run_id > 0 ? 'out_of_scan' : 'monitoring';
	}

	/**
	 * The event's issue rows: the finding's type and severity, and of its context only what names the
	 * component or the file it is about.
	 *
	 * @param array<int,array{type:string,severity:string,context:array<string,mixed>}> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function issue_rows( array $rows ): array {
		$issues = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( $row['severity'], ScanIssue::SEVERITIES, true ) || '' === $row['type'] ) {
				continue;
			}
			$context = $row['context'];
			$issue   = array(
				'severity' => $row['severity'],
				'type'     => $row['type'],
			);
			$kind    = (string) ( $context['c_type'] ?? '' );
			if ( in_array( $kind, array( 'core', 'plugin', 'theme', 'php' ), true ) ) {
				$issue['component'] = $kind;
			}
			foreach ( array(
				'name'      => 'c_name',
				'version'   => 'c_version',
				'available' => 'available',
				'path'      => 'file',
			) as $field => $key ) {
				$value = is_scalar( $context[ $key ] ?? null ) ? trim( (string) $context[ $key ] ) : '';
				if ( 'version' === $field || 'available' === $field ) {
					$value = ReportFacts::version( $value );
				}
				if ( '' !== $value ) {
					$issue[ $field ] = $value;
				}
			}
			if ( CheckFinding::TYPE_VULNERABILITY === $row['type'] && isset( $context['vulnerability_count'] ) ) {
				$issue['count'] = max( 0, (int) $context['vulnerability_count'] );
			}
			$header = (string) ( $context['header'] ?? '' );
			if ( CheckFinding::TYPE_SECURITY_HEADER === $row['type'] && in_array( $header, self::HEADERS, true ) ) {
				$issue['header'] = $header;
			}
			if ( CheckFinding::TYPE_WAF_STATUS === $row['type'] ) {
				$firewall = self::firewall_state( $context );
				if ( null !== $firewall ) {
					$issue['firewall'] = $firewall;
				}
			}
			$issues[] = $issue;
		}

		return $issues;
	}

	/**
	 * What a `waf_status` finding says, from its context: the firewall switched off, no layer
	 * inspecting requests, the OWASP firewall only logging, or the edge's OWASP firewall off.
	 *
	 * @param array<string,mixed> $context
	 */
	private static function firewall_state( array $context ): ?string {
		if ( isset( $context['disabled_by'] ) ) {
			return 'off';
		}
		$mode = (string) ( $context['owasp_mode'] ?? '' );
		if ( OWASPSettingsService::OWASP_MODE_LOG === $mode ) {
			return 'log_only';
		}
		if ( OWASPSettingsService::OWASP_MODE_OFF === $mode ) {
			return WafEnforcementService::SOURCE_REMOTE === ( $context['enforced'] ?? null ) ? 'edge_off' : 'inactive';
		}

		return null;
	}
}
