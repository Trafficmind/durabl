<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class ScanRun extends Model {

	public const STATUS_PENDING   = 'pending';
	public const STATUS_RUNNING   = 'running';
	public const STATUS_COMPLETE  = 'complete';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_TIMED_OUT = 'timed_out';
	public const STATUS_STOPPED   = 'stopped';

	/** @var int */
	public $id;
	/** @var string */
	public $status;
	/** @var string|null */
	public $started_at;
	/** @var string|null */
	public $finished_at;
	/** @var int|null */
	public $duration;
	/** @var int */
	public $issue_count;
	/** @var int */
	public $count_critical;
	/** @var int */
	public $count_high;
	/** @var int */
	public $count_medium;
	/** @var int */
	public $count_low;
	/** @var string|null */
	public $error;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;

	public function __construct(
		int $id,
		string $status,
		?string $started_at,
		?string $finished_at,
		?int $duration,
		int $issue_count,
		int $count_critical,
		int $count_high,
		int $count_medium,
		int $count_low,
		?string $error,
		string $created_at,
		string $updated_at
	) {
		$this->id             = $id;
		$this->status         = $status;
		$this->started_at     = $started_at;
		$this->finished_at    = $finished_at;
		$this->duration       = $duration;
		$this->issue_count    = $issue_count;
		$this->count_critical = $count_critical;
		$this->count_high     = $count_high;
		$this->count_medium   = $count_medium;
		$this->count_low      = $count_low;
		$this->error          = $error;
		$this->created_at     = $created_at;
		$this->updated_at     = $updated_at;
	}

	public static function table_suffix(): string {
		return 'scan_runs';
	}

	/**
	 * Column → wpdb format map for a partial UPDATE.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'status'         => '%s',
			'started_at'     => '%s',
			'finished_at'    => '%s',
			'duration'       => '%d',
			'issue_count'    => '%d',
			'count_critical' => '%d',
			'count_high'     => '%d',
			'count_medium'   => '%d',
			'count_low'      => '%d',
			'error'          => '%s',
			'updated_at'     => '%s',
		);
	}

	/**
	 * Hydrate a scan run from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			$row['status'],
			$row['started_at'] ?? null,
			$row['finished_at'] ?? null,
			isset( $row['duration'] ) ? (int) $row['duration'] : null,
			(int) $row['issue_count'],
			(int) $row['count_critical'],
			(int) $row['count_high'],
			(int) $row['count_medium'],
			(int) $row['count_low'],
			$row['error'] ?? null,
			$row['created_at'],
			$row['updated_at']
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'             => $this->id,
			'status'         => $this->status,
			'started_at'     => $this->started_at,
			'finished_at'    => $this->finished_at,
			'duration'       => $this->duration,
			'issue_count'    => $this->issue_count,
			'count_critical' => $this->count_critical,
			'count_high'     => $this->count_high,
			'count_medium'   => $this->count_medium,
			'count_low'      => $this->count_low,
			'error'          => $this->error,
			'created_at'     => $this->created_at,
			'updated_at'     => $this->updated_at,
		);
	}
}
