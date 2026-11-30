<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Model\ScanPathQueueItem;
use Durabl\Plugin\Model\ScanRun;
use Durabl\Plugin\Repository\ScanIncrementalFindingsRepository;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanPathQueueRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;

defined( 'ABSPATH' ) || exit;

/**
 * Lifecycle and read layer of incremental findings.
 *
 * A finding is keyed by the ignore-rule identity, so the incremental pipeline,
 * the full scan and ignore rules all agree on what "the same issue" is. It moves
 * only on positive evidence about the file's current state:
 *
 * - a malicious verdict creates, confirms or reactivates it;
 * - it is resolved only as `clean` (verdict on the current bytes), `known`
 *   (official checksum) or `deleted` (absence proven by ScanPathPolicy);
 * - leaving the monitoring scope only sets `monitored = 0` — a policy change is
 *   not remediation, and the row stays active;
 * - ignore rules never change it: they are applied when reading.
 *
 * The full scan never resolves an incremental finding: an unchanged malicious
 * file is not re-scanned by the local engine and its issue disappears with the
 * old run, so "absent from the latest run" proves nothing. A completed full scan
 * only re-queues the active paths for a fresh targeted verdict.
 */
class IncrementalFindingsService {

	/**
	 * Action fired with the file's `rel_path` once a finding turns `active` (new, or back
	 * after being resolved): the CDN takes the file off its storage.
	 */
	public const FINDING_ACTIVATED_HOOK = DURABL_PREFIX . 'incremental_finding_activated';

	/** Resolved rows are kept this long, then purged. */
	public const RESOLVED_TTL_SECONDS = 30 * 86400;

	/** Most active rows the read layer considers. */
	public const READ_LIMIT = 5000;

	/** Most malware issues of a run read to hide what it already lists. */
	private const FULL_SCAN_IDENTITY_PAGE = 1000;

	/**
	 * Site transient caching {@see notice_summary()}. Listed in the uninstaller's
	 * site-transient purge.
	 */
	public const NOTICE_TRANSIENT = DURABL_PREFIX . 'incremental_notice';

	/** How stale the notice may be after a detection, a resolution or an ignore. */
	public const NOTICE_TTL_SECONDS = 60;

	/**
	 * The shape of a {@see notice_summary()} watermark, for whoever takes one back from
	 * a request. Fixed width — the id is padded to 20 digits, `bigint unsigned`'s
	 * width — so string order is time-then-id order.
	 */
	public const WATERMARK_PATTERN = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\|\d{20}$/';

	/** @var ScanIncrementalFindingsRepository */
	private $findings;
	/** @var ScanPathQueueRepository */
	private $queue;
	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanIssuesRepository */
	private $issues;

	public function __construct(
		ScanIncrementalFindingsRepository $findings,
		ScanPathQueueRepository $queue,
		ScanIgnoreRuleService $ignore_rules,
		ScanRunsRepository $runs,
		ScanIssuesRepository $issues
	) {
		$this->findings     = $findings;
		$this->queue        = $queue;
		$this->ignore_rules = $ignore_rules;
		$this->runs         = $runs;
		$this->issues       = $issues;
	}

	/**
	 * Records a malicious verdict for the bytes just analysed. Always written,
	 * whatever the ignore rules say.
	 *
	 * @param string $engine         ScanIncrementalFinding::ENGINE_*.
	 * @param string $content_sha256 SHA-256 of the analysed bytes.
	 * @return bool False when the finding could not be stored (no identity, DB error).
	 */
	public function record_malicious( CheckFinding $finding, string $rel_path, string $engine, string $content_sha256, int $now ): bool {
		$identity = $this->ignore_rules->identity_hash( $finding );
		if ( null === $identity ) {
			return false;
		}

		$at     = $this->datetime( $now );
		$fields = array(
			'rel_path'          => $rel_path,
			'rel_path_hash'     => md5( $rel_path ),
			'type'              => $finding->type,
			'severity'          => $finding->severity,
			'engine'            => $engine,
			'content_sha256'    => $content_sha256,
			'short_message'     => mb_substr( $finding->title, 0, 500 ),
			'long_message'      => $finding->description,
			'context'           => (string) wp_json_encode( $finding->data ),
			'monitored'         => 1,
			'last_confirmed_at' => $at,
			'updated_at'        => $at,
		);

		$existing = $this->findings->find_by_identity( $identity );
		if ( null === $existing ) {
			$stored = $this->findings->insert(
				$fields + array(
					'identity_hash' => $identity,
					'status'        => ScanIncrementalFinding::STATUS_ACTIVE,
					'detected_at'   => $at,
					'created_at'    => $at,
				)
			);
			if ( $stored ) {
				$this->announce_active( $rel_path );
			}
			return $stored;
		}

		if ( ScanIncrementalFinding::STATUS_RESOLVED === $existing->status ) {
			$fields += array(
				'status'      => ScanIncrementalFinding::STATUS_ACTIVE,
				'resolution'  => null,
				'resolved_at' => null,
				'detected_at' => $at,
			);
		}
		$stored = $this->findings->update( $existing->id, $fields );
		if ( $stored && ScanIncrementalFinding::STATUS_RESOLVED === $existing->status ) {
			$this->announce_active( $rel_path );
		}
		return $stored;
	}

	private function announce_active( string $rel_path ): void {
		do_action( self::FINDING_ACTIVATED_HOOK, $rel_path ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Whether recording this verdict is worth a report: no active finding holds its identity
	 * (it is new, or was resolved and is back — confirming an active one, as the reconcile
	 * pass does, is not news), and Scan Results would show it: no ignore rule hides these
	 * bytes and the latest closed run, the one the report describes, does not list it already.
	 * Asked before {@see self::record_malicious()}, which makes it active.
	 *
	 * @param string $content_sha256 SHA-256 of the analysed bytes.
	 */
	public function is_reportable_detection( CheckFinding $finding, string $content_sha256 ): bool {
		$identity = $this->ignore_rules->identity_hash( $finding );
		if ( null === $identity ) {
			return false;
		}

		$existing = $this->findings->find_by_identity( $identity );
		if ( null !== $existing && ScanIncrementalFinding::STATUS_ACTIVE === $existing->status ) {
			return false;
		}

		$rules = $this->ignore_rules->ignored_rules( array( $identity ) );
		if ( array_key_exists( $identity, $rules ) && self::rule_hides( $rules[ $identity ], $content_sha256 ) ) {
			return false;
		}

		$run = $this->runs->latest_closed();

		return ! isset( $this->full_scan_identities( null !== $run ? $run->id : null )[ $identity ] );
	}

	/** One active finding by id, for the file actions of Scan Results; null when gone or resolved. */
	public function find_active( int $id ): ?ScanIncrementalFinding {
		$finding = $this->findings->find( $id );

		return null !== $finding && ScanIncrementalFinding::STATUS_ACTIVE === $finding->status ? $finding : null;
	}

	/**
	 * Resolves the active findings on one file, by the hash of its relative path, because the
	 * file itself was repaired (`known`) or deleted (`deleted`) from a finding's action. Nothing
	 * is left active for the next pass to re-list: a finding of a file that is gone or official
	 * again must not outlive the action.
	 */
	public function resolve_file( string $rel_path_hash, string $resolution, int $now ): bool {
		return null !== $this->findings->resolve_by_path( $rel_path_hash, $resolution, $this->datetime( $now ) );
	}

	/** The current bytes were analysed and are clean. */
	public function resolve_clean( string $rel_path, int $now ): bool {
		return $this->resolve( $rel_path, ScanIncrementalFinding::RESOLUTION_CLEAN, $now );
	}

	/** The current bytes match the official release. */
	public function resolve_known( string $rel_path, int $now ): bool {
		return $this->resolve( $rel_path, ScanIncrementalFinding::RESOLUTION_KNOWN, $now );
	}

	/** Absence was proven by ScanPathPolicy::confirm_missing() for an in-scope path. */
	public function resolve_deleted( string $rel_path, int $now ): bool {
		return $this->resolve( $rel_path, ScanIncrementalFinding::RESOLUTION_DELETED, $now );
	}

	/** The path left the monitoring scope; its active findings stay active. */
	public function mark_unmonitored( string $rel_path, int $now ): bool {
		return null !== $this->findings->set_monitored_by_path( md5( $rel_path ), false, $this->datetime( $now ) );
	}

	/** A verdict was reached for the path again, so it is back in scope. */
	public function mark_monitored( string $rel_path, int $now ): bool {
		return null !== $this->findings->set_monitored_by_path( md5( $rel_path ), true, $this->datetime( $now ) );
	}

	/**
	 * `durabl_scan_complete` observer: after a complete full scan, queue every
	 * active incremental path for a fresh targeted verdict. Resolves nothing.
	 */
	public function on_full_scan_complete( int $run_id, string $status ): void {
		if ( ScanRun::STATUS_COMPLETE !== $status ) {
			return;
		}
		try {
			$after = 0;
			$full  = true;
			while ( $full ) {
				$paths = $this->findings->active_paths_after( $after, ScanIncrementalFindingsRepository::CHUNK );
				if ( empty( $paths ) ) {
					break;
				}
				$after = (int) max( array_keys( $paths ) );
				$full  = count( $paths ) === ScanIncrementalFindingsRepository::CHUNK;
				$this->queue->enqueue( array_values( $paths ), ScanPathQueueItem::SOURCE_RECONCILE, time() );
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Incremental scan: re-queuing active findings after a full scan failed.',
				array(
					'run_id'    => $run_id,
					'exception' => get_class( $e ),
				)
			);
		}
	}

	/**
	 * The visible findings — minus those `$run_id` reports as a `new` issue (listed
	 * beside them, with actions; no run, nothing to subtract) and those an applicable
	 * ignore rule hides — as Scan Results lists them beside that run's issues:
	 * `items` narrowed by severity and area, in the list's order (severity, newest
	 * first); `counts_by_component` over the whole visible set, in the shape of
	 * ScanIssuesRepository::count_by_component(). One read serves both.
	 *
	 * The rows come without `long_message` (see {@see with_messages()}), and `truncated`
	 * says the read stopped at READ_LIMIT, so the list and the counts are of the most
	 * severe findings only.
	 *
	 * @return array{items:ScanIncrementalFinding[],counts_by_component:array<string,array<string,int>>,truncated:bool}
	 */
	public function results( ?int $run_id, ?string $severity = null, ?string $component = null ): array {
		$counts  = ScanIssue::empty_component_counts();
		$items   = array();
		$visible = $this->visible( $run_id );
		foreach ( $visible['items'] as $finding ) {
			$area = $finding->component();
			if ( isset( $counts[ $area ][ $finding->severity ] ) && 'total' !== $finding->severity ) {
				++$counts[ $area ][ $finding->severity ];
				++$counts[ $area ]['total'];
			}
			if ( ( null === $severity || $severity === $finding->severity ) && ( null === $component || $component === $area ) ) {
				$items[] = $finding;
			}
		}

		return array(
			'items'               => $items,
			'counts_by_component' => $counts,
			'truncated'           => $visible['truncated'],
		);
	}

	/**
	 * Severity → count of the visible findings, the set Scan Results lists beside `$run_id`'s
	 * issues — what a scan report adds to the run's own counts so a finding detected between
	 * scans is reported like one a scan found.
	 *
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	public function visible_severity_counts( ?int $run_id ): array {
		$counts = array_fill_keys( ScanIssue::SEVERITIES, 0 );
		foreach ( $this->visible( $run_id )['items'] as $finding ) {
			if ( isset( $counts[ $finding->severity ] ) ) {
				++$counts[ $finding->severity ];
			}
		}

		return $counts;
	}

	/**
	 * Fills in `long_message` of findings read by {@see results()}, for the rows a response shows.
	 *
	 * @param ScanIncrementalFinding[] $findings
	 */
	public function with_messages( array $findings ): void {
		$ids = array();
		foreach ( $findings as $finding ) {
			$ids[] = $finding->id;
		}
		$messages = $this->findings->long_messages( $ids );
		foreach ( $findings as $finding ) {
			$finding->long_message = $messages[ $finding->id ] ?? $finding->long_message;
		}
	}

	/**
	 * Ignore one active finding from Scan Results ({@see ScanIgnoreRuleService::ignore_monitoring_finding()}).
	 *
	 * @param string $status ScanIssue::STATUS_IGNORED or STATUS_IGNORED_UNTIL.
	 * @return ScanIssue|\WP_Error
	 */
	public function ignore( int $id, string $status ) {
		$finding = $this->findings->find( $id );
		if ( null === $finding || ScanIncrementalFinding::STATUS_ACTIVE !== $finding->status ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}
		return $this->ignore_rules->ignore_monitoring_finding( $finding, $status );
	}

	/**
	 * What the admin notice for background detections states: the panel's own count and
	 * a watermark naming the newest of those findings, so a dismissal can tell "seen"
	 * from "new". Cached network-wide for NOTICE_TTL_SECONDS — it is read on every
	 * network-admin page, and the findings are the installation's.
	 *
	 * The count is the visible set (`visible()` against the latest closed run, the one
	 * Scan Results shows), never `active_counts()`: that one also
	 * counts findings the operator ignored, which would keep the notice up for good while
	 * the page it links to lists nothing. One visible finding is one file — the pipeline
	 * records only malware findings, keyed by the file.
	 *
	 * The watermark is `detected_at|id` and not the id alone: a resolved finding that turns
	 * malicious again keeps its row and gets a new `detected_at`, and must count as new.
	 *
	 * @return array{count:int,watermark:string}
	 */
	public function notice_summary(): array {
		$cached = get_site_transient( self::NOTICE_TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['count'], $cached['watermark'] ) ) {
			return array(
				'count'     => (int) $cached['count'],
				'watermark' => (string) $cached['watermark'],
			);
		}

		$summary = array(
			'count'     => 0,
			'watermark' => '',
		);
		try {
			if ( $this->findings->active_counts()['active'] > 0 ) {
				$run = $this->runs->latest_closed();
				foreach ( $this->visible( null !== $run ? $run->id : null )['items'] as $finding ) {
					++$summary['count'];
					$summary['watermark'] = max( $summary['watermark'], self::watermark( $finding ) );
				}
			}
		} catch ( \Throwable $e ) {
			// Uncached, so the next page retries; an admin page must never break on it.
			Logger::log_warning( 'Incremental findings notice: read failed.', array( 'exception' => get_class( $e ) ) );
			return $summary;
		}

		set_site_transient( self::NOTICE_TRANSIENT, $summary, self::NOTICE_TTL_SECONDS );

		return $summary;
	}

	/**
	 * A finding's place in detection order, in the {@see self::WATERMARK_PATTERN} shape.
	 */
	public static function watermark( ScanIncrementalFinding $finding ): string {
		return sprintf( '%s|%020d', $finding->detected_at, $finding->id );
	}

	/**
	 * Deletes one chunk of findings resolved longer than RESOLVED_TTL_SECONDS ago.
	 *
	 * @return int|null Rows deleted; null on failure.
	 */
	public function purge_resolved( int $now ): ?int {
		return $this->findings->delete_resolved_before( $this->datetime( $now - self::RESOLVED_TTL_SECONDS ) );
	}

	private function resolve( string $rel_path, string $resolution, int $now ): bool {
		return null !== $this->findings->resolve_by_path( md5( $rel_path ), $resolution, $this->datetime( $now ) );
	}

	/**
	 * The active findings Scan Results shows beside `$run_id`'s issues.
	 *
	 * One row past READ_LIMIT is read to tell a full set from a cut one; the cut is logged.
	 *
	 * @return array{items:ScanIncrementalFinding[],truncated:bool}
	 */
	private function visible( ?int $run_id ): array {
		$active    = $this->findings->active( self::READ_LIMIT + 1, false );
		$truncated = count( $active ) > self::READ_LIMIT;
		if ( $truncated ) {
			$active = array_slice( $active, 0, self::READ_LIMIT );
			Logger::log_warning( 'Incremental findings: more active findings than the read limit; the least severe are left out.' );
		}
		if ( empty( $active ) ) {
			return array(
				'items'     => array(),
				'truncated' => false,
			);
		}

		$reported = $this->full_scan_identities( $run_id );
		$rules    = $this->ignore_rules->ignored_rules(
			array_map(
				static function ( ScanIncrementalFinding $f ): string {
					return $f->identity_hash;
				},
				$active
			)
		);

		$visible = array();
		foreach ( $active as $finding ) {
			if ( isset( $reported[ $finding->identity_hash ] ) ) {
				continue;
			}
			if ( array_key_exists( $finding->identity_hash, $rules ) && self::rule_hides( $rules[ $finding->identity_hash ], $finding->content_sha256 ) ) {
				continue;
			}
			$visible[] = $finding;
		}

		return array(
			'items'     => $visible,
			'truncated' => $truncated,
		);
	}

	/**
	 * Whether an ignore rule hides a finding on these bytes: a permanent rule always, a bound
	 * one while they are the bytes it was bound to. A rule anchored on a file's absence never
	 * hides a finding raised on the file's bytes.
	 *
	 * @param string|null $bound The rule's `ignore_file_sha256`; null for a permanent rule.
	 */
	private static function rule_hides( ?string $bound, string $content_sha256 ): bool {
		return null === $bound || ( ScanIgnoreRuleService::ABSENT_FILE_ANCHOR !== $bound && $bound === $content_sha256 );
	}

	/**
	 * Identities of the `new` malware issues of a run; none without one.
	 *
	 * @return array<string,true>
	 */
	private function full_scan_identities( ?int $run_id ): array {
		if ( null === $run_id ) {
			return array();
		}
		$filters = array(
			'status' => ScanIssue::STATUS_NEW,
			'type'   => CheckFinding::TYPE_MALWARE,
		);

		// Every issue of the run, a page at a time: an identity left out would list the same
		// file twice (as the run's issue and as a monitoring finding) and inflate the counts.
		$out  = array();
		$seen = 0;
		$page = 1;
		do {
			$issues = $this->issues->find_by_run( $run_id, $filters, $page, self::FULL_SCAN_IDENTITY_PAGE );
			foreach ( $issues['data'] as $issue ) {
				$identity = $this->ignore_rules->identity_hash_of( $issue->type, (array) $issue->context, $issue->short_message );
				if ( null !== $identity ) {
					$out[ $identity ] = true;
				}
			}
			$seen += count( $issues['data'] );
			++$page;
		} while ( ! empty( $issues['data'] ) && $seen < $issues['total'] );

		return $out;
	}

	private function datetime( int $epoch ): string {
		return gmdate( 'Y-m-d H:i:s', $epoch );
	}
}
