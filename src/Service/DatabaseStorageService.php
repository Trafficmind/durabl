<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Compat\Str;
use Durabl\Plugin\Cron\NetworkJobGuard;
use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\DatabaseTableSizes;
use Durabl\Plugin\Tools\Filesystem\SortedTreeWalker;

defined( 'ABSPATH' ) || exit;

/**
 * Database storage (Tools → Database, TM-3009): the size of every table of the
 * installation, and the plugin, theme or part of WordPress each one belongs to.
 *
 * **Measured in the background only**, by the job contract {@see SteppedStorageJob}
 * shares with Files on disk. A run has three phases. The first step reads every table's
 * size in one `information_schema` statement ({@see DatabaseTableSizes}) and publishes
 * the figures at once, so a Refresh shows new sizes within a second. If tables of an
 * unknown owner remain, the following steps look for it ({@see self::search()}); those
 * tables read "Other plugins" until the search ends and the result is published again.
 * Last, the row counts are made exact ({@see self::count_rows()}): InnoDB's `TABLE_ROWS` is an
 * estimate from sampled pages, so every listed InnoDB table is counted with `COUNT(*)`
 * and its row figure overwritten, the published estimate standing until then.
 *
 * **Who owns a table.** Durabl's own tables are the `durabl_` names under the base
 * prefix, WordPress core's are the names `$wpdb` declares, with or without a blog's
 * number (`wp_2_posts`). Every other table is attributed by **reading the
 * code**: the name after the prefix (and the blog's number) is looked up in the PHP
 * files of every installed plugin, must-use plugin and theme — as a whole word where
 * code writes a table name ({@see self::NAME_CONTEXT}: a string literal, an
 * interpolation, a `$wpdb` property), never in a comment or in prose — and the
 * component that names it most often owns it (ties go to the first in byte order).
 * Code that assembles its names (`$wpdb->prefix . 'statistics_' . $table`) never writes
 * one out whole, so a name nobody writes out falls back to its longest leading fragment
 * written as the start of a string being built.
 * No list of third-party table names is kept anywhere — the owner's display name comes
 * from its own header (`get_plugins()`, `wp_get_themes()`). A table no code names, or
 * whose owner has since been removed, belongs to "Other plugins". Durabl's own
 * directory is not searched: its code names tables it does not own.
 *
 * **The verdicts are cached** in the result ({@see self::OPTION_RESULT}, `owners`), by
 * table name after the prefix, so a Refresh searches only for what is new: a table
 * never attributed, one whose owner is no longer installed, and — when the set of
 * installed plugins and themes has changed since ({@see self::fingerprint()}) — one no
 * code named last time.
 *
 * **Network-scoped throughout.** One database per installation, so both options are
 * network options (born network-scoped — absent from `NetworkOptionsMigrator::keys()`
 * and from the prime, since only this screen and the cron read them), the start of a run
 * and every step serialise on a network lock, and the daily refresh runs under
 * {@see NetworkJobGuard::JOB_DB_STORAGE_REFRESH} on whichever blog ticks first.
 */
class DatabaseStorageService extends SteppedStorageJob {

	/**
	 * The last measurement: `{computed_at, started_at, available, tables, rest, engines,
	 * blogs, owners, fingerprint}` — `tables` the {@see self::MAX_LISTED_TABLES} largest
	 * as `[name, rows, data, index, engine, collation, updated]`, `rest` every other table summed per name as
	 * `{name: [tables, rows, bytes]}`, `engines` bytes per engine over all of them, `blogs`
	 * the blog numbers found in the table names.
	 */
	public const OPTION_RESULT = DURABL_PREFIX . 'db_storage';

	/** The checkpoint of the run in progress; absent while idle. */
	public const OPTION_STATE = DURABL_PREFIX . 'db_storage_state';

	/** One step of the run; booked without arguments, so a pending one is never doubled. */
	public const STEP_HOOK = DURABL_PREFIX . 'db_storage_step';

	public const SOURCE_DURABL = 'durabl';
	public const SOURCE_CORE   = 'core';
	public const SOURCE_OTHER  = 'other';

	/** The named sources the card shows; everything else is summed into "Other plugins". */
	public const NAMED_SOURCES = 4;

	private const PHASE_MEASURE = 'measure';
	private const PHASE_SEARCH  = 'search';
	private const PHASE_COUNT   = 'count';

	/**
	 * A table whose estimate is above this may take seconds to count, so it is counted
	 * only at the start of a step, with the step's whole budget, and the step moves its
	 * cursor past it first: a count that outlives PHP skips that table instead of failing
	 * the run.
	 */
	private const LARGE_TABLE_ROWS = 100000;

	/** Network lock serialising the start of a run and every step. */
	private const LOCK = 'db_storage';

	/** How old the figures may grow before the hourly tick measures again. */
	private const REFRESH_AFTER_SECONDS = DAY_IN_SECONDS;

	/** How long a completed tick suppresses the next one across the network. */
	private const TICK_WINDOW_SECONDS = 30 * MINUTE_IN_SECONDS;

	/**
	 * Tables the result lists one by one, the largest first. The rest are kept as totals
	 * per name, so a network of thousands of blogs neither outgrows one option row nor
	 * sends megabytes on every poll, while the totals and the sources still count every
	 * table.
	 */
	private const MAX_LISTED_TABLES = 2000;

	/** Files one search step reads at most. */
	private const MAX_FILES_PER_STEP = 5000;

	/** A PHP file larger than this is generated or bundled data, not code naming a table. */
	private const MAX_FILE_BYTES = 2 * 1024 * 1024;

	/** Names one regular expression looks for at once, so no pattern outgrows PCRE. */
	private const NAMES_PER_PATTERN = 200;

	/**
	 * Where code writes a table name: at the start of a string literal or a backticked
	 * identifier, right after an interpolation (`{$wpdb->prefix}name`), or as a `$wpdb`
	 * property (`$wpdb->name`). The same word in a comment, in prose or in a variable
	 * name says nothing about who owns the table, and is not counted.
	 */
	private const NAME_CONTEXT = '(?<=[\'"}`]|->)';

	/** Characters a leading fragment needs before its underscore to attribute a name. */
	private const MIN_FRAGMENT_LENGTH = 3;

	/** Directories that hold no PHP of the component's own. */
	private const SKIPPED_DIRS = array( '.git', '.svn', 'node_modules' );

	/**
	 * Another plugin's log and cache tables, recognised by name — the one rule, with no
	 * plugin named (Durabl's own are listed in {@see Tables::logs_and_caches()}).
	 */
	private const LOG_TABLE_PATTERN = '/(?:^|_)logs?$|_cache$|_sessions$/';

	/** @var SortedTreeWalker */
	private $walker;

	/**
	 * Test seam: replaces {@see DatabaseTableSizes::read()}.
	 *
	 * @var (callable(): (array<int,array{name:string,engine:string,rows:int,data:int,index:int}>|null))|null
	 */
	private $tables_source;

	/**
	 * Test seam: replaces {@see self::current_layout()}.
	 *
	 * @var (callable(): array{roots:array<string,string[]>,exclude:string[]})|null
	 */
	private $layout_source;

	/**
	 * Test seam: replaces {@see DatabaseTableSizes::exact_rows()}.
	 *
	 * @var (callable(string, float, int): ?int)|null
	 */
	private $count_source;

	/**
	 * Test seam: replaces {@see self::installed_labels()}.
	 *
	 * @var (callable(): array<string,string>)|null
	 */
	private $labels_source;

	/**
	 * Test seam: replaces {@see self::MAX_LISTED_TABLES}.
	 *
	 * @var int|null
	 */
	private $listed_override;

	/**
	 * Test seam: replaces {@see self::MAX_FILES_PER_STEP}.
	 *
	 * @var int|null
	 */
	private $files_override;

	public function __construct( SortedTreeWalker $walker ) {
		$this->walker = $walker;
	}

	/**
	 * Test seam: the tables and their sizes, in {@see DatabaseTableSizes::read()}'s shape.
	 *
	 * @param callable(): (array<int,array{name:string,engine:string,rows:int,data:int,index:int}>|null) $source
	 */
	public function use_tables_source( callable $source ): void {
		$this->tables_source = $source;
	}

	/**
	 * Test seam: where the code lives, as `{roots: {plugin|mu|theme: string[]}, exclude: string[]}`
	 * ({@see self::current_layout()} has the shape).
	 *
	 * @param callable(): array{roots:array<string,string[]>,exclude:string[]} $source
	 */
	public function use_layout_source( callable $source ): void {
		$this->layout_source = $source;
	}

	/**
	 * Test seam: the exact row count of one table, in {@see DatabaseTableSizes::exact_rows()}'s shape.
	 *
	 * @param callable(string, float, int): ?int $source
	 */
	public function use_count_source( callable $source ): void {
		$this->count_source = $source;
	}

	/**
	 * Test seam: the installed components' display names, `{key: label}`.
	 *
	 * @param callable(): array<string,string> $source
	 */
	public function use_labels_source( callable $source ): void {
		$this->labels_source = $source;
	}

	/** Test seam: how many tables the result lists one by one. */
	public function use_listed_limit( int $tables ): void {
		$this->listed_override = $tables;
	}

	/** Test seam: the per-step limits. */
	public function use_step_limits( float $seconds, int $files ): void {
		$this->budget_override = $seconds;
		$this->files_override  = $files;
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
		return DURABL_AJAX_DB_STORAGE_STEP;
	}

	protected static function log_tag(): string {
		return 'db_storage';
	}

	/**
	 * What the card shows: the totals, the largest sources and every table, and whether
	 * a run is in progress.
	 *
	 * Also the self-healing point the open tab drives, like Files on disk's: a stalled
	 * run is abandoned, a lost step dispatched again, and an install never measured
	 * starts measuring.
	 *
	 * @return array<string,mixed>
	 */
	public function view(): array {
		$this->expire_stalled_locked();

		$running = $this->running();
		if ( $running ) {
			$this->keep_running();
		} elseif ( null === $this->result() && true === $this->request() ) {
			$running = $this->running();
		}

		$result = $this->result();
		$view   = array(
			'status'      => $running ? self::STATUS_RUNNING : self::STATUS_IDLE,
			'computed_at' => null !== $result ? $result['computed_at'] : null,
			'available'   => null === $result || $result['available'],
		);

		return array_merge( $view, $this->present( null !== $result && $result['available'] ? $result : null ) );
	}

	/**
	 * The hourly tick: measure again once the figures are a day old or could not be read,
	 * and keep a run whose steps went missing moving on a site nobody is looking at.
	 */
	public function refresh_if_stale(): void {
		NetworkJobGuard::run_once(
			NetworkJobGuard::JOB_DB_STORAGE_REFRESH,
			self::TICK_WINDOW_SECONDS,
			function (): void {
				$this->expire_stalled_locked();

				if ( $this->running() ) {
					$this->keep_running();
					return;
				}

				$result   = $this->result();
				$measured = null !== $result ? strtotime( $result['computed_at'] . ' UTC' ) : false;
				$now      = time();
				// A date from the future (clock moved back, imported database) is stale too,
				// and a read the server refused is retried on the next tick: the card offers
				// no Refresh while it has no figures to act on.
				if ( null !== $result && $result['available'] && false !== $measured && $measured <= $now && $now - $measured < self::REFRESH_AFTER_SECONDS ) {
					return;
				}

				$this->request();
			}
		);
	}

	public static function unschedule(): void {
		Cron::unschedule_hook( self::STEP_HOOK );
	}

	/**
	 * Record a fresh run. The layout is captured here and kept in the checkpoint, so
	 * every step attributes files against the same roots whichever blog runs it.
	 */
	protected function start(): void {
		$layout = self::resolve_layout( null !== $this->layout_source ? (array) call_user_func( $this->layout_source ) : self::current_layout() );
		$now    = time();

		NetworkOptions::update(
			self::OPTION_STATE,
			array(
				'run'           => bin2hex( random_bytes( 8 ) ),
				'phase'         => self::PHASE_MEASURE,
				'started_at'    => $now,
				'progressed_at' => $now,
				'roots'         => $layout['roots'],
				// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the directories a filesystem walk skips, not a WP_Query argument.
				'exclude'       => $layout['exclude'],
				'fingerprint'   => self::fingerprint( $layout['components'] ),
				'components'    => $layout['components'],
				'pending'       => array(),
				'matches'       => array(),
				'cursor'        => null,
			),
			false
		);
	}

	/**
	 * One step: the sizes first, then the owner search until it ends.
	 *
	 * @param array<string,mixed> $state
	 * @return bool Whether the run needs another step.
	 */
	protected function advance( array $state ): bool {
		if ( self::PHASE_MEASURE === $state['phase'] ) {
			return $this->measure( $state );
		}

		return self::PHASE_SEARCH === $state['phase'] ? $this->search( $state ) : $this->count_rows( $state );
	}

	/**
	 * The stored checkpoint, or null while idle (or when the row is not one this class
	 * wrote).
	 *
	 * @return array<string,mixed>|null
	 */
	protected function state(): ?array {
		$state = NetworkOptions::get( self::OPTION_STATE, null );
		if ( ! is_array( $state ) || ! isset( $state['run'], $state['phase'], $state['started_at'], $state['progressed_at'], $state['fingerprint'] ) ) {
			return null;
		}

		foreach ( array( 'roots', 'exclude', 'components', 'pending', 'matches' ) as $key ) {
			if ( ! isset( $state[ $key ] ) || ! is_array( $state[ $key ] ) ) {
				return null;
			}
		}

		return in_array( $state['phase'], array( self::PHASE_MEASURE, self::PHASE_SEARCH, self::PHASE_COUNT ), true ) ? $state : null;
	}

	/**
	 * The first step: read the sizes, publish them with every owner already known, and
	 * leave the unknown names to the search.
	 *
	 * A read that outlives PHP's time limit is a fatal no `catch` sees; the attempt
	 * counter {@see SteppedStorageJob::step()} records before every step is what ends a
	 * run whose read keeps dying, instead of re-dispatching it for hours.
	 *
	 * @param array<string,mixed> $state
	 */
	private function measure( array $state ): bool {
		$tables   = null !== $this->tables_source ? call_user_func( $this->tables_source ) : DatabaseTableSizes::read();
		$previous = $this->result();
		$cache    = null !== $previous ? $previous['owners'] : array();

		if ( ! is_array( $tables ) ) {
			// The last figures stay when there are any: one refused read is no reason to
			// blank the card. Without them, the card says the sizes are unavailable.
			if ( null === $previous || ! $previous['available'] ) {
				$this->store_result( $state, array(), array(), $cache, false, null !== $previous ? $previous['fingerprint'] : '' );
			}
			NetworkOptions::delete( self::OPTION_STATE );
			Logger::log_warning( '[db_storage] Table sizes could not be read from information_schema.', array( 'run_id' => $state['run'] ) );

			return false;
		}

		$rows       = self::normalize_tables( $tables );
		$blogs      = self::blog_numbers( $rows );
		$components = array_fill_keys( (array) $state['components'], true );
		$same_set   = null !== $previous && $previous['fingerprint'] === $state['fingerprint'];
		$owners     = array();
		$pending    = array();

		foreach ( $rows as $row ) {
			$name = self::local_name( $row[0], $blogs );
			if ( null === $name || null !== self::builtin_source( $name ) ) {
				continue;
			}

			$cached = $cache[ $name ] ?? null;
			if ( ( self::SOURCE_OTHER === $cached && $same_set ) || ( null !== $cached && isset( $components[ $cached ] ) ) ) {
				$owners[ $name ] = $cached;
				continue;
			}
			$pending[ $name ] = $name;
		}

		$this->store_result( $state, $rows, $blogs, $owners, true, (string) $state['fingerprint'] );

		if ( array() === $pending || array() === $state['roots'] ) {
			return $this->finish( $state, $owners, array_values( $pending ) );
		}

		$state['phase']         = self::PHASE_SEARCH;
		$state['pending']       = array_values( $pending );
		$state['progressed_at'] = time();
		$state['failures']      = 0;
		NetworkOptions::update( self::OPTION_STATE, $state, false );

		return true;
	}

	/**
	 * One step of the owner search: read PHP files for a bounded time and number, counting
	 * per component how often each unknown name is written as a table name, and how often
	 * each of its leading fragments ({@see self::fragments()}) is written as the start of
	 * a name built at runtime.
	 *
	 * @param array<string,mixed> $state
	 */
	private function search( array $state ): bool {
		$deadline = $this->deadline();
		$limit    = null !== $this->files_override ? $this->files_override : self::MAX_FILES_PER_STEP;
		$patterns = self::patterns( (array) $state['pending'] );
		$patterns = array_merge( $patterns, self::fragment_patterns( (array) $state['pending'] ) );
		$roots    = (array) $state['roots'];
		$exclude  = array_fill_keys( (array) $state['exclude'], true );
		$matches  = (array) $state['matches'];
		$handled  = 0;

		$dir_filter = static function ( string $path ) use ( $exclude ): bool {
			if ( in_array( basename( $path ), self::SKIPPED_DIRS, true ) ) {
				return false;
			}
			$real = realpath( $path );

			return false !== $real && ! isset( $exclude[ SortedTreeWalker::normalize( $real ) ] );
		};

		$file_filter = static function ( string $path ): bool {
			if ( '.php' !== strtolower( (string) substr( $path, -4 ) ) || is_link( $path ) ) {
				return false;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file may vanish between the listing and the stat.
			$size = @filesize( $path );

			return false !== $size && $size <= self::MAX_FILE_BYTES;
		};

		// A component installed as a link (a development checkout) is searched; a link
		// deeper inside one is not, since it points at code the component does not own.
		$follow = static function ( string $path ) use ( $roots ): bool {
			foreach ( $roots as $root ) {
				if ( dirname( $path ) === $root[0] ) {
					return true;
				}
			}

			return false;
		};

		$should_stop = static function () use ( &$handled, $deadline, $limit ): bool {
			++$handled;

			return $handled >= $limit || microtime( true ) >= $deadline;
		};

		$incomplete = false;
		$stopped_at = null;
		// The walk starts from the outermost roots only: a root inside another (a theme
		// directory registered inside a plugin) is reached through its parent, and walking
		// it again would count its files twice. Attribution still uses every root.
		$paths = self::outermost(
			array_map(
				static function ( array $root ): string {
					return $root[0];
				},
				$roots
			)
		);

		foreach ( $this->walker->walk( $paths, $state['cursor'], $dir_filter, $file_filter, $incomplete, $follow, $should_stop, $stopped_at ) as $path ) {
			$owner = self::component_of( $path, $roots );
			if ( null === $owner ) {
				continue;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file, read to search it; it may vanish mid-walk.
			$code = @file_get_contents( $path );
			if ( ! is_string( $code ) || '' === $code ) {
				continue;
			}

			foreach ( $patterns as $pattern ) {
				if ( 0 === (int) preg_match_all( $pattern, $code, $found ) ) {
					continue;
				}
				foreach ( $found[0] as $name ) {
					$name = strtolower( $name );
					if ( ! isset( $matches[ $name ][ $owner ] ) ) {
						$matches[ $name ][ $owner ] = 0;
					}
					++$matches[ $name ][ $owner ];
				}
			}
		}

		if ( null !== $stopped_at ) {
			$state['cursor']        = $stopped_at;
			$state['matches']       = $matches;
			$state['progressed_at'] = time();
			$state['failures']      = 0;
			NetworkOptions::update( self::OPTION_STATE, $state, false );

			return true;
		}

		$result = $this->result();
		$owners = null !== $result ? $result['owners'] : array();
		foreach ( (array) $state['pending'] as $name ) {
			$owners[ $name ] = self::owner_of_name( $name, $matches );
		}

		return $this->finish( $state, $owners, array() );
	}

	/**
	 * Publish the attributions, then hand the run to {@see self::count_rows()}, or end it when
	 * no table needs counting.
	 *
	 * @param array<string,mixed>  $state
	 * @param array<string,string> $owners
	 * @param string[]             $unsearched Names left without a search (nothing to search in).
	 * @return bool Whether the run needs another step.
	 */
	private function finish( array $state, array $owners, array $unsearched ): bool {
		foreach ( $unsearched as $name ) {
			$owners[ $name ] = self::SOURCE_OTHER;
		}

		$queue  = array();
		$result = $this->result();
		if ( null !== $result && $result['available'] ) {
			$names = array_fill_keys( array_keys( $result['rest'] ), true );
			foreach ( $result['tables'] as $row ) {
				$name = self::local_name( $row[0], $result['blogs'] );
				if ( null !== $name ) {
					$names[ $name ] = true;
				}
				// Only InnoDB estimates its rows; MyISAM and Aria keep an exact count.
				if ( 0 === strcasecmp( $row[4], 'InnoDB' ) ) {
					$queue[] = array( $row[0], $row[1] );
				}
			}

			$stored                = NetworkOptions::get( self::OPTION_RESULT, array() );
			$stored['owners']      = array_intersect_key( $owners, $names );
			$stored['fingerprint'] = (string) $state['fingerprint'];
			NetworkOptions::update( self::OPTION_RESULT, $stored, false );
		}

		if ( array() === $queue ) {
			$this->end( $state );

			return false;
		}

		// The small tables first, so most figures turn exact within the first step.
		usort(
			$queue,
			static function ( array $a, array $b ): int {
				return 0 !== ( $a[1] <=> $b[1] ) ? $a[1] <=> $b[1] : strcmp( $a[0], $b[0] );
			}
		);

		$state['phase']         = self::PHASE_COUNT;
		$state['queue']         = $queue;
		$state['cursor']        = 0;
		$state['matches']       = array();
		$state['progressed_at'] = time();
		$state['failures']      = 0;
		NetworkOptions::update( self::OPTION_STATE, $state, false );

		return true;
	}

	/**
	 * Count the queued tables' rows exactly and overwrite their estimates in the result.
	 *
	 * Each count is bounded by what is left of the step's budget, and a count the server
	 * stops (or does not start, see {@see DatabaseTableSizes::exact_rows()}) leaves the
	 * estimate in place. Only the listed tables are counted: the rows of the tables summed
	 * into `rest` stay estimates.
	 *
	 * @param array<string,mixed> $state
	 * @return bool Whether the run needs another step.
	 */
	private function count_rows( array $state ): bool {
		$deadline = $this->deadline();
		$queue    = isset( $state['queue'] ) && is_array( $state['queue'] ) ? array_values( $state['queue'] ) : array();
		$first    = max( 0, (int) $state['cursor'] );
		$cursor   = $first;
		$total    = count( $queue );
		$counted  = array();

		while ( $cursor < $total ) {
			$left = $deadline - microtime( true );
			if ( $left <= 0 ) {
				break;
			}

			$name     = (string) $queue[ $cursor ][0];
			$estimate = (int) $queue[ $cursor ][1];
			if ( $estimate > self::LARGE_TABLE_ROWS ) {
				if ( $cursor > $first ) {
					break;
				}
				$state['cursor']        = $cursor + 1;
				$state['progressed_at'] = time();
				$state['failures']      = 0;
				NetworkOptions::update( self::OPTION_STATE, $state, false );
			}

			$rows = null !== $this->count_source
				? call_user_func( $this->count_source, $name, $left, $estimate )
				: DatabaseTableSizes::exact_rows( $name, $left, $estimate );
			if ( null !== $rows ) {
				$counted[ $name ] = (int) $rows;
			}
			++$cursor;
		}

		$this->store_counts( $counted );

		if ( $cursor >= $total ) {
			$this->end( $state );

			return false;
		}

		$state['cursor']        = $cursor;
		$state['progressed_at'] = time();
		$state['failures']      = 0;
		NetworkOptions::update( self::OPTION_STATE, $state, false );

		return true;
	}

	/**
	 * Overwrite the listed tables' row estimates with exact counts.
	 *
	 * @param array<string,int> $counted Full table name => rows.
	 */
	private function store_counts( array $counted ): void {
		if ( array() === $counted ) {
			return;
		}

		NetworkOptions::unprime( self::OPTION_RESULT );
		$stored = NetworkOptions::get( self::OPTION_RESULT, null );
		if ( ! is_array( $stored ) || ! isset( $stored['tables'] ) || ! is_array( $stored['tables'] ) ) {
			return;
		}

		foreach ( $stored['tables'] as $index => $row ) {
			if ( is_array( $row ) && isset( $row[0], $counted[ (string) $row[0] ] ) ) {
				$stored['tables'][ $index ][1] = $counted[ (string) $row[0] ];
			}
		}
		NetworkOptions::update( self::OPTION_RESULT, $stored, false );
	}

	/**
	 * Drop the checkpoint of a run that is done.
	 *
	 * @param array<string,mixed> $state
	 */
	private function end( array $state ): void {
		$result = $this->result();
		NetworkOptions::delete( self::OPTION_STATE );

		Logger::log_info(
			'[db_storage] Calculation finished.',
			array(
				'run_id'       => $state['run'],
				'count'        => null !== $result ? count( $result['tables'] ) + count( $result['rest'] ) : 0,
				'total'        => count( (array) $state['pending'] ),
				'duration_sec' => time() - (int) $state['started_at'],
			)
		);
	}

	/**
	 * Write the result: the largest tables listed, the rest summed per name, and only the
	 * attributions of names that still exist.
	 *
	 * @param array<string,mixed>                                   $state
	 * @param array<int,array{0:string,1:int,2:int,3:int,4:string,5:string,6:string}> $rows  Every table, largest first.
	 * @param array<int,true>                                       $blogs {@see self::blog_numbers()}
	 * @param array<string,string>                                  $owners
	 */
	private function store_result( array $state, array $rows, array $blogs, array $owners, bool $available, string $fingerprint ): void {
		$limit   = null !== $this->listed_override ? $this->listed_override : self::MAX_LISTED_TABLES;
		$listed  = array_slice( $rows, 0, $limit );
		$rest    = array();
		$engines = array();
		$names   = array();

		foreach ( $rows as $index => $row ) {
			$name = self::local_name( $row[0], $blogs );
			$key  = null !== $name ? $name : '';
			if ( '' !== $row[4] ) {
				$engines[ $row[4] ] = ( $engines[ $row[4] ] ?? 0 ) + $row[2] + $row[3];
			}
			if ( null !== $name ) {
				$names[ $name ] = true;
			}
			if ( $index < $limit ) {
				continue;
			}
			if ( ! isset( $rest[ $key ] ) ) {
				$rest[ $key ] = array( 0, 0, 0 );
			}
			++$rest[ $key ][0];
			$rest[ $key ][1] += $row[1];
			$rest[ $key ][2] += $row[2] + $row[3];
		}

		NetworkOptions::update(
			self::OPTION_RESULT,
			array(
				'computed_at' => gmdate( 'Y-m-d H:i:s' ),
				'started_at'  => (int) $state['started_at'],
				'available'   => $available,
				'tables'      => $listed,
				'rest'        => $rest,
				'engines'     => $engines,
				'blogs'       => array_keys( $blogs ),
				'owners'      => $available ? array_intersect_key( $owners, $names ) : $owners,
				'fingerprint' => $fingerprint,
			),
			false
		);
	}

	/**
	 * The size of the database at the last measurement, every table counted; null before
	 * the first one or when it could not be read. What Database backup shows as its size,
	 * read from the stored figures so a screen polling during a backup costs no
	 * `information_schema` query.
	 */
	public function total_bytes(): ?int {
		$totals = $this->totals();

		return null !== $totals ? $totals['bytes'] : null;
	}

	/**
	 * The size, table count and row count of the database at the last measurement, every
	 * table counted; null before the first one or when it could not be read. Read from the
	 * stored figures, like {@see self::total_bytes()}: Tools → Site Information shows them
	 * without an `information_schema` query. `measured_at` is when that measurement was
	 * taken, as stored (UTC, `Y-m-d H:i:s`).
	 *
	 * @return array{bytes:int,tables:int,rows:int,measured_at:string}|null
	 */
	public function totals(): ?array {
		$result = $this->result();
		if ( null === $result || ! $result['available'] ) {
			return null;
		}

		$totals = array(
			'bytes'       => 0,
			'tables'      => 0,
			'rows'        => 0,
			'measured_at' => $result['computed_at'],
		);
		foreach ( $result['tables'] as $row ) {
			$totals['bytes'] += $row[2] + $row[3];
			$totals['rows']  += $row[1];
			++$totals['tables'];
		}
		foreach ( $result['rest'] as $sums ) {
			$totals['bytes']  += $sums[2];
			$totals['rows']   += $sums[1];
			$totals['tables'] += $sums[0];
		}

		return $totals;
	}

	/**
	 * The listed tables of the last measurement, largest first; null before the first one
	 * or when it could not be read. `updated_at` is null where the engine does not keep it.
	 *
	 * @return array<int,array{name:string,engine:string,rows:int,bytes:int,collation:string,updated_at:?string}>|null
	 */
	public function tables(): ?array {
		$result = $this->result();
		if ( null === $result || ! $result['available'] ) {
			return null;
		}

		$tables = array();
		foreach ( $result['tables'] as $row ) {
			$updated  = '' !== $row[6] ? strtotime( $row[6] . ' UTC' ) : false;
			$tables[] = array(
				'name'       => $row[0],
				'engine'     => $row[4],
				'rows'       => $row[1],
				'bytes'      => $row[2] + $row[3],
				'collation'  => $row[5],
				'updated_at' => false !== $updated ? gmdate( 'c', $updated ) : null,
			);
		}

		return $tables;
	}

	/**
	 * Which of `$names` hold logs or caches — what a backup with "Skip log and cache
	 * tables" writes as structure only. The same rule the Largest tables list marks them
	 * by: Durabl's own by {@see Tables::logs_and_caches()}, everybody else's by name,
	 * WordPress core's never.
	 *
	 * @param string[] $names Full table names.
	 * @return string[]
	 */
	public static function log_tables( array $names ): array {
		$rows  = array_map(
			static function ( string $name ): array {
				return array( $name, 0, 0, 0, '', '', '' );
			},
			$names
		);
		$blogs = self::blog_numbers( $rows );

		$logs = array();
		foreach ( $names as $name ) {
			$local  = self::local_name( $name, $blogs );
			$source = null !== $local ? self::builtin_source( $local ) : null;
			if ( self::is_log_table( $local, null !== $source ? $source : self::SOURCE_OTHER ) ) {
				$logs[] = $name;
			}
		}

		return $logs;
	}

	/**
	 * The last measurement, normalised; null when there is none.
	 *
	 * @return array{computed_at:string,started_at:int,available:bool,tables:array<int,array{0:string,1:int,2:int,3:int,4:string,5:string,6:string}>,rest:array<string,array{0:int,1:int,2:int}>,engines:array<string,int>,blogs:array<int,true>,owners:array<string,string>,fingerprint:string}|null
	 */
	private function result(): ?array {
		NetworkOptions::unprime( self::OPTION_RESULT );
		$result = NetworkOptions::get( self::OPTION_RESULT, null );
		if ( ! is_array( $result ) || ! isset( $result['computed_at'] ) ) {
			return null;
		}

		$tables = array();
		foreach ( (array) ( $result['tables'] ?? array() ) as $row ) {
			if ( is_array( $row ) && isset( $row[0] ) ) {
				$tables[] = array( (string) $row[0], max( 0, (int) ( $row[1] ?? 0 ) ), max( 0, (int) ( $row[2] ?? 0 ) ), max( 0, (int) ( $row[3] ?? 0 ) ), (string) ( $row[4] ?? '' ), (string) ( $row[5] ?? '' ), (string) ( $row[6] ?? '' ) );
			}
		}

		$rest = array();
		foreach ( (array) ( $result['rest'] ?? array() ) as $name => $sums ) {
			if ( is_array( $sums ) ) {
				$rest[ (string) $name ] = array( max( 0, (int) ( $sums[0] ?? 0 ) ), max( 0, (int) ( $sums[1] ?? 0 ) ), max( 0, (int) ( $sums[2] ?? 0 ) ) );
			}
		}

		$engines = array();
		foreach ( (array) ( $result['engines'] ?? array() ) as $engine => $bytes ) {
			$engines[ (string) $engine ] = max( 0, (int) $bytes );
		}

		$owners = array();
		foreach ( (array) ( $result['owners'] ?? array() ) as $name => $owner ) {
			$owners[ (string) $name ] = (string) $owner;
		}

		$blogs = array();
		foreach ( (array) ( $result['blogs'] ?? array() ) as $blog ) {
			$blogs[ (int) $blog ] = true;
		}

		return array(
			'computed_at' => (string) $result['computed_at'],
			'started_at'  => (int) ( $result['started_at'] ?? 0 ),
			'available'   => false !== ( $result['available'] ?? true ),
			'tables'      => $tables,
			'rest'        => $rest,
			'engines'     => $engines,
			'blogs'       => $blogs,
			'owners'      => $owners,
			'fingerprint' => (string) ( $result['fingerprint'] ?? '' ),
		);
	}

	/**
	 * The card's figures: totals, the {@see self::NAMED_SOURCES} largest sources plus
	 * "Other plugins", and the listed tables, largest first. The totals and the sources
	 * count every table, the listed ones and the rest alike.
	 *
	 * An attribution to a component no longer installed reads "Other plugins" here at
	 * once, before any Refresh searches again.
	 *
	 * @param array<string,mixed>|null $result {@see self::result()}, or null for no figures.
	 * @return array{summary:array<string,mixed>,sources:array<int,array<string,mixed>>,tables:array<int,array<string,mixed>>}
	 */
	private function present( ?array $result ): array {
		$labels  = null !== $this->labels_source ? (array) call_user_func( $this->labels_source ) : self::installed_labels();
		$labels  = array_merge(
			$labels,
			array(
				self::SOURCE_DURABL => __( 'Durabl', 'durabl' ),
				self::SOURCE_CORE   => __( 'WordPress core', 'durabl' ),
			)
		);
		$owners  = null !== $result ? $result['owners'] : array();
		$blogs   = null !== $result ? $result['blogs'] : array();
		$tables  = array();
		$sources = array();
		$count   = 0;
		$rows    = 0;
		$bytes   = 0;

		$source_of = static function ( ?string $local ) use ( $owners, $labels ): string {
			$source = null !== $local ? self::builtin_source( $local ) : null;
			if ( null !== $source ) {
				return $source;
			}
			$owner = null !== $local ? ( $owners[ $local ] ?? self::SOURCE_OTHER ) : self::SOURCE_OTHER;

			return isset( $labels[ $owner ] ) ? $owner : self::SOURCE_OTHER;
		};

		$add = static function ( string $source, int $tally, int $total ) use ( &$sources ): void {
			if ( ! isset( $sources[ $source ] ) ) {
				$sources[ $source ] = array(
					'bytes'  => 0,
					'tables' => 0,
				);
			}
			$sources[ $source ]['bytes']  += $total;
			$sources[ $source ]['tables'] += $tally;
		};

		foreach ( null !== $result ? $result['tables'] : array() as $row ) {
			list( $name, $table_rows, $data, $index ) = $row;

			$local  = self::local_name( $name, $blogs );
			$source = $source_of( $local );
			$total  = (int) $data + (int) $index;

			$tables[] = array(
				'name'       => $name,
				'source_key' => $source,
				'rows'       => $table_rows,
				'data'       => $data,
				'index'      => $index,
				'total'      => $total,
				'log'        => self::is_log_table( $local, $source ),
			);
			$add( $source, 1, $total );
			++$count;
			$rows  += $table_rows;
			$bytes += $total;
		}

		foreach ( null !== $result ? $result['rest'] : array() as $name => $sums ) {
			$add( $source_of( '' !== $name ? (string) $name : null ), $sums[0], $sums[2] );
			$count += $sums[0];
			$rows  += $sums[1];
			$bytes += $sums[2];
		}

		usort(
			$tables,
			static function ( array $a, array $b ): int {
				return 0 !== ( $b['total'] <=> $a['total'] ) ? $b['total'] <=> $a['total'] : strcmp( $a['name'], $b['name'] );
			}
		);

		return array(
			'summary' => array(
				'bytes'  => $bytes,
				'tables' => $count,
				'rows'   => $rows,
				'engine' => self::largest_key( null !== $result ? $result['engines'] : array(), '' ),
			),
			'sources' => self::rank_sources( $sources, $labels ),
			'tables'  => $tables,
		);
	}

	/**
	 * The named sources by size, the largest {@see self::NAMED_SOURCES} kept and the rest
	 * summed into "Other plugins", which always comes last.
	 *
	 * @param array<string,array{bytes:int,tables:int}> $sources
	 * @param array<string,string>                      $labels
	 * @return array<int,array{key:string,label:string,bytes:int,tables:int}>
	 */
	private static function rank_sources( array $sources, array $labels ): array {
		$other = $sources[ self::SOURCE_OTHER ] ?? array(
			'bytes'  => 0,
			'tables' => 0,
		);
		unset( $sources[ self::SOURCE_OTHER ] );

		$named = array();
		foreach ( $sources as $key => $source ) {
			$named[] = array(
				'key'    => (string) $key,
				'label'  => (string) $labels[ $key ],
				'bytes'  => $source['bytes'],
				'tables' => $source['tables'],
			);
		}
		usort(
			$named,
			static function ( array $a, array $b ): int {
				return 0 !== ( $b['bytes'] <=> $a['bytes'] ) ? $b['bytes'] <=> $a['bytes'] : strcmp( $a['label'], $b['label'] );
			}
		);

		foreach ( array_slice( $named, self::NAMED_SOURCES ) as $folded ) {
			$other['bytes']  += $folded['bytes'];
			$other['tables'] += $folded['tables'];
		}

		$ranked   = array_slice( $named, 0, self::NAMED_SOURCES );
		$ranked[] = array(
			'key'    => self::SOURCE_OTHER,
			'label'  => __( 'Other plugins', 'durabl' ),
			'bytes'  => $other['bytes'],
			'tables' => $other['tables'],
		);

		return $ranked;
	}

	/**
	 * The key with the largest value, the first in byte order on a tie, `$none` for an
	 * empty map. A plain loop rather than `arsort()`, which keeps no order between equal
	 * values before PHP 8.0.
	 *
	 * @param array<string,int> $values
	 */
	private static function largest_key( array $values, string $none ): string {
		$best  = $none;
		$value = null;
		foreach ( $values as $key => $candidate ) {
			$key = (string) $key;
			if ( null === $value || $candidate > $value || ( $candidate === $value && strcmp( $key, $best ) < 0 ) ) {
				$best  = $key;
				$value = $candidate;
			}
		}

		return $best;
	}

	/**
	 * Whether a table holds logs or caches rather than site data: Durabl's by its own
	 * list, everybody else's by name; WordPress core has none.
	 */
	private static function is_log_table( ?string $local, string $source ): bool {
		if ( null === $local || self::SOURCE_CORE === $source ) {
			return false;
		}
		if ( self::SOURCE_DURABL === $source ) {
			return in_array( substr( $local, strlen( DURABL_PREFIX ) ), Tables::logs_and_caches(), true );
		}

		return 1 === preg_match( self::LOG_TABLE_PATTERN, $local );
	}

	/**
	 * The table's name after the base prefix and a blog's number (`wp_2_posts` →
	 * `posts`), lowercased; null for a name outside the prefix.
	 *
	 * A leading number is a blog's only when that blog has its options table
	 * ({@see self::blog_numbers()}) — on a single site too, where a numbered table is
	 * what a former network left behind. Any other leading digits are part of the name
	 * (`wp_404_redirects`, `wp_2fa_codes`).
	 *
	 * @param array<int,true> $blogs
	 */
	private static function local_name( string $table, array $blogs ): ?string {
		global $wpdb;

		$prefix = (string) $wpdb->base_prefix;
		if ( '' === $prefix || 0 !== strpos( $table, $prefix ) ) {
			return null;
		}

		$name = strtolower( (string) substr( $table, strlen( $prefix ) ) );
		if ( 1 === preg_match( '/^([1-9]\d*)_(.+)$/', $name, $match ) && isset( $blogs[ (int) $match[1] ] ) ) {
			$name = $match[2];
		}

		return '' === $name ? null : $name;
	}

	/**
	 * The blog numbers the table names carry: every `<prefix><n>_options`, the table
	 * WordPress creates for each blog.
	 *
	 * @param array<int,array{0:string,1:int,2:int,3:int,4:string,5:string,6:string}> $rows
	 * @return array<int,true>
	 */
	private static function blog_numbers( array $rows ): array {
		global $wpdb;

		$pattern = '/^' . preg_quote( (string) $wpdb->base_prefix, '/' ) . '([1-9]\d*)_options$/i';
		$blogs   = array();
		foreach ( $rows as $row ) {
			if ( 1 === preg_match( $pattern, $row[0], $match ) ) {
				$blogs[ (int) $match[1] ] = true;
			}
		}

		return $blogs;
	}

	/** `durabl` or `core` for a name the plugin can attribute without reading code. */
	private static function builtin_source( string $name ): ?string {
		if ( 0 === strpos( $name, DURABL_PREFIX ) ) {
			return self::SOURCE_DURABL;
		}

		return isset( self::core_names()[ $name ] ) ? self::SOURCE_CORE : null;
	}

	/**
	 * Every table name WordPress core declares, current and retired, global and per blog.
	 *
	 * @return array<string,true>
	 */
	private static function core_names(): array {
		global $wpdb;

		$names = array();
		foreach ( array( 'tables', 'old_tables', 'global_tables', 'ms_global_tables', 'old_ms_global_tables' ) as $list ) {
			if ( isset( $wpdb->$list ) && is_array( $wpdb->$list ) ) {
				foreach ( $wpdb->$list as $name ) {
					$names[ strtolower( (string) $name ) ] = true;
				}
			}
		}

		return $names;
	}

	/**
	 * Driver rows to the compact stored shape, largest first.
	 *
	 * @param array<int,mixed> $tables
	 * @return array<int,array{0:string,1:int,2:int,3:int,4:string,5:string,6:string}>
	 */
	private static function normalize_tables( array $tables ): array {
		$rows = array();
		foreach ( $tables as $table ) {
			if ( ! is_array( $table ) || ! isset( $table['name'] ) ) {
				continue;
			}
			$rows[] = array(
				(string) $table['name'],
				max( 0, (int) ( $table['rows'] ?? 0 ) ),
				max( 0, (int) ( $table['data'] ?? 0 ) ),
				max( 0, (int) ( $table['index'] ?? 0 ) ),
				(string) ( $table['engine'] ?? '' ),
				(string) ( $table['collation'] ?? '' ),
				(string) ( $table['updated'] ?? '' ),
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$by_size = ( $b[2] + $b[3] ) <=> ( $a[2] + $a[3] );

				return 0 !== $by_size ? $by_size : strcmp( $a[0], $b[0] );
			}
		);

		return $rows;
	}

	/**
	 * The patterns that find the unknown names written as table names, longest first so a
	 * name is never matched as part of a longer one, case-insensitively.
	 *
	 * @param string[] $names
	 * @return string[]
	 */
	private static function patterns( array $names ): array {
		usort(
			$names,
			static function ( string $a, string $b ): int {
				return 0 !== ( strlen( $b ) <=> strlen( $a ) ) ? strlen( $b ) <=> strlen( $a ) : strcmp( $a, $b );
			}
		);

		$patterns = array();
		foreach ( array_chunk( $names, self::NAMES_PER_PATTERN ) as $chunk ) {
			$patterns[] = '/' . self::NAME_CONTEXT . '(?:' . implode( '|', array_map( array( self::class, 'quote' ), $chunk ) ) . ')(?![A-Za-z0-9_])/i';
		}

		return $patterns;
	}

	/**
	 * Who owns a name: the component that writes it out whole most often; failing that,
	 * the one that builds it from its longest leading fragment most often
	 * (`'statistics_' . $table`); "other" when no code does either.
	 *
	 * @param array<string,array<string,int>> $matches Name or fragment => component => count.
	 */
	private static function owner_of_name( string $name, array $matches ): string {
		if ( ! empty( $matches[ $name ] ) ) {
			return self::likeliest_owner( $matches[ $name ] );
		}

		foreach ( self::fragments( $name ) as $fragment ) {
			if ( ! empty( $matches[ $fragment ] ) ) {
				return self::likeliest_owner( $matches[ $fragment ] );
			}
		}

		return self::SOURCE_OTHER;
	}

	/**
	 * A name's leading fragments, longest first: every prefix ending at an underscore,
	 * with at least {@see self::MIN_FRAGMENT_LENGTH} characters before it
	 * (`statistics_visitor_relationships` → `statistics_visitor_`, `statistics_`). A code
	 * base that assembles its table names writes one of them as a literal; a shorter one
	 * (`wc_`, `my_`) says too little to attribute anything by.
	 *
	 * @return string[]
	 */
	private static function fragments( string $name ): array {
		$fragments = array();
		$offset    = self::MIN_FRAGMENT_LENGTH;
		$last      = strlen( $name ) - 1;
		while ( $offset < $last ) {
			$at = strpos( $name, '_', $offset );
			if ( false === $at || $at >= $last ) {
				break;
			}
			$fragments[] = substr( $name, 0, $at + 1 );
			$offset      = $at + 1;
		}

		return array_reverse( $fragments );
	}

	/**
	 * The patterns that find the fragments where code builds a name from them: the
	 * fragment where a table name starts, directly followed by the end of a string literal, an
	 * interpolated `{…}` or a `$variable` (`'statistics_' . $name`, `"{$p}statistics_{$name}"`).
	 *
	 * @param string[] $names
	 * @return string[]
	 */
	private static function fragment_patterns( array $names ): array {
		$fragments = array();
		foreach ( $names as $name ) {
			foreach ( self::fragments( $name ) as $fragment ) {
				$fragments[ $fragment ] = $fragment;
			}
		}

		$patterns = array();
		foreach ( array_chunk( array_values( $fragments ), self::NAMES_PER_PATTERN ) as $chunk ) {
			$patterns[] = '/' . self::NAME_CONTEXT . '(?:' . implode( '|', array_map( array( self::class, 'quote' ), $chunk ) ) . ')(?=[\'"{$])/i';
		}

		return $patterns;
	}

	/** A name or fragment as a literal inside one of the patterns. */
	private static function quote( string $text ): string {
		return preg_quote( $text, '/' );
	}

	/**
	 * The component naming a table most often; the first in alphabetical order on a tie,
	 * and "other" when none names it.
	 *
	 * @param array<string,int> $counts
	 */
	private static function likeliest_owner( array $counts ): string {
		return self::largest_key( $counts, self::SOURCE_OTHER );
	}

	/**
	 * The component a file belongs to: the first directory (or the file itself) below the
	 * deepest root it lies under, as `plugin:<slug>`, `mu:<slug>` or `theme:<slug>`.
	 *
	 * @param array<int,array{0:string,1:string}> $roots `[path, kind]`, deepest first.
	 */
	private static function component_of( string $path, array $roots ): ?string {
		foreach ( $roots as $root ) {
			$base = rtrim( $root[0], '/' ) . '/';
			if ( 0 !== strpos( $path, $base ) ) {
				continue;
			}
			$rest  = (string) substr( $path, strlen( $base ) );
			$slash = strpos( $rest, '/' );
			if ( false !== $slash ) {
				return $root[1] . ':' . substr( $rest, 0, $slash );
			}

			// A single-file plugin; a theme is always a directory.
			return 'theme' === $root[1] ? null : $root[1] . ':' . self::file_slug( $rest );
		}

		return null;
	}

	/**
	 * The roots that lie under no other root, in the order given.
	 *
	 * @param string[] $roots Normalised real paths.
	 * @return string[]
	 */
	private static function outermost( array $roots ): array {
		$out = array();
		foreach ( $roots as $root ) {
			foreach ( $roots as $other ) {
				if ( $other !== $root && Str::starts_with( $root, rtrim( $other, '/' ) . '/' ) ) {
					continue 2;
				}
			}
			$out[] = $root;
		}

		return $out;
	}

	/** `hello.php` → `hello`. */
	private static function file_slug( string $file ): string {
		return '.php' === strtolower( (string) substr( $file, -4 ) ) ? (string) substr( $file, 0, -4 ) : $file;
	}

	/**
	 * Where the code lives on this install.
	 *
	 * @return array{roots:array<string,string[]>,exclude:string[]}
	 */
	private static function current_layout(): array {
		$themes = array( (string) get_theme_root() );
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $directory ) {
			$themes[] = (string) $directory;
		}

		return array(
			'roots'   => array(
				'plugin' => array( WP_PLUGIN_DIR ),
				'mu'     => array( WPMU_PLUGIN_DIR ),
				'theme'  => $themes,
			),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the directories a filesystem walk skips, not a WP_Query argument.
			'exclude' => array( DURABL_PLUGIN_DIR ),
		);
	}

	/**
	 * Resolve a layout to real paths: the existing roots, deepest first, the excluded
	 * directories, and the components installed under the roots.
	 *
	 * @param array<string,mixed> $layout {@see self::current_layout()}
	 * @return array{roots:array<int,array{0:string,1:string}>,exclude:string[],components:string[]}
	 */
	private static function resolve_layout( array $layout ): array {
		$roots = array();
		foreach ( (array) ( $layout['roots'] ?? array() ) as $kind => $paths ) {
			foreach ( (array) $paths as $path ) {
				$real = self::real_dir( (string) $path );
				if ( null !== $real && is_readable( $real ) ) {
					$roots[ $real ] = array( $real, (string) $kind );
				}
			}
		}
		$roots = array_values( $roots );
		usort(
			$roots,
			static function ( array $a, array $b ): int {
				return 0 !== ( strlen( $b[0] ) <=> strlen( $a[0] ) ) ? strlen( $b[0] ) <=> strlen( $a[0] ) : strcmp( $a[0], $b[0] );
			}
		);

		$exclude = array();
		foreach ( (array) ( $layout['exclude'] ?? array() ) as $path ) {
			$real = self::real_dir( (string) $path );
			if ( null !== $real ) {
				$exclude[] = $real;
			}
		}

		$components = array();
		foreach ( $roots as $root ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- listing a local code directory.
			$entries = @scandir( $root[0] );
			foreach ( false !== $entries ? $entries : array() as $entry ) {
				if ( '.' === $entry[0] ) {
					continue;
				}
				$path = $root[0] . '/' . $entry;
				if ( is_dir( $path ) ) {
					$components[] = $root[1] . ':' . $entry;
				} elseif ( 'theme' !== $root[1] && '.php' === strtolower( (string) substr( $entry, -4 ) ) ) {
					$components[] = $root[1] . ':' . self::file_slug( $entry );
				}
			}
		}
		$components = array_values( array_unique( $components ) );
		sort( $components, SORT_STRING );

		return array(
			'roots'      => $roots,
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- the directories a filesystem walk skips, not a WP_Query argument.
			'exclude'    => $exclude,
			'components' => $components,
		);
	}

	/**
	 * A digest of the installed components: when it changes, a name no code named last
	 * time is searched for again, since a newly installed plugin may be its owner.
	 *
	 * @param string[] $components
	 */
	private static function fingerprint( array $components ): string {
		return md5( implode( "\n", $components ) );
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
	 * The display name of every installed component, from its own header: the plugins
	 * and must-use plugins WordPress lists, every registered theme, and a must-use
	 * directory (which has no header WordPress reads) by its name.
	 *
	 * @return array<string,string>
	 */
	private static function installed_labels(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$labels = array();
		foreach ( get_plugins() as $file => $data ) {
			// A plugin file is a path; only PHP's array keys could make it an integer.
			$file  = (string) $file;
			$slash = strpos( $file, '/' );
			$slug  = false !== $slash ? (string) substr( $file, 0, $slash ) : self::file_slug( $file );
			$key   = 'plugin:' . $slug;
			if ( ! isset( $labels[ $key ] ) ) {
				$labels[ $key ] = '' !== (string) ( $data['Name'] ?? '' ) ? (string) $data['Name'] : $slug;
			}
		}

		foreach ( get_mu_plugins() as $file => $data ) {
			$slug                    = self::file_slug( (string) $file );
			$labels[ 'mu:' . $slug ] = '' !== (string) ( $data['Name'] ?? '' ) ? (string) $data['Name'] : $slug;
		}
		$mu = self::real_dir( WPMU_PLUGIN_DIR );
		if ( null !== $mu ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_scandir -- listing a local code directory.
			foreach ( (array) @scandir( $mu ) as $entry ) {
				if ( is_string( $entry ) && '' !== $entry && '.' !== $entry[0] && is_dir( $mu . '/' . $entry ) && ! isset( $labels[ 'mu:' . $entry ] ) ) {
					$labels[ 'mu:' . $entry ] = $entry;
				}
			}
		}

		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$name                                      = (string) $theme->get( 'Name' );
			$labels[ 'theme:' . (string) $stylesheet ] = '' !== $name ? $name : (string) $stylesheet;
		}

		return $labels;
	}
}
