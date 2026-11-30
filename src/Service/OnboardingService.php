<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Notifications\DeliveryResolver;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Settings\ScanSchedule;
use Durabl\Plugin\Tools\Ip\IpResolver;

defined( 'ABSPATH' ) || exit;

/**
 * The Dashboard's first-run checklist: which of the setup steps are done, and
 * what the local product is already doing on a fresh install.
 *
 * **A step's "done" is derived from the signal its own control writes, never
 * stored as a tick** — so the card is idempotent and re-enterable: a step done
 * elsewhere reads done here, and turning OWASP back off reopens its step. The
 * OWASP step reads the mode the WAF page edits
 * ({@see OWASPSettingsService::configured_mode()}), which is the panel's once a
 * zone is bound — the local option would then be a switch no screen reaches. The
 * scan schedule and Live Traffic steps read their own switches (schedule on with a
 * scan actually booked, every request logged). **Opening a page never completes a
 * step.** The firewall step is done while the OWASP mode is not `off` (`log` or
 * `block`; a mode the panel did not report counts as not done), and the privacy
 * step once a consent has been decided at least once — a granted or revoked answer
 * stamps its record — or once the operator chose to keep every consent off
 * ({@see self::confirm_privacy_decided()}).
 * The visitor IP turns done only on its own signal — a header a detection
 * round-trip found, or a method or trusted proxies chosen by hand.
 *
 * The first run is complete once **every non-optional step is done** — OWASP
 * blocking, the IP review, a finished scan, the privacy decisions, the firewall mode, the
 * scan schedule and Live Traffic, all of which work without an account — so the
 * verdict and the card's "N of M done" count the same steps. An operator who
 * switched the scan schedule or every-request logging off on purpose therefore
 * keeps that step open: neither is a review. Connecting is offered as an optional step and never enters it.
 *
 * State is **network-scoped** ({@see NetworkOptions}): one installation, one
 * firewall, one scanner, one checklist, rendered on the network admin's
 * Dashboard only. The option was born network-scoped, so it is deliberately
 * absent from `NetworkOptionsMigrator::keys()` (nothing to copy up) and from
 * the prime (nothing on the request path reads it); the uninstall's `sitemeta`
 * sweep reaches it by prefix.
 */
class OnboardingService {

	public const OPTION_STATE = DURABL_PREFIX . 'onboarding';

	public const STEP_OWASP        = 'owasp_block';
	public const STEP_IP_DETECTION = 'ip_detection';
	public const STEP_FIRST_SCAN   = 'first_scan';
	public const STEP_PRIVACY      = 'privacy';
	public const STEP_FIREWALL     = 'configure_firewall';
	public const STEP_SCANNER      = 'scanner_schedule';
	public const STEP_LIVE_TRAFFIC = 'live_traffic';
	public const STEP_CONNECT      = 'connect';

	/** The IP detection found the header carrying the visitor's address. */
	public const DETECTION_DETECTED = 'detected';

	/** The detection ran and found no header carrying the visitor's address (`UNKNOWN`). */
	public const DETECTION_NOT_FOUND = 'not_found';

	/** The detection could not run — the panel unreachable, or the site unreachable from it. */
	public const DETECTION_UNAVAILABLE = 'unavailable';

	/** @var FirewallStatusService */
	private $firewall;
	/** @var OWASPSettingsService */
	private $owasp;
	/** @var ScanRunsRepository */
	private $scan_runs;
	/** @var DetectProxyService */
	private $detect_proxy;
	/** @var DeliveryResolver */
	private $delivery;

	public function __construct(
		FirewallStatusService $firewall,
		OWASPSettingsService $owasp,
		ScanRunsRepository $scan_runs,
		DetectProxyService $detect_proxy,
		DeliveryResolver $delivery
	) {
		$this->firewall     = $firewall;
		$this->owasp        = $owasp;
		$this->scan_runs    = $scan_runs;
		$this->detect_proxy = $detect_proxy;
		$this->delivery     = $delivery;
	}

	/**
	 * The checklist as the Dashboard renders it: every step with its derived
	 * verdict, the first-run verdict, and what already runs.
	 *
	 * @return array{
	 *     dismissed: bool,
	 *     complete: bool,
	 *     steps: array<int, array{key: string, done: bool, optional: bool, applicable: bool}>,
	 *     running: array<string, mixed>
	 * }
	 */
	public function status(): array {
		$state      = $this->state();
		$protection = $this->firewall->protection();

		// The OWASP step follows the switch its link opens: the WAF page's mode, which
		// is the panel's once a zone is bound — the local option is then written by
		// nothing on that page. The "already working" column keeps the local mode,
		// because it describes what the local pipeline runs.
		$signals = array(
			self::STEP_OWASP        => OWASPSettingsService::OWASP_MODE_BLOCK === $this->owasp->configured_mode(),
			self::STEP_IP_DETECTION => self::ip_detection_configured(),
			self::STEP_FIRST_SCAN   => $this->first_scan_finished( $state ),
			self::STEP_PRIVACY      => self::privacy_reviewed( $state ),
			// The firewall is on while its mode is not `off`; `null` is a mode the panel
			// did not report, which proves nothing.
			self::STEP_FIREWALL     => self::firewall_enabled( $this->owasp->configured_mode() ),
			self::STEP_SCANNER      => self::scanning_decided( ScanSchedule::get() ),
			// Once the edge serves every site it records every request, and the local
			// logging mode decides nothing — Tools makes that control inert — so the
			// step cannot be left open on a mode nobody can change there.
			self::STEP_LIVE_TRAFFIC => LocalPipelineSites::PROTECTION_EDGE === $protection['protection']
				|| LiveTrafficSettingsService::MODE_ALL_TRAFFIC === LiveTrafficSettingsService::logging_mode(),
			self::STEP_CONNECT      => AccessGate::connected(),
		);

		$steps    = array();
		$complete = true;
		foreach ( $signals as $key => $signal ) {
			$done     = $signal;
			$optional = self::STEP_CONNECT === $key;
			$complete = $complete && ( $optional || $done );

			$steps[] = array(
				'key'        => $key,
				'done'       => $done,
				'optional'   => $optional,
				'applicable' => ! $done && self::applicable( $key ),
			);
		}

		return array(
			'dismissed' => $state['dismissed'],
			'complete'  => $complete,
			'steps'     => $steps,
			'running'   => $this->running( $this->firewall->owasp_mode(), $protection ),
		);
	}

	/**
	 * Close or reopen the card. Nothing else changes: the steps keep deriving
	 * from their signals whichever way it is.
	 *
	 * @return array{
	 *     dismissed: bool,
	 *     complete: bool,
	 *     steps: array<int, array{key: string, done: bool, optional: bool, applicable: bool}>,
	 *     running: array<string, mixed>
	 * } {@see self::status()}.
	 */
	public function set_dismissed( bool $dismissed ): array {
		$state              = $this->state();
		$state['dismissed'] = $dismissed;
		$this->save( $state );

		return $this->status();
	}

	/**
	 * The operator's explicit "keep everything off" on Privacy and data: every
	 * consent left as it is is an answer. Writes no consent and nothing else —
	 * only the privacy step's stamp ({@see self::latch_privacy_decided()}), which is
	 * idempotent.
	 *
	 * @return array<string, mixed> The full status.
	 */
	public function confirm_privacy_decided(): array {
		$this->latch_privacy_decided();

		return $this->status();
	}

	/**
	 * Switch the OWASP firewall to Block through {@see OWASPSettingsService::update()},
	 * the write the WAF page makes (upstream on a bound zone, locally otherwise). The
	 * write replaces all three settings, so the paranoia level and the anomaly
	 * threshold are read first and kept.
	 *
	 * @return \WP_Error|null The read's or the write's error (an unreachable or
	 *                        refusing panel), or null once the mode is stored.
	 */
	public function block_owasp(): ?\WP_Error {
		$settings = $this->owasp->get();
		if ( $settings instanceof \WP_Error ) {
			return $settings;
		}

		return $this->owasp->update(
			array(
				'mode'              => OWASPSettingsService::OWASP_MODE_BLOCK,
				'paranoia_level'    => (int) $settings['paranoia_level'],
				'anomaly_threshold' => (int) $settings['anomaly_threshold'],
			)
		);
	}

	/**
	 * Whether scan reports have someone to go to: the connected account's owner or a recipient.
	 */
	public function scan_reports_deliverable(): bool {
		return $this->delivery->reaches_anyone();
	}

	/**
	 * Whether scan report emails are on and reach someone.
	 */
	public function scan_reports_active(): bool {
		return EventSettings::is_enabled( EventCatalogue::SCAN_NEW_ISSUES ) && $this->scan_reports_deliverable();
	}

	/**
	 * Run the visitor-IP detection and classify what it found.
	 *
	 * A fresh round-trip every time — {@see DetectProxyService::initiate()}, the
	 * unthrottled call the IP Detection page's button makes — and never the
	 * scanner's {@see DetectProxyService::run_detection()}: that one replays the
	 * stored recommendation for twelve hours after any delivered round-trip, and
	 * this only runs while the review is pending, i.e. while the stored answer is
	 * empty — so a cached answer would always be the empty one, and every click
	 * inside the window would repeat the same failure without asking again.
	 *
	 * The panel calls the site back before it answers, so a delivered round-trip
	 * has already stored its result; it is read past the option cache, which this
	 * request still holds from before the callback. Any failure of the round-trip
	 * is an `unavailable` answer rather than an error: the review then stays open
	 * with its page, which can run the detection again and show why.
	 *
	 * Not consent-gated: Getting started calls it on an administrator's explicit
	 * request.
	 *
	 * @return string One of the `DETECTION_*` constants.
	 */
	public function detect_ip_source(): string {
		try {
			$result = $this->detect_proxy->initiate();
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Onboarding: visitor IP detection failed.',
				array( 'exception' => get_class( $e ) )
			);
			return self::DETECTION_UNAVAILABLE;
		}

		if ( empty( $result['delivered'] ) ) {
			return self::DETECTION_UNAVAILABLE;
		}

		$recommendation = $this->detect_proxy->get_recommendation( true );
		if ( '' === $recommendation ) {
			return self::DETECTION_UNAVAILABLE;
		}

		return 'UNKNOWN' === $recommendation ? self::DETECTION_NOT_FOUND : self::DETECTION_DETECTED;
	}

	/**
	 * What already runs on this install without an account — the card's
	 * "already working" column reads this rather than restating defaults, so an
	 * operator who turned a layer off is not told it is on.
	 *
	 * `protection` is where protection runs for the network — `local`, `edge` or
	 * `mixed` — read off the one model the dashboard score, the WAF page and the
	 * status strip read ({@see FirewallStatusService::protection()}), never the
	 * serving blog's {@see AccessGate::domain_proxied()}: the route is the network
	 * admin's, so that would be the main site's answer stated for every blog, in
	 * either direction. `local_pipeline_sites` is the count behind it, for the mixed
	 * wording. Asked unconditionally — the model re-gates on the domain gate itself
	 * ({@see LocalPipelineSites::known()}), so this surface takes the same path as
	 * the score and the WAF banner and cannot answer an unlink differently.
	 *
	 * @return array{
	 *     protection: string,
	 *     local_pipeline_sites: int,
	 *     firewall: array{owasp_mode: string},
	 *     scanner: array{schedule_enabled: bool, next_run: ?int},
	 *     live_traffic: array{logging_mode: string}
	 * }
	 *
	 * @param string                                          $owasp_mode The local OWASP mode.
	 * @param array{protection:string,local_pipeline_sites:int} $protection {@see FirewallStatusService::protection()}, read once per status.
	 */
	private function running( string $owasp_mode, array $protection ): array {
		$schedule = ScanSchedule::get();

		return $protection + array(
			'firewall'     => array(
				'owasp_mode' => $owasp_mode,
			),
			'scanner'      => array(
				'schedule_enabled' => ScanSchedule::runs_scans( $schedule ),
				'next_run'         => self::next_scan_run( $schedule ),
			),
			'live_traffic' => array(
				'logging_mode' => LiveTrafficSettingsService::logging_mode(),
			),
		);
	}

	/**
	 * Whether the operator has settled how the site is scanned: a scan booked in Automatic,
	 * or Manual, where they chose to start every scan themselves. Automatic with the
	 * schedule paused, or a custom grid with no slot, books nothing and stays open.
	 *
	 * @param array{enabled: bool, mode: string} $schedule {@see ScanSchedule::get()}.
	 */
	private static function scanning_decided( array $schedule ): bool {
		return 'manual' === $schedule['mode'] || null !== self::next_scan_run( $schedule );
	}

	/**
	 * The next booked scheduled scan, or `null` while the schedule is off, in Manual mode or
	 * books nothing — a lingering event of a disabled schedule is not a booked scan.
	 *
	 * @param array{enabled: bool, mode: string} $schedule {@see ScanSchedule::get()}.
	 */
	public static function next_scan_run( array $schedule ): ?int {
		$next_run = ScanSchedule::runs_scans( $schedule ) ? wp_next_scheduled( CronRegistry::SCAN_RUN ) : false;

		return false === $next_run ? null : (int) $next_run;
	}

	/**
	 * A scan that ran to its end. Latched into the state the first time it is
	 * seen, because retention keeps one closed run only — a later run that completes
	 * replaces the finished one, and the step must not reopen for it.
	 *
	 * @param array{dismissed: bool, first_scan_at: ?string, privacy_decided_at: ?string} $state
	 */
	private function first_scan_finished( array $state ): bool {
		if ( null !== $state['first_scan_at'] ) {
			return true;
		}

		$run = $this->scan_runs->latest_finished();
		if ( null === $run ) {
			return false;
		}

		$state['first_scan_at'] = gmdate( 'c' );
		$this->save( $state );

		return true;
	}

	/**
	 * Whether running the detection here may finish a pending step: the IP review only,
	 * and not once a detection round-trip found no header carrying the visitor's
	 * address (`UNKNOWN`). That is a fact about the server, not a failed attempt —
	 * the scan reports it as a finding — so running the detection again gives the
	 * same answer until the proxy setup changes. That review stays with its page,
	 * which shows the detected IP and the controls that fix it.
	 */
	private static function applicable( string $step ): bool {
		return self::STEP_IP_DETECTION === $step
			&& 'UNKNOWN' !== (string) NetworkOptions::get( IpResolver::OPTION_RECOMMENDATION, '' );
	}

	/**
	 * Any trace that the client-IP source was looked at: a method or trusted
	 * proxies chosen on Tools → IP Detection, or a detection round-trip that
	 * found the header carrying the visitor's address. `UNKNOWN` is a round-trip
	 * that found none — the scan reports it as a finding, so it is no answer here.
	 */
	private static function ip_detection_configured(): bool {
		$recommendation = (string) NetworkOptions::get( IpResolver::OPTION_RECOMMENDATION, '' );
		if ( '' !== $recommendation && 'UNKNOWN' !== $recommendation ) {
			return true;
		}

		$configured = array(
			NetworkOptions::get( IpResolver::OPTION_HOW_GET_IPS, IpResolver::METHOD_AUTO ),
			NetworkOptions::get( IpResolver::OPTION_TRUSTED, '' ),
			NetworkOptions::get( IpResolver::OPTION_TRUSTED_PRESET, '' ),
		);

		foreach ( $configured as $value ) {
			if ( ! empty( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the firewall is on: its OWASP mode is `log` or `block`. `null` is a mode
	 * the panel did not report, and says nothing either way.
	 */
	private static function firewall_enabled( ?string $mode ): bool {
		return null !== $mode && OWASPSettingsService::OWASP_MODE_OFF !== $mode;
	}

	/**
	 * The privacy decisions were made: a toggle was answered at least once — each
	 * write stamps `granted_at`, whichever way it went ({@see ConsentService::set()}) —
	 * or the operator chose to keep every consent off. That refusal changes no toggle
	 * and so leaves no stamp; the state keeps it ({@see self::latch_privacy_decided()}).
	 *
	 * @param array{dismissed: bool, first_scan_at: ?string, privacy_decided_at: ?string} $state
	 */
	private static function privacy_reviewed( array $state ): bool {
		if ( null !== $state['privacy_decided_at'] ) {
			return true;
		}

		$raw = NetworkOptions::get( ConsentService::OPTION_CONSENTS, array() );
		if ( ! is_array( $raw ) ) {
			return false;
		}

		foreach ( $raw as $item ) {
			if ( is_array( $item ) && ! empty( $item['granted_at'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Records that the operator decided the consents, the ones left off included.
	 */
	private function latch_privacy_decided(): void {
		$state = $this->state();
		if ( null !== $state['privacy_decided_at'] ) {
			return;
		}

		$state['privacy_decided_at'] = gmdate( 'c' );
		$this->save( $state );
	}

	/**
	 * The stored state, normalised: a corrupt or partial option reads as a
	 * fresh one. A key an earlier build wrote (`acknowledged`) is dropped on the next
	 * save.
	 *
	 * @return array{dismissed: bool, first_scan_at: ?string, privacy_decided_at: ?string}
	 */
	private function state(): array {
		$raw = NetworkOptions::get( self::OPTION_STATE, array() );
		$raw = is_array( $raw ) ? $raw : array();

		return array(
			'dismissed'          => ! empty( $raw['dismissed'] ),
			'first_scan_at'      => isset( $raw['first_scan_at'] ) && is_string( $raw['first_scan_at'] ) && '' !== $raw['first_scan_at']
				? $raw['first_scan_at']
				: null,
			'privacy_decided_at' => isset( $raw['privacy_decided_at'] ) && is_string( $raw['privacy_decided_at'] ) && '' !== $raw['privacy_decided_at']
				? $raw['privacy_decided_at']
				: null,
		);
	}

	/**
	 * Persist the normalised state.
	 *
	 * @param array{dismissed: bool, first_scan_at: ?string, privacy_decided_at: ?string} $state
	 */
	private function save( array $state ): void {
		// Not autoloaded: only the Dashboard reads it.
		NetworkOptions::update( self::OPTION_STATE, $state, false );
	}
}
