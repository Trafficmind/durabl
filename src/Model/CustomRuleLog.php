<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class CustomRuleLog extends Model {

	/** @var string */
	public $rule_id;
	/** @var string */
	public $bucket_started_at;
	/** @var int */
	public $count;
	/** @var string */
	public $updated_at;

	public function __construct(
		string $rule_id,
		string $bucket_started_at,
		int $count,
		string $updated_at
	) {
		$this->rule_id           = $rule_id;
		$this->bucket_started_at = $bucket_started_at;
		$this->count             = $count;
		$this->updated_at        = $updated_at;
	}

	public static function table_suffix(): string {
		return 'custom_rules_logs';
	}

	/**
	 * Hydrate a custom rule match counter from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			$row['rule_id'],
			$row['bucket_started_at'],
			(int) $row['count'],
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
			'rule_id'           => $this->rule_id,
			'bucket_started_at' => $this->bucket_started_at,
			'count'             => $this->count,
			'updated_at'        => $this->updated_at,
		);
	}
}
