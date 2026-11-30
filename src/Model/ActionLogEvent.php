<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * One event of an `action_logs` record, e.g. "User created: anotheruser".
 */
class ActionLogEvent extends Model {

	/** @var int */
	public $id;
	/** @var int */
	public $log_id;
	/** @var string */
	public $category;
	/** @var string */
	public $type;
	/** @var string */
	public $subject;
	/** @var mixed[] */
	public $data;

	/**
	 * Build an audit log event from typed values.
	 *
	 * @param mixed[] $data
	 */
	public function __construct( int $id, int $log_id, string $category, string $type, string $subject, array $data ) {
		$this->id       = $id;
		$this->log_id   = $log_id;
		$this->category = $category;
		$this->type     = $type;
		$this->subject  = $subject;
		$this->data     = $data;
	}

	public static function table_suffix(): string {
		return 'action_log_events';
	}

	/**
	 * Hydrate an event from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$data = json_decode( (string) $row['data'], true );

		return new self(
			(int) $row['id'],
			(int) $row['log_id'],
			(string) $row['category'],
			(string) $row['type'],
			(string) $row['subject'],
			is_array( $data ) ? $data : array()
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'       => $this->id,
			'category' => $this->category,
			'type'     => $this->type,
			'subject'  => $this->subject,
			'data'     => $this->data,
		);
	}
}
