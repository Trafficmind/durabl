<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class CustomRule extends Model {

	/** @var string */
	public $id;
	/** @var string */
	public $name;
	/** @var string */
	public $action;
	/** @var bool */
	public $enabled;
	/** @var string */
	public $expression;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;

	/**
	 * True for a cloud rule the local engine cannot run, so it is enforced only at
	 * the edge ({@see \Durabl\Plugin\Service\WafLocalMirror}). Not a column:
	 * set on a cloud listing, always false for a row read from the local table.
	 *
	 * @var bool
	 */
	public $edge_only = false;

	/**
	 * True for a local rule whose expression fails the validator — one stored with an
	 * operator the grammar no longer offers that could not be rewritten
	 * ({@see \Durabl\Plugin\Migration\Migration0022RewriteLegacyExpressionOperators}),
	 * or with a regular expression the Trafficmind edge's RE2 does not accept
	 * ({@see \Durabl\Plugin\Tools\Expression\Re2Syntax}). It cannot be enabled
	 * until its expression is edited. Not a column: set on the local listing, always
	 * false for a cloud row.
	 *
	 * @var bool
	 */
	public $unsupported = false;

	public function __construct(
		string $id,
		string $name,
		string $action,
		bool $enabled,
		string $expression,
		string $created_at,
		string $updated_at
	) {
		$this->id         = $id;
		$this->name       = $name;
		$this->action     = $action;
		$this->enabled    = $enabled;
		$this->expression = $expression;
		$this->created_at = $created_at;
		$this->updated_at = $updated_at;
	}

	public static function table_suffix(): string {
		return 'custom_rules';
	}

	/**
	 * Column → wpdb format map for a partial UPDATE.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'name'       => '%s',
			'action'     => '%s',
			'enabled'    => '%d',
			'expression' => '%s',
			'updated_at' => '%s',
		);
	}

	/**
	 * Hydrate a custom rule from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			$row['id'],
			$row['name'],
			$row['action'],
			(bool) $row['enabled'],
			$row['expression'],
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
			'id'          => $this->id,
			'name'        => $this->name,
			'action'      => $this->action,
			'enabled'     => $this->enabled,
			'expression'  => $this->expression,
			'created_at'  => $this->created_at,
			'updated_at'  => $this->updated_at,
			'edge_only'   => $this->edge_only,
			'unsupported' => $this->unsupported,
		);
	}
}
