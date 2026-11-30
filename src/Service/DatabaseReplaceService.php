<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Api\ApiError;
use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Repository\Query\BlogScope;
use Durabl\Plugin\Repository\Query\DatabaseTableSizes;
use Durabl\Plugin\Repository\Query\TextColumns;
use Durabl\Plugin\Tools\Database\BackupStore;
use Durabl\Plugin\Tools\Database\PreservedOptions;
use Durabl\Plugin\Tools\Database\ReplaceLogView;
use Durabl\Plugin\Tools\Database\ReplacePattern;
use Durabl\Plugin\Tools\Database\ReplaceRunner;
use Durabl\Plugin\Tools\Database\ReplaceStore;
use Durabl\Plugin\Tools\Database\RestoreRunner;
use Durabl\Plugin\Tools\Database\TableSource;

defined( 'ABSPATH' ) || exit;

/**
 * Find and replace on Tools → Database (TM-3009): the columns it may search, the preview,
 * the replacement, the Change history with its Undo, Restore backup and log, and the
 * preview's CSV — everything the screen asks of it. The work runs in the background
 * through {@see DatabaseOperationsService}, one database operation at a time, on
 * {@see ReplaceRunner}; the files are {@see ReplaceStore}'s.
 *
 * **What is never touched**, whatever the form says: `users.user_pass`; Durabl's own
 * rows — every `durabl_*` option (every options table and `sitemeta`) and user meta key,
 * which hold its settings and secrets (the panel identity, the loopback, two-factor,
 * passkey-token and reCAPTCHA secrets, the backup folder and schedule); a table's key
 * columns, which address the rows being walked; and the tables of a restore in progress.
 * Other plugins' secrets and WordPress' own session tokens and application passwords are
 * ordinary rows here: a search broad enough reaches them. The site addresses are written
 * last, in a pass of their own — the `siteurl` and `home` options and, on a network, the
 * `domain` and `path` columns of `blogs` and `site`, by which WordPress resolves the host
 * of every request — so a moved address cannot break the requests the replacement's own
 * steps travel on.
 *
 * **What is replaced is what was previewed.** The preview is kept with the form it ran
 * on; a replacement names that preview, takes its tables, columns and options, and walks
 * only the tables it found something in — the tables the safety backup copies first.
 * Each row is decided again as it is written, so the count can differ from the preview's
 * when the data moved in between; the history records what was actually changed.
 */
class DatabaseReplaceService {

	/** The range Rows per batch accepts. */
	public const BATCH_MIN = 100;
	public const BATCH_MAX = 100000;

	/** Options written in the last pass. */
	private const URL_OPTIONS = array( 'siteurl', 'home' );

	/** Network address columns written in the last pass, by table name without the prefix. */
	private const URL_COLUMNS = array(
		'blogs' => array( 'domain', 'path' ),
		'site'  => array( 'domain', 'path' ),
	);

	/** @var DatabaseOperationsService */
	private $operations;

	/** @var ReplaceStore */
	private $replaces;

	/** @var BackupStore */
	private $store;

	/** @var DatabaseBackupService */
	private $backups;

	/**
	 * Test seam: replaces {@see DatabaseTableSizes::read()}.
	 *
	 * @var (callable(): (array<int,array{name:string,engine:string,rows:int,data:int,index:int}>|null))|null
	 */
	private $tables_source;

	/**
	 * Test seam: replaces {@see TextColumns::read()}.
	 *
	 * @var (callable(): (array<int,array{table:string,name:string,type:string,charset:string,max:int}>|null))|null
	 */
	private $columns_source;

	/**
	 * Test seam: replaces {@see TableSource::layout()}.
	 *
	 * @var (callable(string): (array{columns:string[],kinds:string[],select:string[],key:string[],key_kinds:string[]}|null))|null
	 */
	private $layout_source;

	public function __construct( DatabaseOperationsService $operations, ReplaceStore $replaces, BackupStore $store, DatabaseBackupService $backups ) {
		$this->operations = $operations;
		$this->replaces   = $replaces;
		$this->store      = $store;
		$this->backups    = $backups;
	}

	/**
	 * Test seams: the tables, the text columns and a table's key, as the queries answer.
	 *
	 * @param callable(): (array<int,array{name:string,engine:string,rows:int,data:int,index:int}>|null) $tables
	 * @param callable(): (array<int,array{table:string,name:string,type:string,charset:string,max:int}>|null) $columns
	 * @param callable(string): (array{columns:string[],kinds:string[],select:string[],key:string[],key_kinds:string[]}|null) $layout
	 */
	public function use_sources( callable $tables, callable $columns, callable $layout ): void {
		$this->tables_source  = $tables;
		$this->columns_source = $columns;
		$this->layout_source  = $layout;
	}

	/**
	 * The text columns of the tables, as `{table, column}`.
	 *
	 * @param string|string[] $tables `all` or table names.
	 * @return array{columns:array<int,array{table:string,column:string}>}|\WP_Error
	 */
	public function columns( $tables ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		$chosen = $this->chosen_tables( $tables );
		if ( $chosen instanceof \WP_Error ) {
			return $chosen;
		}
		$columns = $this->text_columns( array_column( $chosen, 'name' ) );
		if ( null === $columns ) {
			return self::tables_unreadable();
		}

		$list = array();
		foreach ( $columns as $table => $names ) {
			foreach ( $names as $column ) {
				$list[] = array(
					'table'  => (string) $table,
					'column' => (string) $column['name'],
				);
			}
		}

		return array( 'columns' => $list );
	}

	/**
	 * The database operation in progress, the last one finished, and the last preview.
	 *
	 * @return array{operation:array<string,mixed>|null,last_operation:array<string,mixed>|null,preview:array<string,mixed>|null}
	 */
	public function job(): array {
		$view = $this->operations->view();
		// The operation is the backups' too; the preview's cells are another network's data.
		$summary = BlogScope::multi_network() ? null : $this->replaces->preview();

		return array(
			'operation'      => $view['operation'],
			'last_operation' => $view['last_operation'],
			'preview'        => null !== $summary ? self::present_preview( $summary ) : null,
		);
	}

	/**
	 * Start the preview.
	 *
	 * @param array<string,mixed> $input The form: find, replace, matchCase, wholeWords, regex, serialized, tables, columns, rowsPerBatch.
	 * @return true|\WP_Error 400 for an empty Find, a broken regex or nothing to search; 409 while another operation runs.
	 */
	public function preview( array $input ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $this->operations->busy() ) {
			return DatabaseOperationsService::busy_error();
		}

		$params = array(
			'find'        => (string) $input['find'],
			'replace'     => (string) $input['replace'],
			'match_case'  => (bool) $input['matchCase'],
			'whole_words' => (bool) $input['wholeWords'],
			'regex'       => (bool) $input['regex'],
			'serialized'  => (bool) $input['serialized'],
		);
		try {
			ReplacePattern::compile( $params );
		} catch ( \InvalidArgumentException $e ) {
			return ApiError::validation( 'durabl_replace_find_invalid', $e->getMessage() );
		}

		$batch = (int) $input['rowsPerBatch'];
		if ( $batch < self::BATCH_MIN || $batch > self::BATCH_MAX ) {
			return ApiError::validation(
				'durabl_replace_batch',
				/* translators: 1: smallest, 2: largest number of rows per batch. */
				sprintf( __( 'Rows per batch must be between %1$s and %2$s', 'durabl' ), number_format_i18n( self::BATCH_MIN ), number_format_i18n( self::BATCH_MAX ) )
			);
		}

		$chosen = $this->chosen_tables( $input['tables'] );
		if ( $chosen instanceof \WP_Error ) {
			return $chosen;
		}
		$plan = $this->plan( $chosen, $input['columns'] );
		if ( $plan instanceof \WP_Error ) {
			return $plan;
		}

		$echo = array(
			'find'         => $params['find'],
			'replace'      => $params['replace'],
			'matchCase'    => $params['match_case'],
			'wholeWords'   => $params['whole_words'],
			'regex'        => $params['regex'],
			'serialized'   => $params['serialized'],
			'tables'       => $input['tables'],
			'columns'      => $input['columns'],
			'rowsPerBatch' => $batch,
		);

		return $this->operations->start_replace(
			DatabaseOperationsService::TYPE_PREVIEW,
			ReplaceRunner::start_preview( $params, $echo, $plan['plan'], $plan['keyless'], $batch ),
			null
		);
	}

	/**
	 * One page of the last preview's matches.
	 *
	 * @return array{page:int,per_page:int,total:int,matches:array<int,array<string,mixed>>}|\WP_Error
	 */
	public function matches( int $page ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		$summary = $this->replaces->preview();
		if ( null === $summary ) {
			return self::no_preview();
		}

		return array(
			'page'     => max( 1, $page ),
			'per_page' => ReplaceStore::PAGE_SIZE,
			'total'    => (int) $summary['total'],
			'matches'  => $this->replaces->page( (string) $summary['id'], $page, (int) $summary['total'] ),
		);
	}

	/**
	 * Replace what the preview found: the safety backup first when asked for, then the
	 * replacement — both in the background.
	 *
	 * @return true|\WP_Error 409 when the preview is not the last one, or while another
	 *                        operation runs.
	 */
	public function apply( string $preview_id, bool $backup ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $this->operations->busy() ) {
			return DatabaseOperationsService::busy_error();
		}

		$summary = $this->replaces->preview();
		if ( null === $summary || $summary['id'] !== $preview_id ) {
			return ApiError::precondition( 'durabl_replace_preview_stale', __( 'The form changed after the preview. Run the preview again.', 'durabl' ) );
		}
		$plan = (array) $summary['plan'];
		if ( 0 === (int) $summary['total'] || array() === $plan ) {
			return ApiError::precondition( 'durabl_replace_nothing', __( 'The preview found nothing to replace', 'durabl' ) );
		}

		$names  = array_values( array_unique( array_column( $plan, 'table' ) ) );
		$safety = array();
		if ( $backup ) {
			$live = $this->table_sizes();
			if ( null === $live ) {
				return self::tables_unreadable();
			}
			$safety = array_values(
				array_filter(
					$live,
					static function ( array $table ) use ( $names ): bool {
						return in_array( $table['name'], $names, true );
					}
				)
			);
		}

		$entry = $this->new_entry( $summary, $plan );
		if ( ! $this->replaces->save( $entry ) ) {
			return ApiError::internal( 'durabl_backup_dir', __( 'The backup folder could not be created. Check that wp-content is writable.', 'durabl' ) );
		}

		// Logged before the replacement starts: its first step may finish before this request does.
		$params = (array) $summary['params'];
		$this->replaces->append_log(
			$entry['id'],
			'started',
			array(
				'by'          => $entry['by_name'],
				'find'        => $entry['find'],
				'replace'     => $entry['replace'],
				'match_case'  => $entry['match_case'],
				'whole_words' => $entry['whole_words'],
				'regex'       => $entry['regex'],
				'serialized'  => $entry['serialized'],
				'tables'      => $params['tables'] ?? 'all',
				'columns'     => $params['columns'] ?? 'all',
				'batch'       => (int) $summary['batch'],
				'backup'      => $backup ? 'pending' : null,
			)
		);

		$started = $this->operations->start_replace(
			DatabaseOperationsService::TYPE_APPLY,
			ReplaceRunner::start_apply( $entry['id'], (array) $summary['internal'], $plan, (array) $summary['keyless'], (int) $summary['batch'] ),
			$entry['id'],
			$safety
		);
		if ( $started instanceof \WP_Error ) {
			$this->replaces->delete( $entry['id'] );

			return $started;
		}
		// Spent: a second Replace of the same preview — after a failure half-way — would
		// replace again what the first one already changed.
		$this->replaces->drop_preview();

		return true;
	}

	/**
	 * The Change history, newest first.
	 *
	 * @return array{entries:array<int,array<string,mixed>>}
	 */
	public function history(): array {
		$entries = array();
		if ( BlogScope::multi_network() ) {
			return array( 'entries' => $entries );
		}
		foreach ( $this->replaces->all() as $entry ) {
			if ( ReplaceStore::STATUS_RUNNING === $entry['status'] ) {
				continue;
			}
			$entries[] = $this->present_entry( $entry );
		}

		return array( 'entries' => $entries );
	}

	/**
	 * Undo a replacement, from its journal.
	 *
	 * @return true|\WP_Error 404 for an entry that is gone, 409 once it is undone or while
	 *                        another operation runs.
	 */
	public function undo( string $id ) {
		$entry = $this->replaces->find( $id );
		if ( null === $entry || ReplaceStore::STATUS_RUNNING === $entry['status'] ) {
			return self::not_found();
		}
		if ( ! in_array( $entry['status'], array( ReplaceStore::STATUS_APPLIED, ReplaceStore::STATUS_FAILED ), true ) ) {
			return ApiError::precondition( 'durabl_replace_undone', __( 'This replacement has already been undone or rolled back', 'durabl' ) );
		}
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( $this->operations->busy() ) {
			return DatabaseOperationsService::busy_error();
		}

		$journal = $this->replaces->journal_path( $id );
		clearstatcache( true, $journal );

		return $this->operations->start_replace(
			DatabaseOperationsService::TYPE_UNDO,
			ReplaceRunner::start_undo( $entry, is_file( $journal ) ? (int) filesize( $journal ) : 0 ),
			$id
		);
	}

	/**
	 * Restore the safety backup taken before a replacement.
	 *
	 * @return true|\WP_Error 404 for an entry or a backup that is gone.
	 */
	public function restore( string $id ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		$entry = $this->replaces->find( $id );
		if ( null === $entry || ReplaceStore::STATUS_RUNNING === $entry['status'] ) {
			return self::not_found();
		}
		$backup = is_string( $entry['backup_id'] ?? null ) ? $entry['backup_id'] : '';
		if ( '' === $backup || null === $this->store->find( $backup ) ) {
			return ApiError::not_found( 'durabl_replace_backup_missing', __( 'The backup taken before this replacement no longer exists', 'durabl' ) );
		}

		$started = $this->backups->restore( $backup, $id );
		if ( true === $started ) {
			$user = wp_get_current_user();
			$this->replaces->append_log(
				$id,
				'restore_started',
				array(
					'by'     => $user->exists() ? (string) $user->user_login : '',
					'backup' => $backup,
				)
			);
		}

		return $started;
	}

	/**
	 * A replacement's log.
	 *
	 * @return array{events:array<int,array{at:string,event:string,details:string[]}>}|\WP_Error
	 */
	public function log( string $id ) {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		if ( null === $this->replaces->find( $id ) ) {
			return self::not_found();
		}

		return array( 'events' => array_map( array( ReplaceLogView::class, 'present' ), $this->replaces->log( $id ) ) );
	}

	/**
	 * What the CSV download serves: the preview to stream and the name to save it under.
	 *
	 * @return array{preview:string,filename:string}|\WP_Error
	 */
	public function csv() {
		$refused = self::multi_network_refusal();
		if ( null !== $refused ) {
			return $refused;
		}
		$summary = $this->replaces->preview();
		if ( null === $summary ) {
			return self::no_preview();
		}

		$stamp = ( new \DateTimeImmutable( (string) $summary['created_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( DatabaseBackupService::zone() )->format( 'Y-m-d-Hi' );

		return array(
			'preview'  => (string) $summary['id'],
			'filename' => 'durabl-replace-preview-' . $stamp . '.csv',
		);
	}

	/**
	 * The tables a form names, with their sizes: `all` is every table but Durabl's own (the
	 * field's hint says so). Those hold no site content a move has to carry, and some key a
	 * row on a hash of the text it labels (`traffic_dimensions.label_hash`), so rewriting
	 * the text alone would leave the row filed under a label it no longer shows.
	 *
	 * @param string|string[] $tables
	 * @return array<int,array{name:string,rows:int,data:int,index:int}>|\WP_Error
	 */
	private function chosen_tables( $tables ) {
		$live = $this->table_sizes();
		if ( null === $live ) {
			return self::tables_unreadable();
		}

		$own = array();
		foreach ( Tables::all() as $suffix ) {
			$own[] = Tables::name( $suffix );
		}
		$wanted = 'all' === $tables ? null : array_flip( array_map( 'strval', (array) $tables ) );

		$chosen = array_values(
			array_filter(
				$live,
				static function ( array $table ) use ( $wanted, $own ): bool {
					if ( RestoreRunner::is_work_table( $table['name'] ) ) {
						return false;
					}

					return null === $wanted ? ! in_array( $table['name'], $own, true ) : isset( $wanted[ $table['name'] ] );
				}
			)
		);
		if ( array() === $chosen ) {
			return ApiError::validation( 'durabl_replace_no_tables', __( 'Choose at least one table to search', 'durabl' ) );
		}

		return $chosen;
	}

	/**
	 * The tables to walk, each with its key, its chosen text columns and the rows it must
	 * leave alone — and the chosen tables that have no key to walk by.
	 *
	 * @param array<int,array{name:string,rows:int,data:int,index:int}> $tables
	 * @param string|string[]                                         $columns `all` or `table.column` names.
	 * @return array{plan:array<int,array<string,mixed>>,keyless:string[]}|\WP_Error
	 */
	private function plan( array $tables, $columns ) {
		global $wpdb;

		$text = $this->text_columns( array_column( $tables, 'name' ) );
		if ( null === $text ) {
			return self::tables_unreadable();
		}
		$wanted = 'all' === $columns ? null : array_flip( array_map( 'strval', (array) $columns ) );
		$prefix = (string) $wpdb->base_prefix;

		$plan    = array();
		$late    = array();
		$keyless = array();
		foreach ( $tables as $table ) {
			$name   = $table['name'];
			$chosen = array_values(
				array_filter(
					$text[ $name ] ?? array(),
					static function ( array $column ) use ( $wanted, $name ): bool {
						return null === $wanted || isset( $wanted[ $name . '.' . $column['name'] ] );
					}
				)
			);
			if ( array() === $chosen ) {
				continue;
			}

			$layout = null !== $this->layout_source ? call_user_func( $this->layout_source, $name ) : TableSource::layout( $name );
			if ( ! is_array( $layout ) ) {
				return self::tables_unreadable();
			}
			if ( array() === $layout['key'] ) {
				$keyless[] = $name;
				continue;
			}
			// A key column addresses the rows being walked; rewriting it would move them.
			$chosen = array_values(
				array_filter(
					$chosen,
					static function ( array $column ) use ( $layout ): bool {
						return ! in_array( $column['name'], $layout['key'], true );
					}
				)
			);
			if ( array() === $chosen ) {
				continue;
			}

			$entry = array(
				'table'     => $name,
				'key'       => $layout['key'],
				'key_kinds' => $layout['key_kinds'],
				'columns'   => $chosen,
				'filter'    => null,
				'rows'      => (int) $table['rows'],
			);

			$unprefixed = 0 === strpos( $name, $prefix ) ? substr( $name, strlen( $prefix ) ) : '';
			if ( isset( self::URL_COLUMNS[ $unprefixed ] ) ) {
				$address          = self::URL_COLUMNS[ $unprefixed ];
				$is_url           = static function ( array $column ) use ( $address ): bool {
					return in_array( $column['name'], $address, true );
				};
				$deferred         = array_values( array_filter( $chosen, $is_url ) );
				$entry['columns'] = array_values(
					array_filter(
						$chosen,
						static function ( array $column ) use ( $is_url ): bool {
							return ! $is_url( $column );
						}
					)
				);
				if ( array() !== $deferred ) {
					$late[] = array_merge( $entry, array( 'columns' => $deferred ) );
				}
				if ( array() === $entry['columns'] ) {
					continue;
				}
			}

			$has = static function ( string $column ) use ( $text, $name ): bool {
				return in_array( $column, array_column( $text[ $name ] ?? array(), 'name' ), true );
			};
			if ( 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '(?:\d+_)?options$/', $name ) && $has( 'option_name' ) ) {
				$entry['filter'] = array(
					'column' => 'option_name',
					'op'     => 'not_in',
					'values' => array_merge( PreservedOptions::network_keys(), self::URL_OPTIONS ),
					'own'    => true,
				);
				$late[]          = array_merge(
					$entry,
					array(
						'filter' => array(
							'column' => 'option_name',
							'op'     => 'in',
							'values' => self::URL_OPTIONS,
						),
						'rows'   => count( self::URL_OPTIONS ),
					)
				);
			} elseif ( $prefix . 'sitemeta' === $name && $has( 'meta_key' ) ) {
				$entry['filter'] = array(
					'column' => 'meta_key',
					'op'     => 'not_in',
					'values' => PreservedOptions::network_keys(),
					'own'    => true,
				);
			} elseif ( $prefix . 'usermeta' === $name && $has( 'meta_key' ) ) {
				$entry['filter'] = array(
					'column' => 'meta_key',
					'op'     => 'not_in',
					'values' => array(),
					'own'    => true,
				);
			}

			$plan[] = $entry;
		}

		if ( array() === $plan && array() === $late && array() === $keyless ) {
			return ApiError::validation( 'durabl_replace_no_columns', __( 'Choose at least one text column to search', 'durabl' ) );
		}

		return array(
			'plan'    => array_merge( $plan, $late ),
			'keyless' => $keyless,
		);
	}

	/**
	 * The text columns of some tables, by table, without `users.user_pass`.
	 *
	 * @param string[] $tables
	 * @return array<string,array<int,array{table:string,name:string,type:string,charset:string,max:int}>>|null
	 */
	private function text_columns( array $tables ): ?array {
		global $wpdb;

		$columns = null !== $this->columns_source ? call_user_func( $this->columns_source ) : TextColumns::read();
		if ( ! is_array( $columns ) ) {
			return null;
		}

		$wanted = array_flip( $tables );
		$users  = $wpdb->base_prefix . 'users';
		$by     = array();
		foreach ( $columns as $column ) {
			$table = (string) $column['table'];
			if ( ! isset( $wanted[ $table ] ) || ( $users === $table && 'user_pass' === $column['name'] ) ) {
				continue;
			}
			$by[ $table ][] = $column;
		}

		return $by;
	}

	/**
	 * A fresh Change history entry for the replacement of a preview.
	 *
	 * @param array<string,mixed>            $summary
	 * @param array<int,array<string,mixed>> $plan
	 * @return array<string,mixed>
	 */
	private function new_entry( array $summary, array $plan ): array {
		$user     = wp_get_current_user();
		$internal = (array) $summary['internal'];
		$layouts  = array();
		foreach ( $plan as $entry ) {
			if ( isset( $layouts[ $entry['table'] ] ) ) {
				// A table walked in two passes: Undo needs every column either pass wrote.
				$known = array_column( $layouts[ $entry['table'] ]['columns'], 'name' );
				foreach ( $entry['columns'] as $column ) {
					if ( ! in_array( $column['name'], $known, true ) ) {
						$layouts[ $entry['table'] ]['columns'][] = $column;
					}
				}
				continue;
			}
			$layouts[ $entry['table'] ] = array(
				'key'       => $entry['key'],
				'key_kinds' => $entry['key_kinds'],
				'columns'   => $entry['columns'],
			);
		}

		return array(
			'id'          => BackupStore::new_id(),
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'created_by'  => $user->exists() ? (int) $user->ID : null,
			'by_name'     => $user->exists() ? (string) $user->user_login : '',
			'find'        => (string) $internal['find'],
			'replace'     => (string) $internal['replace'],
			'match_case'  => (bool) $internal['match_case'],
			'whole_words' => (bool) $internal['whole_words'],
			'regex'       => (bool) $internal['regex'],
			'serialized'  => (bool) $internal['serialized'],
			'previewed'   => (int) $summary['total'],
			'status'      => ReplaceStore::STATUS_RUNNING,
			'backup_id'   => null,
			'rows'        => 0,
			'cells'       => 0,
			'tables'      => 0,
			'layouts'     => $layouts,
		);
	}

	/**
	 * An entry as the Change history shows it.
	 *
	 * @param array<string,mixed> $entry
	 * @return array<string,mixed>
	 */
	private function present_entry( array $entry ): array {
		$backup = is_string( $entry['backup_id'] ?? null ) ? $entry['backup_id'] : null;

		return array(
			'id'               => (string) $entry['id'],
			'created_at'       => (string) $entry['created_at'],
			'find'             => (string) $entry['find'],
			'replace'          => (string) $entry['replace'],
			'regex'            => (bool) $entry['regex'],
			'rows'             => (int) $entry['rows'],
			'tables'           => (int) $entry['tables'],
			'status'           => (string) $entry['status'],
			'backup_id'        => $backup,
			'backup_available' => null !== $backup && null !== $this->store->find( $backup ),
		);
	}

	/**
	 * A preview as the screen shows it.
	 *
	 * @param array<string,mixed> $summary
	 * @return array<string,mixed>
	 */
	private static function present_preview( array $summary ): array {
		return array(
			'id'         => (string) $summary['id'],
			'params'     => $summary['params'],
			'created_at' => (string) $summary['created_at'],
			'total'      => (int) $summary['total'],
			'tables'     => (array) $summary['tables'],
			'matches'    => (array) $summary['matches'],
			'skipped'    => (int) ( $summary['skipped']['count'] ?? 0 ),
			'keyless'    => (array) $summary['keyless'],
		);
	}

	/**
	 * The tables under the prefix with their sizes.
	 *
	 * @return array<int,array{name:string,rows:int,data:int,index:int}>|null
	 */
	private function table_sizes(): ?array {
		$tables = null !== $this->tables_source ? call_user_func( $this->tables_source ) : DatabaseTableSizes::read();
		if ( ! is_array( $tables ) ) {
			return null;
		}

		return array_map(
			static function ( array $table ): array {
				return array(
					'name'  => (string) $table['name'],
					'rows'  => (int) $table['rows'],
					'data'  => (int) $table['data'],
					'index' => (int) $table['index'],
				);
			},
			$tables
		);
	}

	/**
	 * The refusal on an installation running several networks: one replacement rewrites
	 * every network's rows, and each network is a tenant of its own.
	 */
	private static function multi_network_refusal(): ?\WP_Error {
		if ( ! BlogScope::multi_network() ) {
			return null;
		}

		return ApiError::precondition( 'durabl_replace_multi_network', __( 'Find and replace is not available on an installation that runs several networks: it would change every network\'s data', 'durabl' ) );
	}

	private static function not_found(): \WP_Error {
		return ApiError::not_found( 'durabl_replace_not_found', __( 'This replacement no longer exists', 'durabl' ) );
	}

	private static function no_preview(): \WP_Error {
		return ApiError::not_found( 'durabl_replace_no_preview', __( 'There is no preview. Run the preview again.', 'durabl' ) );
	}

	private static function tables_unreadable(): \WP_Error {
		return ApiError::internal( 'durabl_replace_tables', __( 'The list of database tables could not be read', 'durabl' ) );
	}
}
