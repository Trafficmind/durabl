<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class PendingMessage extends Model {

	public const STATUS_PENDING = 'pending';
	public const STATUS_SENDING = 'sending';
	public const STATUS_FAILED  = 'failed';

	/** @var int */
	public $id;
	/** @var string */
	public $kind;
	/** @var int */
	public $user_id;
	/** @var array<string, mixed> */
	public $payload;
	/** @var int */
	public $attempts;

	/**
	 * Build a queued message from typed values.
	 *
	 * @param array<string, mixed> $payload
	 */
	public function __construct( int $id, string $kind, int $user_id, array $payload, int $attempts ) {
		$this->id       = $id;
		$this->kind     = $kind;
		$this->user_id  = $user_id;
		$this->payload  = $payload;
		$this->attempts = $attempts;
	}

	public static function table_suffix(): string {
		return 'pending_messages';
	}

	/**
	 * Hydrate a queued message from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$payload = json_decode( (string) $row['payload'], true );

		return new self(
			(int) $row['id'],
			(string) $row['kind'],
			(int) $row['user_id'],
			is_array( $payload ) ? $payload : array(),
			(int) $row['attempts']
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
			'kind'     => $this->kind,
			'user_id'  => $this->user_id,
			'payload'  => $this->payload,
			'attempts' => $this->attempts,
		);
	}
}
