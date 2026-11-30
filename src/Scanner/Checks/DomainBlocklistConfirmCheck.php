<?php

namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\BlocklistConnection;
use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\UrlExtractor;
use Durabl\Plugin\Scanner\Settings\ScanSettings;
use Durabl\Plugin\Logging\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Confirms the domain-blocklist candidates that FileContentMalwareCheck and
 * DatabaseContentCheck persist during a scan.
 *
 * Those checks match URLs against the downloaded prefix-hash snapshot, which is
 * only a coarse prefix filter — a match is a CANDIDATE (prefix collisions are
 * possible), so each candidate is emitted as a low-severity issue carrying the
 * matched domain. This check is the authoritative second stage, mirroring how
 * IpBlacklistFirewall confirms a local IP-snapshot hit against the platform:
 * it walks the run's persisted candidates, de-duplicates them by domain, and
 * checks each batch against `POST /plugin/v1/check-domain-blacklist`. Per verdict:
 *
 *   - isBlacked = false → prefix collision / false positive → the issue(s) are
 *     deleted, so they never reach the user.
 *   - isBlacked = true  → confirmed → the issue(s) are raised to the
 *     platform-returned severity and the matched categories are attached.
 *
 * It runs after both producers (file_content_malware, database_content) and
 * before ScanRunService::close_run() recomputes the run's issue_count and
 * severity breakdown, so those totals reflect the reconciled set with no extra
 * bookkeeping. The check has no user option of its own — CheckRegistry::enabled()
 * auto-includes it whenever ScanGeneral::OPTION_DOMAIN_BLOCKLIST is on (the same
 * toggle that arms the domain engine in both content checks).
 *
 * Confirmation is best-effort: any transport failure is logged and the affected
 * candidates are left untouched (they stay as low-severity findings), so a
 * network blip can never delete or mis-score a real finding.
 */
class DomainBlocklistConfirmCheck extends AbstractCheck {

	/**
	 * Candidate issue types carrying a local domain-blocklist match.
	 */
	private const CANDIDATE_TYPES = array(
		CheckFinding::TYPE_BLOCKLISTED_URL,
		CheckFinding::TYPE_BLOCKLISTED_FILE_URL,
	);

	/**
	 * Issues fetched (and distinct domains confirmed) per page. The backend caps
	 * `/check-domain-blacklist` at 50 URLs per request; a page of 50 issues
	 * yields at most 50 distinct domains, so each page is exactly one upstream
	 * call. The stage timer is sampled on page boundaries.
	 */
	private const PAGE_SIZE = 50;

	/**
	 * Backend severity labels → CheckFinding severities. The platform already
	 * speaks the same four levels; the map is explicit so an unexpected value
	 * falls back to low rather than persisting a bad severity.
	 */
	private const SEVERITY_MAP = array(
		'critical' => CheckFinding::SEVERITY_CRITICAL,
		'high'     => CheckFinding::SEVERITY_HIGH,
		'medium'   => CheckFinding::SEVERITY_MEDIUM,
		'low'      => CheckFinding::SEVERITY_LOW,
	);

	/**
	 * Per-location severity ceilings. A blocklisted domain's danger depends on the
	 * domain (what the platform returns) AND on where it sits (blast radius). A
	 * spam/phishing link in a comment is the lowest-trust surface — deleted in one
	 * click, not a site-compromise signal — so it is capped at medium; a post can
	 * be an injection vector but is still content, so it is capped at high.
	 * Sources absent from this map (option, file) keep the platform severity:
	 * a bad domain in wp_options or an executable file is a genuine compromise
	 * indicator and may legitimately be critical. The cap only ever lowers a
	 * severity, never raises it, and the platform categories stay attached either
	 * way so the underlying threat class remains visible.
	 */
	private const LOCATION_SEVERITY_CEILING = array(
		'comment' => CheckFinding::SEVERITY_MEDIUM,
		'post'    => CheckFinding::SEVERITY_HIGH,
	);

	/**
	 * Severity ordering, low → critical, used to compare a platform verdict against
	 * a location ceiling.
	 */
	private const SEVERITY_RANK = array(
		CheckFinding::SEVERITY_LOW      => 0,
		CheckFinding::SEVERITY_MEDIUM   => 1,
		CheckFinding::SEVERITY_HIGH     => 2,
		CheckFinding::SEVERITY_CRITICAL => 3,
	);

	/** @var ScanIssuesRepository|null */
	private $issues;
	/** @var BlocklistConnection|null */
	private $connection;
	/** @var ApiClient|null */
	private $api_client;

	public function __construct(
		?ScanIssuesRepository $issues = null,
		?BlocklistConnection $connection = null,
		?ApiClient $api_client = null
	) {
		$this->issues     = $issues;
		$this->connection = $connection;
		$this->api_client = $api_client;
	}

	public function id(): string {
		return ScanSettings::CHECK_DOMAIN_BLOCKLIST_CONFIRM;
	}

	public function label(): string {
		return __( 'Confirming blocklisted domains with Trafficmind', 'durabl' );
	}

	/**
	 * Walks the run's candidate issues in id order, confirming one page of
	 * distinct domains per upstream call. Pauses on the stage budget by carrying
	 * the id cursor in {after_id}; deletions/updates are committed as it goes, so
	 * a resume simply continues past the cursor. The running confirmed/resolved
	 * tallies ride along in state so the completion log reports the whole check's
	 * totals, not just the segment since the last resume.
	 *
	 * @param array<string, mixed>|null $state Null on the first step. Reads `after_id`,
	 *                                        `confirmed` and `resolved` (int), each optional.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		// Outside a scan context, or without the collaborators, there is nothing
		// to reconcile (e.g. unit tests of unrelated paths).
		$issues     = $this->issues;
		$connection = $this->connection;
		if ( $this->run_id <= 0 || null === $issues || null === $connection ) {
			return $this->complete( array() );
		}

		// Confirmation requires credentials. Without them the producers never
		// armed the domain engine, so no candidate exists to confirm anyway.
		if ( null === $this->api_client || ! $this->api_client->has_credentials() ) {
			return $this->complete( array() );
		}

		$after_id  = is_array( $state ) ? max( 0, (int) ( $state['after_id'] ?? 0 ) ) : 0;
		$confirmed = is_array( $state ) ? max( 0, (int) ( $state['confirmed'] ?? 0 ) ) : 0;
		$resolved  = is_array( $state ) ? max( 0, (int) ( $state['resolved'] ?? 0 ) ) : 0;

		while ( true ) {
			$candidates = $issues->find_blocklist_candidates( $this->run_id, self::CANDIDATE_TYPES, $after_id, self::PAGE_SIZE );
			if ( empty( $candidates ) ) {
				$this->log_completion( $confirmed, $resolved );
				return $this->complete( array() );
			}

			// Group this page's candidates by the name to confirm (see
			// confirmation_domain); advance the cursor past every row in the page
			// (processed or not — a row without a domain has nothing to confirm
			// and must not be revisited).
			$by_domain = array();
			foreach ( $candidates as $issue ) {
				$after_id = max( $after_id, $issue->id );
				$domain   = self::confirmation_domain( $issue->context ?? array() );
				if ( '' === $domain ) {
					continue;
				}
				$by_domain[ $domain ][] = $issue;
			}

			if ( ! empty( $by_domain ) ) {
				$verdicts = $this->confirm( $connection, array_keys( $by_domain ) );
				// null → upstream call failed: leave this page's candidates as-is.
				if ( null !== $verdicts ) {
					$counts     = $this->apply_verdicts( $issues, $by_domain, $verdicts );
					$confirmed += $counts['confirmed'];
					$resolved  += $counts['resolved'];
				}
			}

			// Short page → no more candidates remain.
			if ( count( $candidates ) < self::PAGE_SIZE ) {
				$this->log_completion( $confirmed, $resolved );
				return $this->complete( array() );
			}

			// Full page → more may remain; pause here if the stage budget is spent.
			// Carry the cursor and the running tallies so the resumed run keeps
			// accumulating toward a single accurate completion log.
			if ( null !== $this->timer && $this->timer->exceeded() ) {
				return new CheckRunResult(
					array(),
					array(
						'after_id'  => $after_id,
						'confirmed' => $confirmed,
						'resolved'  => $resolved,
					)
				);
			}
		}
	}

	/**
	 * The name a candidate is confirmed by: the host of the matched URL. The
	 * local match may be a parent of the host, and the platform decides on the
	 * host itself — whether a list entry covers it, and whether an admin
	 * exclusion of the host or of a parent applies to it. The matched domain
	 * stands in when the URL has no usable host.
	 *
	 * @param array<string,mixed> $context
	 */
	private static function confirmation_domain( array $context ): string {
		$host = ( new UrlExtractor() )->host_from_url( (string) ( $context['matched_url'] ?? '' ) );
		if ( null !== $host ) {
			$normalized = UrlExtractor::normalize_domain( $host );
			if ( null !== $normalized ) {
				return $normalized;
			}
		}
		return (string) ( $context['matched_domain'] ?? '' );
	}

	/**
	 * Asks the platform for the authoritative verdict on a batch of domains.
	 * Returns the verdict list, or null when the call failed (logged, never
	 * thrown — best-effort contract).
	 *
	 * @param BlocklistConnection $connection
	 * @param string[]            $domains
	 * @return array<int,array<string,mixed>>|null
	 */
	private function confirm( BlocklistConnection $connection, array $domains ): ?array {
		try {
			return $connection->check_domain_blacklist( $domains );
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Domain blocklist confirmation failed; candidates left unconfirmed.',
				array(
					'run_id'    => $this->run_id,
					'domains'   => count( $domains ),
					'exception' => get_class( $e ),
					'message'   => $e->getMessage(),
				)
			);
			return null;
		}
	}

	/**
	 * Applies one batch of verdicts: deletes the issues for domains the platform
	 * reports as not listed (prefix-collision false positives), and raises the
	 * issues for confirmed domains to the returned severity — lowered to the
	 * per-location ceiling (see cap_severity) — with the matched categories
	 * attached. Domains absent from the response are left untouched.
	 *
	 * @param ScanIssuesRepository               $repository
	 * @param array<string,ScanIssue[]>          $by_domain
	 * @param array<int,array<string,mixed>>     $verdicts
	 * @return array{confirmed:int,resolved:int}
	 */
	private function apply_verdicts( ScanIssuesRepository $repository, array $by_domain, array $verdicts ): array {
		// Index the response by its (lowercased) domain. The platform may report a
		// domain at a different label depth than the candidate we sent — it strips
		// a leading "www." and may canonicalise a subdomain down to its registrable
		// domain — so candidates are matched to verdicts by resolve_verdict() rather
		// than exact-key equality.
		$by_verdict_domain = array();
		foreach ( $verdicts as $verdict ) {
			if ( ! is_array( $verdict ) ) {
				continue;
			}
			$domain = strtolower( trim( (string) ( $verdict['domain'] ?? '' ) ) );
			if ( '' !== $domain ) {
				$by_verdict_domain[ $domain ] = $verdict;
			}
		}

		$delete_ids = array();
		$confirmed  = 0;

		foreach ( $by_domain as $candidate => $issues ) {
			$verdict = $this->resolve_verdict( (string) $candidate, $by_verdict_domain );
			// Platform did not rule on this candidate (or any of its parents) — leave
			// it as the low-severity finding it already is.
			if ( null === $verdict ) {
				continue;
			}

			if ( empty( $verdict['isBlacked'] ) ) {
				foreach ( $issues as $issue ) {
					$delete_ids[] = $issue->id;
				}
				continue;
			}

			$platform_severity = $this->map_severity( (string) ( $verdict['severity'] ?? '' ) );
			$categories        = $this->normalize_categories( $verdict['categories'] ?? array() );
			foreach ( $issues as $issue ) {
				$context = $issue->context ?? array();
				// Lower the platform severity to the ceiling for this candidate's
				// location (comment/post); options and files keep it as-is.
				$severity                        = $this->cap_severity( $platform_severity, $context );
				$context['blocklist_confirmed']  = true;
				$context['blocklist_severity']   = $severity;
				$context['blocklist_categories'] = $categories;
				$repository->update_severity( $issue->id, $severity, $context );
				++$confirmed;
			}
		}

		if ( ! empty( $delete_ids ) ) {
			$repository->delete_by_ids( $delete_ids );
		}

		return array(
			'confirmed' => $confirmed,
			'resolved'  => count( $delete_ids ),
		);
	}

	/**
	 * Finds the verdict that rules on $candidate. Prefers an exact domain match;
	 * otherwise falls back to the most specific verdict whose domain is a dot-
	 * suffix of the candidate. The platform only ever strips leading labels (a
	 * "www." prefix, or a subdomain reduced to its registrable domain) — it never
	 * adds them — so the returned domain is always the candidate itself or a
	 * suffix of it, and the leading-dot test keeps a domain from matching an
	 * unrelated one that merely shares its trailing characters. Returns null
	 * when nothing ruled on the candidate.
	 *
	 * @param array<string,array<string,mixed>> $by_verdict_domain
	 * @return array<string,mixed>|null
	 */
	private function resolve_verdict( string $candidate, array $by_verdict_domain ): ?array {
		$candidate = strtolower( $candidate );
		if ( isset( $by_verdict_domain[ $candidate ] ) ) {
			return $by_verdict_domain[ $candidate ];
		}

		$best     = null;
		$best_len = -1;
		foreach ( $by_verdict_domain as $domain => $verdict ) {
			$len = strlen( (string) $domain );
			if ( $len > $best_len && Str::ends_with( $candidate, '.' . $domain ) ) {
				$best     = $verdict;
				$best_len = $len;
			}
		}

		return $best;
	}

	private function map_severity( string $label ): string {
		return self::SEVERITY_MAP[ strtolower( $label ) ] ?? CheckFinding::SEVERITY_LOW;
	}

	/**
	 * Caps a platform severity to the ceiling for the candidate's location. Reads
	 * the originating surface from the issue's `context.source` (post|comment|
	 * option for DB findings; file findings carry no source and stay uncapped).
	 * Only ever lowers the severity — a verdict already at or below the ceiling is
	 * returned unchanged.
	 *
	 * @param array<string,mixed> $context
	 */
	private function cap_severity( string $severity, array $context ): string {
		$source  = (string) ( $context['source'] ?? '' );
		$ceiling = self::LOCATION_SEVERITY_CEILING[ $source ] ?? null;
		if ( null === $ceiling ) {
			return $severity;
		}

		$severity_rank = self::SEVERITY_RANK[ $severity ] ?? 0;
		$ceiling_rank  = self::SEVERITY_RANK[ $ceiling ];

		return $severity_rank > $ceiling_rank ? $ceiling : $severity;
	}

	/**
	 * Reduces the platform category list to the display fields worth persisting
	 * on the issue context.
	 *
	 * @param mixed $raw
	 * @return array<int,array{id:int,name:string,score:float,severity_label:string}>
	 */
	private function normalize_categories( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $category ) {
			if ( ! is_array( $category ) ) {
				continue;
			}
			$out[] = array(
				'id'             => (int) ( $category['id'] ?? 0 ),
				'name'           => (string) ( $category['name'] ?? '' ),
				'score'          => (float) ( $category['score'] ?? 0 ),
				'severity_label' => (string) ( $category['severity_label'] ?? '' ),
			);
		}

		return $out;
	}

	private function log_completion( int $confirmed, int $resolved ): void {
		if ( 0 === $confirmed && 0 === $resolved ) {
			return;
		}
		$this->log_info(
			'domain_blocklist_confirm_complete',
			sprintf(
				/* translators: 1: confirmed blocklisted-domain issues, 2: false positives removed */
				__( 'Domain blocklist confirmation finished (%1$d confirmed, %2$d false positives removed)', 'durabl' ),
				$confirmed,
				$resolved
			),
			array(
				'confirmed' => $confirmed,
				'resolved'  => $resolved,
			)
		);
	}
}
