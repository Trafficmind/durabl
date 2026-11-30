<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The text of a Durabl database backup (TM-3009) — written by {@see DumpRunner}, read
 * back by {@see RestoreRunner} and checked on upload. Pure functions, no I/O.
 *
 * The layout is mysqldump's, so the file also imports with the `mysql` client:
 *
 * - a header naming the format, the table prefix, the site, the versions and the source
 *   `sql_mode`, then the session statements (`SET NAMES`, `SET TIME_ZONE`, foreign-key
 *   and unique checks off, `NO_AUTO_VALUE_ON_ZERO`), each saved first and put back by the
 *   footer;
 * - per table `DROP TABLE IF EXISTS`, the `SHOW CREATE TABLE` text as the server gave it,
 *   then `INSERT INTO t (columns) VALUES` with **one table row per line of the file**;
 * - {@see self::END_MARK} as the last line — a file without it was cut short and is
 *   never restored.
 *
 * One row per line is what keeps the reader a line reader: every value is quoted with
 * its newlines escaped (or written as a number or a hex literal), so a line ending in
 * `;` always ends a statement, and an `INSERT` too large for the server's packet can be
 * split between rows without parsing SQL.
 */
final class SqlDumpFormat {

	/**
	 * A line of a partition clause after a table's options: `PARTITION BY`, `(PARTITION`,
	 * `PARTITIONS n`, their `SUBPARTITION` forms, MySQL's opening `/*!NNNNN` and its
	 * closing `*\/`.
	 */
	private const PARTITION_LINE = '~^\s*(?:/\*!\d{5}\s+)?(?:\(?(?:SUB)?PARTITION\b|(?:SUB)?PARTITIONS\s+\d+|\*/)~i';

	/**
	 * Engines whose tables read or write outside this database: another server, a file, or
	 * other tables. A definition naming one is refused.
	 */
	private const REMOTE_ENGINES = array( 'FEDERATED', 'FEDERATEDX', 'CONNECT', 'MRG_MYISAM', 'MERGE', 'SPIDER' );

	public const HEADER_MARK = '-- Durabl backup v1';
	public const END_MARK    = '-- Durabl backup end';

	/** How a column's values are written. */
	public const KIND_INT  = 'int';
	public const KIND_HEX  = 'hex';
	public const KIND_TEXT = 'text';

	/**
	 * An `INSERT` is closed once it reaches about this many bytes — mysqldump's own
	 * statement size. Every statement is a commit of its own when the file is imported
	 * with the `mysql` client, so fewer, larger statements load several times faster.
	 */
	public const BYTES_PER_INSERT = 1048576;

	/** The session statements every backup opens with, in order. */
	private const SESSION_KEYS = array( 'NAMES', 'TIME_ZONE', 'FOREIGN_KEY_CHECKS', 'UNIQUE_CHECKS', 'SQL_MODE' );

	/**
	 * The file's opening lines.
	 *
	 * @param array{prefix:string,site:string,home:string,created_at:string,plugin:string,core:string,database:string,sql_mode:string,charset:string,time_zone:string} $meta
	 */
	public static function header( array $meta ): string {
		$lines = array(
			self::HEADER_MARK,
			'-- Prefix: ' . self::comment( $meta['prefix'] ),
			'-- Site: ' . self::comment( $meta['site'] ),
			'-- Home: ' . self::comment( $meta['home'] ),
			'-- Created: ' . self::comment( $meta['created_at'] ) . ' UTC',
			'-- Versions: Durabl ' . self::comment( $meta['plugin'] ) . '; WordPress ' . self::comment( $meta['core'] ) . '; Database ' . self::comment( $meta['database'] ),
			'-- SQL mode: ' . self::comment( $meta['sql_mode'] ),
			'',
			'SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT;',
			'SET @OLD_TIME_ZONE=@@TIME_ZONE;',
			'SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS;',
			'SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS;',
			'SET @OLD_SQL_MODE=@@SQL_MODE;',
		);

		return implode( "\n", array_merge( $lines, self::session( $meta['charset'], $meta['time_zone'] ) ) ) . "\n\n";
	}

	/**
	 * The session statements of a backup taken in `$charset` at `$time_zone`.
	 *
	 * @return string[]
	 */
	public static function session( string $charset, string $time_zone ): array {
		return array(
			'SET NAMES ' . ( 1 === preg_match( '/^[a-z0-9_]+$/i', $charset ) ? $charset : 'utf8mb4' ) . ';',
			"SET TIME_ZONE='" . self::escape( $time_zone ) . "';",
			'SET FOREIGN_KEY_CHECKS=0;',
			'SET UNIQUE_CHECKS=0;',
			"SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';",
		);
	}

	/** The file's closing lines, the end mark last. */
	public static function footer(): string {
		return "\n"
			. "SET TIME_ZONE=@OLD_TIME_ZONE;\n"
			. "SET SQL_MODE=@OLD_SQL_MODE;\n"
			. "SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;\n"
			. "SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;\n"
			. "SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT;\n"
			. self::END_MARK . "\n";
	}

	/** What marks a table written as structure only, after its name. */
	public const STRUCTURE_ONLY = ' (structure only)';

	/**
	 * The table's opening: drop, then the server's own definition. A table written without
	 * its rows says so on its comment line, so a restore of the file alone — uploaded,
	 * without its manifest — still leaves that table's live rows alone.
	 */
	public static function table_head( string $table, string $create, bool $structure_only = false ): string {
		return "\n-- Table " . self::comment( $table ) . ( $structure_only ? self::STRUCTURE_ONLY : '' ) . "\n"
			. 'DROP TABLE IF EXISTS ' . self::identifier( $table ) . ";\n"
			. rtrim( $create, " \t\r\n;" ) . ";\n";
	}

	/**
	 * The first line of an `INSERT`, its rows on the lines after it.
	 *
	 * @param string[] $columns
	 */
	public static function insert_head( string $table, array $columns ): string {
		return 'INSERT INTO ' . self::identifier( $table ) . ' (' . implode( ',', array_map( array( self::class, 'identifier' ), $columns ) ) . ") VALUES\n";
	}

	/**
	 * One row, without its trailing `,` or `;`. Only the first `count( $kinds )` values are
	 * written; anything after them (the key a walk reads along) is left out.
	 *
	 * @param array<int,mixed> $values
	 * @param string[]         $kinds  {@see self::KIND_INT}, {@see self::KIND_HEX} or {@see self::KIND_TEXT} per value.
	 */
	public static function row( array $values, array $kinds ): string {
		$encoded = array();
		foreach ( $kinds as $i => $kind ) {
			$value = $values[ $i ] ?? null;
			// Text first and inline: it is most of the values of most tables.
			$encoded[] = self::KIND_TEXT === $kind && null !== $value ? "'" . self::escape( (string) $value ) . "'" : self::value( $value, $kind );
		}

		return '(' . implode( ',', $encoded ) . ')';
	}

	/**
	 * One value as SQL. `NULL` stays `NULL` whatever the column, never a default in its
	 * place; an integer is written bare only when it is one; a binary value arrives as the
	 * server's `HEX()` and is written as a hex literal (`''` when empty); everything else
	 * is quoted.
	 *
	 * @param mixed $value
	 */
	public static function value( $value, string $kind ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		$value = (string) $value;
		if ( self::KIND_INT === $kind && self::is_integer( $value ) ) {
			return $value;
		}
		if ( self::KIND_HEX === $kind && strlen( $value ) % 2 === 0 && strspn( $value, '0123456789abcdefABCDEF' ) === strlen( $value ) ) {
			return '' === $value ? "''" : '0x' . $value;
		}

		return "'" . self::escape( $value ) . "'";
	}

	/** Whether `$value` is an integer written in digits, with an optional minus. */
	private static function is_integer( string $value ): bool {
		$sign = isset( $value[0] ) && '-' === $value[0] ? 1 : 0;

		return strlen( $value ) > $sign && strspn( $value, '0123456789', $sign ) === strlen( $value ) - $sign;
	}

	/**
	 * A string literal's content, escaped the way `mysql_real_escape_string()` does: no
	 * newline survives, so a value never breaks the one-row-per-line layout.
	 */
	public static function escape( string $value ): string {
		// Most values hold nothing to escape: the scan is far cheaper than the rewrite.
		if ( false === strpbrk( $value, "\\\0\n\r'\"\x1a" ) ) {
			return $value;
		}

		return strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	/** A table or column name in backticks. */
	public static function identifier( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * What the header says, or null for a file that does not open like a Durabl backup.
	 *
	 * @return array{prefix:string,site:string,home:string,created_at:string,versions:string,sql_mode:string,session:string[]}|null
	 */
	public static function parse_header( string $head ): ?array {
		$lines = preg_split( '/\r?\n/', $head );
		if ( ! is_array( $lines ) || self::HEADER_MARK !== ( $lines[0] ?? '' ) ) {
			return null;
		}

		$fields  = array();
		$session = array();
		foreach ( $lines as $line ) {
			if ( 1 === preg_match( '/^-- (Prefix|Site|Home|Created|Versions|SQL mode): ?(.*)$/', $line, $match ) && ! isset( $fields[ $match[1] ] ) ) {
				$fields[ $match[1] ] = $match[2];
				continue;
			}
			if ( 0 === strpos( $line, '-- Table ' ) ) {
				break;
			}
			if ( 1 === preg_match( '/^SET (' . implode( '|', self::SESSION_KEYS ) . ')\b/', $line ) ) {
				$session[] = $line;
			}
		}

		if ( ! isset( $fields['Prefix'] ) || 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $fields['Prefix'] ) ) {
			return null;
		}

		return array(
			'prefix'     => $fields['Prefix'],
			'site'       => $fields['Site'] ?? '',
			'home'       => $fields['Home'] ?? '',
			'created_at' => (string) preg_replace( '/ UTC$/', '', $fields['Created'] ?? '' ),
			'versions'   => $fields['Versions'] ?? '',
			'sql_mode'   => $fields['SQL mode'] ?? '',
			'session'    => self::valid_session( $session ),
		);
	}

	/**
	 * The table a statement writes, and how: `drop`, `create` or `insert`; null for
	 * anything else (a session statement, the footer).
	 *
	 * @return array{0:string,1:string}|null
	 */
	public static function statement_table( string $statement ): ?array {
		if ( 1 === preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `((?:[^`]|``)+)`/', $statement, $match ) ) {
			$verb = array(
				'DROP TABLE IF EXISTS' => 'drop',
				'CREATE TABLE'         => 'create',
				'INSERT INTO'          => 'insert',
			)[ $match[1] ];

			return array( str_replace( '``', '`', $match[2] ), $verb );
		}

		return null;
	}

	/** The statement with the table it writes renamed to `$to`; only the name after the verb changes. */
	public static function rename_table( string $statement, string $from, string $to ): string {
		$quoted = self::identifier( $from );
		foreach ( array( 'DROP TABLE IF EXISTS ', 'CREATE TABLE ', 'INSERT INTO ' ) as $verb ) {
			if ( 0 === strpos( $statement, $verb . $quoted ) ) {
				return $verb . self::identifier( $to ) . substr( $statement, strlen( $verb . $quoted ) );
			}
		}

		return $statement;
	}

	/**
	 * Whether an `INSERT` is exactly what this format writes for `$table`: a column list of
	 * names, then rows of literals only — `NULL`, an integer, a hex literal or a quoted
	 * string. Nothing else may ride along: no `SELECT`, no function, no subquery, so a file
	 * that was edited cannot read other data into a table through a restore.
	 */
	public static function valid_insert( string $statement, string $table ): bool {
		$lines = explode( "\n", $statement );
		$head  = (string) array_shift( $lines );
		$ident = '`(?:[^`]|``)+`';
		if ( 1 !== preg_match( '/^INSERT INTO ' . preg_quote( self::identifier( $table ), '/' ) . ' \(' . $ident . '(?:,' . $ident . ')*\) VALUES$/', $head ) || array() === $lines ) {
			return false;
		}

		$last = count( $lines ) - 1;
		foreach ( $lines as $i => $line ) {
			$end = substr( $line, -1 );
			if ( ( $i === $last ? ';' : ',' ) !== $end || ! self::valid_row( (string) substr( $line, 0, -1 ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a `CREATE TABLE` is a plain definition of `$table`: columns, keys and table
	 * options, its foreign keys referencing only tables of the same backup. Refused: a copy
	 * of another table (`SELECT`, `TABLE`, `VALUES ROW`, `LIKE`), files or connections
	 * outside the database (`DATA DIRECTORY`, `INDEX DIRECTORY`, `CONNECTION`, `UNION`,
	 * {@see self::REMOTE_ENGINES}), an `ENGINE` not written as a bare name, comments, and
	 * file functions.
	 *
	 * The line that closes the column list (`) ENGINE=…`) ends the definition, except for a
	 * partitioned table: the server writes its partition clause on the lines after it —
	 * MySQL inside a `/*!50100 … *\/` comment, MariaDB bare — and only lines of that clause
	 * may follow. The keyword screen covers them like every other line.
	 *
	 * @param array<string,int> $listed The backup's tables.
	 */
	public static function valid_create( string $statement, string $table, array $listed ): bool {
		$lines = explode( "\n", $statement );
		if ( count( $lines ) < 3 || 'CREATE TABLE ' . self::identifier( $table ) . ' (' !== $lines[0] ) {
			return false;
		}
		$close = null;
		foreach ( $lines as $i => $line ) {
			if ( $i > 0 && ')' === substr( $line, 0, 1 ) ) {
				$close = $i;
				break;
			}
		}
		if ( null === $close ) {
			return false;
		}
		foreach ( array_slice( $lines, $close + 1 ) as $line ) {
			if ( 1 !== preg_match( self::PARTITION_LINE, $line ) ) {
				return false;
			}
		}

		if ( 0 < (int) preg_match_all( '/REFERENCES `((?:[^`]|``)+)`/', $statement, $matches ) ) {
			foreach ( $matches[1] as $referenced ) {
				if ( ! isset( $listed[ str_replace( '``', '`', $referenced ) ] ) ) {
					return false;
				}
			}
		}

		// Keywords are looked for outside quoted text and names, so a column comment that
		// happens to say "select" is not a reason to refuse.
		$bare = self::bare_definition( $statement );
		if ( null === $bare || false !== strpos( (string) substr( $bare, 0, -1 ), ';' ) ) {
			return false;
		}

		// `TABLE` once, in `CREATE TABLE`: a second one is a query copying another table.
		// `VALUES` only in a partition's `VALUES LESS THAN` or `VALUES IN`.
		if ( 1 !== preg_match_all( '/\bTABLE\b/i', $bare ) || 1 === preg_match( '/\b(?:SELECT|LIKE|UNION|CONNECTION|FEDERATED|LOAD_FILE|OUTFILE|DUMPFILE|DIRECTORY)\b|\bVALUES\b(?!\s*(?:LESS|IN)\b)/i', $bare ) ) {
			return false;
		}

		// Every `ENGINE` names its engine bare, so the list below sees each one.
		$engines = preg_match_all( '/\bENGINE\s*=\s*([A-Za-z_][A-Za-z0-9_]*)(?![A-Za-z0-9_$\x80-\xff])/i', $bare, $named );
		if ( preg_match_all( '/\bENGINE\b/i', $bare ) !== $engines ) {
			return false;
		}

		return array() === array_intersect( array_map( 'strtoupper', $named[1] ), self::REMOTE_ENGINES );
	}

	/**
	 * The statement as the keyword screen reads it: quoted strings and names emptied
	 * (`''`, ` `` `), each version comment's `/*!NNNNN` and `*\/` turned into spaces. Null
	 * for anything else that is not code: a comment (`/* *\/`, `#`, `-- `), a `"` string
	 * (the server writes none in a definition, and under `ANSI_QUOTES` it is a name), an
	 * unterminated quote, or a version comment that is nested, unclosed or holds `*\/`
	 * inside a quoted string.
	 *
	 * One pass in the server's order, so a quote inside a comment is never paired with one
	 * outside it. The text of a version comment is read as code — the server runs it — and
	 * because no `*\/` may hide in its quotes, the comment ends at the same place whether
	 * the server runs it or skips it.
	 */
	private static function bare_definition( string $statement ): ?string {
		$length  = strlen( $statement );
		$bare    = '';
		$version = false;
		$i       = 0;
		while ( $i < $length ) {
			$char = $statement[ $i ];
			$next = $statement[ $i + 1 ] ?? '';
			if ( "'" === $char || '`' === $char ) {
				$end = self::quoted_end( $statement, $i );
				if ( null === $end || ( $version && false !== strpos( (string) substr( $statement, $i, $end - $i ), '*/' ) ) ) {
					return null;
				}
				$bare .= $char . $char;
				$i     = $end;
				continue;
			}
			if ( '"' === $char || '#' === $char || ( '-' === $char && '-' === $next && ( $i + 2 >= $length || ord( $statement[ $i + 2 ] ) <= 32 ) ) ) {
				return null;
			}
			if ( '/' === $char && '*' === $next ) {
				if ( $version || 1 !== preg_match( '~\G/\*!\d{5}\s~', $statement, $unused, 0, $i ) ) {
					return null;
				}
				$version = true;
				$bare   .= ' ';
				$i      += 8;
				continue;
			}
			if ( '*' === $char && '/' === $next ) {
				if ( ! $version ) {
					return null;
				}
				$version = false;
				$bare   .= ' ';
				$i      += 2;
				continue;
			}
			$bare .= $char;
			++$i;
		}

		return $version ? null : $bare;
	}

	/**
	 * Where the string or name opening at `$at` ends (just past its closing quote), or null
	 * when it never does. A string skips `\x` and `''`, a name ` `` `.
	 */
	private static function quoted_end( string $statement, int $at ): ?int {
		$quote  = $statement[ $at ];
		$length = strlen( $statement );
		$i      = $at + 1;
		while ( $i < $length ) {
			$char = $statement[ $i ];
			if ( "'" === $quote && '\\' === $char ) {
				$i += 2;
				continue;
			}
			if ( $quote === $char ) {
				$following = $statement[ $i + 1 ] ?? '';
				if ( $following !== $quote ) {
					return $i + 1;
				}
				$i += 2;
				continue;
			}
			++$i;
		}

		return null;
	}

	/**
	 * One row without its trailing `,` or `;`: `(v,v,…)` of literals — `NULL`, a number
	 * (`12`, `-0.5`, `1.5e-7`: mysqldump writes decimals and floats bare), a hex literal or
	 * a quoted string.
	 */
	public static function valid_row( string $row ): bool {
		return null !== self::scan_row( $row, false );
	}

	/**
	 * The values of a valid row, the way a walk's cursor holds them: `NULL` as null, a
	 * number as written, a hex literal as its digits, a string unescaped. Null for a row
	 * {@see self::valid_row()} refuses.
	 *
	 * @return array<int,string|null>|null
	 */
	public static function row_values( string $row ): ?array {
		return self::scan_row( $row, true );
	}

	/**
	 * Scan one row — a linear scan rather than a pattern, so a cell of many megabytes cannot
	 * run a regular expression out of its limits.
	 *
	 * @return array<int,string|null>|null Its values when `$decode`, else an empty array; null when it is not a row of literals.
	 */
	private static function scan_row( string $row, bool $decode ): ?array {
		$length = strlen( $row );
		if ( $length < 3 || '(' !== $row[0] ) {
			return null;
		}

		$values = array();
		$i      = 1;
		while ( true ) {
			$start = $i;
			if ( 0 === substr_compare( $row, 'NULL', $i, 4 ) ) {
				$i    += 4;
				$value = null;
			} elseif ( "'" === $row[ $i ] ) {
				++$i;
				while ( true ) {
					$j = $i + strcspn( $row, "'\\", $i );
					if ( $j >= $length ) {
						return null;
					}
					if ( '\\' === $row[ $j ] ) {
						$i = $j + 2;
						continue;
					}
					$i = $j + 1;
					break;
				}
				$value = $decode ? self::unescape( (string) substr( $row, $start + 1, $i - $start - 2 ) ) : null;
			} elseif ( 0 === substr_compare( $row, '0x', $i, 2 ) ) {
				$digits = strspn( $row, '0123456789abcdefABCDEF', $i + 2 );
				if ( 0 === $digits ) {
					return null;
				}
				$i    += 2 + $digits;
				$value = $decode ? (string) substr( $row, $start + 2, $digits ) : null;
			} else {
				$i += self::number_length( $row, $i );
				if ( $i === $start ) {
					return null;
				}
				$value = $decode ? (string) substr( $row, $start, $i - $start ) : null;
			}
			if ( $decode ) {
				$values[] = $value;
			}

			if ( $i >= $length ) {
				return null;
			}
			if ( ',' === $row[ $i ] ) {
				++$i;
				if ( $i >= $length ) {
					return null;
				}
				continue;
			}

			return ')' === $row[ $i ] && $i === $length - 1 ? $values : null;
		}
	}

	/** The length of the number starting at `$at` — `-12`, `0.5`, `1.5e-7` — or 0. */
	private static function number_length( string $row, int $at ): int {
		$i      = $at + ( '-' === $row[ $at ] ? 1 : 0 );
		$digits = strspn( $row, '0123456789', $i );
		if ( 0 === $digits ) {
			return 0;
		}
		$i += $digits;
		if ( '.' === ( $row[ $i ] ?? '' ) ) {
			$fraction = strspn( $row, '0123456789', $i + 1 );
			if ( 0 === $fraction ) {
				return 0;
			}
			$i += 1 + $fraction;
		}
		if ( 'e' === ( $row[ $i ] ?? '' ) || 'E' === ( $row[ $i ] ?? '' ) ) {
			$sign     = '-' === ( $row[ $i + 1 ] ?? '' ) || '+' === ( $row[ $i + 1 ] ?? '' ) ? 1 : 0;
			$exponent = strspn( $row, '0123456789', $i + 1 + $sign );
			if ( 0 === $exponent ) {
				return 0;
			}
			$i += 1 + $sign + $exponent;
		}

		return $i - $at;
	}

	/** A quoted string's content as the server reads it. */
	private static function unescape( string $text ): string {
		if ( false === strpos( $text, '\\' ) ) {
			return $text;
		}

		return (string) preg_replace_callback(
			'/\\\\(.)/s',
			static function ( array $found ): string {
				$map = array(
					'0' => "\0",
					'b' => "\x08",
					'n' => "\n",
					'r' => "\r",
					't' => "\t",
					'Z' => "\x1a",
					// The server keeps these two escaped outside a pattern.
					'%' => '\\%',
					'_' => '\\_',
				);

				return $map[ $found[1] ] ?? $found[1];
			},
			$text
		);
	}

	/** Whether a statement is a session statement the file may carry. */
	public static function is_session_statement( string $statement ): bool {
		return 1 === preg_match( '/^SET (?:@OLD_[A-Z_]+=@@[A-Z_]+|[A-Z_]+=@OLD_[A-Z_]+|' . implode( '|', self::SESSION_KEYS ) . ')\b[^;]*;$/', $statement );
	}

	/**
	 * Split an `INSERT` whose text is longer than `$limit` bytes into several, between rows.
	 * A single row longer than the limit stays a statement of its own: the server decides.
	 *
	 * @return string[]
	 */
	public static function split_insert( string $statement, int $limit ): array {
		if ( strlen( $statement ) <= $limit ) {
			return array( $statement );
		}

		$lines = explode( "\n", $statement );
		$head  = array_shift( $lines ) . "\n";
		$parts = array();
		$rows  = array();
		$size  = strlen( $head );
		foreach ( $lines as $line ) {
			$row = rtrim( $line, ',;' );
			if ( array() !== $rows && $size + strlen( $row ) + 2 > $limit ) {
				$parts[] = $head . implode( ",\n", $rows ) . ';';
				$rows    = array();
				$size    = strlen( $head );
			}
			$rows[] = $row;
			$size  += strlen( $row ) + 2;
		}
		if ( array() !== $rows ) {
			$parts[] = $head . implode( ",\n", $rows ) . ';';
		}

		return $parts;
	}

	/**
	 * The session statements of a header that are the ones this format writes, so an
	 * edited file cannot run anything else through them.
	 *
	 * @param string[] $session
	 * @return string[]
	 */
	private static function valid_session( array $session ): array {
		return array_values(
			array_filter(
				$session,
				static function ( string $line ): bool {
					return 1 === preg_match( "/^SET (?:NAMES [a-z0-9_]+|TIME_ZONE='[^'\\\\]*'|FOREIGN_KEY_CHECKS=0|UNIQUE_CHECKS=0|SQL_MODE='NO_AUTO_VALUE_ON_ZERO');$/i", $line );
				}
			)
		);
	}

	/** A value safe on one comment line. */
	private static function comment( string $value ): string {
		return str_replace( array( "\r", "\n" ), ' ', $value );
	}
}
