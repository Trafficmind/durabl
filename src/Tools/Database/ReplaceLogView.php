<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A replacement's log as the Replacement log dialog shows it (TM-3009). The log stores
 * what happened as data ({@see ReplaceStore::append_log()}); the sentences are written
 * here, when it is read, in the language of whoever opens it — as {@see BackupLogView}
 * does for a backup.
 */
final class ReplaceLogView {

	/** Skipped cells listed by name; the rest are counted. */
	private const LISTED = 100;

	/**
	 * One event as `{at, event, details[]}`.
	 *
	 * @param array{at:string,code:string,data:array<string,mixed>} $event
	 * @return array{at:string,event:string,details:string[]}
	 */
	public static function present( array $event ): array {
		$data = $event['data'];
		switch ( $event['code'] ) {
			case 'started':
				$title   = __( 'Replacement started', 'durabl' );
				$details = self::started( $data );
				break;
			case 'applied':
				$title   = __( 'Replacement finished', 'durabl' );
				$details = self::outcome( $data );
				break;
			case 'failed':
				$title   = __( 'The database search-and-replace operation failed', 'durabl' );
				$details = array_merge(
					array(
						(string) ( $data['error'] ?? '' ),
						__( 'The cells changed before the failure can be undone', 'durabl' ),
					),
					self::outcome( $data )
				);
				break;
			case 'undone':
				$title   = __( 'Undone', 'durabl' );
				$details = self::undone( $data );
				break;
			case 'undo_failed':
				$title   = __( 'The database replacement could not be undone', 'durabl' );
				$details = array( self::by( $data ), (string) ( $data['error'] ?? '' ) );
				break;
			case 'restore_started':
				$title   = __( 'Backup restore started', 'durabl' );
				$details = array( self::by( $data ), self::backup( $data ) );
				break;
			case 'restored':
				$title   = __( 'Backup restored', 'durabl' );
				$details = array( self::by( $data ), self::backup( $data ) );
				break;
			default:
				$title   = (string) $event['code'];
				$details = array();
		}

		$non_empty = static function ( string $detail ): bool {
			return '' !== $detail;
		};

		return array(
			'at'      => $event['at'],
			'event'   => $title,
			'details' => array_values( array_filter( $details, $non_empty ) ),
		);
	}

	/**
	 * What the replacement was asked to do.
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private static function started( array $data ): array {
		$flags = array();
		foreach (
			array(
				'match_case'  => __( 'Match case', 'durabl' ),
				'whole_words' => __( 'Whole words only', 'durabl' ),
				'regex'       => __( 'Regular expression', 'durabl' ),
				'serialized'  => __( 'Handle serialized data', 'durabl' ),
			) as $flag => $label
		) {
			if ( ! empty( $data[ $flag ] ) ) {
				$flags[] = $label;
			}
		}

		$tables  = $data['tables'] ?? 'all';
		$columns = $data['columns'] ?? 'all';

		return array(
			self::by( $data ),
			/* translators: %s: the text searched for. */
			sprintf( __( 'Find: %s', 'durabl' ), (string) ( $data['find'] ?? '' ) ),
			/* translators: %s: the replacement text. */
			sprintf( __( 'Replace with: %s', 'durabl' ), (string) ( $data['replace'] ?? '' ) ),
			/* translators: %s: comma-separated option names. */
			sprintf( __( 'Options: %s', 'durabl' ), array() !== $flags ? implode( ', ', $flags ) : __( 'None', 'durabl' ) ),
			/* translators: %s: comma-separated table names, or "All tables". */
			sprintf( __( 'Tables: %s', 'durabl' ), 'all' === $tables ? __( 'All tables', 'durabl' ) : implode( ', ', (array) $tables ) ),
			/* translators: %s: comma-separated column names, or "All text columns". */
			sprintf( __( 'Columns: %s', 'durabl' ), 'all' === $columns ? __( 'All text columns', 'durabl' ) : implode( ', ', (array) $columns ) ),
			/* translators: %s: number of rows read at a time. */
			sprintf( __( 'Rows per batch: %s', 'durabl' ), number_format_i18n( (int) ( $data['batch'] ?? 0 ) ) ),
			null !== ( $data['backup'] ?? null )
				? __( 'A safety backup of the affected tables is taken first', 'durabl' )
				: __( 'No backup taken', 'durabl' ),
		);
	}

	/**
	 * What a replacement did: per table, the cells left alone, the tables left out.
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private static function outcome( array $data ): array {
		$details = array();

		$started  = strtotime( (string) ( $data['started_at'] ?? '' ) . ' UTC' );
		$finished = strtotime( (string) ( $data['finished_at'] ?? '' ) . ' UTC' );
		if ( false !== $started && false !== $finished ) {
			/* translators: %s: how long the replacement took, e.g. "2 mins". */
			$details[] = sprintf( __( 'Took %s', 'durabl' ), human_time_diff( $started, max( $started + 1, $finished ) ) );
		}
		if ( null !== ( $data['backup'] ?? null ) ) {
			/* translators: %s: backup id. */
			$details[] = sprintf( __( 'Safety backup %s', 'durabl' ), (string) $data['backup'] );
		}

		foreach ( (array) ( $data['tables'] ?? array() ) as $table ) {
			$scanned   = (int) ( $table['scanned'] ?? 0 );
			$cells     = (int) ( $table['cells'] ?? 0 );
			$details[] = sprintf(
				/* translators: 1: table name, 2: "N rows read", 3: "N cells changed". */
				__( '%1$s: %2$s, %3$s', 'durabl' ),
				(string) ( $table['name'] ?? '' ),
				/* translators: %s: number of rows. */
				sprintf( _n( '%s row read', '%s rows read', $scanned, 'durabl' ), number_format_i18n( $scanned ) ),
				/* translators: %s: number of cells. */
				sprintf( _n( '%s cell changed', '%s cells changed', $cells, 'durabl' ), number_format_i18n( $cells ) )
			);
		}

		return array_merge( $details, self::skipped( (array) ( $data['skipped'] ?? array() ) ), self::keyless( (array) ( $data['keyless'] ?? array() ) ) );
	}

	/**
	 * What an Undo did.
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private static function undone( array $data ): array {
		return array_merge(
			array(
				self::by( $data ),
				sprintf(
					/* translators: %s: number of cells. */
					_n( '%s cell reverted', '%s cells reverted', (int) ( $data['reverted'] ?? 0 ), 'durabl' ),
					number_format_i18n( (int) ( $data['reverted'] ?? 0 ) )
				),
				(int) ( $data['unchanged'] ?? 0 ) > 0
					? sprintf(
						/* translators: %s: number of cells. */
						_n( '%s cell already held its earlier value', '%s cells already held their earlier value', (int) $data['unchanged'], 'durabl' ),
						number_format_i18n( (int) $data['unchanged'] )
					)
					: '',
			),
			self::skipped( (array) ( $data['skipped'] ?? array() ) )
		);
	}

	/**
	 * The cells left alone, by name while there are few.
	 *
	 * @param array<string,mixed> $skipped {count, sample}
	 * @return string[]
	 */
	private static function skipped( array $skipped ): array {
		$count = (int) ( $skipped['count'] ?? 0 );
		if ( 0 === $count ) {
			return array();
		}

		/* translators: %s: number of cells. */
		$lines = array( sprintf( _n( '%s cell skipped', '%s cells skipped', $count, 'durabl' ), number_format_i18n( $count ) ) );
		foreach ( array_slice( (array) ( $skipped['sample'] ?? array() ), 0, self::LISTED ) as $cell ) {
			$lines[] = sprintf(
				/* translators: 1: table name, 2: row key, 3: column name, 4: why the cell was skipped. */
				__( '%1$s #%2$s %3$s: %4$s', 'durabl' ),
				(string) ( $cell['table'] ?? '' ),
				(string) ( $cell['row'] ?? '' ),
				(string) ( $cell['column'] ?? '' ),
				self::reason( (string) ( $cell['reason'] ?? '' ) )
			);
		}
		if ( $count > self::LISTED ) {
			/* translators: %s: number of cells not listed. */
			$lines[] = sprintf( __( 'And %s more', 'durabl' ), number_format_i18n( $count - self::LISTED ) );
		}

		return $lines;
	}

	/**
	 * The tables left out for having no key.
	 *
	 * @param string[] $tables
	 * @return string[]
	 */
	private static function keyless( array $tables ): array {
		if ( array() === $tables ) {
			return array();
		}

		/* translators: %s: comma-separated table names. */
		return array( sprintf( __( 'Skipped, no primary key: %s', 'durabl' ), implode( ', ', $tables ) ) );
	}

	/** Why a cell was left alone, as a sentence. */
	private static function reason( string $code ): string {
		switch ( $code ) {
			case ReplaceRunner::CHANGED_MEANWHILE:
				return __( 'The value changed during processing', 'durabl' );
			case ReplaceRunner::TOO_LONG:
				return __( 'The replacement value exceeds the column length limit', 'durabl' );
			case ReplaceRunner::WRITE_FAILED:
				return __( 'The database rejected the change', 'durabl' );
			case ReplacePattern::INVALID_TEXT:
				return __( 'The value is not valid UTF-8 text', 'durabl' );
			case ReplacePattern::PATTERN_ERROR:
				return __( 'The regular expression could not process this value', 'durabl' );
			case SerializedText::UNREADABLE:
				return __( 'Serialized data could not be read', 'durabl' );
			case SerializedText::CUSTOM:
				return __( 'This serialized object uses a custom format', 'durabl' );
			case SerializedText::LIMITS:
				return __( 'Serialized data exceeds the supported size or nesting depth', 'durabl' );
			default:
				return $code;
		}
	}

	/**
	 * Who did it.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function by( array $data ): string {
		$name = (string) ( $data['by'] ?? '' );

		/* translators: %s: a user's login name. */
		return '' !== $name ? sprintf( __( 'By %s', 'durabl' ), $name ) : '';
	}

	/**
	 * The backup named in an event.
	 *
	 * @param array<string,mixed> $data
	 */
	private static function backup( array $data ): string {
		/* translators: %s: backup id. */
		return sprintf( __( 'Backup %s', 'durabl' ), (string) ( $data['backup'] ?? '' ) );
	}
}
