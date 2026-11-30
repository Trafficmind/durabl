<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Hardening\CspLearning;
use Durabl\Plugin\Hardening\CspLearningScript;
use Durabl\Plugin\Hardening\SecurityHeaderSettings;
use Durabl\Plugin\Repository\CspSourcesRepository;
use Durabl\Plugin\Tools\FixedWindowCounter;
use Durabl\Plugin\Tools\LoopbackRequest;
use Durabl\Plugin\Tools\NamedLock;
use Durabl\Plugin\Tools\Sentences;

defined( 'ABSPATH' ) || exit;

/**
 * CSP (Content Security Policy) learning mode's session: start, stop, close, the
 * retention purge, the collector's reports and its self-check. The state is written on
 * the security headers save lock ({@see SecurityHeadersService::change_learning()}), and
 * each transition is decided on the state read inside it, so two administrators cannot
 * both start or close a session.
 */
class CspLearningService {

	/** The counter of new sources per client ({@see CspLearning::NEW_SOURCES_PER_CLIENT}). */
	private const NEW_SOURCES_BUCKET = 'csp_learning_sources';

	/** The counter of new pages per client ({@see CspLearning::NEW_PAGES_PER_CLIENT}). */
	private const NEW_PAGES_BUCKET = 'csp_learning_pages';

	/**
	 * The network lock every report write runs under, taken without waiting, so the
	 * session limits and the client budgets are read and spent by one report at a time.
	 */
	private const RECORD_LOCK = 'csp_learning_record';

	/** Seconds the self-check waits for the report route. */
	private const CHECK_TIMEOUT_SECONDS = 10;

	/** The statuses of a self-check answer that can be the REST API refusing the route. */
	private const REST_REFUSALS = array( 401, 403, 404 );

	/** What the self-check posts: a packet for the page `/` with no item, which writes nothing. */
	private const CHECK_PACKET = '{"p":"2f","i":[]}';

	/** @var SecurityHeadersService */
	private $headers;

	/** @var CspSourcesRepository */
	private $sources;

	/**
	 * The Allow or Dismiss decision of the review in progress, made inside the save lock
	 * and read by the step that writes the dismissed marks there.
	 *
	 * @var array{policy: array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}|null, done: int[], skipped: list<array{id: int, reason: string}>, marks: int[]}|null
	 */
	private $decided = null;

	public function __construct( SecurityHeadersService $headers, CspSourcesRepository $sources ) {
		$this->headers = $headers;
		$this->sources = $sources;
	}

	/**
	 * The state now.
	 *
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}
	 */
	public function status(): array {
		return CspLearning::status( SecurityHeaderSettings::learning(), time() );
	}

	/** Whether a session runs now. */
	public function is_running(): bool {
		return CspLearning::STATE_RUNNING === CspLearning::state( SecurityHeaderSettings::learning(), time() );
	}

	/**
	 * The state and the review counts, as the status route answers them: times in UTC ISO
	 * 8601, the listed sources ({@see CspLearning::items()}) in all (`detected`) and per
	 * status, and whether the session holds {@see CspLearning::MAX_SOURCES} entries.
	 *
	 * @return array{state: string, started_at: string|null, ends_at: string|null, collector: string|null, detected: int, pending: int, allowed: int, dismissed: int, truncated: bool}|\WP_Error
	 */
	public function overview() {
		$rows = $this->sources->all();
		if ( null === $rows ) {
			return self::unreadable();
		}

		$status = $this->status();
		$counts = self::counts( CspLearning::items( $rows, SecurityHeaderSettings::csp() ) );

		return array(
			'state'      => $status['state'],
			'started_at' => self::iso( $status['started_at'] ),
			'ends_at'    => self::iso( $status['ends_at'] ),
			'collector'  => $status['collector'],
			'detected'   => array_sum( $counts ),
			'pending'    => $counts[ CspLearning::STATUS_PENDING ],
			'allowed'    => $counts[ CspLearning::STATUS_ALLOWED ],
			'dismissed'  => $counts[ CspLearning::STATUS_DISMISSED ],
			'truncated'  => CspLearning::truncated( count( $rows ) ),
		);
	}

	/**
	 * The listed sources grouped by card row, in the card's order, each with its first
	 * {@see CspLearning::LISTED_PAGES} pages and its page count; `since` is the session's
	 * start.
	 *
	 * @return array{since: string|null, counts: array<string, int>, truncated: bool, groups: list<array{directive: string, sources: list<array{id: int, source: string, status: string, sensitive: bool, pages: string[], page_count: int}>}>}|\WP_Error
	 */
	public function listing() {
		$rows = $this->sources->all();
		if ( null === $rows ) {
			return self::unreadable();
		}

		$items = CspLearning::items( $rows, SecurityHeaderSettings::csp() );
		$pages = $this->listed_pages( $items );
		if ( null === $pages ) {
			return self::unreadable();
		}

		$groups = array();
		foreach ( $items as $item ) {
			$groups[ $item['directive'] ][] = self::answer( $item, $pages[ $item['id'] ] );
		}

		$listed = array();
		foreach ( $groups as $directive => $sources ) {
			$listed[] = array(
				'directive' => (string) $directive,
				'sources'   => $sources,
			);
		}

		return array(
			'since'     => self::iso( $this->status()['started_at'] ),
			'counts'    => self::counts( $items ),
			'truncated' => CspLearning::truncated( count( $rows ) ),
			'groups'    => $listed,
		);
	}

	/**
	 * One listed source with every page it was reported on, its card row in `directive`.
	 * `$id` may be any entry of the source; a source not listed is not found.
	 *
	 * @return array{id: int, directive: string, source: string, status: string, sensitive: bool, pages: string[], page_count: int}|\WP_Error
	 */
	public function source( int $id ) {
		$rows = $this->sources->all();
		if ( null === $rows ) {
			return self::unreadable();
		}

		foreach ( CspLearning::items( $rows, SecurityHeaderSettings::csp() ) as $item ) {
			if ( ! in_array( $id, $item['ids'], true ) ) {
				continue;
			}

			$pages = $this->all_pages( $item['ids'] );
			if ( null === $pages ) {
				return self::unreadable();
			}

			return array( 'directive' => $item['directive'] ) + self::answer(
				$item,
				array(
					'pages'      => $pages,
					'page_count' => count( $pages ),
				)
			);
		}

		return ApiError::not_found( 'csp_learning_source_not_found', __( 'This source is no longer listed', 'durabl' ) );
	}

	/**
	 * Allow the sources `$ids` name in their card rows ({@see CspLearning::allow()}).
	 *
	 * @param int[] $ids
	 * @return array{policies: array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>, status: array<string, mixed>, sources: array<string, mixed>, done: int[], skipped: list<array{id: int, reason: string}>}|\WP_Error
	 */
	public function allow( array $ids ) {
		return $this->review( $ids, true );
	}

	/**
	 * Dismiss the sources `$ids` name ({@see CspLearning::dismiss()}).
	 *
	 * @param int[] $ids
	 * @return array{policies: array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>, status: array<string, mixed>, sources: array<string, mixed>, done: int[], skipped: list<array{id: int, reason: string}>}|\WP_Error
	 */
	public function dismiss( array $ids ) {
		return $this->review( $ids, false );
	}

	/**
	 * Decide Allow or Dismiss on the CSP policy and the entries read inside the security
	 * headers save lock, write the policy through the same checks as `PUT …/csp` (a ticked
	 * row refused there fails the request, nothing written), then the dismissed marks,
	 * still inside the lock. The answer carries every policy as stored, the status and the
	 * listing, so the screen needs no other read.
	 *
	 * @param int[] $ids
	 * @return array{policies: array<string, array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>}>, status: array<string, mixed>, sources: array<string, mixed>, done: int[], skipped: list<array{id: int, reason: string}>}|\WP_Error
	 */
	private function review( array $ids, bool $allow ) {
		$this->decided = null;
		$policies      = $this->headers->change(
			SecurityHeaderSettings::POLICY_CSP,
			function ( array $policy ) use ( $ids, $allow ) {
				$rows = $this->sources->all();
				if ( null === $rows ) {
					return self::unreadable();
				}

				$this->decided = $allow ? CspLearning::allow( $policy, $rows, $ids ) : CspLearning::dismiss( $policy, $rows, $ids );

				return $this->decided['policy'];
			},
			function () use ( $allow ) {
				$marks = null === $this->decided ? array() : $this->decided['marks'];
				if ( array() === $marks || $this->sources->set_dismissed( $marks, ! $allow ) ) {
					return true;
				}

				return ApiError::internal( 'csp_learning_not_saved' );
			}
		);
		$decided       = $this->decided;
		$this->decided = null;
		if ( $policies instanceof \WP_Error ) {
			return $policies;
		}

		$status = $this->overview();
		if ( $status instanceof \WP_Error ) {
			return $status;
		}
		$sources = $this->listing();
		if ( $sources instanceof \WP_Error ) {
			return $sources;
		}

		return array(
			'policies' => $policies,
			'status'   => $status,
			'sources'  => $sources,
			'done'     => null === $decided ? array() : $decided['done'],
			'skipped'  => null === $decided ? array() : $decided['skipped'],
		);
	}

	/**
	 * The pages each listed item shows, keyed by its id: its first
	 * {@see CspLearning::LISTED_PAGES} and how many it has. An item of one entry is read
	 * with one bounded statement for all; an item merged from equivalent entries reads its
	 * entries' pages in full, since their union cannot be counted from per-entry counts.
	 * Null when a read failed.
	 *
	 * @param list<array{id: int, ids: int[]}> $items
	 * @return array<int, array{pages: string[], page_count: int}>|null
	 */
	private function listed_pages( array $items ): ?array {
		$single = array();
		$merged = array();
		foreach ( $items as $item ) {
			if ( 1 === count( $item['ids'] ) ) {
				$single[] = $item['id'];
			} else {
				$merged = array_merge( $merged, $item['ids'] );
			}
		}

		$counts = $this->sources->page_counts( $single );
		$first  = $this->sources->first_pages( $single, CspLearning::LISTED_PAGES );
		$all    = $this->pages_by_source( $merged );
		if ( null === $counts || null === $first || null === $all ) {
			return null;
		}

		$pages = array();
		foreach ( $items as $item ) {
			if ( 1 === count( $item['ids'] ) ) {
				$pages[ $item['id'] ] = array(
					'pages'      => $first[ $item['id'] ] ?? array(),
					'page_count' => $counts[ $item['id'] ] ?? 0,
				);
				continue;
			}

			$union                = self::union( $all, $item['ids'] );
			$pages[ $item['id'] ] = array(
				'pages'      => array_slice( $union, 0, CspLearning::LISTED_PAGES ),
				'page_count' => count( $union ),
			);
		}

		return $pages;
	}

	/**
	 * Every page of the given entries, in path order, each once; null when the read failed.
	 *
	 * @param int[] $ids
	 * @return string[]|null
	 */
	private function all_pages( array $ids ): ?array {
		$by_source = $this->pages_by_source( $ids );

		return null === $by_source ? null : self::union( $by_source, $ids );
	}

	/**
	 * Every page of the given entries, keyed by entry id; null when the read failed.
	 *
	 * @param int[] $ids
	 * @return array<int, string[]>|null
	 */
	private function pages_by_source( array $ids ): ?array {
		if ( array() === $ids ) {
			return array();
		}

		$pages = $this->sources->pages( $ids );
		if ( null === $pages ) {
			return null;
		}

		$by_source = array();
		foreach ( $pages as $page ) {
			$by_source[ $page->source_id ][] = $page->page;
		}

		return $by_source;
	}

	/**
	 * The pages of several entries, each once, in path order.
	 *
	 * @param array<int, string[]> $by_source
	 * @param int[]                $ids
	 * @return string[]
	 */
	private static function union( array $by_source, array $ids ): array {
		$union = array();
		foreach ( $ids as $id ) {
			foreach ( $by_source[ $id ] ?? array() as $page ) {
				$union[ $page ] = true;
			}
		}

		$union = array_map( 'strval', array_keys( $union ) );
		sort( $union, SORT_STRING );

		return $union;
	}

	/**
	 * A listed item as the routes answer it.
	 *
	 * @param array{id: int, source: string, status: string, sensitive: bool} $item
	 * @param array{pages: string[], page_count: int}                         $pages
	 * @return array{id: int, source: string, status: string, sensitive: bool, pages: string[], page_count: int}
	 */
	private static function answer( array $item, array $pages ): array {
		return array(
			'id'         => $item['id'],
			'source'     => $item['source'],
			'status'     => $item['status'],
			'sensitive'  => $item['sensitive'],
			'pages'      => $pages['pages'],
			'page_count' => $pages['page_count'],
		);
	}

	/**
	 * The listed items per status.
	 *
	 * @param list<array{status: string}> $items
	 * @return array<string, int>
	 */
	private static function counts( array $items ): array {
		$counts = array_fill_keys( CspLearning::STATUSES, 0 );
		foreach ( $items as $item ) {
			++$counts[ $item['status'] ];
		}

		return $counts;
	}

	/** A UTC Unix time as ISO 8601, or null. */
	private static function iso( ?int $time ): ?string {
		return null === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	private static function unreadable(): \WP_Error {
		return ApiError::internal( 'csp_learning_not_read' );
	}

	/**
	 * Record a checked report ({@see \Durabl\Plugin\Hardening\CspLearningReport::parse()})
	 * while a session runs; outside one, or for a client without an address, nothing is
	 * written.
	 *
	 * The sources are read in one statement, and the page for every stored source in one
	 * more: a report of sources and pages already stored costs those two reads and
	 * nothing else. Anything new is written under the network lock
	 * {@see self::RECORD_LOCK}, taken without waiting: a report that finds it held is
	 * dropped, so two reports never both pass a limit one of them reached. Under it the
	 * reads are repeated and only what is missing is added, within the session limits
	 * ({@see CspLearning::MAX_SOURCES}, {@see CspLearning::MAX_SOURCES_PER_DIRECTIVE},
	 * {@see CspLearning::MAX_PAGES_PER_SOURCE}) and the client's budgets
	 * ({@see CspLearning::NEW_SOURCES_PER_CLIENT} sources and
	 * {@see CspLearning::NEW_PAGES_PER_CLIENT} pages per hour). A budget is charged
	 * before its insert and refunded when the insert fails.
	 *
	 * @param array{page: string, sources: list<array{0: string, 1: string}>} $report
	 * @param string                                                          $client The client's address subject; '' adds nothing.
	 */
	public function record( array $report, string $client ): void {
		if ( '' === $client || array() === $report['sources'] || ! $this->is_running() ) {
			return;
		}

		if ( ! $this->adds_anything( $report ) ) {
			return;
		}

		NamedLock::with_network(
			self::RECORD_LOCK,
			0,
			function () use ( $report, $client ): bool {
				$this->write( $report, $client );

				return true;
			}
		);
	}

	/**
	 * Whether the report names a source or a page not stored yet. False when a read
	 * failed: nothing is written on guesswork.
	 *
	 * @param array{page: string, sources: list<array{0: string, 1: string}>} $report
	 */
	private function adds_anything( array $report ): bool {
		$ids = $this->sources->source_ids( $report['sources'] );
		if ( null === $ids ) {
			return false;
		}
		if ( array() !== self::missing_sources( $report['sources'], $ids ) ) {
			return true;
		}

		$source_ids = self::flat_ids( $ids );
		$stored     = $this->sources->stored_pages( self::page_pairs( $source_ids, $report['page'] ) );

		return null !== $stored && array() !== self::missing_pages( $source_ids, $report['page'], $stored );
	}

	/**
	 * Add what the report names and the store misses, under {@see self::RECORD_LOCK}.
	 *
	 * @param array{page: string, sources: list<array{0: string, 1: string}>} $report
	 */
	private function write( array $report, string $client ): void {
		$pages_left = CspLearning::NEW_PAGES_PER_CLIENT - FixedWindowCounter::hits( self::NEW_PAGES_BUCKET, $client, true );
		if ( $pages_left <= 0 ) {
			return;
		}

		$ids = $this->sources->source_ids( $report['sources'] );
		if ( null === $ids ) {
			return;
		}

		$added   = array();
		$missing = self::missing_sources( $report['sources'], $ids );
		if ( array() !== $missing ) {
			$added = $this->add_sources( $missing, $client, $pages_left );
			if ( null === $added ) {
				return;
			}
		}

		// The new sources first, so the page budget never leaves one without its page.
		$source_ids = array_values( array_unique( array_merge( self::flat_ids( $added ), self::flat_ids( $ids ) ) ) );
		$this->add_pages( $source_ids, $report['page'], $client, $pages_left );
	}

	/**
	 * Add the missing sources the session limits and the client's budget admit, at most
	 * `$limit` (the pages the client may still add: each new source takes one). Their ids,
	 * keyed like {@see CspSourcesRepository::source_ids()}; null when a statement failed.
	 *
	 * @param list<array{0: string, 1: string}> $missing
	 * @return array<string, array<string, int>>|null
	 */
	private function add_sources( array $missing, string $client, int $limit ): ?array {
		$budget = min( $limit, CspLearning::NEW_SOURCES_PER_CLIENT - FixedWindowCounter::hits( self::NEW_SOURCES_BUCKET, $client, true ) );
		if ( $budget <= 0 ) {
			return array();
		}

		$counts = $this->sources->source_counts();
		if ( null === $counts ) {
			return null;
		}

		$total         = $counts['total'];
		$per_directive = $counts['directives'];
		$admitted      = array();
		foreach ( $missing as $pair ) {
			if ( count( $admitted ) >= $budget || $total >= CspLearning::MAX_SOURCES ) {
				break;
			}
			if ( ( $per_directive[ $pair[0] ] ?? 0 ) >= CspLearning::MAX_SOURCES_PER_DIRECTIVE ) {
				continue;
			}

			$admitted[]                = $pair;
			$per_directive[ $pair[0] ] = ( $per_directive[ $pair[0] ] ?? 0 ) + 1;
			++$total;
		}

		if ( array() === $admitted ) {
			return array();
		}

		FixedWindowCounter::charge( self::NEW_SOURCES_BUCKET, $client, count( $admitted ), CspLearning::NEW_SOURCES_WINDOW, true );
		if ( ! $this->sources->insert_sources( $admitted ) ) {
			FixedWindowCounter::refund( self::NEW_SOURCES_BUCKET, $client, count( $admitted ), true );
			return null;
		}

		return $this->sources->source_ids( $admitted );
	}

	/**
	 * Add `$page` to every source in `$source_ids` that does not hold it yet and holds
	 * fewer than {@see CspLearning::MAX_PAGES_PER_SOURCE} pages, at most `$budget` pages
	 * in the order given, each charged to the client.
	 *
	 * @param int[] $source_ids
	 */
	private function add_pages( array $source_ids, string $page, string $client, int $budget ): void {
		if ( array() === $source_ids ) {
			return;
		}

		$stored = $this->sources->stored_pages( self::page_pairs( $source_ids, $page ) );
		if ( null === $stored ) {
			return;
		}

		$missing = self::missing_pages( $source_ids, $page, $stored );
		if ( array() === $missing ) {
			return;
		}

		$counts = $this->sources->page_counts( $missing );
		if ( null === $counts ) {
			return;
		}

		$admitted = array();
		foreach ( $missing as $source_id ) {
			if ( ( $counts[ $source_id ] ?? 0 ) < CspLearning::MAX_PAGES_PER_SOURCE ) {
				$admitted[] = $source_id;
			}
		}

		$pairs = self::page_pairs( array_slice( $admitted, 0, $budget ), $page );
		if ( array() === $pairs ) {
			return;
		}

		FixedWindowCounter::charge( self::NEW_PAGES_BUCKET, $client, count( $pairs ), CspLearning::NEW_SOURCES_WINDOW, true );
		if ( ! $this->sources->insert_pages( $pairs ) ) {
			FixedWindowCounter::refund( self::NEW_PAGES_BUCKET, $client, count( $pairs ), true );
		}
	}

	/**
	 * The pairs of `$pairs` that `$ids` does not hold.
	 *
	 * @param list<array{0: string, 1: string}> $pairs
	 * @param array<string, array<string, int>> $ids
	 * @return list<array{0: string, 1: string}>
	 */
	private static function missing_sources( array $pairs, array $ids ): array {
		$missing = array();
		foreach ( $pairs as $pair ) {
			if ( ! isset( $ids[ $pair[0] ][ $pair[1] ] ) ) {
				$missing[] = $pair;
			}
		}

		return $missing;
	}

	/**
	 * The sources of `$source_ids` that `$stored` does not show holding `$page`.
	 *
	 * @param int[]                           $source_ids
	 * @param array<int, array<string, true>> $stored
	 * @return int[]
	 */
	private static function missing_pages( array $source_ids, string $page, array $stored ): array {
		$missing = array();
		foreach ( $source_ids as $source_id ) {
			if ( ! isset( $stored[ $source_id ][ $page ] ) ) {
				$missing[] = $source_id;
			}
		}

		return $missing;
	}

	/**
	 * `[ source id, page ]` for every source.
	 *
	 * @param int[] $source_ids
	 * @return list<array{0: int, 1: string}>
	 */
	private static function page_pairs( array $source_ids, string $page ): array {
		$pairs = array();
		foreach ( $source_ids as $source_id ) {
			$pairs[] = array( $source_id, $page );
		}

		return $pairs;
	}

	/**
	 * The ids of a `directive` → `source` → id map.
	 *
	 * @param array<string, array<string, int>> $ids
	 * @return int[]
	 */
	private static function flat_ids( array $ids ): array {
		$flat = array();
		foreach ( $ids as $sources ) {
			foreach ( $sources as $id ) {
				$flat[] = (int) $id;
			}
		}

		return array_values( array_unique( $flat ) );
	}

	/**
	 * Whether browsers can reach the report route: the site posts a packet with no item to
	 * it over loopback. A 204 is `ok`. Only a refusal by the REST API itself is
	 * `unreachable`: a 401, 403 or 404 whose body is a REST error (REST closed to
	 * visitors, the route not registered). Any other answer is `unknown`: this plugin's
	 * own challenge or block page (an HTML page a visitor's browser can pass or may never
	 * meet), another status, or no answer at all.
	 */
	public function collector_check(): string {
		$answer = LoopbackRequest::post_json( CspLearningScript::report_url(), self::CHECK_PACKET, self::CHECK_TIMEOUT_SECONDS );

		if ( 204 === $answer['status'] ) {
			return CspLearning::COLLECTOR_OK;
		}

		return in_array( $answer['status'], self::REST_REFUSALS, true ) && self::is_rest_error( $answer['body'] )
			? CspLearning::COLLECTOR_UNREACHABLE
			: CspLearning::COLLECTOR_UNKNOWN;
	}

	/**
	 * Whether a response body is a REST error: a JSON object with a string `code` and a
	 * string `message`, as `WP_REST_Server` writes a `WP_Error`.
	 */
	private static function is_rest_error( string $body ): bool {
		$error = json_decode( $body, true );

		return is_array( $error ) && isset( $error['code'], $error['message'] )
			&& is_string( $error['code'] ) && is_string( $error['message'] );
	}

	/**
	 * Start a session of `$days` days ({@see CspLearning::DURATIONS}) after the collector's
	 * self-check. A running session, a policy without a ticked, valid source row and an
	 * enforced sandbox that stops the collector are refused before the check, and again
	 * under the lock by {@see self::start()}.
	 *
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}|\WP_Error
	 */
	public function begin( int $days ) {
		if ( $this->is_running() ) {
			return self::running();
		}
		$refusal = self::start_refusal( SecurityHeaderSettings::csp() );
		if ( null !== $refusal ) {
			return $refusal;
		}

		return $this->start( $days, $this->collector_check() );
	}

	/**
	 * Start a session of `$days` days ({@see CspLearning::DURATIONS}). What the previous
	 * session collected is removed first. Refused while a session runs, when no source row
	 * is ticked and valid, and when the enforced sandbox stops the collector, since nothing
	 * would be reported.
	 *
	 * @param string $collector The self-check's answer, one of {@see CspLearning::COLLECTORS}.
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}|\WP_Error
	 */
	public function start( int $days, string $collector ) {
		return $this->headers->change_learning(
			function ( ?array $learning ) use ( $days, $collector ) {
				$now = time();
				if ( CspLearning::STATE_RUNNING === CspLearning::state( $learning, $now ) ) {
					return self::running();
				}
				$refusal = self::start_refusal( SecurityHeaderSettings::csp() );
				if ( null !== $refusal ) {
					return $refusal;
				}
				if ( ! $this->sources->delete_all() ) {
					return ApiError::internal( 'csp_learning_not_cleared' );
				}

				return CspLearning::started( $now, $days, $collector );
			}
		);
	}

	/**
	 * End the running session now; what it collected stays for review.
	 *
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}|\WP_Error
	 */
	public function stop() {
		return $this->headers->change_learning(
			static function ( ?array $learning ) {
				$now = time();
				if ( null === $learning || CspLearning::STATE_RUNNING !== CspLearning::state( $learning, $now ) ) {
					return ApiError::precondition( 'csp_learning_not_running', __( 'Learning mode is not running', 'durabl' ) );
				}

				return CspLearning::stopped( $learning, $now );
			}
		);
	}

	/**
	 * Close the review: what the session collected is removed, then its state. Refused
	 * while a session runs; with no session it removes any rows left behind.
	 *
	 * @return array{state: string, started_at: int|null, ends_at: int|null, collector: string|null}|\WP_Error
	 */
	public function done() {
		return $this->headers->change_learning(
			function ( ?array $learning ) {
				if ( CspLearning::STATE_RUNNING === CspLearning::state( $learning, time() ) ) {
					return self::running();
				}
				if ( ! $this->sources->delete_all() ) {
					return ApiError::internal( 'csp_learning_not_cleared' );
				}

				return null;
			}
		);
	}

	/**
	 * The daily retention purge: a finished session that was never closed is closed once
	 * {@see CspLearning::expired()}, and rows no session owns any more (with no session
	 * stored) are removed. A running or recent session is left alone. Without a session,
	 * a network with no rows is left without taking the lock; the lock is not waited for,
	 * so a save holding it skips this night's pass. Whether a purge ran.
	 */
	public function purge_expired(): bool {
		$now    = time();
		$stored = SecurityHeaderSettings::learning();
		if ( ! self::purgeable( $stored, $now ) ) {
			return false;
		}
		if ( null === $stored && ! $this->sources->has_rows() ) {
			return false;
		}

		$purged = false;
		$result = $this->headers->change_learning(
			function ( ?array $learning ) use ( $now, &$purged ) {
				// Decided again under the lock: a session started meanwhile is not touched.
				if ( ! self::purgeable( $learning, $now ) ) {
					return $learning;
				}
				if ( ! $this->sources->delete_all() ) {
					return ApiError::internal( 'csp_learning_not_cleared' );
				}
				$purged = true;

				return null;
			},
			false
		);

		return $purged && ! $result instanceof \WP_Error;
	}

	/**
	 * No session stored, or a finished one past its retention.
	 *
	 * @param array{started_at: int, ends_at: int, collector: string}|null $learning
	 */
	private static function purgeable( ?array $learning, int $now ): bool {
		return null === $learning || CspLearning::expired( $learning, $now );
	}

	private static function running(): \WP_Error {
		return ApiError::precondition( 'csp_learning_running', __( 'Learning mode is running', 'durabl' ) );
	}

	/**
	 * Why this CSP policy cannot be learned, or null: no ticked, valid source row, or an
	 * enforced sandbox that stops the collector ({@see CspLearning::sandbox_blocks_collector()}).
	 *
	 * @param array{enabled: bool, fields: array<string, array{send: bool, value: mixed}>} $policy
	 */
	private static function start_refusal( array $policy ): ?\WP_Error {
		if ( array() === CspLearning::valid_rows( $policy ) ) {
			return ApiError::precondition( 'csp_learning_nothing_to_learn', __( 'Tick at least one source directive first', 'durabl' ) );
		}
		if ( CspLearning::sandbox_blocks_collector( $policy ) ) {
			return ApiError::precondition(
				'csp_learning_sandbox_blocks_collector',
				Sentences::join(
					__( 'Sandbox stops learning mode', 'durabl' ),
					__( 'Tick Scripts and Same origin under sandbox until learning ends, or untick sandbox, first', 'durabl' )
				)
			);
		}

		return null;
	}
}
