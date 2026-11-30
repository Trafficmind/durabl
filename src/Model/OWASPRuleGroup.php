<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class OWASPRuleGroup extends Model {

	/** @var int */
	public $id;
	/** @var string */
	public $description;

	public function __construct(
		int $id,
		string $description
	) {
		$this->id          = $id;
		$this->description = $description;
	}

	public static function table_suffix(): string {
		return 'owasp_rule_groups';
	}

	/**
	 * Hydrate an OWASP rule group from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			$row['description']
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
			'description' => $this->description,
		);
	}
}
