<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Client\ApiException;
use Durabl\Plugin\Client\CdnConnection;
use Durabl\Plugin\Cron\CronRegistry;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Repository\CdnFilesRepository;
use Durabl\Plugin\Tools\BackgroundStep;
use Durabl\Plugin\Tools\LoopbackDetector;
use Durabl\Plugin\Tools\NamedLock;

defined( 'ABSPATH' ) || exit;

/**
 * Notices files that were changed or deleted on the CDN storage outside the plugin (over SFTP)
 * and takes their rows back to `modified`, so the URL rewriter serves the origin again and the
 * next push uploads the local file. The local copy is the source of truth for plugin files.
 *
 * **The feed.** The panel lists the storage's changes by cursor
 * ({@see CdnConnection::storage_changes()}): one item per path with its current state, `present`
 * with the MD5 of the object (`content_md5`, null from an old CDN service) or `absent`. A row is
 * matched by its `remote_key`, and only while it is `synced` or `uploaded`: a `pending`,
 * `modified` or `failed` row is being uploaded, so its object's state means nothing yet.
 * {@see self::changed_outside()} is the whole rule:
 *   - `absent` is an outside deletion;
 *   - `present` with a `content_md5` unlike the row's `remote_md5` (the MD5 of the bytes the
 *     plugin uploaded) is an outside overwrite; an equal one is the plugin's own upload;
 *   - a `present` item without `content_md5`, or a row without `remote_md5` (uploaded before the
 *     column existed), is never judged by hash.
 * A path that is the current key of no row (a retired object, a visitor's own file) is ignored.
 * Every item is current state, so reading a page twice changes nothing.
 *
 * **When it reads.** On the panel's webhook hint, at the end of every auto-sync tick, when a
 * push finishes, on every heartbeat, and in the daily {@see self::reconcile()}. A hint runs the
 * best way the host allows ({@see self::on_hint()}): after the response in the same request,
 * else over a loopback, else in WP-Cron; a run 90 seconds after the last hint always follows,
 * for the changes the panel's 60-second hint window held back. A run reads a budget of pages; if
 * the feed reports more, the next run is dispatched at once until it does not, so a large batch
 * needs no new hint.
 *
 * **The cursor** is stored after each page. It is opaque to the plugin, so it cannot be moved
 * back by a few seconds to cover a row that committed late; the stored value is the cursor the
 * page was read from instead, which re-reads the last page on the next run. The first page of
 * a walk (empty cursor) stores the cursor it returned, or the walk would restart forever.
 *
 * **One run at a time**, under a network lock that is not waited for: the hint arrives in a
 * request the panel is waiting on, and a second hint during a run needs no second run — the run
 * reads again while a hint arrived meanwhile ({@see self::OPTION_PULL_REQUESTED}).
 *
 * A change found takes the page cache of every blog and brings the next auto-sync tick forward
 * ({@see CdnFileTrackingService::FILES_INVALIDATED_HOOK}). A panel without the `cdn` capability
 * (402, 403) is not a failure and is not logged; any other failure warns and keeps the cursor.
 */
class CdnRemoteChangesService {

	/** Network option: the cursor the next read starts from. Autoload off. */
	public const OPTION_CURSOR = DURABL_PREFIX . 'cdn_remote_changes_cursor';

	/** Network option: the time of a webhook hint no run has taken yet. Autoload off. */
	public const OPTION_PULL_REQUESTED = DURABL_PREFIX . 'cdn_remote_pull_requested';

	/** Network option: when the last complete reconcile ended. Autoload off. */
	public const OPTION_RECONCILED_AT = DURABL_PREFIX . 'cdn_remote_reconciled_at';

	/** Fired by the webhook receiver once a `cdn.storage_files_changed` hint is stored. */
	public const HINT_HOOK = DURABL_PREFIX . 'cdn_storage_files_changed';

	/** Items per page, the feed's maximum. */
	private const PAGE_LIMIT = 1000;

	/** Pages per run from a tick, a finished push, a heartbeat or WP-Cron. */
	public const PAGES_DEFAULT = 20;

	/** Pages per run after a webhook response: it holds a PHP worker. */
	public const PAGES_AFTER_RESPONSE = 5;

	/** Seconds before a WP-Cron run, and before the next run of a batch no loopback can continue. */
	private const CRON_DELAY = 15;

	/** Seconds after a hint for the run that catches what the 60-second hint window held back. */
	private const TAIL_DELAY = 90;

	/** A complete reconcile within this many seconds makes the daily one wait. */
	private const RECONCILE_INTERVAL = 20 * HOUR_IN_SECONDS;

	/**
	 * Pages a reconcile may read (200 000 files). WHY: the walk keeps one 16-byte entry per listed
	 * key in memory, so the cap bounds it to a few tens of MB, which fits a typical PHP
	 * `memory_limit`; a storage beyond it is judged by the changes feed alone
	 * ({@see self::walk_storage()}).
	 */
	private const RECONCILE_MAX_PAGES = 200;

	/** Rows per page of the reconcile's own reads. */
	private const ROW_PAGE = 1000;

	private const LOCK = 'cdn_remote_changes';

	private const OUTCOME_DONE   = 'done';
	private const OUTCOME_MORE   = 'more';
	private const OUTCOME_FAILED = 'failed';

	/** @var CdnConnection */
	private $connection;
	/** @var CdnService */
	private $cdn;
	/** @var CdnFilesRepository */
	private $files;
	/** @var CdnPurgeTaskService */
	private $purge;
	/** @var (callable(): void)|null */
	private $finish_response;
	/** @var bool */
	private $shutdown_hooked = false;

	/**
	 * Builds the service around the storage client and the file table.
	 *
	 * @param (callable(): void)|null $finish_response Defaults to the server's own finish call: PHP-FPM's or LiteSpeed's.
	 */
	public function __construct( CdnConnection $connection, CdnService $cdn, CdnFilesRepository $files, CdnPurgeTaskService $purge, ?callable $finish_response = null ) {
		$this->connection      = $connection;
		$this->cdn             = $cdn;
		$this->files           = $files;
		$this->purge           = $purge;
		$this->finish_response = $finish_response;
	}

	/** Book the daily reconcile. Idempotent. */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( CronRegistry::CDN_REMOTE_RECONCILE ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', CronRegistry::CDN_REMOTE_RECONCILE );
		}
	}

	/**
	 * Whether a row in `$state` of the object's feed item has changed outside the plugin.
	 *
	 * @param string      $state       `present` or `absent`; anything else is not judged.
	 * @param string|null $content_md5 The storage's MD5 of the object; null when unknown.
	 * @param string|null $remote_md5  The MD5 of the bytes the plugin uploaded; null when unknown.
	 */
	public static function changed_outside( string $state, ?string $content_md5, ?string $remote_md5 ): bool {
		if ( 'absent' === $state ) {
			return true;
		}

		return 'present' === $state && null !== $content_md5 && null !== $remote_md5 && $content_md5 !== $remote_md5;
	}

	/**
	 * The webhook hint: read the feed soon, the best way this host allows. The first of:
	 *   1. after the response, in the same request, where the server can finish it early;
	 *   2. in a signed loopback request, which does not depend on WP-Cron;
	 *   3. in WP-Cron, in about 15 seconds.
	 * A WP-Cron run 90 seconds out is booked in every case. The receiver has already verified
	 * the signature; nothing here reads the hint's data, which carries none.
	 */
	public function on_hint(): void {
		try {
			if ( ! $this->may_pull() ) {
				NetworkOptions::delete( self::OPTION_PULL_REQUESTED );
				return;
			}

			// Cleared first: a booking within ten minutes of an earlier one of the same hook is
			// dropped, and the run that matters is the one after the last hint.
			wp_clear_scheduled_hook( CronRegistry::CDN_REMOTE_PULL_TAIL );
			wp_schedule_single_event( time() + self::TAIL_DELAY, CronRegistry::CDN_REMOTE_PULL_TAIL );

			if ( $this->can_finish_response() ) {
				if ( ! $this->shutdown_hooked ) {
					$this->shutdown_hooked = true;
					add_action( 'shutdown', array( $this, 'pull_after_response' ), PHP_INT_MAX, 0 );
				}
				return;
			}

			if ( $this->dispatch_loopback() ) {
				return;
			}

			$this->schedule_run();
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'A CDN storage change hint could not be handled.', array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * The `shutdown` handler of stage 1: complete the response, then read a few pages.
	 * Bounded, and under a lock it does not wait for.
	 */
	public function pull_after_response(): void {
		if ( null !== $this->finish_response ) {
			( $this->finish_response )();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		$this->pull( self::PAGES_AFTER_RESPONSE );
	}

	/**
	 * Read the feed from the stored cursor, at most `$max_pages` pages, and apply what it
	 * reports. Never throws; a refused lock (another run is reading) is a no-op.
	 */
	public function pull( int $max_pages = self::PAGES_DEFAULT ): void {
		try {
			if ( ! $this->may_pull() ) {
				return;
			}

			$outcome = NamedLock::with_network(
				self::LOCK,
				0,
				function () use ( $max_pages ): string {
					return $this->read_feed( $max_pages );
				}
			);

			if ( self::OUTCOME_MORE === $outcome ) {
				$this->continue_later();
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The CDN storage changes could not be read.', array( 'message' => $e->getMessage() ) );
		}
	}

	/**
	 * The daily check of every row against the storage's whole file list, for a change the feed
	 * never delivered (a lost cursor, an event the panel dropped). A `synced` row becomes
	 * `modified` when its key is missing from the list or its MD5 differs from the upload's.
	 * The objects of a deleted file that are still listed are queued for server-side deletion
	 * again. The stored cursor then moves to the walk's end.
	 *
	 * Does nothing within 20 hours of the last complete one unless `$force`.
	 */
	public function reconcile( bool $force = false ): void {
		try {
			if ( ! $this->may_pull() ) {
				return;
			}

			if ( ! $force && time() - (int) NetworkOptions::get( self::OPTION_RECONCILED_AT, 0 ) < self::RECONCILE_INTERVAL ) {
				return;
			}

			$done = NamedLock::with_network(
				self::LOCK,
				5,
				function (): bool {
					return $this->walk_storage();
				}
			);

			if ( null === $done ) {
				// A run is reading: take this one in a few minutes.
				wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, CronRegistry::CDN_REMOTE_RECONCILE, array( $force ) );
			}
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The CDN storage could not be reconciled.', array( 'message' => $e->getMessage() ) );
		}
	}

	/** Whether this site may read the feed: the `cdn` capability and a bound storage. */
	protected function may_pull(): bool {
		return CdnService::available() && $this->cdn->has_storage();
	}

	/** Whether the server can complete a response while the request goes on. */
	protected function can_finish_response(): bool {
		return null !== $this->finish_response || function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' );
	}

	/** Empty the page cache of every blog: one purge for a whole batch of changes. */
	protected function purge_page_caches(): void {
		CdnLapseService::purge_page_caches();
	}

	/** Send a run over the loopback; false where no loopback works here. */
	protected function dispatch_loopback(): bool {
		return LoopbackDetector::dispatch_ajax( DURABL_AJAX_CDN_REMOTE_PULL );
	}

	/** The next run of a batch the budget did not finish: a loopback at once, else WP-Cron. */
	private function continue_later(): void {
		if ( ! $this->dispatch_loopback() ) {
			$this->schedule_run();
		}
	}

	/** A WP-Cron run in about 15 seconds, kept if one is already booked. */
	private function schedule_run(): void {
		if ( false === wp_next_scheduled( CronRegistry::CDN_REMOTE_PULL ) ) {
			wp_schedule_single_event( time() + self::CRON_DELAY, CronRegistry::CDN_REMOTE_PULL );
		}
		BackgroundStep::nudge_cron();
	}

	/**
	 * The body of {@see self::pull()}, under its lock: read pages while the feed has more, the
	 * budget lasts, or a hint arrived during the run.
	 */
	private function read_feed( int $max_pages ): string {
		$pages   = 0;
		$changed = 0;
		$outcome = self::OUTCOME_DONE;

		do {
			NetworkOptions::delete( self::OPTION_PULL_REQUESTED );
			$cursor = (string) NetworkOptions::get( self::OPTION_CURSOR, '' );

			do {
				if ( $pages >= $max_pages ) {
					$outcome = self::OUTCOME_MORE;
					break 2;
				}

				try {
					$page = $this->connection->storage_changes( $cursor, self::PAGE_LIMIT );
				} catch ( ApiException $e ) {
					$this->report_failure( $e, '' !== $cursor );
					$outcome = self::OUTCOME_FAILED;
					break 2;
				}
				++$pages;

				$changed += $this->apply_items( self::items_of( $page ) );

				$next = (string) ( $page['next_cursor'] ?? '' );
				// See the class docblock: the cursor the page was read from, except on the first page of a walk.
				$stored = '' === $cursor ? $next : $cursor;
				if ( '' !== $stored ) {
					NetworkOptions::update( self::OPTION_CURSOR, $stored, false );
				}

				$more   = ! empty( $page['has_more'] ) && '' !== $next && $next !== $cursor;
				$cursor = '' !== $next ? $next : $cursor;
			} while ( $more );
		} while ( ! empty( NetworkOptions::get( self::OPTION_PULL_REQUESTED, 0 ) ) );

		if ( $changed > 0 ) {
			$this->react_to_changes();
		}

		return $outcome;
	}

	/**
	 * The body of {@see self::reconcile()}, under the lock: walk the whole list, then judge the
	 * rows the walk did not mention.
	 *
	 * @return bool Whether the walk completed.
	 */
	private function walk_storage(): bool {
		$started = gmdate( 'Y-m-d H:i:s' );
		$seen    = array();
		$changed = 0;
		$cursor  = '';
		$last    = '';
		$ended   = false;
		$capped  = false;

		for ( $pages = 0; $pages < self::RECONCILE_MAX_PAGES; $pages++ ) {
			try {
				$page = $this->connection->storage_changes( $cursor, self::PAGE_LIMIT );
			} catch ( ApiException $e ) {
				$this->report_failure( $e, false );
				return false;
			}

			$items = self::items_of( $page );
			foreach ( $items as $item ) {
				// Later pages are change pages: the last word on a path wins.
				if ( 'present' === $item['state'] ) {
					$seen[ md5( $item['path'], true ) ] = true;
				} else {
					unset( $seen[ md5( $item['path'], true ) ] );
				}
			}
			$changed += $this->apply_items( $items );

			$next = (string) ( $page['next_cursor'] ?? '' );
			if ( '' !== $next ) {
				$last = $next;
			}

			if ( empty( $page['has_more'] ) ) {
				$ended = true;
				break;
			}
			if ( '' === $next || $next === $cursor ) {
				break;
			}
			$cursor = $next;
			$capped = $pages + 1 >= self::RECONCILE_MAX_PAGES;
		}

		if ( $capped && ! $ended ) {
			// The list is incomplete, so an unlisted row proves nothing: none goes to `modified`.
			// The time is still recorded, or every run would repeat the same capped walk.
			Logger::log_warning( 'The CDN storage has more files than one reconcile can list; unlisted rows were not checked.', array( 'passes' => self::RECONCILE_MAX_PAGES ) );
			// A listed object of a `deleted` or infected row is still re-queued: that needs no complete list.
			$this->requeue_listed_leftovers( $seen );
			NetworkOptions::update( self::OPTION_RECONCILED_AT, time(), false );
			if ( $changed > 0 ) {
				$this->react_to_changes();
			}

			return true;
		}

		if ( ! $ended ) {
			Logger::log_warning( 'The CDN storage list could not be read to its end; the reconcile was skipped.' );
			return false;
		}

		$changed += $this->mark_unlisted( $seen, $started );
		$this->requeue_listed_leftovers( $seen );

		if ( '' !== $last ) {
			NetworkOptions::update( self::OPTION_CURSOR, $last, false );
		}
		NetworkOptions::update( self::OPTION_RECONCILED_AT, time(), false );

		if ( $changed > 0 ) {
			$this->react_to_changes();
		}

		return true;
	}

	/**
	 * Take the `synced` rows whose key the walk did not list to `modified`. A row committed
	 * since the walk began is left alone: its object may have come after the page that would
	 * have listed it.
	 *
	 * @param array<string,bool> $seen Keyed by the raw MD5 of each listed path.
	 * @return int Rows changed.
	 */
	private function mark_unlisted( array $seen, string $started ): int {
		$changed   = 0;
		$after     = 0;
		$rows_read = 0;

		do {
			$page      = $this->files->page_with_remote_key( array( 'synced' ), $after, self::ROW_PAGE, $started );
			$rows_read = count( $page );
			$missing   = array();
			foreach ( $page as $row ) {
				$after = $row['id'];
				if ( ! isset( $seen[ md5( $row['remote_key'], true ) ] ) ) {
					$missing[] = array(
						'id'         => $row['id'],
						'remote_key' => $row['remote_key'],
					);
				}
			}
			if ( array() !== $missing ) {
				$changed += $this->files->mark_modified_externally( $missing );
			}
		} while ( self::ROW_PAGE === $rows_read );

		return $changed;
	}

	/**
	 * Queue the objects of a file the scanner removed from the CDN, when the storage still
	 * lists them: a deletion that was lost, or an object that was uploaded again. A row
	 * `deleted` qualifies as it is; a `modified` one only with an open malware finding, since
	 * a `modified` row's old object normally stays until the next push.
	 *
	 * @param array<string,bool> $seen Keyed by the raw MD5 of each listed path.
	 */
	private function requeue_listed_leftovers( array $seen ): void {
		$after     = 0;
		$queued    = false;
		$rows_read = 0;

		do {
			$page       = $this->files->page_with_remote_key( array( 'deleted', 'modified' ), $after, self::ROW_PAGE );
			$rows_read  = count( $page );
			$candidates = array();
			foreach ( $page as $row ) {
				$after = $row['id'];
				if ( isset( $seen[ md5( $row['remote_key'], true ) ] ) ) {
					$candidates[] = $row;
				}
			}

			$modified = array();
			foreach ( $candidates as $row ) {
				if ( 'modified' === $row['sync_status'] ) {
					$modified[] = $row['rel_path_hash'];
				}
			}
			$infected = array() === $modified ? array() : array_flip( $this->files->has_open_malware( $modified ) );
			foreach ( $candidates as $row ) {
				if ( 'modified' === $row['sync_status'] && ! isset( $infected[ $row['rel_path_hash'] ] ) ) {
					continue;
				}
				$queued = $this->purge->enqueue_path( $row['rel_path_hash'], $row['remote_key'] ) || $queued;
			}
		} while ( self::ROW_PAGE === $rows_read );

		if ( $queued ) {
			$this->purge->dispatch();
		}
	}

	/**
	 * Take the rows these items show changed to `modified`; logs how many (info channel).
	 *
	 * @param array<int,array{path:string,state:string,content_md5:string|null}> $items
	 * @return int Rows changed.
	 */
	private function apply_items( array $items ): int {
		$by_path = array();
		foreach ( $items as $item ) {
			$by_path[ $item['path'] ] = $item;
		}
		if ( array() === $by_path ) {
			return 0;
		}

		$changes = array();
		foreach ( $this->files->open_rows_by_remote_keys( array_keys( $by_path ) ) as $key => $rows ) {
			$item = $by_path[ $key ] ?? null;
			if ( null === $item ) {
				continue;
			}
			foreach ( $rows as $row ) {
				if ( self::changed_outside( $item['state'], $item['content_md5'], $row['remote_md5'] ) ) {
					$changes[] = array(
						'id'         => $row['id'],
						'remote_key' => (string) $key,
					);
				}
			}
		}

		$moved = array() === $changes ? 0 : $this->files->mark_modified_externally( $changes );
		if ( $moved > 0 ) {
			Logger::log_info( 'CDN files changed outside the plugin were set to modified.', array( 'rows' => $moved ) );
		}

		return $moved;
	}

	/**
	 * The items of a feed page, reduced to what the rule reads. An item without a path or with
	 * another state is dropped; a `content_md5` that is not 32 hex digits reads as unknown.
	 *
	 * @param array<string,mixed> $page
	 * @return array<int,array{path:string,state:string,content_md5:string|null}>
	 */
	private static function items_of( array $page ): array {
		$items = array();
		foreach ( is_array( $page['items'] ?? null ) ? $page['items'] : array() as $item ) {
			$path  = is_array( $item ) ? (string) ( $item['path'] ?? '' ) : '';
			$state = is_array( $item ) ? (string) ( $item['state'] ?? '' ) : '';
			if ( '' === $path || ! in_array( $state, array( 'present', 'absent' ), true ) ) {
				continue;
			}

			$md5     = (string) ( $item['content_md5'] ?? '' );
			$items[] = array(
				'path'        => $path,
				'state'       => $state,
				'content_md5' => 1 === preg_match( '/^[0-9a-f]{32}$/i', $md5 ) ? strtolower( $md5 ) : null,
			);
		}

		return $items;
	}

	/** Changes were found: one page-cache purge, and the push that uploads the local files. */
	private function react_to_changes(): void {
		try {
			$this->purge_page_caches();
		} catch ( \Throwable $e ) {
			Logger::log_warning( 'The page cache could not be purged after CDN files changed.', array( 'message' => $e->getMessage() ) );
		}

		do_action( CdnFileTrackingService::FILES_INVALIDATED_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is DURABL_PREFIX-prefixed.
	}

	/**
	 * Settle a refused or failed read. No capability (402, 403) is quiet. A cursor the panel
	 * rejects (400) is dropped and a forced reconcile booked, which rebuilds the position. Any
	 * other failure warns; the cursor stays, so the next run repeats the read.
	 */
	private function report_failure( ApiException $e, bool $had_cursor ): void {
		if ( 402 === $e->status || 403 === $e->status ) {
			return;
		}

		if ( 400 === $e->status && $had_cursor ) {
			NetworkOptions::delete( self::OPTION_CURSOR );
			wp_schedule_single_event( time(), CronRegistry::CDN_REMOTE_RECONCILE, array( true ) );
			Logger::log_warning( 'The CDN changes cursor was rejected; the storage will be reconciled.' );
			return;
		}

		Logger::log_warning(
			'The CDN storage changes could not be read.',
			array(
				'http'    => $e->status,
				'message' => $e->getMessage(),
			)
		);
	}
}
