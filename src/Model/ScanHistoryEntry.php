<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * What one complete scan run scanned, kept after retention removes the run itself.
 */
class ScanHistoryEntry extends Model {

	/** @var int */
	public $id;
	/** @var int */
	public $run_id;
	/** @var string UTC, `Y-m-d H:i:s`. */
	public $finished_at;
	/** @var int */
	public $scanned_files;

	public function __construct( int $id, int $run_id, string $finished_at, int $scanned_files ) {
		$this->id            = $id;
		$this->run_id        = $run_id;
		$this->finished_at   = $finished_at;
		$this->scanned_files = $scanned_files;
	}

	public static function table_suffix(): string {
		return 'scan_history';
	}

	/**
	 * Column → wpdb format map for a partial UPDATE.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'run_id'        => '%d',
			'finished_at'   => '%s',
			'scanned_files' => '%d',
		);
	}

	/**
	 * Hydrate an entry from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(int) $row['run_id'],
			(string) $row['finished_at'],
			(int) $row['scanned_files']
		);
	}

	/**
	 * Serialises the entry for JSON output: the run, its finish as a Unix timestamp and its
	 * file count.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'run_id'        => $this->run_id,
			'finished_at'   => (int) strtotime( $this->finished_at . ' UTC' ),
			'scanned_files' => $this->scanned_files,
		);
	}
}
