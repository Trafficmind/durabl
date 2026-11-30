<?php

namespace Durabl\Plugin\Scanner\Notifications;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Notifications\Events\AlertLimiter;
use Durabl\Plugin\Notifications\Events\EventCatalogue;
use Durabl\Plugin\Notifications\Events\EventSettings;
use Durabl\Plugin\Notifications\Events\NotificationDispatcher;
use Durabl\Plugin\Notifications\Events\NotificationEvent;
use Durabl\Plugin\Notifications\Report\ReportFacts;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Reputation\ReputationStore;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Service\ConsentService;

defined( 'ABSPATH' ) || exit;

/**
 * The scanner's three run-bound notification events besides the report: `scan.failed`,
 * `scan.core_files` and `scan.ip_blocklisted`.
 *
 * One subscriber of {@see ScanNotificationDispatcher::SCAN_COMPLETE_HOOK}, so a closed run is
 * the only trigger and no job is booked. It runs in the scan's own request (a loopback step or a
 * cron tick), never one a visitor waits for, so it sends inline like the report does. Each event
 * checks its own switch first; a switched-off event costs one read of the settings option.
 *
 * - `scan.failed`: a run that `failed` or `timed_out`. A run the user stopped is not a failure.
 * - `scan.core_files`: a run that closed with `core_file` findings **not announced before**
 *   ({@see NewFindings}, spec D20), carrying their count and a bounded list of file facts. A run that
 *   gives way to the retained complete run is skipped, like the report: its findings are carried there.
 * - `scan.ip_blocklisted`: fired when a **new provider** lists the server address (or the listed address
 *   changes), not on every scan that finds it listed — the Spam Check finding keeps saying so. Only with
 *   the site reputation consent, which the check needs anyway. The memory is {@see self::OPTION_LISTING};
 *   it is read from the run's own reputation snapshot, so a run whose Spam Check did not answer (consent
 *   off, panel unreachable) neither fires nor resets it.
 */
class ScanEventNotifier {

	/**
	 * The listing last announced: `array{ip:string, sources:string[]}` — the listed address and the
	 * providers listing it. A provider that drops off leaves it, so listing again is new. Network-scoped,
	 * never autoloaded. (`{listed, ip}` of an earlier build reads as "every current provider known".)
	 */
	public const OPTION_LISTING = DURABL_PREFIX . 'notify_server_ip_listing';

	/** The most changed files one alert lists. */
	private const CORE_FILE_ROWS = 25;

	/** The most reputation providers one alert lists. */
	private const CHECK_ROWS = 50;

	/** @var NotificationDispatcher */
	private $notifications;
	/** @var ScanRunsRepository */
	private $runs;
	/** @var AlertLimiter */
	private $limiter;
	/** @var NewFindings */
	private $findings;

	public function __construct(
		NotificationDispatcher $notifications,
		ScanRunsRepository $runs,
		AlertLimiter $limiter,
		NewFindings $findings
	) {
		$this->notifications = $notifications;
		$this->runs          = $runs;
		$this->limiter       = $limiter;
		$this->findings      = $findings;
	}

	/**
	 * Completion-hook subscriber.
	 */
	public function on_scan_complete( int $run_id, string $status ): void {
		if ( $this->is_failure( $status ) && EventSettings::is_enabled( EventCatalogue::SCAN_FAILED ) ) {
			$this->send_failed( $status );
		}

		if ( EventSettings::is_enabled( EventCatalogue::SCAN_CORE_FILES )
			&& ScanNotificationDispatcher::reports_completion( $status )
			&& ! $this->gives_way( $run_id, $status ) ) {
			$this->send_core_files( $run_id );
		}

		if ( EventSettings::is_enabled( EventCatalogue::SCAN_IP_BLOCKLISTED )
			&& ConsentService::granted( ConsentService::AGREEMENT_SITE_REPUTATION ) ) {
			$this->check_listing( $run_id );
		}
	}

	private function is_failure( string $status ): bool {
		return ScanRun::STATUS_FAILED === $status || ScanRun::STATUS_TIMED_OUT === $status;
	}

	/**
	 * A timed-out run the retained complete run replaces is deleted a moment later; what it
	 * found is carried onto the retained run and reported from there.
	 */
	private function gives_way( int $run_id, string $status ): bool {
		if ( ScanRun::STATUS_COMPLETE === $status ) {
			return false;
		}
		$retained = $this->runs->latest_complete( $run_id );

		return null !== $retained && ScanStatus::holds_retained( (int) $retained->id );
	}

	private function send_failed( string $status ): void {
		$this->notifications->dispatch(
			new NotificationEvent(
				EventCatalogue::SCAN_FAILED,
				array(
					'status'     => $status,
					'reason'     => ScanRun::STATUS_TIMED_OUT === $status ? 'time_limit' : 'internal_error',
					'scanned_at' => gmdate( 'Y-m-d H:i:s' ),
					'report_url' => ScanReportLink::mail_url(),
				)
			)
		);
	}

	/**
	 * Announce the core file changes not announced before. Remembered after a send that went out, and when
	 * nothing is new (so a file restored and changed again is new); a failed or held-back send is repeated
	 * by the next scan.
	 */
	private function send_core_files( int $run_id ): void {
		$open  = $this->findings->open( $run_id, CheckFinding::TYPE_CORE_FILE );
		$fresh = NewFindings::fresh( NewFindings::SCOPE_CORE_FILES, $open );
		$count = count( $fresh );
		if ( $count < 1 ) {
			NewFindings::remember( NewFindings::SCOPE_CORE_FILES, $open );
			return;
		}
		if ( ! $this->limiter->would_allow( EventCatalogue::SCAN_CORE_FILES ) ) {
			return;
		}

		$rows    = $this->findings->fresh_rows( $run_id, CheckFinding::TYPE_CORE_FILE, $fresh, self::CORE_FILE_ROWS );
		$data    = array( 'files_count' => $count );
		$version = ReportFacts::version( $this->core_version( $rows ) );
		if ( '' !== $version ) {
			$data['version'] = $version;
		}
		$files = $this->core_files( $rows );
		if ( array() !== $files ) {
			$data['files'] = $files;
		}
		$data['scanned_at'] = gmdate( 'Y-m-d H:i:s' );
		$data['report_url'] = ScanReportLink::mail_url();

		$result = $this->notifications->dispatch( new NotificationEvent( EventCatalogue::SCAN_CORE_FILES, $data ) );
		if ( null !== $result && $result->is_sent() ) {
			NewFindings::remember( NewFindings::SCOPE_CORE_FILES, $open );
		}
	}

	/**
	 * The WordPress version the scan checked, or the current one as a fallback.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 */
	private function core_version( array $rows ): string {
		foreach ( $rows as $row ) {
			$version = (string) ( $row['context']['c_version'] ?? '' );
			if ( '' !== $version ) {
				return $version;
			}
		}

		return (string) get_bloginfo( 'version' );
	}

	/**
	 * Structured file facts only: no finding sentence, which belongs to the scan page.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @return array<int,array<string,mixed>>
	 */
	private function core_files( array $rows ): array {
		$files = array();
		foreach ( $rows as $row ) {
			$context  = $row['context'];
			$path     = (string) ( $context['file'] ?? '' );
			$severity = (string) ( $row['severity'] ?? '' );
			if ( '' === $path || ! in_array( $severity, ScanIssue::SEVERITIES, true ) ) {
				continue;
			}

			$missing = ! empty( $context[ CheckFinding::DATA_MISSING_FILE ] );
			$kind    = 'modified';
			if ( $missing ) {
				$kind = 'missing';
			} elseif ( ! empty( $context['no_backup'] ) ) {
				$kind = 'unverified';
			} elseif ( isset( $context['in_release'] ) && false === $context['in_release'] ) {
				$kind = 'unknown';
			}

			$file = array(
				'path'     => $path,
				'severity' => $severity,
				'kind'     => $kind,
			);
			if ( ! $missing ) {
				$real = (string) ( $context['real_file'] ?? '' );
				$stat = CheckFinding::file_stat( '' !== $real ? $real : ABSPATH . $path );
				if ( '' !== $stat ) {
					list( $size, $modified ) = array_map( 'intval', explode( ':', $stat, 2 ) );
					$file['size']            = $size;
					$file['modified']        = gmdate( 'Y-m-d H:i:s', $modified );
				}
			}
			$files[] = $file;
		}

		return $files;
	}

	/**
	 * Compare this run's Spam Check answer with the listing last announced and announce a new provider.
	 *
	 * The memory follows the answer: a provider that drops off is forgotten at once (so listing again is new),
	 * a new one is remembered only after a send that went out, so a failed or dropped mail is announced again
	 * by the next scan; a crash between send and write may repeat it.
	 */
	private function check_listing( int $run_id ): void {
		$snapshot = ReputationStore::get( ScanSettings::CHECK_SPAM_CHECK );
		if ( null === $snapshot || (int) ( $snapshot['run_id'] ?? 0 ) !== $run_id ) {
			return;
		}

		$lists = $this->listed_sources( $snapshot );
		$ips   = array_values( array_filter( (array) ( $snapshot['listed_ips'] ?? array() ), 'is_string' ) );
		$ip    = $ips[0] ?? '';
		$known = $this->announced( $ip, $lists );
		$still = array_values( array_intersect( $known, $lists ) );
		$fresh = array_values( array_diff( $lists, $known ) );

		if ( array() === $fresh ) {
			$this->remember_listing( $ip, $still );
			return;
		}
		if ( ! $this->limiter->would_allow( EventCatalogue::SCAN_IP_BLOCKLISTED ) ) {
			return;
		}

		// The address is optional: a result that names none leaves the key out.
		$data   = array(
			'blocklists' => $lists,
			'checks'     => $this->checks( $snapshot ),
			'scanned_at' => gmdate( 'Y-m-d H:i:s' ),
			'report_url' => ScanReportLink::mail_url(),
		);
		$result = $this->notifications->dispatch(
			new NotificationEvent( EventCatalogue::SCAN_IP_BLOCKLISTED, '' === $ip ? $data : array( 'server_ip' => $ip ) + $data )
		);

		$this->remember_listing( $ip, null !== $result && $result->is_sent() ? $lists : $still );
	}

	/**
	 * The providers already announced for `$ip`: none for another address.
	 *
	 * @param string[] $lists The providers listing it now.
	 * @return string[]
	 */
	private function announced( string $ip, array $lists ): array {
		$state = NetworkOptions::get( self::OPTION_LISTING, array() );
		if ( ! is_array( $state ) || (string) ( $state['ip'] ?? '' ) !== $ip ) {
			return array();
		}
		if ( ! isset( $state['sources'] ) ) {
			// The earlier `{listed, ip}` shape: a listed address was announced with whatever lists it.
			return ! empty( $state['listed'] ) ? $lists : array();
		}

		return array_values( array_filter( (array) $state['sources'], 'is_string' ) );
	}

	/**
	 * Store the listing as announced, unless it is already stored.
	 *
	 * @param string[] $sources
	 */
	private function remember_listing( string $ip, array $sources ): void {
		$state = array(
			'ip'      => array() === $sources ? '' : $ip,
			'sources' => $sources,
		);
		if ( NetworkOptions::get( self::OPTION_LISTING, null ) === $state ) {
			return;
		}
		NetworkOptions::update( self::OPTION_LISTING, $state, false );
	}

	/**
	 * Every source the run consulted with its answer, as the event carries it.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return array<int,array{name:string,status:string}>
	 */
	private function checks( array $snapshot ): array {
		$checks = array();
		foreach ( (array) ( $snapshot['sources'] ?? array() ) as $source ) {
			if ( ! is_array( $source ) || ! is_string( $source['name'] ?? null ) || '' === $source['name'] ) {
				continue;
			}
			$status = 'clean';
			if ( ! empty( $source['listed'] ) ) {
				$status = 'listed';
			} elseif ( ! empty( $source['failed'] ) ) {
				$status = 'unchecked';
			}
			$checks[] = array(
				'name'   => $source['name'],
				'status' => $status,
			);
			if ( count( $checks ) >= self::CHECK_ROWS ) {
				break;
			}
		}

		return $checks;
	}

	/**
	 * Names of the sources that flagged the address.
	 *
	 * @param array<string,mixed> $snapshot
	 * @return string[]
	 */
	private function listed_sources( array $snapshot ): array {
		$names = array();
		foreach ( (array) ( $snapshot['sources'] ?? array() ) as $source ) {
			if ( is_array( $source ) && ! empty( $source['listed'] ) && is_string( $source['name'] ?? null ) ) {
				$names[] = $source['name'];
			}
		}

		return $names;
	}
}
