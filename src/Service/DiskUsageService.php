<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Network;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Tools\Filesystem\SortedTreeWalker;
use Durabl\Plugin\Tools\LoopbackDetector;

defined( 'ABSPATH' ) || exit;

/**
 * Files on disk (Tools → Database, TM-3009): how much the install's files take,
 * split into plugins, themes, uploads, must-use plugins and everything else.
 *
 * **Measured in the background only**, by the job contract {@see SteppedStorageJob}
 * shares with Database storage: each step walks for a bounded time and a bounded number
 * of entries ({@see SortedTreeWalker}'s pause), stores the cursor and the running totals
 * in its checkpoint ({@see self::OPTION_STATE}) and dispatches the next one — over the
 * loopback ({@see LoopbackDetector::dispatch_ajax()}), or as the WP-Cron event
 * {@see self::STEP_HOOK} where none works — until the tree is exhausted. The checkpoint
 * lives beside the result ({@see self::OPTION_RESULT}), so a run in progress never hides
 * the last finished figures.
 *
 * **Network-scoped throughout.** One filesystem per installation, so both options are
 * network options (born network-scoped — absent from
 * `NetworkOptionsMigrator::keys()` and from the prime, since only this screen and the
 * cron read them), the step serialises on a network lock, and the daily refresh runs
 * under {@see NetworkJobGuard::JOB_STORAGE_REFRESH} on whichever blog ticks first.
 *
 * **Where a file belongs.** The layout is captured when a run starts and kept in the
 * checkpoint, so every step classifies against the same roots whichever blog runs it.
 * Every root is resolved to its real path; a file belongs to the deepest section root
 * it lies under, and to "other" when it lies under none (the rest of `ABSPATH` and of
 * `WP_CONTENT_DIR`). The walk starts from the outermost roots only, so a nested root
 * is never counted twice, and a root outside `ABSPATH` (a relocated content directory,
 * a theme directory registered elsewhere) is walked from itself. Symbolic links are
 * never followed, file or directory: a link is a pointer to bytes counted where they
 * really live, or bytes outside the install.
 *
 * **Measured again after a change WordPress reports.** Installing, updating or
 * deleting a plugin or a theme, and adding or deleting media, notes the change
 * ({@see self::note_change()}) and books one deferred recalculation
 * ({@see self::CHANGE_HOOK}) — short for code, longer for media, which arrives in
 * batches. A series of changes inside that delay books nothing more, so it costs one
 * walk. A change made while a run is walking is settled when the run finishes: that
 * run may have passed the changed directory already, so another one is booked. The
 * pending change is a network option ({@see self::OPTION_CHANGED}) dropped by the
 * first run that started after it, whichever path started that run; the hourly tick
 * starts one for a change whose booking was lost. A change made outside WordPress
 * (FTP, a deployment) raises no hook and waits for the daily refresh.
 *
 * **What it does not see.** A directory that cannot be read is skipped and marks its
 * section `not_accessible` (the path goes to the log); a section root that does not
 * exist reads `missing` with zero bytes — the usual state of `mu-plugins`.
 */
class DiskUsageService extends SteppedStorageJob {

	/** The last finished measurement: `{computed_at, started_at, total, sections}`. */
	public const OPTION_RESULT = DURABL_PREFIX . 'disk_usage';

	/** The checkpoint of the run in progress; absent while idle. */
	public const OPTION_STATE = DURABL_PREFIX . 'disk_usage_state';

	/** One step of the walk; booked without arguments, so a pending one is never doubled. */
	public const STEP_HOOK = DURABL_PREFIX . 'disk_usage_step';

	/**
	 * The hourly tick behind the daily refresh, shared with Database storage
	 * ({@see DatabaseStorageService::refresh_if_stale()}): one tick, each job deciding for
	 * itself, under its own network guard, whether its figures are a day old.
	 */
	public const REFRESH_HOOK = DURABL_PREFIX . 'storage_refresh';

	/** The deferred recalculation after a reported change; booked without arguments. */
	public const CHANGE_HOOK = DURABL_PREFIX . 'disk_usage_changed';

	/** The latest change no run has measured yet: `{at, delay}`; absent once one has. */
	public const OPTION_CHANGED = DURABL_PREFIX . 'disk_usage_changed';

	/** How long a plugin, theme or core change waits before it is measured. */
	public const CHANGE_DELAY_CODE = 5 * MINUTE_IN_SECONDS;

	/** How long a media change waits: uploads come in batches, one walk covers a batch. */
	public const CHANGE_DELAY_UPLOADS = 30 * MINUTE_IN_SECONDS;

	public const SECTION_OK             = 'ok';
	public const SECTION_NOT_ACCESSIBLE = 'not_accessible';
	public const SECTION_MISSING        = 'missing';

	/** The five sections, in the order the result lists them; `other` is the remainder. */
	public const SECTIONS = array( 'plugins', 'themes', 'uploads', 'mu_plugins', 'other' );

	/** Network lock serialising the start of a run and every step. */
	private const LOCK = 'disk_usage';

	/** How old the figures may grow before the hourly tick measures again. */
	private const REFRESH_AFTER_SECONDS = DAY_IN_SECONDS;

	/**
	 * How long a completed tick suppresses the next one across the network. The tick is
	 * hourly per blog; the staleness check is the real gate, this only keeps N blogs
	 * from each reading the options every hour.
	 */
	private const TICK_WINDOW_SECONDS = 30 * MINUTE_IN_SECONDS;

	/** Entries (files and directories) one step handles at most. */
	private const MAX_ENTRIES_PER_STEP = 50000;

	/** Unreadable directories logged per step; the rest are counted, not listed. */
	private const MAX_LOGGED_PATHS = 20;

	/** @var SortedTreeWalker */
	private $walker;

	/**
	 * Test seam: replaces {@see self::current_layout()}.
	 *
	 * @var (callable(): array{sections:array<string,string[]>,roots:string[]})|null
	 */
	private $layout_source;

	/**
	 * Test seam: replaces {@see self::MAX_ENTRIES_PER_STEP}.
	 *
	 * @var int|null
	 */
	private $entries_override;

	public function __construct( SortedTreeWalker $walker ) {
		$this->walker = $walker;
	}

	/**
	 * Test seam: the section roots to measure, as `{sections: {key: string[]}, roots: string[]}`
	 * with absolute paths ({@see self::current_layout()} has the shape).
	 *
	 * @param callable(): array{sections:array<string,string[]>,roots:string[]} $source
	 */
	public function use_layout_source( callable $source ): void {
		$this->layout_source = $source;
	}

	/** Test seam: the per-step limits. */
	public function use_step_limits( float $seconds, int $entries ): void {
		$this->budget_override  = $seconds;
		$this->entries_override = $entries;
	}

	protected static function lock_name(): string {
		return self::LOCK;
	}

	protected static function state_option(): string {
		return self::OPTION_STATE;
	}

	protected static function step_hook(): string {
		return self::STEP_HOOK;
	}

	protected static function step_action(): string {
		return DURABL_AJAX_DISK_USAGE_STEP;
	}

	protected static function log_tag(): string {
		return 'disk_usage';
	}

	/**
	 * What the card shows: the last result and whether a run is in progress.
	 *
	 * Also the self-healing point the open tab drives, polling every second while a run
	 * is in progress: a run nothing has advanced for hours is abandoned, one whose step
	 * was lost in transit is dispatched again ({@see self::keep_running()}), and an
	 * install that has never been measured starts measuring — the tab is never empty for
	 * want of a click.
	 *
	 * @return array{status:string,computed_at:?string,total:int,sections:array<string,array{bytes:int,status:string}>}
	 */
	public function view(): array {
		$this->expire_stalled_locked();

		$state = $this->state();
		if ( null !== $state ) {
			$this->keep_running();
		} elseif ( null === $this->result() && true === $this->request() ) {
			$state = $this->state();
		}

		$result = $this->result();

		return array(
			'status'      => null !== $state ? self::STATUS_RUNNING : self::STATUS_IDLE,
			'computed_at' => null !== $result ? $result['computed_at'] : null,
			'total'       => null !== $result ? $result['total'] : 0,
			'sections'    => null !== $result ? $result['sections'] : self::empty_sections(),
		);
	}

	/**
	 * The hourly tick: measure again once the figures are a day old, and keep a run whose
	 * steps went missing moving on a site nobody is looking at.
	 */
	public function refresh_if_stale(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_STORAGE_REFRESH,
			self::TICK_WINDOW_SECONDS,
			function (): void {
				$this->expire_stalled_locked();

				if ( null !== $this->state() ) {
					$this->keep_running();
					return;
				}

				$result   = $this->result();
				$measured = null !== $result ? strtotime( $result['computed_at'] . ' UTC' ) : false;
				$now      = time();

				// A change whose deferred booking was lost (a blog whose cron never fires).
				$change = self::pending_change();
				if ( null !== $change && $now - $change['at'] >= $change['delay'] && ! $this->covers( $change ) ) {
					$this->request();
					return;
				}

				// A date from the future (clock moved back, imported database) is stale too.
				if ( false !== $measured && $measured <= $now && $now - $measured < self::REFRESH_AFTER_SECONDS ) {
					return;
				}

				$this->request();
			}
		);
	}

	/**
	 * The deferred recalculation after a reported change: start a run unless one that
	 * began after the change already finished. A run in progress is left alone — it
	 * books its own follow-up when it finishes ({@see self::settle_change()}).
	 */
	public function refresh_after_change(): void {
		$this->expire_stalled_locked();

		$change = self::pending_change();
		if ( null === $change ) {
			return;
		}

		if ( null !== $this->state() ) {
			$this->keep_running();
			return;
		}

		if ( $this->covers( $change ) ) {
			NetworkOptions::delete( self::OPTION_CHANGED );
			return;
		}

		$this->request();
	}

	/**
	 * Hook the changes WordPress reports. Static and cheap: nothing is built until one
	 * of them fires, and then only a network option is written and an event booked.
	 *
	 * `deleted_theme` exists from WordPress 5.8; below it a deleted theme waits for the
	 * daily refresh.
	 */
	public static function register_change_hooks(): void {
		add_action( 'upgrader_process_complete', array( self::class, 'handle_code_changed' ) );
		add_action( 'deleted_plugin', array( self::class, 'handle_code_deleted' ), 10, 2 );
		add_action( 'deleted_theme', array( self::class, 'handle_code_deleted' ), 10, 2 );
		add_action( 'add_attachment', array( self::class, 'handle_uploads_changed' ) );
		add_action( 'delete_attachment', array( self::class, 'handle_uploads_changed' ) );
	}

	/** A plugin, theme, core or translation install or update finished. */
	public static function handle_code_changed(): void {
		self::note_change( self::CHANGE_DELAY_CODE );
	}

	/**
	 * A plugin or a theme was deleted.
	 *
	 * @param string $item    Plugin file or theme stylesheet.
	 * @param bool   $deleted Whether its files are gone.
	 */
	public static function handle_code_deleted( $item, $deleted = true ): void {
		if ( true === $deleted ) {
			self::note_change( self::CHANGE_DELAY_CODE );
		}
	}

	/** A media item was added or is being deleted. */
	public static function handle_uploads_changed(): void {
		self::note_change( self::CHANGE_DELAY_UPLOADS );
	}

	/**
	 * Record a change and book its recalculation `$delay` seconds out, or sooner if a
	 * shorter delay is already pending; an earlier booking is kept as it is.
	 *
	 * Skipped on an install never measured: the first measurement starts when the tab is
	 * first opened, and a change before that is part of it.
	 */
	public static function note_change( int $delay ): void {
		if ( null === NetworkOptions::get( self::OPTION_RESULT, null ) && null === NetworkOptions::get( self::OPTION_STATE, null ) ) {
			return;
		}

		$change = self::pending_change();
		if ( null !== $change ) {
			$delay = min( $delay, $change['delay'] );
		}

		NetworkOptions::update(
			self::OPTION_CHANGED,
			array(
				'at'    => time(),
				'delay' => $delay,
			),
			false
		);
		self::book_change( $delay );
	}

	/** Book the hourly tick on the current blog — every blog books it, see `CronRegistry`. */
	public static function schedule(): void {
		if ( false !== wp_next_scheduled( self::REFRESH_HOOK ) ) {
			return;
		}

		$at = time() + HOUR_IN_SECONDS;
		// Without `$wp_error`, which needs 5.7: a refusal is `false` on every release, a
		// booking `true` from 5.1 and nothing at all before it.
		$booked = false !== wp_schedule_event( $at, 'hourly', self::REFRESH_HOOK );

		if ( ! $booked ) {
			Logger::log_warning( '[disk_usage] Hourly refresh event could not be booked.', array( 'at' => $at ) );
		}
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::REFRESH_HOOK );
		Cron::unschedule_hook( self::STEP_HOOK );
		Cron::unschedule_hook( self::CHANGE_HOOK );
	}

	/**
	 * Record a fresh run. Called under the lock with no run in progress.
	 */
	protected function start(): void {
		$layout = null !== $this->layout_source ? (array) call_user_func( $this->layout_source ) : $this->current_layout();
		$layout = self::resolve_layout( $layout );
		$now    = time();

		$state = array(
			'run'           => bin2hex( random_bytes( 8 ) ),
			'started_at'    => $now,
			'progressed_at' => $now,
			'sections'      => $layout['sections'],
			'roots'         => $layout['roots'],
			'cursor'        => null,
			'bytes'         => array_fill_keys( self::SECTIONS, 0 ),
			'statuses'      => $layout['statuses'],
			'files'         => 0,
			'unreadable'    => 0,
		);

		NetworkOptions::update( self::OPTION_STATE, $state, false );
	}

	/**
	 * Walk one step of the run: until the step's budget is spent or the tree is
	 * exhausted, then store the checkpoint, or the result.
	 *
	 * @param array<string,mixed> $state
	 * @return bool Whether the run needs another step.
	 */
	protected function advance( array $state ): bool {
		$deadline = $this->deadline();
		$limit    = null !== $this->entries_override ? $this->entries_override : self::MAX_ENTRIES_PER_STEP;
		$prefixes = self::section_prefixes( $state['sections'] );
		$bytes    = $state['bytes'];
		$statuses = $state['statuses'];
		$files    = (int) $state['files'];
		$skipped  = (int) $state['unreadable'];
		$logged   = 0;
		$handled  = 0;

		$dir_filter = static function ( string $path ) use ( $prefixes, &$statuses, &$skipped, &$logged, $state ): bool {
			if ( is_link( $path ) ) {
				return false;
			}
			// Listable but not searchable hides its entries just as unreadable does.
			if ( is_readable( $path ) && file_exists( $path . '/.' ) ) {
				return true;
			}

			$section              = self::section_of( $path, $prefixes );
			$statuses[ $section ] = self::SECTION_NOT_ACCESSIBLE;
			++$skipped;
			if ( $logged < self::MAX_LOGGED_PATHS ) {
				++$logged;
				Logger::log_warning(
					'[disk_usage] Directory not readable; its files are not counted.',
					array(
						'run_id'  => $state['run'],
						'section' => $section,
						'path'    => $path,
					)
				);
			}

			return false;
		};

		$file_filter = static function ( string $path ): bool {
			return ! is_link( $path );
		};

		$never_follow = static function (): bool {
			return false;
		};

		$should_stop = static function () use ( &$handled, $deadline, $limit ): bool {
			++$handled;

			return $handled >= $limit || microtime( true ) >= $deadline;
		};

		$incomplete = false;
		$stopped_at = null;

		foreach ( $this->walker->walk( $state['roots'], $state['cursor'], $dir_filter, $file_filter, $incomplete, $never_follow, $should_stop, $stopped_at ) as $path ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file may vanish between the listing and the stat.
			$size = @filesize( $path );
			if ( false === $size ) {
				continue;
			}

			$bytes[ self::section_of( $path, $prefixes ) ] += $size;
			++$files;
		}

		if ( null !== $stopped_at ) {
			$state['cursor']        = $stopped_at;
			$state['bytes']         = $bytes;
			$state['statuses']      = $statuses;
			$state['files']         = $files;
			$state['unreadable']    = $skipped;
			$state['progressed_at'] = time();
			$state['failures']      = 0;
			NetworkOptions::update( self::OPTION_STATE, $state, false );

			return true;
		}

		$this->finish( $state, $bytes, $statuses, $files, $skipped );

		return false;
	}

	/**
	 * Store the result and drop the checkpoint.
	 *
	 * @param array<string,mixed>  $state
	 * @param array<string,int>    $bytes
	 * @param array<string,string> $statuses
	 */
	private function finish( array $state, array $bytes, array $statuses, int $files, int $skipped ): void {
		$sections = array();
		foreach ( self::SECTIONS as $key ) {
			$sections[ $key ] = array(
				'bytes'  => (int) $bytes[ $key ],
				'status' => (string) $statuses[ $key ],
			);
		}

		NetworkOptions::update(
			self::OPTION_RESULT,
			array(
				'computed_at' => gmdate( 'Y-m-d H:i:s' ),
				'started_at'  => (int) $state['started_at'],
				'total'       => (int) array_sum( $bytes ),
				'sections'    => $sections,
			),
			false
		);
		NetworkOptions::delete( self::OPTION_STATE );
		self::settle_change( (int) $state['started_at'] );

		Logger::log_info(
			'[disk_usage] Calculation finished.',
			array(
				'run_id'       => $state['run'],
				'count'        => $files,
				'failed'       => $skipped,
				'duration_sec' => time() - (int) $state['started_at'],
			)
		);
	}

	/**
	 * A run finished: a change noted before it started is measured and dropped; one
	 * noted while it walked may lie behind its cursor, so another run is booked.
	 */
	private static function settle_change( int $started_at ): void {
		$change = self::pending_change();
		if ( null === $change ) {
			return;
		}

		if ( $change['at'] < $started_at ) {
			NetworkOptions::delete( self::OPTION_CHANGED );
			return;
		}

		self::book_change( $change['delay'] );
	}

	/**
	 * Whether the last finished run started after `$change`, so it measured it.
	 *
	 * @param array{at:int,delay:int} $change
	 */
	private function covers( array $change ): bool {
		$result = $this->result();

		return null !== $result && $result['started_at'] > $change['at'];
	}

	/**
	 * The pending change, read past the prime; null when there is none.
	 *
	 * @return array{at:int,delay:int}|null
	 */
	private static function pending_change(): ?array {
		NetworkOptions::unprime( self::OPTION_CHANGED );
		$change = NetworkOptions::get( self::OPTION_CHANGED, null );
		if ( ! is_array( $change ) || ! isset( $change['at'], $change['delay'] ) ) {
			return null;
		}

		return array(
			'at'    => (int) $change['at'],
			'delay' => max( 0, (int) $change['delay'] ),
		);
	}

	/**
	 * Book the deferred recalculation `$delay` seconds out. A pending one due no later is
	 * kept, so a series of changes books one; one due later is brought forward.
	 */
	private static function book_change( int $delay ): void {
		$due     = time() + $delay;
		$pending = wp_next_scheduled( self::CHANGE_HOOK );
		if ( false !== $pending ) {
			if ( (int) $pending <= $due ) {
				return;
			}
			wp_unschedule_event( (int) $pending, self::CHANGE_HOOK );
		}

		wp_schedule_single_event( $due, self::CHANGE_HOOK );
	}

	/**
	 * The stored checkpoint, or null while idle (or when the row is not one this class
	 * wrote).
	 *
	 * @return array<string,mixed>|null
	 */
	protected function state(): ?array {
		$state = NetworkOptions::get( self::OPTION_STATE, null );
		if ( ! is_array( $state ) || ! isset( $state['run'], $state['roots'], $state['sections'], $state['bytes'], $state['statuses'], $state['progressed_at'], $state['started_at'] ) || ! is_array( $state['roots'] ) ) {
			return null;
		}

		foreach ( self::SECTIONS as $key ) {
			if ( ! isset( $state['bytes'][ $key ], $state['statuses'][ $key ] ) ) {
				return null;
			}
		}

		return $state;
	}

	/**
	 * The last finished measurement, normalised; null when there is none.
	 *
	 * @return array{computed_at:string,started_at:int,total:int,sections:array<string,array{bytes:int,status:string}>}|null
	 */
	private function result(): ?array {
		$result = NetworkOptions::get( self::OPTION_RESULT, null );
		if ( ! is_array( $result ) || ! isset( $result['computed_at'], $result['sections'] ) || ! is_array( $result['sections'] ) ) {
			return null;
		}

		$sections = self::empty_sections();
		foreach ( self::SECTIONS as $key ) {
			$section = $result['sections'][ $key ] ?? null;
			if ( is_array( $section ) ) {
				$sections[ $key ] = array(
					'bytes'  => max( 0, (int) ( $section['bytes'] ?? 0 ) ),
					'status' => in_array( $section['status'] ?? '', array( self::SECTION_OK, self::SECTION_NOT_ACCESSIBLE, self::SECTION_MISSING ), true ) ? $section['status'] : self::SECTION_OK,
				);
			}
		}

		return array(
			'computed_at' => (string) $result['computed_at'],
			// Absent from a result stored before it was recorded: covers no change.
			'started_at'  => (int) ( $result['started_at'] ?? 0 ),
			'total'       => max( 0, (int) ( $result['total'] ?? 0 ) ),
			'sections'    => $sections,
		);
	}

	/**
	 * Every section at zero, what the card reads before the first measurement.
	 *
	 * @return array<string,array{bytes:int,status:string}>
	 */
	private static function empty_sections(): array {
		$sections = array();
		foreach ( self::SECTIONS as $key ) {
			$sections[ $key ] = array(
				'bytes'  => 0,
				'status' => self::SECTION_OK,
			);
		}

		return $sections;
	}

	/**
	 * Where the sections live on this install.
	 *
	 * Uploads are the **main site's** upload base: on a network every other blog's
	 * directory (`uploads/sites/N`) lies under it, whereas a subsite's own base would
	 * leave its neighbours' media in "other". Themes take every registered theme
	 * directory, so one registered outside `wp-content` is still a theme root.
	 *
	 * @return array{sections:array<string,string[]>,roots:string[]}
	 */
	private function current_layout(): array {
		$themes = array( (string) get_theme_root() );
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $directory ) {
			$themes[] = (string) $directory;
		}

		$switched = is_multisite() && (int) Network::main_site_id() !== (int) get_current_blog_id();
		if ( $switched ) {
			switch_to_blog( (int) Network::main_site_id() );
		}
		try {
			$uploads = wp_get_upload_dir();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}

		return array(
			'sections' => array(
				'plugins'    => array( WP_PLUGIN_DIR ),
				'themes'     => $themes,
				'uploads'    => $this->upload_roots( $uploads ),
				'mu_plugins' => array( WPMU_PLUGIN_DIR ),
			),
			'roots'    => array( ABSPATH, WP_CONTENT_DIR ),
		);
	}

	/**
	 * Where uploads live: the main site's upload base, and on a network also the two
	 * layouts that base does not cover — `wp-content/uploads` itself (a secondary
	 * network's main site uploads into `uploads/sites/<id>`, so its neighbours' media
	 * would read as "other") and the legacy ms-files `wp-content/blogs.dir`. A root that
	 * does not exist is dropped when the layout is resolved; a nested one is classified
	 * by the deepest match, so none is counted twice.
	 *
	 * @param array<string,mixed> $uploads `wp_get_upload_dir()` of the main site.
	 * @return string[]
	 */
	private function upload_roots( array $uploads ): array {
		$roots = array();
		if ( empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$roots[] = (string) $uploads['basedir'];
		}
		if ( is_multisite() ) {
			$roots[] = WP_CONTENT_DIR . '/uploads';
			$roots[] = WP_CONTENT_DIR . '/blogs.dir';
		}

		return $roots;
	}

	/**
	 * Resolve a layout to real paths: each section's existing roots and its starting
	 * status, and the outermost roots the walk starts from.
	 *
	 * @param array<string,mixed> $layout {@see self::current_layout()}
	 * @return array{sections:array<string,string[]>,roots:string[],statuses:array<string,string>}
	 */
	private static function resolve_layout( array $layout ): array {
		$sections = array();
		$statuses = array();
		$all      = array();

		foreach ( self::SECTIONS as $key ) {
			$sections[ $key ] = array();
			$statuses[ $key ] = self::SECTION_OK;
			if ( 'other' === $key ) {
				continue;
			}

			$found = false;
			foreach ( (array) ( $layout['sections'][ $key ] ?? array() ) as $path ) {
				$real = self::real_dir( (string) $path );
				if ( null === $real ) {
					continue;
				}
				$found = true;
				// Kept for classification even when unreadable, so whatever the walk
				// cannot enter below it is charged to this section, not to "other".
				$sections[ $key ][ $real ] = $real;
				if ( ! is_readable( $real ) ) {
					$statuses[ $key ] = self::SECTION_NOT_ACCESSIBLE;
					continue;
				}
				$all[ $real ] = $real;
			}

			if ( ! $found ) {
				$statuses[ $key ] = self::SECTION_MISSING;
			}
			$sections[ $key ] = array_values( $sections[ $key ] );
		}

		foreach ( (array) ( $layout['roots'] ?? array() ) as $path ) {
			$real = self::real_dir( (string) $path );
			if ( null === $real ) {
				continue;
			}
			if ( ! is_readable( $real ) ) {
				$statuses['other'] = self::SECTION_NOT_ACCESSIBLE;
				continue;
			}
			$all[ $real ] = $real;
		}

		return array(
			'sections' => $sections,
			'roots'    => self::outermost( array_values( $all ) ),
			'statuses' => $statuses,
		);
	}

	/** The real path of an existing directory, forward slashes, no trailing slash. */
	private static function real_dir( string $path ): ?string {
		if ( '' === $path ) {
			return null;
		}

		$real = realpath( $path );
		if ( false === $real || ! is_dir( $real ) ) {
			return null;
		}

		return SortedTreeWalker::normalize( $real );
	}

	/**
	 * The roots that lie under no other root.
	 *
	 * @param string[] $roots Normalised real paths.
	 * @return string[]
	 */
	private static function outermost( array $roots ): array {
		$out = array();
		foreach ( $roots as $root ) {
			foreach ( $roots as $other ) {
				if ( $other !== $root && self::under( $root, $other ) ) {
					continue 2;
				}
			}
			$out[] = $root;
		}
		sort( $out, SORT_STRING );

		return $out;
	}

	/** Whether `$path` is `$root` itself or lies below it. */
	private static function under( string $path, string $root ): bool {
		return $path === $root || Str::starts_with( $path, rtrim( $root, '/' ) . '/' );
	}

	/**
	 * Section roots, deepest first, so the first match is the deepest.
	 *
	 * @param array<string,string[]> $sections
	 * @return array<int,array{0:string,1:string}> `[root/, section]` pairs.
	 */
	private static function section_prefixes( array $sections ): array {
		$prefixes = array();
		foreach ( $sections as $key => $roots ) {
			foreach ( (array) $roots as $root ) {
				$prefixes[] = array( rtrim( (string) $root, '/' ) . '/', (string) $key );
			}
		}

		usort(
			$prefixes,
			static function ( array $a, array $b ): int {
				$by_length = strlen( $b[0] ) <=> strlen( $a[0] );

				return 0 !== $by_length ? $by_length : strcmp( $a[0], $b[0] );
			}
		);

		return $prefixes;
	}

	/**
	 * The section a path belongs to.
	 *
	 * @param array<int,array{0:string,1:string}> $prefixes {@see self::section_prefixes()}
	 */
	private static function section_of( string $path, array $prefixes ): string {
		foreach ( $prefixes as $prefix ) {
			if ( Str::starts_with( $path . '/', $prefix[0] ) ) {
				return $prefix[1];
			}
		}

		return 'other';
	}
}
