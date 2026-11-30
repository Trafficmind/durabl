<?php

namespace Durabl\Plugin\Tools\Database;

use Durabl\Plugin\Tools\Filesystem\Stream;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged

/**
 * The files of Find and replace (Tools → Database, TM-3009), beside the backups in
 * {@see BackupDirectory} — files rather than options for the reason the backups are:
 * they outlive a restore of the database, and a Change history entry is what lets a
 * replacement be undone after one.
 *
 * - `replace-<id>.json` — one Change history entry: what was replaced, by whom, the
 *   outcome, the safety backup taken first and the key layout of every table it wrote.
 * - `replace-<id>.journal` — every cell the replacement changed, its value before and
 *   after, as length-prefixed gzip frames ({@see self::FRAME_HEAD}). Undo replays it.
 * - `replace-<id>.log.jsonl` — its log, as data: the sentences are
 *   {@see ReplaceLogView}'s.
 * - `preview-<16 hex>.jsonl` with `preview-<16 hex>.idx` — every match of the last
 *   preview, one JSON line per cell, and the byte offset of every
 *   {@see self::PAGE_SIZE}-th line as fixed-width decimals, so one page is one `fseek()`.
 *   Only the last preview is kept; its summary is the `replace-preview` state file.
 */
class ReplaceStore {

	public const STATUS_RUNNING  = 'running';
	public const STATUS_APPLIED  = 'applied';
	public const STATUS_FAILED   = 'failed';
	public const STATUS_UNDONE   = 'undone';
	public const STATUS_RESTORED = 'restored';

	/** The state file holding the last preview's summary. */
	public const STATE_PREVIEW = 'replace-preview';

	/** Matches per page of "Show all matches". */
	public const PAGE_SIZE = 50;

	/** One index entry: an offset as 12 decimal digits and a newline. */
	public const INDEX_ENTRY = 13;

	/** Bytes before each journal frame: its length, `pack( 'N' )`. */
	public const FRAME_HEAD = 4;

	/** A preview id. */
	private const PREVIEW_PATTERN = '/^[0-9a-f]{16}$/';

	/** @var BackupStore */
	private $store;

	public function __construct( BackupStore $store ) {
		$this->store = $store;
	}

	/** The backup folder, created on first use; null when it cannot be. */
	public function dir(): ?string {
		return $this->store->dir();
	}

	/**
	 * One Change history entry, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function find( string $id ): ?array {
		if ( ! BackupStore::valid_id( $id ) ) {
			return null;
		}
		$entry = $this->store->read_file( 'replace-' . $id . '.json' );

		return null !== $entry && ( $entry['id'] ?? '' ) === $id ? $entry : null;
	}

	/**
	 * Write a Change history entry.
	 *
	 * @param array<string,mixed> $entry
	 */
	public function save( array $entry ): bool {
		return BackupStore::valid_id( (string) $entry['id'] ) && $this->store->write_file( 'replace-' . $entry['id'] . '.json', $entry );
	}

	/** Remove an entry with its journal and log: a replacement that never started. */
	public function delete( string $id ): void {
		if ( ! BackupStore::valid_id( $id ) ) {
			return;
		}
		foreach ( array( '.json', '.journal', '.log.jsonl' ) as $suffix ) {
			$file = $this->store->path( 'replace-' . $id . $suffix );
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
		}
	}

	/**
	 * Every entry, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function all(): array {
		$dir = BackupDirectory::root();
		if ( ! is_dir( $dir ) ) {
			return array();
		}

		$entries = array();
		foreach ( (array) glob( $dir . '/replace-*.json' ) as $file ) {
			// The pattern above guarantees the prefix, so the rest is a string, '' at the least.
			$entry = $this->find( (string) substr( basename( (string) $file, '.json' ), strlen( 'replace-' ) ) );
			if ( null !== $entry ) {
				$entries[] = $entry;
			}
		}

		usort(
			$entries,
			static function ( array $a, array $b ): int {
				return 0 !== strcmp( (string) $b['created_at'], (string) $a['created_at'] ) ? strcmp( (string) $b['created_at'], (string) $a['created_at'] ) : strcmp( (string) $b['id'], (string) $a['id'] );
			}
		);

		return $entries;
	}

	/** The journal of a replacement. */
	public function journal_path( string $id ): string {
		return $this->store->path( 'replace-' . $id . '.journal' );
	}

	/**
	 * Add an event to a replacement's log.
	 *
	 * @param array<string,mixed> $data
	 */
	public function append_log( string $id, string $code, array $data = array() ): void {
		if ( ! BackupStore::valid_id( $id ) ) {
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
			@file_put_contents( $this->store->path( 'replace-' . $id . '.log.jsonl' ), $line . "\n", FILE_APPEND | LOCK_EX );
		}
	}

	/**
	 * A replacement's log, oldest first.
	 *
	 * @return array<int,array{at:string,code:string,data:array<string,mixed>}>
	 */
	public function log( string $id ): array {
		if ( ! BackupStore::valid_id( $id ) ) {
			return array();
		}

		$text = @file_get_contents( $this->store->path( 'replace-' . $id . '.log.jsonl' ) );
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

	/** A fresh preview id. */
	public static function new_preview_id(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	public static function valid_preview_id( string $id ): bool {
		return 1 === preg_match( self::PREVIEW_PATTERN, $id );
	}

	/** The match list of a preview. */
	public function preview_path( string $id ): string {
		return $this->store->path( 'preview-' . $id . '.jsonl' );
	}

	/** The page index of a preview's match list. */
	public function index_path( string $id ): string {
		return $this->store->path( 'preview-' . $id . '.idx' );
	}

	/**
	 * The last preview's summary, or null when there is none (or its match list is gone).
	 *
	 * @return array<string,mixed>|null
	 */
	public function preview(): ?array {
		$summary = $this->store->read_state( self::STATE_PREVIEW );
		if ( null === $summary || ! self::valid_preview_id( (string) ( $summary['id'] ?? '' ) ) || ! is_file( $this->preview_path( (string) $summary['id'] ) ) ) {
			return null;
		}

		return $summary;
	}

	/**
	 * Make `$summary` the last preview, dropping the files of the one it replaces.
	 *
	 * @param array<string,mixed> $summary
	 */
	public function save_preview( array $summary ): bool {
		$previous = $this->store->read_state( self::STATE_PREVIEW );
		if ( ! $this->store->write_state( self::STATE_PREVIEW, $summary ) ) {
			return false;
		}
		if ( null !== $previous && ( $previous['id'] ?? '' ) !== $summary['id'] ) {
			$this->drop_preview_files( (string) ( $previous['id'] ?? '' ) );
		}

		return true;
	}

	/** Forget the last preview and its files: applied, or replaced by a newer one. */
	public function drop_preview(): void {
		$summary = $this->store->read_state( self::STATE_PREVIEW );
		$this->store->write_state( self::STATE_PREVIEW, null );
		if ( null !== $summary ) {
			$this->drop_preview_files( (string) ( $summary['id'] ?? '' ) );
		}
	}

	/** Delete one preview's match list and index. */
	public function drop_preview_files( string $id ): void {
		if ( ! self::valid_preview_id( $id ) ) {
			return;
		}
		foreach ( array( $this->preview_path( $id ), $this->index_path( $id ) ) as $file ) {
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
		}
	}

	/**
	 * One page of a preview's matches, read from its index without reading what comes
	 * before.
	 *
	 * @return array<int,array<string,mixed>> The matches as the preview stores them.
	 */
	public function page( string $id, int $page, int $lines ): array {
		$first = ( max( 1, $page ) - 1 ) * self::PAGE_SIZE;
		if ( ! self::valid_preview_id( $id ) || $first >= $lines ) {
			return array();
		}

		$index = @fopen( $this->index_path( $id ), 'rb' );
		if ( false === $index ) {
			return array();
		}
		fseek( $index, intdiv( $first, self::PAGE_SIZE ) * self::INDEX_ENTRY );
		$offset = (int) trim( (string) Stream::read( $index, self::INDEX_ENTRY ) );
		fclose( $index );

		$handle = @fopen( $this->preview_path( $id ), 'rb' );
		if ( false === $handle ) {
			return array();
		}
		fseek( $handle, $offset );
		$matches = array();
		$count   = min( self::PAGE_SIZE, $lines - $first );
		for ( $i = 0; $i < $count; $i++ ) {
			$line = fgets( $handle );
			if ( false === $line ) {
				break;
			}
			$match = json_decode( $line, true );
			if ( is_array( $match ) ) {
				$matches[] = $match;
			}
		}
		fclose( $handle );

		return $matches;
	}

	/**
	 * Every match of a preview, one at a time — what the CSV streams.
	 *
	 * @return \Generator<int,array<string,mixed>>
	 */
	public function each_match( string $id ): \Generator {
		$handle = self::valid_preview_id( $id ) ? @fopen( $this->preview_path( $id ), 'rb' ) : false;
		if ( false === $handle ) {
			return;
		}
		try {
			while ( false !== ( $line = fgets( $handle ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition,Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				$match = json_decode( $line, true );
				if ( is_array( $match ) ) {
					yield $match;
				}
			}
		} finally {
			fclose( $handle );
		}
	}
}
