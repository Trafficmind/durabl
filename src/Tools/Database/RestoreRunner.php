<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Model\Tables;
use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

// Exception messages here are plain text for the JSON answer and the log, never HTML output.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * Restores a database backup, a bounded step at a time (TM-3009).
 *
 * **The live tables are untouched until the last statement.** The file is checked
 * (checksum, header, prefix, end mark), a compressed one is unpacked so later steps can
 * seek in it, and every table is loaded into a temporary table of its own; the row count
 * of each is compared with the manifest, and only then does one `RENAME TABLE` swap all
 * of them in at once. Any SQL error stops the restore with the site as it was — never
 * skipped and counted, which is how a restore ends half-applied without anyone knowing.
 * The statement text is not rewritten: only the table name right after `DROP TABLE IF
 * EXISTS`, `CREATE TABLE` or `INSERT INTO` changes, so a value that happens to contain a
 * table name stays as it was.
 *
 * **Tables in a foreign key are the exception.** A constraint name is unique in the
 * schema, so a temporary copy carrying the live table's constraints cannot be created,
 * and after a `RENAME` a constraint keeps pointing at the table it was created against.
 * Those tables — every one named on either side of a constraint, in the database now or
 * in the file — are loaded straight into their live names with foreign-key checks off,
 * in a second pass that runs only after every other table has loaded without an error.
 * The safety backup taken before the restore covers them like the rest. A table defined
 * with a named CHECK constraint goes the same way: MySQL 8.0.16+ keeps those names unique
 * in the schema as well.
 *
 * Restoring only the tables the backup holds: every other table stays as it is. What
 * belongs to the installation rather than to the backup is written back after the swap
 * ({@see PreservedOptions}).
 */
final class RestoreRunner {

	public const PHASE_VERIFY = 'verify';
	public const PHASE_UNPACK = 'unpack';
	public const PHASE_LOAD   = 'load';
	public const PHASE_CHECK  = 'check';
	public const PHASE_SWAP   = 'swap';

	/** Bytes unpacked per read. */
	private const UNPACK_CHUNK = 1048576;

	/** Session modes a restore turns off: the source may hold what they would refuse. */
	private const RELAXED_MODES = array( 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'NO_BACKSLASH_ESCAPES', 'ANSI_QUOTES', 'ANSI', 'ONLY_FULL_GROUP_BY', 'ERROR_FOR_DIVISION_BY_ZERO' );

	/** @var BackupStore */
	private $store;

	public function __construct( BackupStore $store ) {
		$this->store = $store;
	}

	/**
	 * Whether this database user may create, rename and drop tables — what the swap needs.
	 * Asked before anything else, so a server that refuses `RENAME` refuses the restore
	 * up front instead of after the safety backup.
	 *
	 * @return string|null Null when it may; the server's error otherwise.
	 */
	public static function probe(): ?string {
		global $wpdb;

		$name    = 'durabl_rs_probe_' . bin2hex( random_bytes( 4 ) );
		$renamed = $name . '_b';
		$error   = null;

		$suppress = $wpdb->suppress_errors( true );
		// With a primary key: MySQL 8 under `sql_require_primary_key` refuses a table without one.
		if ( false === $wpdb->query( 'CREATE TABLE `' . $name . '` (`id` int NOT NULL PRIMARY KEY)' ) ) {
			$error = (string) $wpdb->last_error;
		} elseif ( false === $wpdb->query( 'RENAME TABLE `' . $name . '` TO `' . $renamed . '`' ) ) {
			$error = (string) $wpdb->last_error;
			$wpdb->query( 'DROP TABLE IF EXISTS `' . $name . '`' );
		} elseif ( false === $wpdb->query( 'DROP TABLE `' . $renamed . '`' ) ) {
			$error = (string) $wpdb->last_error;
		}
		$wpdb->suppress_errors( $suppress );

		return null === $error ? null : ( '' !== $error ? $error : 'refused' );
	}

	/**
	 * A fresh restore's state.
	 *
	 * @param array<string,mixed> $manifest The backup's manifest.
	 * @return array<string,mixed>
	 */
	public static function start( array $manifest ): array {
		$tables   = array();
		$expected = array();
		foreach ( (array) $manifest['tables'] as $table ) {
			$tables[]                            = (string) $table['name'];
			$expected[ (string) $table['name'] ] = (int) $table['rows'];
		}

		return array(
			'backup'    => (string) $manifest['id'],
			'file'      => (string) $manifest['file'],
			'compress'  => (bool) $manifest['compressed'],
			'sha256'    => (string) ( $manifest['sha256'] ?? '' ),
			'raw'       => (int) ( $manifest['raw_bytes'] ?? 0 ),
			'run'       => bin2hex( random_bytes( 4 ) ),
			'tables'    => $tables,
			'expected'  => $expected,
			'skipped'   => array_values( (array) ( $manifest['skipped_data'] ?? array() ) ),
			'fk'        => array(),
			'kept'      => array(),
			'phase'     => self::PHASE_VERIFY,
			'sql'       => null,
			'members'   => self::members( $manifest ),
			'member'    => 0,
			'pos'       => 0,
			'table_pos' => 0,
			'checked'   => 0,
			'pass'      => 1,
			'preserved' => null,
			'session'   => array(),
			'warnings'  => array(),
			'restored'  => array(),
			'triggers'  => array(),
		);
	}

	/**
	 * How far the restore is, 0–1.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function progress( array $state ): float {
		$raw = max( 1, (int) $state['raw'] );
		switch ( $state['phase'] ) {
			case self::PHASE_VERIFY:
				return 0.0;
			case self::PHASE_UNPACK:
				return 0.15 * min( 1, (int) $state['pos'] / $raw );
			case self::PHASE_LOAD:
				$pass = 1 === (int) $state['pass'] ? 0 : 1;

				return 0.15 + 0.8 * min( 1, ( $pass + (int) $state['pos'] / $raw ) / 2 );
			default:
				return 0.95;
		}
	}

	/**
	 * After a step that died without saving: load the current table again from its first
	 * statement. The statements that step ran past the checkpoint are in the table already,
	 * and running them twice would fail on their keys; the table's own `DROP TABLE IF EXISTS`
	 * starts it over.
	 *
	 * @param array<string,mixed> $state
	 */
	public static function rewind( array &$state ): void {
		if ( self::PHASE_LOAD === $state['phase'] ) {
			$state['pos'] = (int) $state['table_pos'];
		}
	}

	/**
	 * Advance the restore until `$deadline`.
	 *
	 * @param array<string,mixed> $state
	 * @return bool Whether the restore is finished.
	 * @throws OperationFailure When it cannot go on: the live tables are as they were,
	 *                           except the foreign-key group once its pass began.
	 */
	public function advance( array &$state, float $deadline ): bool {
		while ( microtime( true ) < $deadline ) {
			switch ( $state['phase'] ) {
				case self::PHASE_VERIFY:
					$this->verify( $state );
					break;
				case self::PHASE_UNPACK:
					$this->unpack( $state, $deadline );
					break;
				case self::PHASE_LOAD:
					$this->load( $state, $deadline );
					break;
				case self::PHASE_CHECK:
					$this->check( $state, $deadline );
					// End the step here, so the swap always starts from a saved checkpoint:
					// one that dies after its `RENAME` then runs again from that point.
					if ( self::PHASE_SWAP === $state['phase'] ) {
						return false;
					}
					break;
				case self::PHASE_SWAP:
					$this->swap( $state );
					return true;
			}
		}

		return false;
	}

	/**
	 * Drop what a restore that will not finish left behind: its temporary tables and the
	 * unpacked copy.
	 *
	 * @param array<string,mixed> $state
	 */
	public function abandon( array $state ): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		foreach ( array_keys( $state['tables'] ) as $i ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . SqlDumpFormat::identifier( self::temp_name( $state, (int) $i ) ) );
		}
		$wpdb->suppress_errors( $suppress );

		$this->drop_unpacked( $state );
	}

	/**
	 * Checksum, header and prefix — before anything is unpacked or loaded.
	 *
	 * @param array<string,mixed> $state
	 */
	private function verify( array &$state ): void {
		global $wpdb;

		$path = $this->store->path( $state['file'] );
		if ( ! is_file( $path ) ) {
			throw new OperationFailure( __( 'The backup file is missing', 'durabl' ) );
		}
		if ( '' !== $state['sha256'] && ! hash_equals( $state['sha256'], (string) hash_file( 'sha256', $path ) ) ) {
			throw new OperationFailure( __( 'The backup file is damaged: it does not match its checksum', 'durabl' ) );
		}

		$header = SqlDumpFormat::parse_header( self::head( $path, $state['compress'] ) );
		if ( null === $header ) {
			throw new OperationFailure( __( 'The file is not a Durabl backup', 'durabl' ) );
		}
		if ( $header['prefix'] !== (string) $wpdb->base_prefix ) {
			throw new OperationFailure(
				/* translators: 1: table prefix of the backup, 2: table prefix of this site. */
				sprintf( __( 'The backup uses the table prefix %1$s, and this site uses %2$s', 'durabl' ), $header['prefix'], $wpdb->base_prefix )
			);
		}

		$state['session'] = $header['session'];
		// Read before anything is loaded: the foreign-key pass writes live tables, and a swap
		// step that dies after its `RENAME` runs again — by either point these rows could be
		// the backup's rather than the installation's.
		$state['preserved'] = PreservedOptions::capture( self::keeps_schema_stamps( $state['tables'] ) );
		$state['fk']        = $this->foreign_key_tables( $state['tables'] );
		// Read before the foreign-key pass drops a live table, which takes its triggers along.
		$state['triggers'] = $this->triggered_tables( $state['tables'] );

		if ( (bool) $state['compress'] ) {
			$state['sql']    = $state['backup'] . '-' . $state['run'] . '.unpacked';
			$state['pos']    = 0;
			$state['member'] = 0;
			$state['phase']  = self::PHASE_UNPACK;
			return;
		}

		if ( ! self::ends_with_mark( $path ) ) {
			throw new OperationFailure( __( 'The backup file is incomplete', 'durabl' ) );
		}
		$state['sql']   = $state['file'];
		$state['phase'] = self::PHASE_LOAD;
	}

	/**
	 * Unpack the compressed file into a plain copy, one gzip member at a time.
	 *
	 * A backup's file is a run of gzip members — one per step that wrote it, or per 32 MB
	 * for an uploaded file, which is repacked so on arrival — and the manifest records where
	 * each one starts. A step seeks straight to the member it resumes at and inflates from
	 * there; `gzseek()` would inflate everything before the position again on every step,
	 * so past a few hundred megabytes a step would spend its whole budget getting back to
	 * where it was. The copy is cut back to the member's start, so a member a dead step
	 * half-wrote is written again whole.
	 *
	 * @param array<string,mixed> $state
	 */
	private function unpack( array &$state, float $deadline ): void {
		$source  = $this->store->path( $state['file'] );
		$target  = $this->store->path( $state['sql'] );
		$members = $state['members'];
		$out     = @fopen( $target, file_exists( $target ) ? 'r+b' : 'wb' );
		if ( false === $out ) {
			throw new OperationFailure( __( 'The backup could not be unpacked', 'durabl' ) );
		}

		try {
			$member = (int) $state['member'];
			$offset = (int) $members[ $member ][1];
			if ( $offset < 0 ) {
				throw new OperationFailure( __( 'The backup file is damaged', 'durabl' ) );
			}
			ftruncate( $out, $offset );
			fseek( $out, $offset );
			$state['pos'] = $offset;

			$total = count( $members );
			while ( $member < $total && microtime( true ) < $deadline ) {
				$in = @fopen( $source, 'rb' );
				if ( false === $in || 0 !== fseek( $in, (int) $members[ $member ][0] ) ) {
					throw new OperationFailure( __( 'The backup file could not be opened', 'durabl' ) );
				}
				// The inflate filter reads one gzip member and stops at its end.
				if ( false === stream_filter_append( $in, 'zlib.inflate', STREAM_FILTER_READ, array( 'window' => 31 ) ) ) {
					fclose( $in );
					throw new OperationFailure( __( 'The backup could not be unpacked', 'durabl' ) );
				}
				$written = 0;
				while ( ! feof( $in ) ) {
					$chunk = Stream::read( $in, self::UNPACK_CHUNK );
					if ( false === $chunk ) {
						fclose( $in );
						throw new OperationFailure( __( 'The backup file is damaged', 'durabl' ) );
					}
					if ( '' !== $chunk && fwrite( $out, $chunk ) !== strlen( $chunk ) ) {
						fclose( $in );
						throw new OperationFailure( __( 'The backup could not be unpacked. The disk may be full.', 'durabl' ) );
					}
					$written += strlen( $chunk );
				}
				fclose( $in );

				$expected = isset( $members[ $member + 1 ] ) ? (int) $members[ $member + 1 ][1] - (int) $members[ $member ][1] : null;
				if ( null !== $expected && $expected !== $written ) {
					throw new OperationFailure( __( 'The backup file is damaged', 'durabl' ) );
				}
				$state['pos'] += $written;
				++$member;
				$state['member'] = $member;
			}
		} finally {
			fclose( $out );
		}

		if ( $member < count( $members ) ) {
			return;
		}

		if ( ! self::ends_with_mark( $target ) ) {
			throw new OperationFailure( __( 'The backup file is incomplete', 'durabl' ) );
		}
		$state['raw']   = $state['pos'];
		$state['pos']   = 0;
		$state['phase'] = self::PHASE_LOAD;
	}

	/**
	 * Run the file's statements from the recorded position: in the first pass every table
	 * outside the foreign-key group into its temporary table, in the second the group into
	 * its live tables.
	 *
	 * A step's rows are one transaction, committed when the step ends (a definition commits
	 * what came before it, as DDL does): a commit per `INSERT` is a disk flush per
	 * statement, which is most of a load's time. A step that dies loses only what it had not
	 * committed, and {@see self::rewind()} loads that table again from its `DROP` anyway.
	 *
	 * @param array<string,mixed> $state
	 */
	private function load( array &$state, float $deadline ): void {
		global $wpdb;

		$handle = @fopen( $this->store->path( (string) $state['sql'] ), 'rb' );
		if ( false === $handle ) {
			throw new OperationFailure( __( 'The backup file could not be opened', 'durabl' ) );
		}

		$saved    = $this->relax_session( $state['session'] );
		$suppress = $wpdb->suppress_errors( true );
		$index    = array_flip( $state['tables'] );
		$limit    = max( 65536, (int) $wpdb->get_var( 'SELECT @@max_allowed_packet' ) - 4096 );
		$ended    = false;
		$wpdb->query( 'SET autocommit = 0' );
		try {
			fseek( $handle, (int) $state['pos'] );
			while ( microtime( true ) < $deadline ) {
				$start     = (int) ftell( $handle );
				$statement = self::next_statement( $handle );
				if ( null === $statement ) {
					$ended = true;
					break;
				}
				if ( 0 === strpos( $statement, 'DROP TABLE IF EXISTS ' ) ) {
					$state['table_pos'] = $start;
				}
				$this->run( $state, $statement, $index, $limit );
				$state['pos'] = (int) ftell( $handle );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new OperationFailure( __( 'The restored rows could not be saved', 'durabl' ), (string) $wpdb->last_error );
			}
		} finally {
			fclose( $handle );
			// Commits whatever is still open: a failed step ends the restore anyway.
			$wpdb->query( 'SET autocommit = 1' );
			$wpdb->suppress_errors( $suppress );
			$this->restore_session( $saved );
		}

		if ( ! $ended ) {
			return;
		}
		if ( 1 === (int) $state['pass'] && array() !== $state['fk'] ) {
			// Backed up as structure only and still there: the live table keeps its rows, the
			// rule {@see self::swap()} applies to the other tables. Decided once, before the
			// second pass drops anything, so a step resumed after a drop decides the same.
			$state['kept']      = array_values( array_intersect( $state['fk'], $state['skipped'], $this->existing_tables() ) );
			$state['pass']      = 2;
			$state['pos']       = 0;
			$state['table_pos'] = 0;
			return;
		}
		$state['phase'] = self::PHASE_CHECK;
	}

	/**
	 * Run one statement in the pass it belongs to.
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,int>   $index Table name → its position in the backup.
	 */
	private function run( array &$state, string $statement, array $index, int $limit ): void {
		$target = SqlDumpFormat::statement_table( $statement );
		if ( null === $target ) {
			if ( SqlDumpFormat::is_session_statement( $statement ) ) {
				return;
			}
			throw new OperationFailure( __( 'The backup file holds a statement a restore does not run', 'durabl' ) );
		}

		list( $table, $verb ) = $target;
		if ( ! isset( $index[ $table ] ) || 0 !== strpos( $table, (string) $GLOBALS['wpdb']->base_prefix ) ) {
			throw new OperationFailure(
				/* translators: %s: database table name. */
				sprintf( __( 'The backup file writes table %s, which the backup does not list', 'durabl' ), $table )
			);
		}

		// Only the grammar this format writes, checked after the table name too: an exact
		// drop, a plain definition whose keys reference the backup's own tables, and rows of
		// literals. An edited file therefore cannot copy in other data (`SELECT`,
		// `LOAD_FILE`), reach files or servers (`DATA DIRECTORY`, a federated table) or
		// touch a table the backup does not list.
		$valid = 'drop' === $verb
			? SqlDumpFormat::identifier( $table ) . ';' === substr( $statement, strlen( 'DROP TABLE IF EXISTS ' ) )
			: ( 'create' === $verb ? SqlDumpFormat::valid_create( $statement, $table, $index ) : SqlDumpFormat::valid_insert( $statement, $table ) );
		if ( ! $valid ) {
			throw new OperationFailure(
				/* translators: %s: database table name. */
				sprintf( __( 'The backup file holds a statement for table %s that a restore does not run', 'durabl' ), $table )
			);
		}

		// A definition naming a foreign key moves its table, and the tables it references,
		// to the second pass — however the database looks today. So does one naming a CHECK
		// constraint, whose name is unique in the schema too.
		if ( 1 === (int) $state['pass'] && 'create' === $verb && self::loads_live( $statement ) ) {
			$this->join_fk_group( $state, $table, $statement, $index );
		}

		$in_group = in_array( $table, $state['fk'], true );
		if ( ( 1 === (int) $state['pass'] ) === $in_group ) {
			return;
		}
		if ( 2 === (int) $state['pass'] && in_array( $table, (array) ( $state['kept'] ?? array() ), true ) ) {
			return;
		}

		if ( 1 === (int) $state['pass'] ) {
			$statement = SqlDumpFormat::rename_table( $statement, $table, self::temp_name( $state, $index[ $table ] ) );
		}

		$parts = 'insert' === $verb ? SqlDumpFormat::split_insert( $statement, $limit ) : array( $statement );
		foreach ( $parts as $part ) {
			self::execute( $part, $table );
		}
	}

	/**
	 * Whether a definition has to be loaded under its live name in the second pass: it names
	 * a foreign key, or a named CHECK constraint. MySQL 8.0.16+ keeps CHECK constraint names
	 * unique in the schema, so a temporary copy carrying the live table's name for one cannot
	 * be created. A column-level CHECK without a name (MariaDB writes one for a JSON column)
	 * gets a name of its own table's scope and does not move.
	 */
	public static function loads_live( string $statement ): bool {
		if ( false !== stripos( $statement, 'FOREIGN KEY' ) ) {
			return true;
		}

		// Quoted text and names are blanked first, so a comment or a column called "check"
		// is not read as a constraint.
		$bare = preg_replace( array( "/'(?:[^'\\\\]|\\\\.)*'/s", '/`(?:[^`]|``)*`/' ), array( "''", '``' ), $statement );

		return is_string( $bare ) && 1 === preg_match( '/\bCONSTRAINT\s+``\s+CHECK\b/i', $bare );
	}

	/**
	 * Put a table defined with a foreign key, and every table it references, into the
	 * group loaded live in the second pass; a temporary copy already loaded for one of them
	 * is dropped.
	 *
	 * @param array<string,mixed> $state
	 * @param array<string,int>   $index
	 */
	private function join_fk_group( array &$state, string $table, string $statement, array $index ): void {
		global $wpdb;

		$members = array( $table );
		if ( 0 < (int) preg_match_all( '/REFERENCES `((?:[^`]|``)+)`/', $statement, $matches ) ) {
			foreach ( $matches[1] as $referenced ) {
				$members[] = str_replace( '``', '`', $referenced );
			}
		}

		foreach ( $members as $member ) {
			if ( ! isset( $index[ $member ] ) || in_array( $member, $state['fk'], true ) ) {
				continue;
			}
			$state['fk'][] = $member;
			$wpdb->query( 'DROP TABLE IF EXISTS ' . SqlDumpFormat::identifier( self::temp_name( $state, $index[ $member ] ) ) );
		}
	}

	/**
	 * Every loaded table holds the rows the manifest says it should — one table after
	 * another, resumably, since a count over a large database can outlast a step.
	 *
	 * @param array<string,mixed> $state
	 */
	private function check( array &$state, float $deadline ): void {
		$skipped = array_flip( $state['skipped'] );
		$tables  = count( $state['tables'] );
		while ( (int) $state['checked'] < $tables ) {
			if ( microtime( true ) >= $deadline ) {
				return;
			}
			$i     = (int) $state['checked'];
			$table = $state['tables'][ $i ];
			if ( ! isset( $skipped[ $table ] ) ) {
				$name  = in_array( $table, $state['fk'], true ) ? $table : self::temp_name( $state, $i );
				$count = TableSource::count( $name );
				if ( null === $count || (int) ( $state['expected'][ $table ] ?? -1 ) !== $count ) {
					throw new OperationFailure(
						/* translators: %s: database table name. */
						sprintf( __( 'Table %s did not load completely', 'durabl' ), $table ),
						sprintf( 'expected %d rows, found %s', (int) ( $state['expected'][ $table ] ?? -1 ), null === $count ? 'none' : (string) $count )
					);
				}
			}
			$state['checked'] = $i + 1;
		}

		$state['phase'] = self::PHASE_SWAP;
	}

	/**
	 * Swap every temporary table in with one `RENAME TABLE`, drop the old ones, and give the
	 * installation its own rows back.
	 *
	 * @param array<string,mixed> $state
	 */
	private function swap( array &$state ): void {
		global $wpdb;

		$existing = array_flip( $this->existing_tables() );

		$renames  = array();
		$old      = array();
		$replaced = array_values( array_diff( $state['fk'], (array) ( $state['kept'] ?? array() ) ) );
		foreach ( $state['tables'] as $i => $table ) {
			$temp = self::temp_name( $state, $i );
			// Not there: in the foreign-key group, or swapped in by a step that died after it.
			if ( in_array( $table, $state['fk'], true ) || ! isset( $existing[ $temp ] ) ) {
				continue;
			}
			// Backed up as structure only: the live table keeps its rows; the empty copy is
			// swapped in only where the table is missing.
			if ( isset( $existing[ $table ] ) && in_array( $table, $state['skipped'], true ) ) {
				$old[] = $temp;
				continue;
			}
			if ( isset( $existing[ $table ] ) ) {
				$old[]      = self::old_prefix( $state ) . $i;
				$renames[]  = SqlDumpFormat::identifier( $table ) . ' TO ' . SqlDumpFormat::identifier( end( $old ) );
				$replaced[] = $table;
			}
			$renames[] = SqlDumpFormat::identifier( $temp ) . ' TO ' . SqlDumpFormat::identifier( $table );
		}
		foreach ( array_keys( $existing ) as $name ) {
			if ( 0 === strpos( (string) $name, self::old_prefix( $state ) ) && ! in_array( $name, $old, true ) ) {
				$old[] = (string) $name;
			}
		}

		$suppress = $wpdb->suppress_errors( true );
		try {
			if ( array() !== $renames && false === $wpdb->query( 'RENAME TABLE ' . implode( ', ', $renames ) ) ) {
				throw new OperationFailure( __( 'The restored tables could not be swapped in', 'durabl' ), (string) $wpdb->last_error );
			}
			// First, before anything slower: until these rows are back the options name the
			// backup's folder and loopback secret, and a step dying here would lose its way.
			PreservedOptions::restore( $state['preserved'] );
			foreach ( $old as $name ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . SqlDumpFormat::identifier( $name ) );
			}
		} finally {
			$wpdb->suppress_errors( $suppress );
		}

		$this->drop_unpacked( $state );

		$state['restored'] = $state['tables'];
		// A replaced table's triggers went with the table it replaced, and a backup holds none.
		$lost = array_values( array_intersect( (array) ( $state['triggers'] ?? array() ), $replaced ) );
		if ( array() !== $lost ) {
			$state['warnings'][] = array(
				'code'   => 'triggers_removed',
				'tables' => $lost,
			);
		}
		$theme = $this->missing_theme();
		if ( null !== $theme ) {
			$state['warnings'][] = array(
				'code'  => 'theme_missing',
				'theme' => $theme,
			);
		}
	}

	/**
	 * Every table of the backup that is in a foreign key in the database now, on either side.
	 *
	 * @param string[] $tables
	 * @return string[]
	 */
	private function foreign_key_tables( array $tables ): array {
		$linked = array();
		foreach ( self::foreign_keys() as $link ) {
			$linked[ $link[0] ] = true;
			$linked[ $link[1] ] = true;
		}

		return array_values(
			array_filter(
				$tables,
				static function ( string $table ) use ( $linked ): bool {
					return isset( $linked[ $table ] );
				}
			)
		);
	}

	/**
	 * The foreign keys of the schema today, as `[table, referenced table]` pairs.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function foreign_keys(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			'SELECT `TABLE_NAME` AS `a`, `REFERENCED_TABLE_NAME` AS `b` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`'
			. ' WHERE `CONSTRAINT_SCHEMA` = DATABASE()',
			ARRAY_A
		);

		$links = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$links[] = array( (string) $row['a'], (string) $row['b'] );
		}

		return $links;
	}

	/**
	 * `$tables` with every table they reference through `$links`, followed transitively:
	 * a definition whose foreign key names a table the backup lacks is refused by every
	 * restore ({@see SqlDumpFormat::valid_create()}).
	 *
	 * @param string[]                            $tables
	 * @param array<int,array{0:string,1:string}> $links From {@see self::foreign_keys()}.
	 * @return string[] `$tables` first, then the referenced tables in the order found.
	 */
	public static function with_referenced( array $tables, array $links ): array {
		$references = array();
		foreach ( $links as $link ) {
			$references[ $link[0] ][] = $link[1];
		}

		$result = array_values( array_unique( $tables ) );
		$seen   = array_flip( $result );
		$queue  = $result;
		while ( array() !== $queue ) {
			foreach ( $references[ array_shift( $queue ) ] ?? array() as $referenced ) {
				if ( ! isset( $seen[ $referenced ] ) ) {
					$seen[ $referenced ] = true;
					$result[]            = $referenced;
					$queue[]             = $referenced;
				}
			}
		}

		return $result;
	}

	/**
	 * The tables of `$tables` that have a trigger in the schema today.
	 *
	 * @param string[] $tables
	 * @return string[]
	 */
	private function triggered_tables( array $tables ): array {
		global $wpdb;

		$names = $wpdb->get_col( 'SELECT DISTINCT `EVENT_OBJECT_TABLE` FROM `information_schema`.`TRIGGERS` WHERE `EVENT_OBJECT_SCHEMA` = DATABASE()' );

		return is_array( $names ) ? array_values( array_intersect( $tables, array_map( 'strval', $names ) ) ) : array();
	}

	/**
	 * The base tables of the schema today.
	 *
	 * @return string[]
	 */
	private function existing_tables(): array {
		global $wpdb;

		$names = $wpdb->get_col( "SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = 'BASE TABLE'" );

		return is_array( $names ) ? array_map( 'strval', $names ) : array();
	}

	/** The theme the restored options name, when it is not on disk; nothing is switched. */
	private function missing_theme(): ?string {
		$stylesheet = (string) get_option( 'stylesheet' );
		if ( '' === $stylesheet ) {
			return null;
		}

		return wp_get_theme( $stylesheet )->exists() ? null : $stylesheet;
	}

	/**
	 * The session a load runs in: the header's statements, and a `sql_mode` without the
	 * strictness the source may not have had.
	 *
	 * @param string[] $session
	 * @return array<string,string> What to put back.
	 */
	private function relax_session( array $session ): array {
		global $wpdb;

		$saved = $wpdb->get_row( 'SELECT @@SESSION.sql_mode AS `mode`, @@SESSION.time_zone AS `zone`, @@SESSION.foreign_key_checks AS `fk`, @@SESSION.unique_checks AS `uq`', ARRAY_A );
		$saved = is_array( $saved ) ? array_map( 'strval', $saved ) : array();

		foreach ( $session as $statement ) {
			if ( 0 !== stripos( $statement, 'SET SQL_MODE' ) ) {
				$wpdb->query( $statement );
			}
		}

		$modes   = array_filter(
			explode( ',', (string) ( $saved['mode'] ?? '' ) ),
			static function ( string $mode ): bool {
				return '' !== $mode && ! in_array( strtoupper( $mode ), self::RELAXED_MODES, true );
			}
		);
		$modes[] = 'NO_AUTO_VALUE_ON_ZERO';
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', implode( ',', array_unique( $modes ) ) ) );
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );
		$wpdb->query( 'SET UNIQUE_CHECKS = 0' );

		return $saved;
	}

	/**
	 * Put the session back as {@see self::relax_session()} found it.
	 *
	 * @param array<string,string> $saved
	 */
	private function restore_session( array $saved ): void {
		global $wpdb;

		if ( isset( $saved['mode'] ) ) {
			$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $saved['mode'] ) );
		}
		if ( isset( $saved['zone'] ) ) {
			$wpdb->query( $wpdb->prepare( 'SET time_zone = %s', $saved['zone'] ) );
		}
		$wpdb->query( 'SET FOREIGN_KEY_CHECKS = ' . ( '0' === ( $saved['fk'] ?? '1' ) ? '0' : '1' ) );
		$wpdb->query( 'SET UNIQUE_CHECKS = ' . ( '0' === ( $saved['uq'] ?? '1' ) ? '0' : '1' ) );
		$dbh = $wpdb->dbh; // @phpstan-ignore property.protected (wpdb::__get() serves the connection handle, and core has no other accessor for the set_charset() call below.)
		if ( $dbh instanceof \mysqli ) {
			$wpdb->set_charset( $dbh, $wpdb->charset, $wpdb->collate );
		}
	}

	/**
	 * Run one statement; any error ends the restore.
	 *
	 * @throws OperationFailure With the server's error.
	 */
	private static function execute( string $statement, string $table ): void {
		global $wpdb;

		// wpdb::__set() ignores a write to `check_current_query`, so core's charset screening
		// of the statement stays on: a value invalid for its column's charset fails here.
		if ( false === $wpdb->query( $statement ) ) {
			throw new OperationFailure(
				/* translators: %s: database table name. */
				sprintf( __( 'Table %s could not be restored', 'durabl' ), $table ),
				(string) $wpdb->last_error
			);
		}
	}

	/**
	 * The next statement from the file: lines up to one ending in `;`. Comments and blank
	 * lines between statements are skipped; null at the end of the file.
	 *
	 * @param resource $handle
	 * @throws OperationFailure On a statement the file cuts off.
	 */
	private static function next_statement( $handle ): ?string {
		$statement = '';
		while ( true ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$line = rtrim( $line, "\r\n" );
			if ( '' === $statement && ( '' === $line || 0 === strpos( $line, '--' ) ) ) {
				continue;
			}
			$statement .= ( '' === $statement ? '' : "\n" ) . $line;
			if ( ';' === substr( $line, -1 ) ) {
				return $statement;
			}
		}

		if ( '' !== $statement ) {
			throw new OperationFailure( __( 'The backup file is incomplete', 'durabl' ) );
		}

		return null;
	}

	/**
	 * The temporary table of the `$i`-th table of the backup. Under this installation's
	 * prefix, so another installation sharing the database never sweeps it.
	 *
	 * @param array<string,mixed> $state
	 */
	private static function temp_name( array $state, int $i ): string {
		return $GLOBALS['wpdb']->base_prefix . 'durabl_rs_' . $state['run'] . '_' . $i;
	}

	/**
	 * The names the replaced live tables are parked under until they are dropped.
	 *
	 * @param array<string,mixed> $state
	 */
	private static function old_prefix( array $state ): string {
		return $GLOBALS['wpdb']->base_prefix . 'durabl_ro_' . $state['run'] . '_';
	}

	/** Whether a table name is one a restore parks or loads into. */
	public static function is_work_table( string $name ): bool {
		return 1 === preg_match( '/^' . preg_quote( (string) $GLOBALS['wpdb']->base_prefix, '/' ) . 'durabl_r[so]_[0-9a-f]{8}_\\d+$/', $name );
	}

	/**
	 * Drop the work tables a restore that never finished left behind — a crash, an
	 * uninstall in between. Only while no operation runs: the current one owns its own.
	 */
	public static function drop_leftovers(): void {
		global $wpdb;

		$names    = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE %s',
				$wpdb->esc_like( (string) $wpdb->base_prefix . 'durabl_r' ) . '%'
			)
		);
		$suppress = $wpdb->suppress_errors( true );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			if ( self::is_work_table( (string) $name ) ) {
				$wpdb->query( 'DROP TABLE IF EXISTS ' . SqlDumpFormat::identifier( (string) $name ) );
			}
		}
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Where each gzip member of a backup starts: `[compressed offset, unpacked offset]`.
	 * A backup made before the manifest recorded them is one member from the start.
	 *
	 * @param array<string,mixed> $manifest
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function members( array $manifest ): array {
		$members = array();
		foreach ( (array) ( $manifest['members'] ?? array() ) as $member ) {
			if ( is_array( $member ) && isset( $member[0], $member[1] ) ) {
				$members[] = array( (int) $member[0], (int) $member[1] );
			}
		}

		return array() !== $members ? $members : array( array( 0, 0 ) );
	}

	/**
	 * Whether the restore keeps the installation's schema and build stamps rather than the
	 * backup's: only when the backup holds no Durabl table at all, so every Durabl table
	 * stays as it is now and the current stamps describe it.
	 *
	 * A backup holding any Durabl table brings that table's structure from the build that
	 * wrote it, so its own stamps win: from an older build the next request then runs the
	 * migrations and the upgrade again, and each migration step checks the state it changes,
	 * so a table that is current already passes through unchanged. Keeping the current stamps
	 * there would mark an old table structure as migrated for good.
	 *
	 * @param string[] $tables The tables the backup holds.
	 */
	public static function keeps_schema_stamps( array $tables ): bool {
		foreach ( Tables::all() as $suffix ) {
			if ( in_array( Tables::name( $suffix ), $tables, true ) ) {
				return false;
			}
		}

		return true;
	}

	/** The first bytes of a backup, uncompressed. */
	private static function head( string $path, bool $compress ): string {
		$handle = $compress ? @gzopen( $path, 'rb' ) : @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return '';
		}
		$head = $compress ? gzread( $handle, 8192 ) : fread( $handle, 8192 );
		if ( $compress ) {
			gzclose( $handle );
		} else {
			fclose( $handle );
		}

		return is_string( $head ) ? $head : '';
	}

	/** Whether a plain file's last line is the end mark. */
	public static function ends_with_mark( string $path ): bool {
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return false;
		}
		$size = (int) filesize( $path );
		$tail = strlen( SqlDumpFormat::END_MARK ) + 2;
		fseek( $handle, max( 0, $size - $tail ) );
		$end = (string) Stream::read( $handle, $tail );
		fclose( $handle );

		return SqlDumpFormat::END_MARK === trim( $end, "\r\n" ) || SqlDumpFormat::END_MARK === substr( rtrim( $end, "\r\n" ), -strlen( SqlDumpFormat::END_MARK ) );
	}

	/**
	 * Delete the unpacked copy of a compressed backup.
	 *
	 * @param array<string,mixed> $state
	 */
	private function drop_unpacked( array $state ): void {
		if ( ! (bool) $state['compress'] || null === $state['sql'] ) {
			return;
		}
		$path = $this->store->path( (string) $state['sql'] );
		if ( is_file( $path ) ) {
			@unlink( $path );
		}
	}
}
