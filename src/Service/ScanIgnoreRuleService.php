<?php
namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Model\ScanIncrementalFinding;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\Query\AbsentIgnoreRules;
use Durabl\Plugin\Repository\ScanFileEntriesRepository;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Repository\ScanRunsRepository;
use Durabl\Plugin\Scanner\Checks\CheckFinding;
use Durabl\Plugin\Scanner\Checks\SpamCheck;
use Durabl\Plugin\Scanner\Checks\SpamvertisingCheck;
use Durabl\Plugin\Scanner\ScanPathPolicy;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Tools\Filesystem\PathGuard;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Ignore-rule identity hashing, pre-insert filtering of already-ignored
 * findings, and ignore/restore transitions on a scan issue or a background-monitoring
 * finding.
 */
class ScanIgnoreRuleService {

	private const MONITORING_LOCK_TIMEOUT_SECONDS = 5;

	/** Absence-anchored rules checked per statement by prune_absent_rules(). */
	private const ABSENT_PRUNE_BATCH = 200;

	/**
	 * Fired by {@see self::filter_already_ignored()} with the ids of the ignore rules
	 * that suppressed a finding: the problem behind each is still there.
	 */
	public const SUPPRESSED_HOOK = DURABL_PREFIX . 'scan_findings_suppressed';

	/**
	 * `ignore_file_sha256` of an "until the file changes" rule for a file missing from
	 * disk: the rule holds while the file stays absent and is lifted once it exists again.
	 */
	public const ABSENT_FILE_ANCHOR = 'absent';

	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanRunsRepository */
	private $runs;
	/** @var ScanFileEntriesRepository */
	private $file_entries;
	/** @var PathGuard */
	private $path_guard;
	/** @var ScanPathPolicy */
	private $paths;
	/** @var ScanRunRecount|null */
	private $recount;

	public function __construct(
		ScanIssuesRepository $issues,
		ScanRunsRepository $runs,
		ScanFileEntriesRepository $file_entries,
		PathGuard $path_guard,
		ScanPathPolicy $paths,
		?ScanRunRecount $recount = null
	) {
		$this->recount      = $recount;
		$this->issues       = $issues;
		$this->runs         = $runs;
		$this->file_entries = $file_entries;
		$this->path_guard   = $path_guard;
		$this->paths        = $paths;
	}

	/**
	 * Change a scan issue's status, recording or lifting its ignore rule.
	 *
	 * @param bool $recount False for a caller changing many issues, which recounts their
	 *                      runs once afterwards ({@see self::recount_run()}).
	 * @return ScanIssue|\WP_Error
	 */
	public function update_issue_status( int $id, string $status, bool $recount = true ) {
		$issue = $this->issues->find( $id );
		if ( null === $issue ) {
			return ApiError::not_found( 'not_found', __( 'This security scan finding no longer exists', 'durabl' ) );
		}

		$ignore_hash        = null;
		$ignore_file_sha256 = null;
		$new_run_id         = null;

		if ( ScanIssue::STATUS_IGNORED === $status || ScanIssue::STATUS_IGNORED_UNTIL === $status ) {
			$context = $issue->context ?? array();

			// IGNORED_UNTIL is an API-input signal — always stored as IGNORED.
			// The file-expire intent is carried by ignore_file_sha256 instead.
			// A plugin or theme that could not be verified names no file: its identity
			// already holds only until the component's version or the reason changes,
			// so the request is recorded under that identity alone.
			$wants_file_expire = ScanIssue::STATUS_IGNORED_UNTIL === $status
				&& CheckFinding::is_file_based( $issue->type )
				&& ! CheckFinding::is_unverified_component( $issue->type, $context );

			$status = ScanIssue::STATUS_IGNORED;

			$ignore_hash = $this->compute_ignore_hash_raw(
				$issue->type,
				$context,
				$issue->short_message
			);
			if ( null === $ignore_hash ) {
				$ignore_hash = md5( $issue->type . '|id:' . $issue->id );
			}

			if ( $wants_file_expire && CheckFinding::is_missing_file( $issue->type, $context ) ) {
				// A missing file is anchored on its absence, which must be proven now:
				// a file back on disk is a new state no scan has judged yet.
				if ( ScanPathPolicy::MISSING_CONFIRMED !== $this->paths->confirm_missing( (string) $context['real_file'] ) ) {
					return ApiError::precondition(
						'no_file_fingerprint',
						__( 'This file can no longer be confirmed missing. Run a new scan to check it again.', 'durabl' )
					);
				}
				$ignore_file_sha256 = self::ABSENT_FILE_ANCHOR;
			} elseif ( $wants_file_expire ) {
				$real_file          = (string) ( $context['real_file'] ?? '' );
				$ignore_file_sha256 = '' !== $real_file ? $this->file_fingerprint_sha256( $real_file ) : null;
				// A file that is gone or unreadable has nothing to expire on, and a silent
				// permanent rule would hide whatever is written to that path next.
				if ( null === $ignore_file_sha256 ) {
					return ApiError::precondition(
						'no_file_fingerprint',
						__( 'This file cannot be read to fingerprint it. Choose "Don’t show again" instead, or run a new scan first.', 'durabl' )
					);
				}
			}
		} elseif ( ScanIssue::STATUS_NEW === $status
			&& ScanIssue::STATUS_IGNORED === $issue->status
			&& ScanIssue::RUN_NONE === $issue->scan_run_id
		) {
			// A rule recorded from a background finding: lifting it shows that finding
			// again, while it is still active — no run raised it to re-attach.
			if ( ! $this->issues->delete( $id ) ) {
				return ApiError::internal( 'update_failed', __( 'Could not update issue status', 'durabl' ) );
			}
			$issue->status = ScanIssue::STATUS_NEW;
			return $issue;
		} elseif ( ScanIssue::STATUS_NEW === $status
			&& ScanIssue::STATUS_IGNORED === $issue->status
		) {
			// Restore: re-attach the issue to the most recent scan run so
			// it shows up under the current results. Refuse the restore
			// when no scan_runs exist — otherwise the row would silently
			// stay orphaned under a deleted run.
			if ( ! $this->runs->has_any_run() ) {
				return ApiError::precondition(
					'no_scan_runs',
					__( 'Cannot restore the issue: no scan runs exist. Start a new scan first.', 'durabl' )
				);
			}

			// Sentinel: repo resolves "latest" inside the same UPDATE — keeps
			// the read+write atomic against a scan starting mid-flight.
			$new_run_id = ScanIssuesRepository::SCAN_RUN_ID_LATEST;
		}

		$updated = $this->issues->update_status( $id, $status, $ignore_hash, $ignore_file_sha256, $new_run_id );
		if ( null === $updated ) {
			return ApiError::internal( 'update_failed', __( 'Could not update issue status', 'durabl' ) );
		}

		// An ignored or restored finding leaves or joins its stage's open count at once.
		if ( $recount ) {
			$this->recount_run( $updated->scan_run_id );
		}

		return $updated;
	}

	/**
	 * Re-derives a run's totals after its issues changed status — what
	 * {@see self::update_issue_status()} does per issue, once for a batch.
	 */
	public function recount_run( int $run_id ): void {
		if ( null !== $this->recount ) {
			$this->recount->recount_run( $run_id );
		}
	}

	/**
	 * Ignore a background-monitoring finding: record an ignore rule under its identity,
	 * as an `ignored` row of no run ({@see ScanIssue::RUN_NONE}), so the Ignored tab lists
	 * it and a full scan suppresses the same file. `ignored_until` binds the rule to the
	 * bytes the finding was raised on. A stale rule under the same identity is rebound.
	 *
	 * @return ScanIssue|\WP_Error
	 */
	public function ignore_monitoring_finding( ScanIncrementalFinding $finding, string $status ) {
		$sha256 = null;
		if ( ScanIssue::STATUS_IGNORED_UNTIL === $status ) {
			// Without the bytes the finding was raised on there is nothing to expire on, and a
			// silent permanent rule would hide whatever is written to that path next.
			if ( '' === $finding->content_sha256 ) {
				return ApiError::precondition(
					'no_file_fingerprint',
					__( 'This finding has no file fingerprint to expire on. Choose "Don’t show again" instead, or run a new scan first.', 'durabl' )
				);
			}
			$sha256 = $finding->content_sha256;
		}

		// The lookup and the insert are one decision: `ignore_hash` has no unique index,
		// so two concurrent requests would each insert a rule for the same identity.
		$lock    = 'scan_ignore_monitoring_' . $finding->identity_hash;
		$ignored = NamedLock::with_network(
			$lock,
			self::MONITORING_LOCK_TIMEOUT_SECONDS,
			function () use ( $finding, $sha256 ) {
				$existing = $this->issues->find_ignored_by_hashes( array( $finding->identity_hash ) )[ $finding->identity_hash ] ?? null;
				if ( null !== $existing ) {
					$ignored = $this->issues->update_status( (int) $existing['id'], ScanIssue::STATUS_IGNORED, $finding->identity_hash, $sha256 );
				} else {
					$ignored = $this->issues->insert_ignored(
						array(
							'scan_run_id'        => ScanIssue::RUN_NONE,
							'type'               => $finding->type,
							'severity'           => $finding->severity,
							'short_message'      => $finding->short_message,
							'long_message'       => $finding->long_message,
							'context'            => $finding->context,
							'ignore_hash'        => $finding->identity_hash,
							'ignore_file_sha256' => $sha256,
							'rel_path_hash'      => isset( $finding->context['file'] ) ? md5( (string) $finding->context['file'] ) : '',
						)
					);
				}

				return $ignored;
			}
		);

		if ( null === $ignored ) {
			// A null from the lock is "another request holds it", from the callback "the write failed".
			if ( NamedLock::held_network( $lock ) ) {
				return ApiError::precondition(
					'ignore_in_progress',
					__( 'This finding is being ignored by another request. Try again in a moment.', 'durabl' )
				);
			}
			return ApiError::internal( 'update_failed', __( 'Could not update issue status', 'durabl' ) );
		}
		return $ignored;
	}

	/**
	 * Logical identity of a finding — the key ignore rules are stored under, and
	 * the one incremental findings and the full scan are deduplicated by. Null
	 * when the finding has no machine-readable anchor.
	 */
	public function identity_hash( CheckFinding $finding ): ?string {
		return $this->compute_ignore_hash_raw( $finding->type, $finding->data, $finding->title );
	}

	/**
	 * Identity of a stored issue from its persisted type/context/title — the same
	 * answer identity_hash() gives for the finding that produced it.
	 *
	 * @param array<string,mixed> $context
	 */
	public function identity_hash_of( string $type, array $context, string $title = '' ): ?string {
		return $this->compute_ignore_hash_raw( $type, $context, $title );
	}

	/**
	 * Read-only view of the active ignore rules for the given identities:
	 * `null` for a permanent ignore, otherwise the file SHA-256 the rule is bound to
	 * (ignored_until) or ABSENT_FILE_ANCHOR, which matches no content digest.
	 * Unlike filter_already_ignored(), never deletes a rule and never reads the
	 * file index or the file.
	 *
	 * @param string[] $identity_hashes
	 * @return array<string,?string> Keyed by identity hash; absent = no rule.
	 */
	public function ignored_rules( array $identity_hashes ): array {
		$rules = array();
		foreach ( $this->issues->find_ignored_by_hashes( array_values( array_unique( $identity_hashes ) ) ) as $hash => $row ) {
			$rules[ (string) $hash ] = $row['ignore_file_sha256'];
		}
		return $rules;
	}

	/**
	 * Compute the identity hash (MD5) for an issue/finding.
	 *
	 * The hash encodes WHAT was found (type + natural key) — not WHEN or
	 * whether the file changed. The file-content fingerprint is stored
	 * separately in `ignore_file_sha256` for IGNORED_UNTIL rules.
	 *
	 * Anchor strategy:
	 *   • A finding attributed to a site — the site joins the key (see below).
	 *   • A plugin or theme that could not be verified — the component, the reason
	 *     and the component's version: it names no file, and a new version or a new
	 *     reason is a new finding.
	 *   • File-based types  — `real_file` / `url` is the natural key.
	 *   • CORE_UPDATE / PHP_OUTDATED — type alone (one row per kind).
	 *   • Other types — per-type key (option_name, c_name, cve, …), with
	 *     $title as last-resort fallback when no machine-readable key exists.
	 *
	 * @param array<string,mixed> $ctx
	 */
	private function compute_ignore_hash_raw( string $type, array $ctx, string $title = '' ): ?string {
		$parts = array( $type );

		// A finding attributed to a site carries it into the identity: every per-blog key
		// below collides across a network (`post:5`, `option:siteurl`, and a title fallback
		// is identical everywhere), so without this, ignoring an injected post on one
		// subsite would silence the same post id on all of them. A finding about the
		// installation carries no attribution and keeps the hash it always had.
		$site = $ctx[ ScanSites::CONTEXT_SITE_ID ] ?? null;
		if ( null !== $site ) {
			$parts[] = 'site:' . (int) $site;
		}

		if ( CheckFinding::is_unverified_component( $type, $ctx ) ) {
			$parts[] = 'component:' . (string) ( $ctx['c_type'] ?? '' ) . ':' . (string) ( $ctx['c_key'] ?? '' );
			$parts[] = 'reason:' . (string) $ctx[ CheckFinding::DATA_UNVERIFIED_REASON ];
			$parts[] = 'version:' . (string) ( $ctx['c_version'] ?? '' );
			return md5( implode( '|', $parts ) );
		}

		if ( CheckFinding::is_file_based( $type ) ) {
			$key = (string) ( $ctx['real_file'] ?? '' );

			if ( '' === $key ) {
				return null;
			}

			$parts[] = $key;
			return md5( implode( '|', $parts ) );
		}

		$key = '';
		switch ( $type ) {
			case CheckFinding::TYPE_PUBLIC_FILE:
			case CheckFinding::TYPE_DIRECTORY_LISTING:
				$key = (string) ( $ctx['url'] ?? '' );
				break;
			case CheckFinding::TYPE_VERSION_DISCLOSURE:
				// The source, not the version: an ignored generator tag stays ignored
				// across WordPress updates that change the number it shows.
				$key = (string) ( $ctx['source'] ?? '' );
				break;
			case CheckFinding::TYPE_SECURITY_HEADER:
				$key = (string) ( $ctx['header'] ?? '' );
				break;
			case CheckFinding::TYPE_REMOTE_ANALYSIS_PREVIEW:
				// The counts are the finding: an ignored clean summary must not hide a
				// later one that flagged files.
				$key = sprintf(
					'checked:%d|flagged:%d',
					(int) ( $ctx['checked'] ?? 0 ),
					(int) ( $ctx['flagged'] ?? 0 )
				);
				break;
			case CheckFinding::TYPE_UNSCANNED_FILE:
				// By path, size and mtime: the file has no digest to bind an "until it
				// changes" rule to, and hashing it on Ignore is the read the scan could
				// not afford — but a path alone would hide every later payload padded
				// past the limit at that path. A previously flagged file is its own key,
				// so ignoring the low finding cannot hide the high one.
				$real_file = (string) ( $ctx['real_file'] ?? '' );
				if ( '' !== $real_file ) {
					$key = $real_file . '|' . (int) ( $ctx['size'] ?? 0 ) . '|' . (int) ( $ctx['mtime'] ?? 0 )
						. ( empty( $ctx['previously_flagged'] ) ? '' : '|flagged' );
				}
				break;
			case CheckFinding::TYPE_WEAK_PASSWORD:
			case CheckFinding::TYPE_SUSPICIOUS_USER:
				$key = (string) ( $ctx['user_login'] ?? $ctx['user_id'] ?? '' );
				break;
			case CheckFinding::TYPE_CONFIG_ISSUE:
				$key = (string) ( $ctx['option_name'] ?? $ctx['pattern'] ?? '' );
				// The known-vulnerability check raises two findings under one title: the
				// consent skip and a failed gateway call. Without the reason both fall back
				// to the same title identity, so ignoring the skip would hide a later
				// failure. Only the failure carries it, so existing consent ignores keep
				// their hash.
				if ( 'api_error' === ( $ctx['reason'] ?? null ) ) {
					$parts[] = 'reason:api_error';
				}
				break;
			case CheckFinding::TYPE_SUSPICIOUS_CONTENT:
				// DB-content finding: identity is the source row plus the matched
				// signature, so an ignore survives re-scans (the row keeps its id)
				// and stays specific to the signature that fired.
				if ( isset( $ctx['option_name'] ) ) {
					$key = 'option:' . $ctx['option_name'];
				} elseif ( isset( $ctx['comment_id'] ) ) {
					$key = 'comment:' . $ctx['comment_id'];
				} elseif ( isset( $ctx['post_id'] ) ) {
					$key = 'post:' . $ctx['post_id'];
				}
				if ( '' !== (string) ( $ctx['signature_id'] ?? '' ) ) {
					$key = ( '' === $key ? '' : $key . '|' ) . (string) $ctx['signature_id'];
				}
				break;
			case CheckFinding::TYPE_BAD_POST_TITLE:
				// Title-injection finding: identity is the post plus the matched
				// signature, so an ignore survives re-scans (the post keeps its id)
				// and stays specific to the signature that fired.
				if ( isset( $ctx['post_id'] ) ) {
					$key = 'post:' . $ctx['post_id'];
				}
				if ( '' !== (string) ( $ctx['signature_id'] ?? '' ) ) {
					$key = ( '' === $key ? '' : $key . '|' ) . (string) $ctx['signature_id'];
				}
				break;
			case CheckFinding::TYPE_BLOCKLISTED_URL:
				if ( isset( $ctx['post_id'] ) ) {
					$key = 'post:' . $ctx['post_id'];
				} elseif ( isset( $ctx['comment_id'] ) ) {
					$key = 'comment:' . $ctx['comment_id'];
				} elseif ( isset( $ctx['option_name'] ) ) {
					$key = 'option:' . $ctx['option_name'];
				}
				if ( '' !== (string) ( $ctx['matched_domain'] ?? '' ) ) {
					$key = ( '' === $key ? '' : $key . '|' ) . (string) $ctx['matched_domain'];
				}
				break;
			case CheckFinding::TYPE_PLUGIN_UPDATE:
			case CheckFinding::TYPE_THEME_UPDATE:
			case CheckFinding::TYPE_INACTIVE_PLUGIN:
			case CheckFinding::TYPE_INACTIVE_THEME:
				$key = (string) ( $ctx['c_name'] ?? '' );
				break;
			case CheckFinding::TYPE_VULNERABILITY:
				$key = (string) ( $ctx['cve'] ?? $ctx['uuid'] ?? '' );
				if ( '' === $key ) {
					$key = self::advisory_set_key( $ctx );
				}
				break;
			case SpamCheck::TYPE_LISTED:
				$key = self::ip_listing_key( $ctx );
				break;
			case SpamvertisingCheck::TYPE_LISTED:
				$key = self::domain_listing_key( $ctx );
				break;
			case CheckFinding::TYPE_CORE_UPDATE:
			case CheckFinding::TYPE_PHP_OUTDATED:
				// Type alone is the identity — one row per kind regardless of version.
				return md5( implode( '|', $parts ) );
		}

		if ( '' !== $key ) {
			$parts[] = $key;
		} elseif ( '' !== $title ) {
			$parts[] = 'title:' . $title;
		} else {
			return null;
		}

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Identity of a component's rolled-up vulnerability finding: the component and
	 * the set of its advisory ids, without the version. A new or replaced advisory
	 * changes it; the advisory order, the title language and an update that leaves
	 * the same advisories open do not.
	 *
	 * Empty when the component or any advisory id is missing, which leaves the
	 * finding on the title identity.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private static function advisory_set_key( array $ctx ): string {
		$c_type = (string) ( $ctx['c_type'] ?? '' );
		$c_name = (string) ( $ctx['c_name'] ?? '' );
		$vulns  = $ctx['vulnerabilities'] ?? null;
		if ( '' === $c_type || '' === $c_name || ! is_array( $vulns ) || empty( $vulns ) ) {
			return '';
		}

		$ids = array();
		foreach ( $vulns as $vuln ) {
			$id = '';
			foreach ( array( 'uuid', 'cve' ) as $field ) {
				if ( is_array( $vuln ) && isset( $vuln[ $field ] ) && is_scalar( $vuln[ $field ] ) && '' !== (string) $vuln[ $field ] ) {
					$id = (string) $vuln[ $field ];
					break;
				}
			}
			if ( '' === $id ) {
				return '';
			}
			$ids[ $id ] = true;
		}
		// A numeric id became an int key above; compare every id as a string.
		$ids = array_map( 'strval', array_keys( $ids ) );
		sort( $ids, SORT_STRING );

		return 'component:' . $c_type . ':' . $c_name . '|advisories:' . implode( ',', $ids );
	}

	/**
	 * Identity of the server IP listing finding: each listed address with the
	 * providers that list it, sorted. A new address or a new listing provider
	 * changes it; the same listings in another order do not.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private static function ip_listing_key( array $ctx ): string {
		$listed = array();
		foreach ( (array) ( $ctx['spam_check_ips'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['blacklisted'] ) ) {
				continue;
			}
			$ip = strtolower( trim( (string) ( $item['value'] ?? '' ) ) );
			if ( '' === $ip ) {
				continue;
			}
			$sources = $listed[ $ip ] ?? array();
			foreach ( (array) ( $item['details'] ?? array() ) as $detail ) {
				$source = is_array( $detail ) ? trim( (string) ( $detail['source'] ?? '' ) ) : '';
				if ( '' !== $source ) {
					$sources[ $source ] = true;
				}
			}
			$listed[ $ip ] = $sources;
		}

		$entries = array();
		foreach ( $listed as $ip => $sources ) {
			$names = array_map( 'strval', array_keys( $sources ) );
			sort( $names, SORT_STRING );
			$entries[] = $ip . '=' . implode( ',', $names );
		}
		sort( $entries, SORT_STRING );

		return empty( $entries ) ? '' : 'listed:' . implode( ';', $entries );
	}

	/**
	 * Identity of the domain listing finding: each adverse source/list pair, the
	 * way the check counts them (listed with a penalty), sorted. A new provider
	 * or list changes it; the order, duplicates and informational matches do not.
	 *
	 * @param array<string, mixed> $ctx
	 */
	private static function domain_listing_key( array $ctx ): string {
		$pairs = array();
		foreach ( (array) ( $ctx['listings'] ?? array() ) as $listing ) {
			if ( ! is_array( $listing ) || empty( $listing['listed'] ) || (int) ( $listing['penalty'] ?? 0 ) <= 0 ) {
				continue;
			}
			$source = strtolower( trim( (string) ( $listing['source'] ?? '' ) ) );
			if ( '' === $source ) {
				continue;
			}
			$pairs[ $source . '/' . strtolower( trim( (string) ( $listing['list'] ?? '' ) ) ) ] = true;
		}

		$pairs = array_map( 'strval', array_keys( $pairs ) );
		sort( $pairs, SORT_STRING );

		return empty( $pairs ) ? '' : 'listed:' . implode( ';', $pairs );
	}

	/**
	 * Walk a batch of just-discovered findings and decide which ones to
	 * actually persist:
	 *
	 *   • Identity hash matches an `ignored` row                     → skip.
	 *   • Identity hash matches an `ignored_until` row AND the stored
	 *     ignore_file_sha256 equals the current file SHA-256 from
	 *     scan_file_entries (file unchanged)                         → skip.
	 *   • Identity hash matches an `ignored_until` row BUT the file
	 *     SHA-256 differs (file changed since ignore was set)        → delete
	 *     the stale row and let the new finding be inserted.
	 *   • Identity hash matches a row anchored on the file's absence
	 *     (ABSENT_FILE_ANCHOR): a missing-file finding while the file
	 *     is still absent                                            → skip;
	 *     the file exists again (index row or on disk)               → delete
	 *     the stale row and keep the finding.
	 *   • No match                                                   → keep.
	 *
	 * @param CheckFinding[] $findings
	 * @return CheckFinding[]
	 */
	public function filter_already_ignored( array $findings ): array {
		// --- Phase 1: compute identity hash per finding; collect abs_paths
		//     that need a current-SHA-256 lookup from scan_file_entries.
		$meta            = array();
		$identity_hashes = array();
		$abs_paths       = array();

		foreach ( $findings as $idx => $finding ) {
			if ( ! ( $finding instanceof CheckFinding ) ) {
				continue;
			}

			$ctx           = $finding->data;
			$identity_hash = $this->compute_ignore_hash_raw( $finding->type, $ctx, $finding->title );

			if ( null === $identity_hash ) {
				$meta[ $idx ] = array( 'pass' => true );
				continue;
			}

			$identity_hashes[ $identity_hash ] = true;

			$real_file = (string) ( $ctx['real_file'] ?? '' );
			if ( '' !== $real_file && CheckFinding::is_file_based( $finding->type ) ) {
				$abs_paths[ $real_file ] = true;
			}

			$meta[ $idx ] = array(
				'identity_hash' => $identity_hash,
				'real_file'     => $real_file,
			);
		}

		// --- Phase 2: two batched DB calls — one for ignore rows, one for
		//     current file SHA-256s.  No JSON_EXTRACT, no per-file disk reads.
		$all_hashes  = array_keys( $identity_hashes );
		$hash_to_row = empty( $all_hashes )
			? array()
			: $this->issues->find_ignored_by_hashes( $all_hashes );

		$current_sha256s = empty( $abs_paths )
			? array()
			: $this->file_entries->find_sha256_by_abs_paths( array_keys( $abs_paths ) );

		// --- Phase 3: decide.
		$keep      = array();
		$stale_ids = array();
		$refresh   = array();

		foreach ( $findings as $idx => $finding ) {
			if ( ! isset( $meta[ $idx ] ) ) {
				continue;
			}
			$m = $meta[ $idx ];

			if ( ! empty( $m['pass'] ) ) {
				$keep[] = $finding;
				continue;
			}

			$row = $hash_to_row[ $m['identity_hash'] ] ?? null;
			if ( null === $row ) {
				$keep[] = $finding;
				continue;
			}

			if ( ScanIssue::STATUS_IGNORED === $row['status'] ) {
				if ( null === $row['ignore_file_sha256'] ) {
					// Permanently ignored — suppress.
					$refresh[ $row['id'] ] = $finding;
					continue;
				}

				$real_file = $m['real_file'];

				if ( self::ABSENT_FILE_ANCHOR === $row['ignore_file_sha256'] ) {
					if ( isset( $current_sha256s[ $real_file ] ) || self::exists_on_disk( $real_file ) ) {
						// The file is back — the rule is lifted, as a changed SHA-256 lifts a bound one.
						$stale_ids[ $row['id'] ] = true;
					} elseif ( CheckFinding::is_missing_file( $finding->type, $finding->data ) ) {
						// Still absent — suppress.
						$refresh[ $row['id'] ] = $finding;
						continue;
					}
					$keep[] = $finding;
					continue;
				}

				// File-expire ignore — compare stored SHA-256 against current.
				$stored_sha256  = $row['ignore_file_sha256'];
				$current_sha256 = $current_sha256s[ $real_file ]
					?? $this->file_fingerprint_sha256( $real_file );

				if ( null !== $current_sha256 && $current_sha256 === $stored_sha256 ) {
					// File unchanged — suppress.
					$refresh[ $row['id'] ] = $finding;
					continue;
				}

				// File confirmed changed — stale rule, schedule deletion.
				// If current_sha256 is null (file temporarily unreadable), resurface
				// the finding but keep the rule so the next scan can re-evaluate.
				if ( null !== $current_sha256 ) {
					$stale_ids[ $row['id'] ] = true;
				}
			}

			$keep[] = $finding;
		}

		if ( ! empty( $stale_ids ) ) {
			$this->issues->delete_by_ids( array_keys( $stale_ids ) );
		}

		// An ignored row outlives the run that raised it and stays actionable, so it
		// takes this scan's context: Repair/Delete compare against the component
		// version and file hash recorded here, never against the original run's.
		foreach ( $refresh as $id => $finding ) {
			$this->issues->update_context( (int) $id, $finding->with_file_md5()->data );
		}
		if ( ! empty( $refresh ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the constant holds a hook name with the plugin's durabl_ prefix.
			do_action( self::SUPPRESSED_HOOK, array_map( 'intval', array_keys( $refresh ) ) );
		}

		return $keep;
	}

	/**
	 * Delete every rule anchored on a file's absence whose file exists again (an index
	 * row or anything on disk, as filter_already_ignored() decides). A file restored
	 * identical to the official copy raises no finding to lift the rule, so without this
	 * pass a later deletion of that file would stay hidden.
	 *
	 * @return int The rules deleted.
	 */
	public function prune_absent_rules(): int {
		$deleted  = 0;
		$after_id = 0;
		do {
			$page = AbsentIgnoreRules::page( self::ABSENT_FILE_ANCHOR, $after_id, self::ABSENT_PRUNE_BATCH );
			if ( empty( $page ) ) {
				break;
			}
			$after_id = (int) max( array_keys( $page ) );
			$full     = count( $page ) === self::ABSENT_PRUNE_BATCH;

			$paths   = array_values(
				array_unique(
					array_filter(
						$page,
						static function ( string $path ): bool {
							return '' !== $path;
						}
					)
				)
			);
			$indexed = empty( $paths ) ? array() : $this->file_entries->find_sha256_by_abs_paths( $paths );

			$present = array();
			foreach ( $page as $id => $real_file ) {
				if ( isset( $indexed[ $real_file ] ) || self::exists_on_disk( $real_file ) ) {
					$present[] = $id;
				}
			}
			if ( ! empty( $present ) ) {
				$deleted += $this->issues->delete_ignored_by_ids( $present );
			}
		} while ( $full );

		return $deleted;
	}

	/**
	 * Whether anything (a file or a link, dangling included) stands at the path.
	 */
	private static function exists_on_disk( string $real_file ): bool {
		return '' !== $real_file && ( file_exists( $real_file ) || is_link( $real_file ) );
	}

	/**
	 * SHA-256 of the file contents at the given path. Tries the path as-is
	 * (treated as absolute) and falls back to ABSPATH-relative resolution
	 * because different checks store paths in slightly different forms.
	 * Returns null when the file can't be read.
	 */
	private function file_fingerprint_sha256( string $real_file ): ?string {
		if ( '' === $real_file ) {
			return null;
		}

		$candidates = array( $real_file );
		if ( defined( 'ABSPATH' ) && '/' !== substr( $real_file, 0, 1 ) ) {
			$candidates[] = rtrim( ABSPATH, '/' ) . '/' . ltrim( $real_file, '/' );
		}

		$abspath = $this->path_guard->get_abspath();
		if ( $abspath instanceof \WP_Error ) {
			return null;
		}

		foreach ( $candidates as $path ) {
			$resolved = realpath( $path );
			if ( false === $resolved ) {
				continue;
			}
			if ( null !== $this->path_guard->assert_within_root( $resolved, $abspath ) ) {
				continue;
			}
			$hash = @hash_file( 'sha256', $resolved ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $hash ) {
				return $hash;
			}
		}

		return null;
	}
}
