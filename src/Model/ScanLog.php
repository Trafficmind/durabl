<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class ScanLog extends Model {

	public const LEVEL_INFO    = 'info';
	public const LEVEL_ERROR   = 'error';
	public const LEVEL_SUMMARY = 'summary';

	/** @var int */
	public $id;
	/** @var int */
	public $scan_run_id;
	/** @var string|null */
	public $check_id;
	/** @var string */
	public $level;
	/** @var string */
	public $event;
	/** @var string */
	public $message;
	/** @var mixed[]|null */
	public $context;
	/** @var string */
	public $created_at;

	/**
	 * Build a scan activity log entry from typed values.
	 *
	 * @param mixed[]|null $context
	 */
	public function __construct(
		int $id,
		int $scan_run_id,
		?string $check_id,
		string $level,
		string $event,
		string $message,
		?array $context,
		string $created_at
	) {
		$this->id          = $id;
		$this->scan_run_id = $scan_run_id;
		$this->check_id    = $check_id;
		$this->level       = $level;
		$this->event       = $event;
		$this->message     = $message;
		$this->context     = $context;
		$this->created_at  = $created_at;
	}

	public static function table_suffix(): string {
		return 'scan_logs';
	}

	/**
	 * Hydrate a scan activity log entry from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$context = null;
		if ( ! empty( $row['context'] ) ) {
			$decoded = json_decode( (string) $row['context'], true );
			if ( is_array( $decoded ) ) {
				$context = $decoded;
			}
		}

		return new self(
			(int) $row['id'],
			(int) $row['scan_run_id'],
			isset( $row['check_id'] ) && '' !== $row['check_id'] ? (string) $row['check_id'] : null,
			(string) $row['level'],
			(string) $row['event'],
			(string) $row['message'],
			$context,
			(string) $row['created_at']
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'          => $this->id,
			'scan_run_id' => $this->scan_run_id,
			'check_id'    => $this->check_id,
			'level'       => $this->level,
			'event'       => $this->event,
			'message'     => $this->message,
			'context'     => $this->context,
			'created_at'  => $this->created_at,
		);
	}
}
