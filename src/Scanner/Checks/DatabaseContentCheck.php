<?php
namespace Durabl\Plugin\Scanner\Checks;

use Durabl\Plugin\Client\ApiClient;
use Durabl\Plugin\Repository\Query\Sql;
use Durabl\Plugin\Scanner\BlocklistedUrlFinder;
use Durabl\Plugin\Scanner\ScanSites;
use Durabl\Plugin\Scanner\Settings\ScanGeneral;
use Durabl\Plugin\Scanner\MalwareSignaturesProvider;
use Durabl\Plugin\Scanner\Settings\ScanSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Scans database content (posts, comments, options) with two engines sharing
 * one chunked pass over each row — the same pairing FileContentMalwareCheck
 * uses for files:
 *
 *  - the signature engine (regex malware patterns from the database catalog),
 *  - the domain engine (URLs checked against the local domain blocklist via
 *    BlocklistedUrlFinder), active under ScanGeneral::OPTION_DOMAIN_BLOCKLIST.
 *
 * Which sources are walked is decided by the per-phase content options
 * (OPTION_SCAN_POSTS / OPTION_SCAN_COMMENTS / OPTION_SCAN_OPTIONS); the
 * domain option is a pure modulator on top of them — with all three phase
 * options disabled nothing is scanned regardless of the domain toggle.
 *
 * Domain matches produce TYPE_BLOCKLISTED_URL findings at low severity — they
 * are unconfirmed candidates (the local snapshot is a coarse prefix filter), so
 * DomainBlocklistConfirmCheck later raises confirmed ones to the platform
 * severity or deletes prefix-collision false positives. Signature matches keep
 * their TYPE_SUSPICIOUS_CONTENT findings. Both engines stop per row on their
 * first match, and a row paused mid-scan carries found-flags in the state so
 * resume never re-emits a finding.
 *
 * The posts phase additionally runs a title-only signature pass over post_title
 * (the `post_title` signature target), emitting TYPE_BAD_POST_TITLE at the
 * signature's declared severity. Script / meta-refresh markup is legitimate in
 * a post body (so the concatenated db scan tolerates it) but never in a title,
 * so this is matched against the title field alone to catch stored-XSS /
 * SEO-spam title injections without flooding bodies with false positives.
 *
 * Posts, comments and options are a blog's own rows, so the site walk is the outer loop:
 * the state carries a site cursor beside the phase and row offsets, one step scans one
 * site, and the end of a site's phases hands over to the next. The row totals carry
 * across sites; the per-domain cap is per site. See Scanner/CLAUDE.md.
 */
class DatabaseContentCheck extends AbstractCheck {

	/** @var MalwareSignaturesProvider|null */
	private $signature_provider;

	use ChunkedContentScan;

	const POSTS_BATCH_SIZE    = 50;
	const COMMENTS_BATCH_SIZE = 200;
	const OPTIONS_BATCH_SIZE  = 200;
	const MAX_MATCH_LENGTH    = 200;

	/**
	 * Cap on domain findings emitted per blocklisted domain across the whole DB
	 * content scan (posts + comments + options combined), so one injected domain
	 * repeated across thousands of rows cannot flood the issue list or balloon the
	 * confirmation check's per-page upstream calls. It is an emission cap, not a
	 * coverage limit: once the user fixes the flagged rows and re-scans, those
	 * stop matching and the next batch surfaces — so everything is eventually
	 * reported across fix/re-scan cycles.
	 */
	const MAX_FINDINGS_PER_DOMAIN = 10;

	/**
	 * Bytes matched per chunk, mirroring FileContentMalwareCheck. Each item's
	 * content is walked in CHUNK_SIZE windows so an arbitrarily large field is
	 * matched in full and a single huge item can be paused mid-scan. The field is
	 * still loaded whole into memory by the row fetch (get_posts()/get_comments()/
	 * $wpdb) — chunking bounds per-call regex cost and enables resume, not memory.
	 */
	const CHUNK_SIZE = 1024 * 1024;

	/**
	 * Tail re-scanned at the end of every chunk so a signature straddling a chunk
	 * boundary is still matched. See FileContentMalwareCheck::OVERLAP_BYTES.
	 */
	const OVERLAP_BYTES = 64 * 1024;

	/**
	 * Bytes matched per window (one chunk plus the overlap tail).
	 *
	 * @var int
	 */
	const READ_SIZE = self::CHUNK_SIZE + self::OVERLAP_BYTES;

	/** @var BlocklistedUrlFinder|null */
	private $blocklist_finder;
	/** @var ApiClient|null */
	private $api_client;

	/**
	 * Running per-phase count of fully-scanned rows, accumulated across resume
	 * steps (seeded from / serialised back into the check state) so the
	 * completion summary reports accurate totals. One entry per phase.
	 *
	 * @var array{posts:int,comments:int,options:int}
	 */
	private $phase_totals = array(
		'posts'    => 0,
		'comments' => 0,
		'options'  => 0,
	);

	/**
	 * Running count of domain findings emitted per blocklisted domain, keyed
	 * `site|domain`: shared across all three phases and accumulated across resume steps
	 * (seeded from / serialised back into the check state, like $phase_totals), but reset
	 * at a site handover — the same injection on ten sites is ten findings worth having.
	 * Enforces MAX_FINDINGS_PER_DOMAIN.
	 *
	 * @var array<string,int>
	 */
	private $domain_seen = array();

	/**
	 * Memoised state of the domain blocklist option (OPTION_DOMAIN_BLOCKLIST).
	 *
	 * @var bool|null
	 */
	private $domain_blocklist;

	/** The site this step is scanning; the cursor rides in the check's state.
	 *
	 * @var int */
	private $site = 0;

	public function __construct(
		?MalwareSignaturesProvider $signature_provider = null,
		?BlocklistedUrlFinder $blocklist_finder = null,
		?ApiClient $api_client = null
	) {
		$this->signature_provider = $signature_provider;
		$this->blocklist_finder   = $blocklist_finder;
		$this->api_client         = $api_client;
	}

	public function id(): string {
		return ScanSettings::CHECK_DATABASE_CONTENT;
	}

	public function label(): string {
		return __( 'Scanning database content for malicious code', 'durabl' );
	}

	/**
	 * Runs the check.
	 *
	 * @param array<string, mixed>|null $state Null on the first call, else the state the previous step returned.
	 */
	public function run( ?array $state = null ): CheckRunResult {
		$signatures = null !== $this->signature_provider ? $this->signature_provider->database_signatures() : array();
		// Title-only signatures, applied to post_title alone in the posts phase
		// (in addition to the concatenated db-content scan above). Markup like
		// <script> / meta-refresh is legitimate in post bodies but never in a
		// title, so this catches stored-XSS / SEO-spam title injections the
		// concatenated db scan deliberately tolerates.
		$title_signatures = null !== $this->signature_provider ? $this->signature_provider->title_signatures() : array();

		$domain_enabled = $this->domain_blocklist_enabled();
		$domain_ready   = $domain_enabled && $this->domain_blocklist_ready();

		// Degraded-coverage findings are emitted on the first step only — a
		// resumed step re-evaluates the same conditions and would otherwise
		// duplicate them on every continuation of a multi-step scan.
		$pre_findings = array();
		if ( null === $state ) {
			// No db-targeted signatures. Distinguish a catalog that simply has none
			// from one that could not be loaded at all (remote down and no cache) —
			// the latter means the signature engine checked nothing, so surface it
			// instead of reporting the database content clean.
			if ( empty( $signatures ) && null !== $this->signature_provider && ! $this->signature_provider->is_available() ) {
				$pre_findings[] = $this->signatures_unavailable_finding();
			}
			if ( $domain_enabled && ! $domain_ready ) {
				$pre_findings[] = $this->domain_blocklist_unavailable_finding();
			}
		}

		if ( empty( $signatures ) && empty( $title_signatures ) && ! $domain_ready ) {
			return $this->complete( $pre_findings );
		}

		$this->site  = isset( $state['site'] ) ? (int) $state['site'] : ScanSites::first();
		$phase       = $state['phase'] ?? $this->first_enabled_phase();
		$offset      = is_array( $state ) ? max( 0, (int) ( $state['offset'] ?? 0 ) ) : 0;
		$byte_offset = is_array( $state ) ? max( 0, (int) ( $state['byte_offset'] ?? 0 ) ) : 0;
		// Identity of the row the byte cursor belongs to (post ID / comment ID /
		// option_name). OFFSET pagination can shift if rows are inserted/deleted
		// between steps, so byte_offset is applied only when the head row still
		// matches this identity; otherwise that row is scanned from the start.
		$row_id = is_array( $state ) ? (string) ( $state['row_id'] ?? '' ) : '';
		// Per-engine found flags for the row the byte cursor belongs to, so a row
		// paused after one engine already matched does not re-emit that finding
		// when the scan resumes.
		$row_malware_found = is_array( $state ) && ! empty( $state['row_malware_found'] );
		$row_domain_found  = is_array( $state ) && ! empty( $state['row_domain_found'] );
		// Posts only: whether the title scan already ran for the head row, so a
		// post paused mid-content-scan does not re-scan / re-emit its title finding
		// when the step resumes.
		$row_title_done = is_array( $state ) && ! empty( $state['row_title_done'] );

		// Seed the running totals from the carried state so they accumulate across
		// resume steps; missing keys default to zero.
		$this->phase_totals = array(
			'posts'    => is_array( $state ) ? max( 0, (int) ( $state['totals']['posts'] ?? 0 ) ) : 0,
			'comments' => is_array( $state ) ? max( 0, (int) ( $state['totals']['comments'] ?? 0 ) ) : 0,
			'options'  => is_array( $state ) ? max( 0, (int) ( $state['totals']['options'] ?? 0 ) ) : 0,
		);
		// Per-domain emission counters for the site being scanned.
		$this->domain_seen = is_array( $state ) ? (array) ( $state['domain_seen'] ?? array() ) : array();

		// First step only: seed the expected grand total so the live counter can
		// render "done / total". The persisted value survives resume steps
		// (mark_check_started() resets it only when the check begins), and the
		// snapshot is taken before scanning, so rows added or removed mid-scan
		// drift it slightly — acceptable for a UI hint.
		if ( null === $state && null !== $this->status ) {
			$this->report_progress( 0, $this->estimate_total_rows() );
		}

		$resume = array(
			'row_id'        => $row_id,
			'byte_offset'   => $byte_offset,
			'malware_found' => $row_malware_found,
			'domain_found'  => $row_domain_found,
			'title_done'    => $row_title_done,
		);

		// `done` when every content option is off. Those options are the installation's,
		// so the answer cannot differ per site — there is nothing to walk.
		if ( ! in_array( $phase, array( 'posts', 'comments', 'options' ), true ) ) {
			return $this->complete( $pre_findings );
		}

		// Entered once for the whole step: the phase walk pauses mid-row, so a step
		// spanning two sites would have to track which findings came from which.
		$result = ScanSites::within(
			$this->site,
			function () use ( $phase, $offset, $resume, $signatures, $title_signatures, $domain_ready ): CheckRunResult {
				if ( 'posts' === $phase ) {
					return $this->scan_posts( $offset, $resume, $signatures, $title_signatures, $domain_ready );
				}
				if ( 'comments' === $phase ) {
					return $this->scan_comments( $offset, $resume, $signatures, $domain_ready );
				}

				return $this->scan_options( $offset, $resume, $signatures, $domain_ready );
			}
		);

		$result->findings = $this->attribute_to_site( $this->site, $result->findings );

		if ( ! empty( $pre_findings ) ) {
			$result->findings = array_merge( $pre_findings, $result->findings );
		}

		return $result;
	}

	/**
	 * Walks one row's content in overlapping CHUNK_SIZE windows from $start and
	 * runs both engines on every window. Each engine stops at its first match;
	 * streaming stops once every active engine has its answer.
	 *
	 * Returned keys:
	 *   malware      — fresh signature match from this step, or null
	 *   domain       — fresh blocklisted-domain match from this step, or null
	 *   malware_done — the signature engine needs no further windows of this row
	 *   domain_done  — the domain engine needs no further windows of this row
	 *   next_offset  — non-null when the stage budget hit between windows; resume here
	 *
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 * @return array{malware:?array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string},domain:?array{url:string,domain:string},malware_done:bool,domain_done:bool,next_offset:?int}
	 */
	private function scan_row(
		string $content,
		array $signatures,
		int $start,
		bool $domain_active,
		bool $malware_done,
		bool $domain_done
	): array {
		$malware = null;
		$domain  = null;

		$scan = $this->scan_string_windows(
			$content,
			function ( string $window ) use ( $signatures, $domain_active, &$malware, &$domain, &$malware_done, &$domain_done ): ?bool {
				if ( ! $malware_done && ! empty( $signatures ) ) {
					$match = $this->match_signatures( $window, $signatures );
					if ( null !== $match ) {
						$malware      = $match;
						$malware_done = true;
					}
				}

				if ( $domain_active && ! $domain_done && null !== $this->blocklist_finder ) {
					$domain_match = $this->blocklist_finder->find_in( $window );
					if ( null !== $domain_match ) {
						$domain      = $domain_match;
						$domain_done = true;
					}
				}

				// Stop streaming once every active engine has its answer: the
				// signature engine is "done" when it matched or has no patterns
				// to apply, the domain engine when it matched or is not active.
				if ( ( $malware_done || empty( $signatures ) ) && ( $domain_done || ! $domain_active ) ) {
					return true;
				}

				return null;
			},
			$start
		);

		return array(
			'malware'      => $malware,
			'domain'       => $domain,
			'malware_done' => $malware_done,
			'domain_done'  => $domain_done,
			'next_offset'  => $scan['next_offset'],
		);
	}

	/**
	 * Cheap row-count snapshot summed over the enabled phases, mirroring each
	 * phase's fetch semantics: posts — 'any' post types (exclude_from_search
	 * = false) in the four scanned statuses; comments — approved; options —
	 * the same WHERE clause as scan_options().
	 */
	private function estimate_total_rows(): int {
		// Summed over every site: the numerator climbs across all of them, so one site's
		// denominator would send the live counter past 100 %.
		$total = 0;

		foreach ( $this->site_ids() as $site_id ) {
			$total += ScanSites::within(
				$site_id,
				function (): int {
					return $this->count_site_rows();
				}
			);
		}

		return $total;
	}

	/** The row-count snapshot for the site this is called in. */
	private function count_site_rows(): int {
		$total = 0;
		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_SCAN_POSTS ) ) {
			$total += $this->count_posts();
		}
		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_SCAN_COMMENTS ) ) {
			// Same filter as scan_comments() so the estimate matches what is scanned.
			$total += (int) get_comments(
				array(
					'count'        => true,
					'status'       => 'approve',
					'type__not_in' => array( 'order_note' ),
				)
			);
		}
		if ( $this->is_general_option_enabled( ScanGeneral::OPTION_SCAN_OPTIONS ) ) {
			$total += $this->count_options();
		}
		return $total;
	}

	private function count_posts(): int {
		$count = 0;
		foreach ( get_post_types( array( 'exclude_from_search' => false ) ) as $type ) {
			$counts = wp_count_posts( $type );
			foreach ( array( 'publish', 'draft', 'pending', 'private' ) as $status ) {
				$count += (int) ( $counts->$status ?? 0 );
			}
		}
		return $count;
	}

	private function count_options(): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$count = $wpdb->get_var(
			Sql::prepare(
				'SELECT COUNT(*) FROM %i
				WHERE `option_name` NOT LIKE %s
				AND `option_name` NOT LIKE %s
				AND `option_name` NOT LIKE %s
				AND LENGTH(`option_value`) >= 20',
				$wpdb->options,
				$wpdb->esc_like( '_transient_' ) . '%',
				$wpdb->esc_like( '_site_transient_' ) . '%',
				$wpdb->esc_like( DURABL_PREFIX ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return max( 0, (int) $count );
	}

	private function first_enabled_phase(): string {
		foreach ( array(
			'posts'    => ScanGeneral::OPTION_SCAN_POSTS,
			'comments' => ScanGeneral::OPTION_SCAN_COMMENTS,
			'options'  => ScanGeneral::OPTION_SCAN_OPTIONS,
		) as $phase => $option_id ) {
			if ( $this->is_general_option_enabled( $option_id ) ) {
				return $phase;
			}
		}
		return 'done';
	}

	/**
	 * Returns the next phase after $current that has an enabled option, or null if none.
	 */
	private function next_phase( string $current ): ?string {
		$order = array(
			'posts'    => ScanGeneral::OPTION_SCAN_POSTS,
			'comments' => ScanGeneral::OPTION_SCAN_COMMENTS,
			'options'  => ScanGeneral::OPTION_SCAN_OPTIONS,
		);
		$found = false;
		foreach ( $order as $phase => $option_id ) {
			if ( $found && $this->is_general_option_enabled( $option_id ) ) {
				return $phase;
			}
			if ( $phase === $current ) {
				$found = true;
			}
		}
		return null;
	}

	/**
	 * Scans one batch of posts with both engines, plus a title-only signature
	 * pass over post_title (see $title_signatures).
	 *
	 * @param array{row_id:string,byte_offset:int,malware_found:bool,domain_found:bool,title_done:bool} $resume
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $title_signatures
	 */
	private function scan_posts( int $offset, array $resume, array $signatures, array $title_signatures, bool $domain_ready ): CheckRunResult {
		$posts = get_posts(
			array(
				'numberposts'      => self::POSTS_BATCH_SIZE,
				'offset'           => $offset,
				'post_status'      => array( 'publish', 'draft', 'pending', 'private' ),
				'post_type'        => 'any',
				'suppress_filters' => false,
				'orderby'          => 'ID',
				'order'            => 'ASC',
			)
		);

		$findings = array();
		foreach ( $posts as $i => $post ) {
			$content = $post->post_title . ' ' . $post->post_content . ' ' . $post->post_excerpt;
			$head    = $this->is_resumed_row( $i, (string) $post->ID, $resume );
			$scan    = $this->scan_row(
				$content,
				$signatures,
				$head ? $resume['byte_offset'] : 0,
				$domain_ready,
				$head && $resume['malware_found'],
				$head && $resume['domain_found']
			);

			if ( null !== $scan['malware'] ) {
				$match      = $scan['malware'];
				$title      = CheckFinding::plain_text( (string) $post->post_title );
				$findings[] = $this->make_finding(
					$match,
					sprintf(
					/* translators: post title */
						__( 'Suspicious code in post: %s', 'durabl' ),
						'' !== $title && '0' !== $title ? $title : '#' . $post->ID
					),
					array(
						'post_id'           => $post->ID,
						'post_title'        => $title,
						'post_type'         => $post->post_type,
						'post_status'       => $post->post_status,
						'matched_text'      => $this->truncate_match( $match['matched'] ),
						'signature_id'      => $match['id'],
						'signature_src'     => $match['source'],
						'malware_type'      => $match['type'],
						'signature_version' => $match['version'],
						'edit_url'          => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
					)
				);
			}

			if ( null !== $scan['domain'] && $this->domain_finding_allowed( $scan['domain']['domain'] ) ) {
				$findings[] = $this->post_domain_finding( $post, $scan['domain'] );
			}

			// Title-only pass: the title is short, so match it directly (no
			// chunking/streaming). Skipped on the resumed head row when it already
			// ran on the step that paused this post, so it never double-emits.
			$title_found = $head && $resume['title_done'];
			if ( ! $title_found && ! empty( $title_signatures ) ) {
				$title_match = $this->match_signatures( (string) $post->post_title, $title_signatures );
				if ( null !== $title_match ) {
					$findings[] = $this->bad_post_title_finding( $post, $title_match );
				}
			}

			if ( null !== $scan['next_offset'] ) {
				// Paused mid-item: resume this exact row (absolute offset + index) at
				// the byte cursor, pinned to the row identity so an OFFSET shift between
				// steps cannot apply the cursor to the wrong row. Findings already
				// emitted for this row are flagged so the resumed step skips them.
				return $this->resume_at(
					'posts',
					$offset + $i,
					$findings,
					array(
						'byte_offset'   => $scan['next_offset'],
						'row_id'        => (string) $post->ID,
						'malware_found' => $scan['malware_done'],
						'domain_found'  => $scan['domain_done'],
						'title_done'    => true,
					)
				);
			}

			++$this->phase_totals['posts'];
			$this->report_progress( 1 );

			if ( null !== $this->timer && $this->timer->exceeded() ) {
				// Stage budget hit on an item boundary: resume at the next row.
				return $this->resume_at( 'posts', $offset + $i + 1, $findings );
			}
		}

		if ( count( $posts ) >= self::POSTS_BATCH_SIZE ) {
			return $this->resume_at( 'posts', $offset + self::POSTS_BATCH_SIZE, $findings );
		}

		return $this->advance_phase( 'posts', $findings );
	}

	/**
	 * Scans one batch of approved comments with both engines.
	 *
	 * @param array{row_id:string,byte_offset:int,malware_found:bool,domain_found:bool,title_done:bool} $resume
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 */
	private function scan_comments( int $offset, array $resume, array $signatures, bool $domain_ready ): CheckRunResult {
		$comments = get_comments(
			array(
				'number'       => self::COMMENTS_BATCH_SIZE,
				'offset'       => $offset,
				'status'       => 'approve',
				'type__not_in' => array( 'order_note' ),
				'orderby'      => 'comment_ID',
				'order'        => 'ASC',
			)
		);

		$findings = array();
		foreach ( $comments as $i => $comment ) {
			$content = $comment->comment_content . ' ' . $comment->comment_author_url . ' ' . $comment->comment_author;
			$head    = $this->is_resumed_row( $i, (string) $comment->comment_ID, $resume );
			$scan    = $this->scan_row(
				$content,
				$signatures,
				$head ? $resume['byte_offset'] : 0,
				$domain_ready,
				$head && $resume['malware_found'],
				$head && $resume['domain_found']
			);

			if ( null !== $scan['malware'] ) {
				$match      = $scan['malware'];
				$findings[] = $this->make_finding(
					$match,
					sprintf(
					/* translators: comment ID */
						__( 'Suspicious content in comment #%d', 'durabl' ),
						$comment->comment_ID
					),
					array(
						'comment_id'        => $comment->comment_ID,
						'post_id'           => $comment->comment_post_ID,
						'matched_text'      => $this->truncate_match( $match['matched'] ),
						'signature_id'      => $match['id'],
						'signature_src'     => $match['source'],
						'malware_type'      => $match['type'],
						'signature_version' => $match['version'],
					)
				);
			}

			if ( null !== $scan['domain'] && $this->domain_finding_allowed( $scan['domain']['domain'] ) ) {
				$findings[] = $this->comment_domain_finding( $comment, $scan['domain'] );
			}

			if ( null !== $scan['next_offset'] ) {
				return $this->resume_at(
					'comments',
					$offset + $i,
					$findings,
					array(
						'byte_offset'   => $scan['next_offset'],
						'row_id'        => (string) $comment->comment_ID,
						'malware_found' => $scan['malware_done'],
						'domain_found'  => $scan['domain_done'],
					)
				);
			}

			++$this->phase_totals['comments'];
			$this->report_progress( 1 );

			if ( null !== $this->timer && $this->timer->exceeded() ) {
				return $this->resume_at( 'comments', $offset + $i + 1, $findings );
			}
		}

		if ( count( $comments ) >= self::COMMENTS_BATCH_SIZE ) {
			return $this->resume_at( 'comments', $offset + self::COMMENTS_BATCH_SIZE, $findings );
		}

		return $this->advance_phase( 'comments', $findings );
	}

	/**
	 * Scan one options-table page.
	 *
	 * @param array{row_id:string,byte_offset:int,malware_found:bool,domain_found:bool,title_done:bool} $resume
	 * @param array<int,array{id:string,pattern:string,severity:string,type:string,description:string,source:string,version:string}> $signatures
	 */
	private function scan_options( int $offset, array $resume, array $signatures, bool $domain_ready ): CheckRunResult {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared by Sql::prepare().
		$rows = $wpdb->get_results(
			Sql::prepare(
				'SELECT `option_name`, `option_value` FROM %i
				WHERE `option_name` NOT LIKE %s
				AND `option_name` NOT LIKE %s
				AND `option_name` NOT LIKE %s
				AND LENGTH(`option_value`) >= 20
				ORDER BY `option_name` ASC
				LIMIT %d OFFSET %d',
				$wpdb->options,
				$wpdb->esc_like( '_transient_' ) . '%',
				$wpdb->esc_like( '_site_transient_' ) . '%',
				$wpdb->esc_like( DURABL_PREFIX ) . '%',
				self::OPTIONS_BATCH_SIZE,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		// get_results() answers a list; array_values() states it for the row index below.
		$rows           = is_array( $rows ) ? array_values( $rows ) : array();
		$findings       = array();
		$signature_seen = array();

		foreach ( $rows as $i => $row ) {
			$head = $this->is_resumed_row( $i, (string) $row['option_name'], $resume );
			$scan = $this->scan_row(
				(string) $row['option_value'],
				$signatures,
				$head ? $resume['byte_offset'] : 0,
				$domain_ready,
				$head && $resume['malware_found'],
				$head && $resume['domain_found']
			);

			if ( null !== $scan['malware'] ) {
				$match = $scan['malware'];

				// Cap findings per signature to avoid flooding when one signature matches many options.
				$signature_seen[ $match['id'] ] = ( $signature_seen[ $match['id'] ] ?? 0 ) + 1;
				if ( $signature_seen[ $match['id'] ] <= 3 ) {
					$findings[] = $this->make_finding(
						$match,
						sprintf(
						/* translators: option name */
							__( 'Suspicious code in database option: %s', 'durabl' ),
							$row['option_name']
						),
						array(
							'option_name'       => $row['option_name'],
							'matched_text'      => $this->truncate_match( $match['matched'] ),
							'signature_id'      => $match['id'],
							'signature_src'     => $match['source'],
							'malware_type'      => $match['type'],
							'signature_version' => $match['version'],
						)
					);
				}
			}

			if ( null !== $scan['domain'] && $this->domain_finding_allowed( $scan['domain']['domain'] ) ) {
				$findings[] = $this->option_domain_finding( (string) $row['option_name'], $scan['domain'] );
			}

			if ( null !== $scan['next_offset'] ) {
				return $this->resume_at(
					'options',
					$offset + $i,
					$findings,
					array(
						'byte_offset'   => $scan['next_offset'],
						'row_id'        => (string) $row['option_name'],
						'malware_found' => $scan['malware_done'],
						'domain_found'  => $scan['domain_done'],
					)
				);
			}

			++$this->phase_totals['options'];
			$this->report_progress( 1 );

			if ( null !== $this->timer && $this->timer->exceeded() ) {
				return $this->resume_at( 'options', $offset + $i + 1, $findings );
			}
		}

		if ( count( $rows ) >= self::OPTIONS_BATCH_SIZE ) {
			return $this->resume_at( 'options', $offset + self::OPTIONS_BATCH_SIZE, $findings );
		}

		// Options is the last phase *of a site*, so a short batch ends this site's work —
		// which is the next site's turn, or the end of the check. `advance_phase()` owns
		// that decision for all three phases; short-circuiting to `complete_scan()` here is
		// what once finished the check on the first site of a network.
		return $this->advance_phase( 'options', $findings );
	}

	/**
	 * Whether the row at $index is the head row of a resumed batch whose saved
	 * identity still matches, i.e. the byte cursor and found-flags in the carried
	 * state belong to it (so an OFFSET shift between steps can never apply them
	 * to a different row).
	 *
	 * @param array{row_id:string,byte_offset:int,malware_found:bool,domain_found:bool,title_done:bool} $resume
	 */
	private function is_resumed_row( int $index, string $identity, array $resume ): bool {
		return 0 === $index && '' !== $resume['row_id'] && $identity === $resume['row_id'];
	}

	/**
	 * Builds a resume CheckRunResult that re-enters $phase at the given row
	 * offset. $carry holds the optional mid-row cursor (byte_offset, row_id,
	 * per-engine found flags); keys default to "start the head row from scratch".
	 * Running totals and the per-domain emission counters are serialised straight
	 * from instance state, so every resume path preserves them uniformly.
	 *
	 * @param CheckFinding[] $findings
	 * @param array{byte_offset?:int,row_id?:string,malware_found?:bool,domain_found?:bool,title_done?:bool} $carry
	 */
	private function resume_at( string $phase, int $offset, array $findings, array $carry = array() ): CheckRunResult {
		$this->report_progress( 0, null, true );
		return new CheckRunResult(
			$findings,
			array(
				'site'              => $this->site,
				'phase'             => $phase,
				'offset'            => $offset,
				'byte_offset'       => (int) ( $carry['byte_offset'] ?? 0 ),
				'row_id'            => (string) ( $carry['row_id'] ?? '' ),
				'row_malware_found' => ! empty( $carry['malware_found'] ),
				'row_domain_found'  => ! empty( $carry['domain_found'] ),
				'row_title_done'    => ! empty( $carry['title_done'] ),
				'totals'            => $this->phase_totals,
				'domain_seen'       => $this->domain_seen,
			)
		);
	}

	/**
	 * Moves to the next enabled phase after $current, or completes the check when
	 * there is none.
	 *
	 * @param CheckFinding[] $findings
	 */
	private function advance_phase( string $current, array $findings ): CheckRunResult {
		$next = $this->next_phase( $current );
		if ( null === $next ) {
			return $this->advance_site( $findings );
		}
		return $this->resume_at( $next, 0, $findings );
	}

	/**
	 * Hand over to the next site, or finish the check. The row totals carry across, since
	 * they feed one coverage line for the whole check; the phase and row cursors reset
	 * because they index this site's rows, and so do the per-domain counters — their keys
	 * name the site just finished and are never consulted again, so carrying them would
	 * grow the checkpoint by every domain of every site scanned so far.
	 *
	 * @param CheckFinding[] $findings
	 */
	private function advance_site( array $findings ): CheckRunResult {
		$next = ScanSites::next( $this->site );
		if ( null === $next ) {
			return $this->complete_scan( $findings );
		}

		$this->report_progress( 0, null, true );

		return new CheckRunResult(
			$findings,
			array(
				'site'        => $next,
				'phase'       => $this->first_enabled_phase(),
				'offset'      => 0,
				'byte_offset' => 0,
				'row_id'      => '',
				'totals'      => $this->phase_totals,
				'domain_seen' => array(),
			)
		);
	}

	/**
	 * Terminal completion shared by every phase path: reports the step's row delta
	 * to the live counter and logs one cumulative coverage line (posts/comments/
	 * options scanned across all resume steps), so the persisted activity log keeps
	 * a record of what the database scan actually covered.
	 *
	 * @param CheckFinding[] $findings
	 */
	private function complete_scan( array $findings ): CheckRunResult {
		$this->report_progress( 0, null, true );
		$this->log_info(
			'db_scan_complete',
			sprintf(
			/* translators: 1: posts scanned, 2: comments scanned, 3: options scanned */
				__( 'Database content scan finished (%1$d posts, %2$d comments, %3$d options)', 'durabl' ),
				$this->phase_totals['posts'],
				$this->phase_totals['comments'],
				$this->phase_totals['options']
			),
			$this->phase_totals
		);
		return $this->complete( $findings );
	}

	/**
	 * Builds a suspicious-content finding from a signature match.
	 *
	 * @param array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string} $pattern_match
	 * @param array<string, mixed> $data
	 */
	private function make_finding( array $pattern_match, string $title, array $data ): CheckFinding {
		return $this->finding(
			$pattern_match['severity'],
			CheckFinding::TYPE_SUSPICIOUS_CONTENT,
			$title,
			$pattern_match['description'],
			$data
		);
	}

	/**
	 * Builds a title-injection finding for a post. Distinct type (not
	 * TYPE_SUSPICIOUS_CONTENT) so it carries its own severity, ignore identity
	 * (post + signature), and UI label. Severity is whatever the matched
	 * signature declares. The title is stored as plain text — decoded, never
	 * escaped — per the scanner escaping invariant: React escapes at render.
	 *
	 * @param array{id:string,severity:string,type:string,description:string,matched:string,source:string,version:string} $title_match
	 */
	private function bad_post_title_finding( \WP_Post $post, array $title_match ): CheckFinding {
		$title = CheckFinding::plain_text( (string) $post->post_title );
		return $this->finding(
			$title_match['severity'],
			CheckFinding::TYPE_BAD_POST_TITLE,
			sprintf(
				/* translators: post title */
				__( 'Suspicious code in post title: %s', 'durabl' ),
				'' !== $title && '0' !== $title ? $title : '#' . $post->ID
			),
			$title_match['description'],
			array(
				'post_id'           => $post->ID,
				'post_title'        => $title,
				'post_type'         => $post->post_type,
				'post_status'       => $post->post_status,
				'matched_text'      => $this->truncate_match( $title_match['matched'] ),
				'signature_id'      => $title_match['id'],
				'signature_src'     => $title_match['source'],
				'malware_type'      => $title_match['type'],
				'signature_version' => $title_match['version'],
				'edit_url'          => admin_url( 'post.php?post=' . $post->ID . '&action=edit' ),
			)
		);
	}

	/**
	 * Builds a blocklisted-URL finding for a post.
	 *
	 * @param array{url:string,domain:string} $domain_match
	 */
	private function post_domain_finding( \WP_Post $post, array $domain_match ): CheckFinding {
		$title = CheckFinding::plain_text( (string) $post->post_title );
		return $this->low(
			CheckFinding::TYPE_BLOCKLISTED_URL,
			sprintf(
			/* translators: post title */
				__( 'Blocklisted URL in post: %s', 'durabl' ),
				'' !== $title && '0' !== $title ? $title : '#' . $post->ID
			),
			__( 'This post contains a URL whose domain matches the local Trafficmind domain blocklist. Review the link and remove it if it was injected or points to a spam, malware, or phishing destination.', 'durabl' ),
			array(
				'source'         => 'post',
				'post_id'        => $post->ID,
				'post_title'     => $title,
				'matched_url'    => $domain_match['url'],
				'matched_domain' => $domain_match['domain'],
				'edit_link'      => get_edit_post_link( $post->ID, 'raw' ),
			)
		);
	}

	/**
	 * Builds a blocklisted-URL finding for a comment.
	 *
	 * @param array{url:string,domain:string} $domain_match
	 */
	private function comment_domain_finding( \WP_Comment $comment, array $domain_match ): CheckFinding {
		return $this->low(
			CheckFinding::TYPE_BLOCKLISTED_URL,
			sprintf(
			/* translators: comment ID */
				__( 'Blocklisted URL in comment #%d', 'durabl' ),
				$comment->comment_ID
			),
			__( 'A URL in this comment matches the local Trafficmind domain blocklist. Review the comment and remove the URL if it is spam or malicious.', 'durabl' ),
			array(
				'source'         => 'comment',
				'comment_id'     => $comment->comment_ID,
				'comment_author' => $comment->comment_author,
				'comment_date'   => $comment->comment_date,
				'matched_url'    => $domain_match['url'],
				'matched_domain' => $domain_match['domain'],
			)
		);
	}

	/**
	 * Builds a blocklisted-URL finding for an options-table row.
	 *
	 * @param array{url:string,domain:string} $domain_match
	 */
	private function option_domain_finding( string $option_name, array $domain_match ): CheckFinding {
		return $this->low(
			CheckFinding::TYPE_BLOCKLISTED_URL,
			sprintf(
			/* translators: option name */
				__( 'Blocklisted URL found in database option: %s', 'durabl' ),
				$option_name
			),
			__( 'A URL in this WordPress option matches the local Trafficmind domain blocklist. Review the entry and remove the URL if it is malicious or unwanted.', 'durabl' ),
			array(
				'source'         => 'option',
				'option_name'    => $option_name,
				'matched_url'    => $domain_match['url'],
				'matched_domain' => $domain_match['domain'],
			)
		);
	}

	/**
	 * Memoised lookup of the domain blocklist option.
	 */
	private function domain_blocklist_enabled(): bool {
		if ( null === $this->domain_blocklist ) {
			$this->domain_blocklist = $this->is_general_option_enabled( ScanGeneral::OPTION_DOMAIN_BLOCKLIST );
		}
		return $this->domain_blocklist;
	}

	private function domain_blocklist_ready(): bool {
		return null !== $this->api_client
			&& $this->api_client->has_credentials()
			&& null !== $this->blocklist_finder
			&& $this->blocklist_finder->is_available();
	}

	/**
	 * Degraded-coverage finding emitted when the malware signature catalog could
	 * not be loaded (remote endpoint unreachable and no local cache), so the
	 * database content was not scanned this run. Mirrors the "unreachable"
	 * findings in the network checks; the title is kept stable so its ignore
	 * identity resolves via the title fallback.
	 */
	private function signatures_unavailable_finding(): CheckFinding {
		return $this->low(
			CheckFinding::TYPE_CONFIG_ISSUE,
			__( 'Database malware signatures unavailable', 'durabl' ),
			__( 'The malware signature catalog could not be fetched from the Trafficmind backend and no cached copy was available, so post, comment, and option content was not scanned for malicious code this run. The scan continues; re-run it once connectivity is restored.', 'durabl' ),
			array( CheckFinding::DATA_COVERAGE_GAP => true )
		);
	}

	/**
	 * Degraded-coverage finding for the domain engine: distinguishes a missing
	 * installation token from a missing/corrupt blocklist snapshot. Titles are
	 * kept stable so their ignore identity resolves via the title fallback.
	 */
	private function domain_blocklist_unavailable_finding(): CheckFinding {
		if ( null === $this->api_client || ! $this->api_client->has_credentials() ) {
			return $this->low(
				CheckFinding::TYPE_CONFIG_ISSUE,
				__( 'Domain blocklist credentials unavailable', 'durabl' ),
				__( 'The domain blocklist scan requires a Trafficmind installation token. The scan continues, but database URLs were not checked against the local domain blocklist this run.', 'durabl' )
			);
		}
		return $this->low(
			CheckFinding::TYPE_CONFIG_ISSUE,
			__( 'Domain blocklist unavailable', 'durabl' ),
			__( 'The domain blocklist file has not been downloaded yet or could not be read. The scan continues, but database URLs were not checked against the local domain blocklist this run.', 'durabl' )
		);
	}

	/**
	 * Records one more sighting of $domain and reports whether a finding may still
	 * be emitted for it. The counter keeps incrementing past the cap (so the state
	 * stays an honest sighting tally), but emission stops once MAX_FINDINGS_PER_DOMAIN
	 * is reached — shared across posts, comments, and options so one injected domain
	 * cannot flood the issue list regardless of where it appears.
	 */
	private function domain_finding_allowed( string $domain ): bool {
		$key                       = $this->site . '|' . $domain;
		$this->domain_seen[ $key ] = ( $this->domain_seen[ $key ] ?? 0 ) + 1;
		return $this->domain_seen[ $key ] <= self::MAX_FINDINGS_PER_DOMAIN;
	}

	private function truncate_match( string $matched_text ): string {
		if ( strlen( $matched_text ) <= self::MAX_MATCH_LENGTH ) {
			return $matched_text;
		}

		return substr( $matched_text, 0, self::MAX_MATCH_LENGTH ) . '...';
	}
}
