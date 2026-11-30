<?php

namespace Durabl\Plugin\Scanner\Notifications;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Service\IncrementalFindingsService;
use Durabl\Plugin\Service\ScanIgnoreRuleService;

defined( 'ABSPATH' ) || exit;

/**
 * Which open findings a scan email has not announced yet (spec D20: repeats only on change).
 *
 * A finding is known by its identity — what was found and where
 * ({@see ScanIgnoreRuleService::identity_hash_of()}, the key an ignore rule matches), never by its row id,
 * which every run writes anew. The memory is one network option per email ({@see self::OPTION}), holding the
 * identities **open** when that email last went out: a finding that closes leaves the memory, so its return is new
 * again. With no memory (the first scan) every open finding is new.
 */
class NewFindings {

	/**
	 * Announced identities per email: `array<string, string[]>` (scope → 16-hex identity prefixes).
	 * Network-scoped, never autoloaded.
	 */
	public const OPTION = DURABL_PREFIX . 'notify_scan_findings';

	/** The `scan.new_issues` report. */
	public const SCOPE_ISSUES = 'new_issues';

	/** The `scan.core_files` alert. */
	public const SCOPE_CORE_FILES = 'core_files';

	/** Identities remembered per scope, the most severe first; past it a finding may be announced again. */
	public const MAX_REMEMBERED = 5000;

	/** Rows read per statement. */
	private const PAGE = 500;

	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanIgnoreRuleService */
	private $identities;
	/** @var IncrementalFindingsService|null */
	private $incremental;

	public function __construct(
		ScanIssuesRepository $issues,
		ScanIgnoreRuleService $identities,
		?IncrementalFindingsService $incremental = null
	) {
		$this->issues      = $issues;
		$this->identities  = $identities;
		$this->incremental = $incremental;
	}

	/**
	 * The open findings of a run (`0`: none), plus background monitoring's visible ones unless `$type` is given.
	 * `$except` leaves one type out of both (the report leaves out `core_file` while `scan.core_files` may be sent).
	 *
	 * @return array<string, string> Identity → severity.
	 */
	public function open( int $run_id, ?string $type = null, ?string $except = null ): array {
		$open = array();
		if ( $run_id > 0 ) {
			$after = 0;
			do {
				$rows = $this->issues->open_identity_rows( $run_id, $type, $after, self::PAGE, $except );
				$read = count( $rows );
				foreach ( $rows as $row ) {
					$after = $row['id'];
					$hash  = $this->identities->identity_hash_of( $row['type'], $row['context'], $row['short_message'] );
					$open[ self::key( $hash ?? $row['type'] . '|' . $row['short_message'] ) ] = $row['severity'];
				}
			} while ( self::PAGE === $read );
		}

		if ( null === $type && null !== $this->incremental ) {
			try {
				foreach ( $this->incremental->results( $run_id > 0 ? $run_id : null )['items'] as $finding ) {
					if ( null !== $except && $except === (string) $finding->type ) {
						continue;
					}
					$open[ self::key( (string) $finding->identity_hash ) ] = (string) $finding->severity;
				}
			} catch ( \Throwable $e ) {
				// The scan's own findings are still reported.
				unset( $e );
			}
		}

		return $open;
	}

	/**
	 * The stored rows behind a fresh identity map, capped for an email's detail table.
	 *
	 * @param array<string,string> $fresh Identity → severity, from {@see self::fresh()}.
	 * @return array<int,array{id:int,type:string,severity:string,short_message:string,context:array<string,mixed>}>
	 */
	public function fresh_rows( int $run_id, string $type, array $fresh, int $limit ): array {
		$rows = array();
		if ( $limit < 1 || array() === $fresh ) {
			return $rows;
		}

		$after = 0;
		do {
			$page = $this->issues->open_identity_rows( $run_id, $type, $after, self::PAGE );
			$read = count( $page );
			foreach ( $page as $row ) {
				$after = $row['id'];
				$hash  = $this->identities->identity_hash_of( $row['type'], $row['context'], $row['short_message'] );
				if ( ! array_key_exists( self::key( $hash ?? $row['type'] . '|' . $row['short_message'] ), $fresh ) ) {
					continue;
				}
				$rows[] = $row;
				if ( count( $rows ) >= $limit ) {
					break 2;
				}
			}
		} while ( self::PAGE === $read );

		return $rows;
	}

	/**
	 * The findings behind a fresh identity map of the report — the run's and background monitoring's, as {@see self::open()}
	 * reads them — the most severe first, at most `$limit`.
	 *
	 * @param array<string,string> $fresh Identity → severity, from {@see self::fresh()}.
	 * @return array<int,array{type:string,severity:string,context:array<string,mixed>}>
	 */
	public function fresh_issue_rows( int $run_id, array $fresh, ?string $except, int $limit ): array {
		$rows = array();
		if ( $limit < 1 || array() === $fresh ) {
			return $rows;
		}

		if ( $run_id > 0 ) {
			$after = 0;
			do {
				$page = $this->issues->open_identity_rows( $run_id, null, $after, self::PAGE, $except );
				$read = count( $page );
				foreach ( $page as $row ) {
					$after = $row['id'];
					$hash  = $this->identities->identity_hash_of( $row['type'], $row['context'], $row['short_message'] );
					if ( array_key_exists( self::key( $hash ?? $row['type'] . '|' . $row['short_message'] ), $fresh ) ) {
						$rows[] = array(
							'type'     => $row['type'],
							'severity' => $row['severity'],
							'context'  => $row['context'],
						);
					}
				}
			} while ( self::PAGE === $read );
		}

		if ( null !== $this->incremental ) {
			try {
				foreach ( $this->incremental->results( $run_id > 0 ? $run_id : null )['items'] as $finding ) {
					if ( ( null !== $except && $except === (string) $finding->type ) || ! array_key_exists( self::key( (string) $finding->identity_hash ), $fresh ) ) {
						continue;
					}
					$rows[] = array(
						'type'     => (string) $finding->type,
						'severity' => (string) $finding->severity,
						'context'  => is_array( $finding->context ) ? $finding->context + array( 'file' => (string) $finding->rel_path ) : array( 'file' => (string) $finding->rel_path ),
					);
				}
			} catch ( \Throwable $e ) {
				// The scan's own findings are still listed.
				unset( $e );
			}
		}

		$rank = array_flip( ScanIssue::SEVERITIES );
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $rank ): int {
				return ( $rank[ $a['severity'] ] ?? 9 ) <=> ( $rank[ $b['severity'] ] ?? 9 );
			}
		);

		return array_slice( $rows, 0, $limit );
	}

	/**
	 * The findings of `$open` this email has not announced.
	 *
	 * @param array<string, string> $open Identity → severity.
	 * @return array<string, string>
	 */
	public static function fresh( string $scope, array $open ): array {
		$known = self::known( $scope );

		return array_diff_key( $open, array_flip( $known ) );
	}

	/**
	 * Remember `$open` as what this email has announced: called after the email went out, or when there was
	 * nothing new to send (so a closed finding leaves the memory).
	 *
	 * @param array<string, string> $open Identity → severity.
	 */
	public static function remember( string $scope, array $open ): void {
		$rank = array_flip( ScanIssue::SEVERITIES );
		uasort(
			$open,
			static function ( string $a, string $b ) use ( $rank ): int {
				return ( $rank[ $a ] ?? PHP_INT_MAX ) <=> ( $rank[ $b ] ?? PHP_INT_MAX );
			}
		);

		$state = NetworkOptions::get( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		$keys  = array_map( 'strval', array_slice( array_keys( $open ), 0, self::MAX_REMEMBERED ) );
		if ( ( $state[ $scope ] ?? null ) === $keys ) {
			return;
		}
		$state[ $scope ] = $keys;
		NetworkOptions::update( self::OPTION, $state, false );
	}

	/**
	 * Count findings per severity.
	 *
	 * @param array<string, string> $findings Identity → severity.
	 * @return array{critical:int,high:int,medium:int,low:int}
	 */
	public static function counts( array $findings ): array {
		$counts = array(
			ScanIssue::SEVERITY_CRITICAL => 0,
			ScanIssue::SEVERITY_HIGH     => 0,
			ScanIssue::SEVERITY_MEDIUM   => 0,
			ScanIssue::SEVERITY_LOW      => 0,
		);
		foreach ( $findings as $severity ) {
			if ( isset( $counts[ $severity ] ) ) {
				++$counts[ $severity ];
			}
		}

		return $counts;
	}

	/**
	 * The identities this email announced.
	 *
	 * @return string[]
	 */
	private static function known( string $scope ): array {
		$state = NetworkOptions::get( self::OPTION, array() );
		$known = is_array( $state ) ? ( $state[ $scope ] ?? array() ) : array();

		return is_array( $known ) ? array_map( 'strval', $known ) : array();
	}

	/** The remembered form of an identity: 64 bits of its digest. */
	private static function key( string $identity ): string {
		return substr( md5( $identity ), 0, 16 );
	}
}
