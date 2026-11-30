<?php

namespace Durabl\Plugin\Tools\Database;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * The files of the database backups (TM-3009), all in {@see BackupDirectory}.
 *
 * **The folder is the source of truth, not a table.** Each backup is its data file
 * (`<id>.sql.gz` or `<id>.sql`), its manifest (`<id>.json`) and its log
 * (`<id>.log.jsonl`); the list is whatever manifests the folder holds, so "Rescan
 * folder" simply reads them again, and a restore — which rewrites the database — can
 * never take the list of backups with it. For the same reason the state of the database
 * operation in progress is a file here ({@see self::read_state()}), never an option: a
 * restore replaces the options table under the very step reading its own checkpoint.
 *
 * Ids carry a 64-bit random part, so neither a data file nor a manifest can be fetched by
 * guessing its name on a server that serves the folder.
 */
final class BackupStore {

	/** A backup id: `<YYYYmmdd>-<HHMMSS>-<16 hex>`. */
	public const ID_PATTERN = '/^\d{8}-\d{6}-[0-9a-f]{16}$/';

	public const TYPE_MANUAL    = 'manual';
	public const TYPE_SCHEDULED = 'scheduled';
	public const TYPE_SAFETY    = 'safety';
	public const TYPE_UPLOADED  = 'uploaded';

	/** The state files this store keeps beside the backups. */
	public const STATE_OPERATION = 'operation';
	public const STATE_LAST      = 'last-operation';

	/** What a state file opens with, so the web server never serves its content. */
	private const PHP_GUARD = "<?php exit; ?>\n";

	/** Mint a fresh id. */
	public static function new_id(): string {
		return gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 8 ) );
	}

	public static function valid_id( string $id ): bool {
		return 1 === preg_match( self::ID_PATTERN, $id );
	}

	/** The backup directory, created on first use; null when it cannot be. */
	public function dir(): ?string {
		return BackupDirectory::ensure();
	}

	/** Absolute path of a file in the directory. */
	public function path( string $name ): string {
		return BackupDirectory::root() . '/' . basename( $name );
	}

	/**
	 * Every backup the folder holds, newest first. A manifest whose data file is gone is
	 * left out — there is nothing to restore or download.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function all(): array {
		$dir = BackupDirectory::root();
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$backups = array();
		foreach ( (array) glob( $dir . '/*.json' ) as $file ) {
			$id = basename( (string) $file, '.json' );
			if ( ! self::valid_id( $id ) ) {
				continue;
			}
			$manifest = $this->find( $id );
			if ( null !== $manifest ) {
				$backups[] = $manifest;
			}
		}

		usort(
			$backups,
			static function ( array $a, array $b ): int {
				return 0 !== strcmp( $b['created_at'], $a['created_at'] ) ? strcmp( $b['created_at'], $a['created_at'] ) : strcmp( $b['id'], $a['id'] );
			}
		);

		return $backups;
	}

	/**
	 * One backup's manifest, or null when there is no such backup (or its data file is gone).
	 *
	 * @return array<string,mixed>|null
	 */
	public function find( string $id ): ?array {
		if ( ! self::valid_id( $id ) ) {
			return null;
		}

		$manifest = $this->read_json( $this->path( $id . '.json' ) );
		if ( null === $manifest || ( $manifest['id'] ?? '' ) !== $id || ! is_string( $manifest['file'] ?? null ) ) {
			return null;
		}
		if ( 1 !== preg_match( '/^' . preg_quote( $id, '/' ) . '\.sql(?:\.gz)?$/', $manifest['file'] ) || ! is_file( $this->path( $manifest['file'] ) ) ) {
			return null;
		}

		return $manifest;
	}

	/**
	 * Write a backup's manifest.
	 *
	 * @param array<string,mixed> $manifest
	 */
	public function save( array $manifest ): bool {
		return $this->write_json( $this->path( $manifest['id'] . '.json' ), $manifest );
	}

	/** Remove a backup: its data file, manifest and log. */
	public function delete( string $id ): bool {
		if ( ! self::valid_id( $id ) ) {
			return false;
		}

		$deleted = false;
		foreach ( array( '.sql.gz', '.sql', '.json', '.log.jsonl' ) as $suffix ) {
			$file = $this->path( $id . $suffix );
			if ( is_file( $file ) ) {
				$deleted = @unlink( $file ) || $deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Add an event to a backup's log.
	 *
	 * @param array<string,mixed> $data
	 */
	public function append_log( string $id, string $code, array $data = array() ): void {
		if ( ! self::valid_id( $id ) ) {
			return;
		}

		$line = wp_json_encode(
			array(
				'at'   => gmdate( 'Y-m-d H:i:s' ),
				'code' => $code,
				'data' => $data,
			)
		);
		if ( false !== $line ) {
			@file_put_contents( $this->path( $id . '.log.jsonl' ), $line . "\n", FILE_APPEND | LOCK_EX );
		}
	}

	/**
	 * A backup's log, oldest first.
	 *
	 * @return array<int,array{at:string,code:string,data:array<string,mixed>}>
	 */
	public function log( string $id ): array {
		if ( ! self::valid_id( $id ) ) {
			return array();
		}

		$text = @file_get_contents( $this->path( $id . '.log.jsonl' ) );
		if ( ! is_string( $text ) ) {
			return array();
		}

		$events = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$event = json_decode( $line, true );
			if ( is_array( $event ) && is_string( $event['at'] ?? null ) && is_string( $event['code'] ?? null ) ) {
				$events[] = array(
					'at'   => $event['at'],
					'code' => $event['code'],
					'data' => is_array( $event['data'] ?? null ) ? $event['data'] : array(),
				);
			}
		}

		return $events;
	}

	/**
	 * A state file ({@see self::STATE_OPERATION}, {@see self::STATE_LAST}), or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function read_state( string $name ): ?array {
		return $this->read_json( $this->state_path( $name ) );
	}

	/**
	 * Write a state file, or remove it with null. Written to a temporary file and renamed
	 * over, so a reader never sees half of it.
	 *
	 * @param array<string,mixed>|null $state
	 */
	public function write_state( string $name, ?array $state ): bool {
		$file = $this->state_path( $name );
		if ( null === $state ) {
			return ! is_file( $file ) || @unlink( $file );
		}

		return $this->write_json( $file, $state );
	}

	/**
	 * Another JSON file of the folder by its name, or null when it is missing or unreadable.
	 *
	 * @return array<string,mixed>|null
	 */
	public function read_file( string $name ): ?array {
		return $this->read_json( $this->path( $name ) );
	}

	/**
	 * Write another JSON file of the folder, by its name.
	 *
	 * @param array<string,mixed> $value
	 */
	public function write_file( string $name, array $value ): bool {
		return $this->write_json( $this->path( $name ), $value );
	}

	/**
	 * A state file's path. Its name is fixed, unlike a backup's, so it is a PHP file that
	 * exits before its JSON: a server that serves the folder despite its guards runs it and
	 * answers nothing, instead of handing out the id of the backup in progress.
	 */
	private function state_path( string $name ): string {
		return $this->path( $name . '.php' );
	}

	/**
	 * The files the folder holds that no backup owns: unfinished data files, unpacked or
	 * staged copies and upload parts — with their age, for the sweep.
	 *
	 * @return array<string,int> Path → modification time.
	 */
	public function leftovers(): array {
		$dir = BackupDirectory::root();
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$found = array();
		foreach ( array( '*.part', '*.unpacked', '*.upload', '*.repack' ) as $pattern ) {
			foreach ( (array) glob( $dir . '/' . $pattern ) as $file ) {
				$found[ (string) $file ] = (int) @filemtime( (string) $file );
			}
		}

		return $found;
	}

	/**
	 * A JSON file as an array, or null when it is missing or unreadable.
	 *
	 * @return array<string,mixed>|null
	 */
	private function read_json( string $file ): ?array {
		if ( ! is_file( $file ) ) {
			return null;
		}

		$text = @file_get_contents( $file );
		if ( is_string( $text ) && 0 === strpos( $text, self::PHP_GUARD ) ) {
			$text = substr( $text, strlen( self::PHP_GUARD ) );
		}
		$value = is_string( $text ) ? json_decode( $text, true ) : null;

		return is_array( $value ) ? $value : null;
	}

	/**
	 * Write a JSON file through a temporary file renamed over it.
	 *
	 * @param array<string,mixed> $value
	 */
	private function write_json( string $file, array $value ): bool {
		if ( null === $this->dir() ) {
			return false;
		}

		$json = wp_json_encode( $value );
		if ( false === $json ) {
			return false;
		}

		if ( '.php' === substr( $file, -4 ) ) {
			$json = self::PHP_GUARD . $json;
		}
		$temp = $file . '.' . bin2hex( random_bytes( 4 ) ) . '.tmp';
		if ( false === @file_put_contents( $temp, $json, LOCK_EX ) ) {
			return false;
		}
		if ( ! @rename( $temp, $file ) ) {
			@unlink( $temp );

			return false;
		}

		return true;
	}
}
