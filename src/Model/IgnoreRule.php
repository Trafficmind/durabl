<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class IgnoreRule extends Model {

	/** @var int */
	public $id;
	/** @var string */
	public $name;
	/** @var string */
	public $expression;
	/** @var bool */
	public $enabled;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;

	/**
	 * Requests the rule kept out of the log over the last 24 hours. Not a column.
	 *
	 * @var int
	 */
	public $hits_24h = 0;

	public function __construct(
		int $id,
		string $name,
		string $expression,
		bool $enabled,
		string $created_at,
		string $updated_at
	) {
		$this->id         = $id;
		$this->name       = $name;
		$this->expression = $expression;
		$this->enabled    = $enabled;
		$this->created_at = $created_at;
		$this->updated_at = $updated_at;
	}

	public static function table_suffix(): string {
		return Tables::IGNORE_RULES;
	}

	/**
	 * Column → wpdb format map for a partial UPDATE.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'name'       => '%s',
			'expression' => '%s',
			'enabled'    => '%d',
			'updated_at' => '%s',
		);
	}

	/**
	 * Hydrate a rule from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['name'],
			(string) $row['expression'],
			(bool) $row['enabled'],
			(string) $row['created_at'],
			(string) $row['updated_at']
		);
	}

	/**
	 * The rule as the REST API exposes it.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'         => $this->id,
			'name'       => $this->name,
			'expression' => $this->expression,
			'enabled'    => $this->enabled,
			'hits_24h'   => $this->hits_24h,
			'created_at' => $this->created_at,
			'updated_at' => $this->updated_at,
		);
	}
}
