<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Scanner\DeletePolicy;
use Durabl\Plugin\Scanner\ScanExclusionMatcher;
use Durabl\Plugin\Scanner\ScanLogger;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\ScanStatus;
use Durabl\Plugin\Scanner\ScanTimer;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;

defined( 'ABSPATH' ) || exit;

abstract class AbstractCheck implements CheckInterface {

	/**
	 * Injected by ScanEngine before each run() call.
	 * Null when no time limit is in effect (e.g. unit tests).
	 *
	 * @var ScanTimer|null
	 */
	protected $timer;

	/**
	 * Run-scoped activity logger, already bound to this check's id.
	 * Injected by ScanEngine before run(); null outside a scan (e.g. unit tests),
	 * so every helper below guards on it with a null check.
	 *
	 * @var ScanLogger|null
	 */
	protected $logger;

	/**
	 * DB run ID injected by ScanEngine.  Zero when running outside a scan
	 * context (e.g. unit tests) — checks must guard on $this->run_id > 0
	 * before performing any run-scoped DB operations.
	 *
	 * @var int
	 */
	protected $run_id = 0;

	/**
	 * Live progress tracker injected by ScanEngine before run(). Long-running
	 * checks call report_progress() to surface a moving item counter; null
	 * outside a scan (e.g. unit tests), so the helper guards with a null check.
	 *
	 * @var ScanStatus|null
	 */
	protected $status;

	/** @var ScanExclusionMatcher|null */
	private $exclusions;

	/** @var DeletePolicy|null */
	private $delete_policy;

	/**
	 * Finding data for one file's Delete: what DeletePolicy allows, and why.
	 *
	 * @param string    $rel        Path relative to ABSPATH.
	 * @param bool|null $in_release Whether the official manifest of the owner lists the file; null when none is available.
	 * @param string    $owner      `plugin` or `theme` for a registered component, else empty.
	 * @return array<string,mixed>
	 */
	protected function delete_flags( string $rel, ?bool $in_release, string $owner = '' ): array {
		if ( null === $this->delete_policy ) {
			$this->delete_policy = DeletePolicy::for_site();
		}
		return $this->delete_policy->flags(
			$rel,
			array(
				'owner'      => $owner,
				'in_release' => $in_release,
			)
		);
	}

	/**
	 * Called by ScanEngine to inject the active scan timer before run().
	 * Checks that perform per-file iteration read $this->timer directly.
	 */
	public function set_timer( ?ScanTimer $timer ): void {
		$this->timer = $timer;
	}

	/**
	 * Called by ScanEngine to inject the current scan run ID before run().
	 */
	public function set_run_id( int $run_id ): void {
		$this->run_id = $run_id;
	}

	/**
	 * Called by ScanEngine to inject the run-scoped logger (already bound to
	 * this check's id) before run(). Null disables logging (e.g. unit tests).
	 */
	public function set_logger( ?ScanLogger $logger ): void {
		$this->logger = $logger;
	}

	/**
	 * Called by ScanEngine to inject the live progress tracker before run().
	 */
	public function set_status( ?ScanStatus $status ): void {
		$this->status = $status;
	}

	/**
	 * Reports within-check progress (items processed since the last report) so a
	 * long-running stage shows a live, climbing counter in the activity bar
	 * instead of appearing frozen. No-op outside a scan context.
	 *
	 * @param int      $done_delta Items processed since the previous report.
	 * @param int|null $total      Expected total for this check, when cheaply known.
	 * @param bool     $force      Persist immediately, used before pausing or completing.
	 */
	protected function report_progress( int $done_delta, ?int $total = null, bool $force = false ): void {
		if ( null !== $this->status ) {
			$this->status->report_progress( $done_delta, $total, $force );
		}
	}

	/**
	 * Records an informational event for this check.
	 *
	 * @param array<string,mixed> $context
	 */
	protected function log_info( string $event, string $message, array $context = array() ): void {
		if ( null !== $this->logger ) {
			$this->logger->info( $event, $message, $context );
		}
	}

	/**
	 * Records an error event for this check.
	 *
	 * @param array<string,mixed> $context
	 */
	protected function log_error( string $event, string $message, array $context = array() ): void {
		if ( null !== $this->logger ) {
			$this->logger->error( $event, $message, $context );
		}
	}

	/**
	 * Records a failed external-service call as a scan-log error entry — used
	 * in place of a CheckFinding when the check simply could not run because
	 * the Trafficmind platform call failed (not a security finding about the
	 * site itself). Distinguishes a transport failure (no response reached
	 * this server at all — `ApiException::$status === 0`) from a response the
	 * service actually returned, since the two point the user at different
	 * places to look. The service-side message is safe to surface verbatim:
	 * the platform's error envelope is curated for end-user display and never
	 * carries raw internal error detail.
	 *
	 * @param array<string,mixed> $context
	 */
	protected function log_api_error( string $event, string $intro, ApiException $e, array $context = array() ): void {
		$message = 0 === $e->status
			? sprintf(
				/* translators: 1: short description of what failed, 2: transport error message */
				__( '%1$s: could not connect to the Trafficmind service (%2$s). Check outbound connectivity from this server to the Trafficmind API.', 'durabl' ),
				$intro,
				$e->getMessage()
			)
			: sprintf(
				/* translators: 1: short description of what failed, 2: HTTP status code, 3: service error message */
				__( '%1$s: the service reported an error (HTTP %2$d): %3$s', 'durabl' ),
				$intro,
				$e->status,
				$e->getMessage()
			);

		$this->log_error( $event, $message, array_merge( array( 'status' => $e->status ), $context ) );
	}

	public function requires_file_index(): bool {
		return false;
	}

	public function requires_hash_checks(): bool {
		return false;
	}

	/**
	 * Wraps findings in a completed CheckRunResult (no continuation).
	 * Use this in run() implementations that finish in a single request.
	 *
	 * @param CheckFinding[] $findings
	 */
	protected function complete( array $findings ): CheckRunResult {
		return new CheckRunResult( $findings );
	}

	/**
	 * Finish without a verdict: the lookup this check depends on did not answer, so
	 * the absence of findings must not read as a clean result.
	 *
	 * @param CheckFinding[] $findings
	 */
	protected function complete_unverified( array $findings ): CheckRunResult {
		return new CheckRunResult( $findings, null, true );
	}

	protected function is_general_option_enabled( string $option_id ): bool {
		return ScanGeneral::is_enabled( $option_id );
	}

	/**
	 * The sites to visit when this check's subject belongs to a blog. One id on
	 * single-site.
	 *
	 * @return int[]
	 */
	protected function site_ids(): array {
		return ScanSites::ids();
	}

	/**
	 * The whole body of a check whose per-site inspection fits in one call: walks every
	 * site, resuming at the carried cursor.
	 *
	 * Pauses only *between* sites (the resume invariant) and always advances by one, so a
	 * spent budget cannot stall the walk. A check that pauses within a site carries its
	 * own cursor instead. A raising site is logged and skipped while others remain,
	 * and the step that skipped it completes or pauses unverified, since that site
	 * was not looked at; with one site the exception goes to `ScanEngine`, whose
	 * `check_failed` is the accurate report. See Scanner/CLAUDE.md → Multisite scope.
	 *
	 * @param  array<string, mixed>|null   $state   The check's carried state.
	 * @param  callable(): CheckFinding[]  $inspect Runs with one site as the current blog.
	 */
	protected function walk_sites( ?array $state, callable $inspect ): CheckRunResult {
		$sites            = $this->site_ids();
		$resume_at        = isset( $state['site'] ) ? (int) $state['site'] : ScanSites::first();
		$contain_failures = count( $sites ) > 1;
		$findings         = array();
		$skipped          = false;

		// Re-indexed from the cursor, so the site to resume at next step is the neighbour
		// in this list rather than a repeated search through every id.
		$queue = array_values(
			array_filter(
				$sites,
				static function ( int $id ) use ( $resume_at ): bool {
					return $id >= $resume_at;
				}
			)
		);

		foreach ( $queue as $position => $site_id ) {
			try {
				$findings = array_merge(
					$findings,
					$this->attribute_to_site( $site_id, ScanSites::within( $site_id, $inspect ) )
				);
			} catch ( \Throwable $e ) {
				if ( ! $contain_failures ) {
					throw $e;
				}

				$this->log_error(
					'site_skipped',
					sprintf(
						/* translators: 1: site id, 2: error message */
						__( 'Site %1$d could not be inspected and was skipped: %2$s', 'durabl' ),
						$site_id,
						$e->getMessage()
					),
					array( 'site' => $site_id )
				);
				$skipped = true;
			}

			$next = $queue[ $position + 1 ] ?? null;
			if ( null !== $next && null !== $this->timer && $this->timer->exceeded() ) {
				return new CheckRunResult( $findings, array( 'site' => $next ), $skipped );
			}
		}

		return $skipped ? $this->complete_unverified( $findings ) : $this->complete( $findings );
	}

	/**
	 * Stamp findings with the site they came from — a no-op on single-site. Exposed to
	 * subclasses for the one check that enters a site itself because it pauses mid-row.
	 *
	 * A finding's own `data` wins on a key collision, so a check that already named its
	 * site keeps what it set.
	 *
	 * @param  CheckFinding[] $findings
	 * @return CheckFinding[]
	 */
	protected function attribute_to_site( int $site_id, array $findings ): array {
		$attribution = ScanSites::attribution( $site_id );
		if ( empty( $attribution ) ) {
			return $findings;
		}

		foreach ( $findings as $finding ) {
			$finding->data = $attribution + $finding->data;
		}

		return $findings;
	}

	/**
	 * Builds a finding with an explicit severity (a CheckFinding::SEVERITY_*
	 * value). Use this when the severity is data-driven; prefer the named
	 * helpers below when it is fixed at the call site.
	 *
	 * @param array<string, mixed> $data Structured context data (see CheckFinding::$data).
	 */
	protected function finding( string $severity, string $type, string $title, string $description, array $data = array() ): CheckFinding {
		return new CheckFinding( $type, $severity, $title, $description, $data );
	}

	/**
	 * Builds a critical-severity finding.
	 *
	 * @param array<string, mixed> $data Structured context data (see CheckFinding::$data).
	 */
	protected function critical( string $type, string $title, string $description, array $data = array() ): CheckFinding {
		return $this->finding( CheckFinding::SEVERITY_CRITICAL, $type, $title, $description, $data );
	}

	/**
	 * Builds a high-severity finding.
	 *
	 * @param array<string, mixed> $data Structured context data (see CheckFinding::$data).
	 */
	protected function high( string $type, string $title, string $description, array $data = array() ): CheckFinding {
		return $this->finding( CheckFinding::SEVERITY_HIGH, $type, $title, $description, $data );
	}

	/**
	 * Builds a medium-severity finding.
	 *
	 * @param array<string, mixed> $data Structured context data (see CheckFinding::$data).
	 */
	protected function medium( string $type, string $title, string $description, array $data = array() ): CheckFinding {
		return $this->finding( CheckFinding::SEVERITY_MEDIUM, $type, $title, $description, $data );
	}

	/**
	 * Builds a low-severity finding.
	 *
	 * @param array<string, mixed> $data Structured context data (see CheckFinding::$data).
	 */
	protected function low( string $type, string $title, string $description, array $data = array() ): CheckFinding {
		return $this->finding( CheckFinding::SEVERITY_LOW, $type, $title, $description, $data );
	}

	protected function is_excluded( string $relative_path, string $absolute_path ): bool {
		if ( null === $this->exclusions ) {
			$this->exclusions = ScanExclusionMatcher::from_options();
		}

		return $this->exclusions->is_excluded( $relative_path, $absolute_path );
	}
}
