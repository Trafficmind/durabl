<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class RateLimit extends Model {

	/** @var string */
	public $id;
	/** @var string */
	public $name;
	/** @var string */
	public $scope_type;
	/** @var int */
	public $threshold;
	/** @var string */
	public $threshold_interval;
	/** @var string */
	public $threshold_action;
	/** @var string */
	public $action_duration;
	/** @var mixed[] */
	public $content_types;
	/** @var string|null */
	public $expression;
	/** @var bool */
	public $enabled;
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

	/**
	 * Build a rate limit rule from typed values.
	 *
	 * @param mixed[] $content_types
	 */
	public function __construct(
		string $id,
		string $name,
		string $scope_type,
		int $threshold,
		string $threshold_interval,
		string $threshold_action,
		string $action_duration,
		array $content_types,
		?string $expression,
		bool $enabled,
		string $created_at,
		string $updated_at
	) {
		$this->id                 = $id;
		$this->name               = $name;
		$this->scope_type         = $scope_type;
		$this->threshold          = $threshold;
		$this->threshold_interval = $threshold_interval;
		$this->threshold_action   = $threshold_action;
		$this->action_duration    = $action_duration;
		$this->content_types      = $content_types;
		$this->expression         = $expression;
		$this->enabled            = $enabled;
		$this->created_at         = $created_at;
		$this->updated_at         = $updated_at;
	}

	public static function table_suffix(): string {
		return 'rate_limits';
	}

	/**
	 * Column → wpdb format map for a partial UPDATE.
	 *
	 * @return array<string, '%s'|'%d'|'%f'>
	 */
	public static function column_formats(): array {
		return array(
			'name'               => '%s',
			'scope_type'         => '%s',
			'threshold'          => '%d',
			'threshold_interval' => '%s',
			'threshold_action'   => '%s',
			'action_duration'    => '%s',
			'content_types'      => '%s',
			'expression'         => '%s',
			'enabled'            => '%d',
			'updated_at'         => '%s',
		);
	}

	/**
	 * Hydrate a rate limit rule from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$content_types = array();
		if ( ! empty( $row['content_types'] ) ) {
			$decoded = json_decode( (string) $row['content_types'], true );
			if ( is_array( $decoded ) ) {
				$content_types = $decoded;
			}
		}

		return new self(
			$row['id'],
			$row['name'],
			$row['scope_type'],
			(int) $row['threshold'],
			$row['threshold_interval'],
			$row['threshold_action'],
			$row['action_duration'],
			$content_types,
			$row['expression'] ?? null,
			(bool) $row['enabled'],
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
			'id'                 => $this->id,
			'name'               => $this->name,
			'scope_type'         => $this->scope_type,
			'threshold'          => $this->threshold,
			'threshold_interval' => $this->threshold_interval,
			'threshold_action'   => $this->threshold_action,
			'action_duration'    => $this->action_duration,
			'content_types'      => $this->content_types,
			'expression'         => $this->expression,
			'enabled'            => $this->enabled,
			'created_at'         => $this->created_at,
			'updated_at'         => $this->updated_at,
			'edge_only'          => $this->edge_only,
			'unsupported'        => $this->unsupported,
		);
	}
}
