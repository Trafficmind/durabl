<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A backup's log as the Log dialog shows it (TM-3009). The log stores what happened as
 * data ({@see BackupStore::append_log()}); the sentences are written here, when it is
 * read, so they come out in the language of whoever opens it.
 */
final class BackupLogView {

	/**
	 * One event as `{at, event, details[]}`.
	 *
	 * @param array{at:string,code:string,data:array<string,mixed>} $event
	 * @return array{at:string,event:string,details:string[]}
	 */
	public static function present( array $event ): array {
		$data = $event['data'];
		switch ( $event['code'] ) {
			case 'created':
				$title   = __( 'Backup created', 'durabl' );
				$details = self::created( $data );
				break;
			case 'restored':
				$title   = __( 'Restored', 'durabl' );
				$details = self::restored( $data );
				break;
			case 'restore_failed':
				$title   = __( 'The database backup could not be restored', 'durabl' );
				$details = self::restore_failed( $data );
				break;
			case 'downloaded':
				$title   = __( 'Downloaded', 'durabl' );
				$details = array( self::by( $data ) );
				break;
			case 'uploaded':
				$title   = __( 'Uploaded', 'durabl' );
				$details = array(
					self::by( $data ),
					/* translators: %s: the uploaded file's name. */
					sprintf( __( 'File: %s', 'durabl' ), (string) ( $data['name'] ?? '' ) ),
				);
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
	 * The lines of a backup's creation.
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private static function created( array $data ): array {
		$details = array(
			! empty( $data['scheduled'] ) ? __( 'Started by the schedule', 'durabl' ) : self::by( $data ),
			self::type( (string) ( $data['type'] ?? '' ) ),
			self::reason( $data['reason'] ?? null ),
		);

		$started  = strtotime( (string) ( $data['started_at'] ?? '' ) . ' UTC' );
		$finished = strtotime( (string) ( $data['finished_at'] ?? '' ) . ' UTC' );
		if ( false !== $started && false !== $finished ) {
			/* translators: %s: how long the backup took, e.g. "2 mins". */
			$details[] = sprintf( __( 'Took %s', 'durabl' ), human_time_diff( $started, max( $started + 1, $finished ) ) );
		}

		$details[] = sprintf(
			/* translators: 1: number of tables, 2: number of rows. */
			__( '%1$s tables, %2$s rows', 'durabl' ),
			number_format_i18n( (int) ( $data['tables'] ?? 0 ) ),
			number_format_i18n( (int) ( $data['rows'] ?? 0 ) )
		);
		$details[] = sprintf(
			/* translators: 1: the file format, 2: the file's size. */
			__( '%1$s, %2$s', 'durabl' ),
			! empty( $data['compressed'] ) ? __( 'Compressed (.sql.gz)', 'durabl' ) : __( 'Plain (.sql)', 'durabl' ),
			(string) size_format( (int) ( $data['bytes'] ?? 0 ), 1 )
		);
		if ( ! empty( $data['skipped'] ) ) {
			/* translators: %s: comma-separated table names. */
			$details[] = sprintf( __( 'Structure only, no data: %s', 'durabl' ), implode( ', ', (array) $data['skipped'] ) );
		}
		if ( ! empty( $data['keyless'] ) ) {
			/* translators: %s: comma-separated table names. */
			$details[] = sprintf( __( 'Copied without a unique key, by position: %s', 'durabl' ), implode( ', ', (array) $data['keyless'] ) );
		}
		/* translators: %s: the file's SHA-256 checksum. */
		$details[] = sprintf( __( 'SHA-256 %s', 'durabl' ), (string) ( $data['sha256'] ?? '' ) );
		$details[] = self::versions( (array) ( $data['versions'] ?? array() ) );
		foreach ( (array) ( $data['warnings'] ?? array() ) as $warning ) {
			$details[] = self::warning( (array) $warning );
		}
		$details[] = __( 'Views, triggers and stored procedures are excluded from this backup', 'durabl' );

		return $details;
	}

	/**
	 * The lines of a restore from the backup.
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private static function restored( array $data ): array {
		$details = array(
			self::by( $data ),
			sprintf(
				/* translators: %s: number of tables. */
				__( '%s tables restored', 'durabl' ),
				number_format_i18n( (int) ( $data['tables'] ?? 0 ) )
			),
			null !== ( $data['safety'] ?? null )
				? __( 'A safety backup of these tables was created first', 'durabl' )
				: __( 'No safety backup was needed because none of these tables existed', 'durabl' ),
		);
		foreach ( (array) ( $data['warnings'] ?? array() ) as $warning ) {
			$details[] = self::warning( (array) $warning );
		}

		return $details;
	}

	/**
	 * The lines of a restore that failed.
	 *
	 * @param array<string,mixed> $data
	 * @return string[]
	 */
	private static function restore_failed( array $data ): array {
		return array(
			self::by( $data ),
			(string) ( $data['error'] ?? '' ),
			'' !== (string) ( $data['detail'] ?? '' )
				/* translators: %s: the database server's error message. */
				? sprintf( __( 'Server: %s', 'durabl' ), self::server_error( (string) $data['detail'] ) )
				: '',
			null !== ( $data['safety'] ?? null )
				? __( 'A safety backup was created before restoration', 'durabl' )
				: '',
		);
	}

	/**
	 * The server's error without the SQL it quotes: MySQL's "near '…'" part can carry row
	 * data — a password hash, another plugin's key — which a log meant for the screen must
	 * not show.
	 */
	private static function server_error( string $detail ): string {
		$clause = preg_split( "/ near '|; check the manual/", $detail, 2 );

		return trim( is_array( $clause ) ? (string) $clause[0] : $detail );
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

	private static function type( string $type ): string {
		$labels = array(
			BackupStore::TYPE_MANUAL    => __( 'Type: Manual', 'durabl' ),
			BackupStore::TYPE_SCHEDULED => __( 'Type: Scheduled', 'durabl' ),
			BackupStore::TYPE_SAFETY    => __( 'Type: Safety backup', 'durabl' ),
			BackupStore::TYPE_UPLOADED  => __( 'Type: Uploaded', 'durabl' ),
		);

		return $labels[ $type ] ?? '';
	}

	/**
	 * Why a safety backup was taken.
	 *
	 * @param mixed $reason
	 */
	private static function reason( $reason ): string {
		if ( ! is_array( $reason ) ) {
			return '';
		}
		if ( 'restore' === ( $reason['kind'] ?? '' ) ) {
			/* translators: %s: date and time of the backup being restored, UTC. */
			return sprintf( __( 'Taken before restoring the backup of %s UTC', 'durabl' ), (string) ( $reason['backup_created_at'] ?? '' ) );
		}
		if ( 'find_replace' === ( $reason['kind'] ?? '' ) ) {
			$tables = (int) ( $reason['tables'] ?? 0 );

			/* translators: %d: number of tables. */
			return sprintf( _n( 'Taken before Find & Replace changed %d table', 'Taken before Find & Replace changed %d tables', $tables, 'durabl' ), $tables );
		}

		return '';
	}

	/**
	 * The versions the backup was taken under.
	 *
	 * @param array<string,mixed> $versions
	 */
	private static function versions( array $versions ): string {
		return sprintf(
			/* translators: 1: Durabl version, 2: WordPress version, 3: database server version. */
			__( 'Durabl %1$s · WordPress %2$s · Database %3$s', 'durabl' ),
			(string) ( $versions['plugin'] ?? '' ),
			(string) ( $versions['core'] ?? '' ),
			(string) ( $versions['database'] ?? '' )
		);
	}

	/**
	 * One warning as a sentence.
	 *
	 * @param array<string,mixed> $warning
	 */
	private static function warning( array $warning ): string {
		switch ( $warning['code'] ?? '' ) {
			case 'table_changed':
				/* translators: %s: database table name. */
				return sprintf( __( 'Table %s changed while being copied. The backup may contain data from different points in time.', 'durabl' ), (string) ( $warning['table'] ?? '' ) );
			case 'triggers_removed':
				/* translators: %s: comma-separated table names. */
				return sprintf( __( 'The restore removed the triggers of these tables, which a backup does not hold: %s', 'durabl' ), implode( ', ', array_map( 'strval', (array) ( $warning['tables'] ?? array() ) ) ) );
			case 'theme_missing':
				/* translators: %s: theme folder name. */
				return sprintf( __( 'The restored site uses the theme %s, which is not installed. Choose a theme under Appearance.', 'durabl' ), (string) ( $warning['theme'] ?? '' ) );
			default:
				return '';
		}
	}
}
