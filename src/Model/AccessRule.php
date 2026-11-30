<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class AccessRule extends Model {

	public const ACCESS_RULE_SOURCE_IP_BLACKLIST = 'ip_blacklist';

	/** @var string */
	public $id;
	/** @var string */
	public $action;
	/** @var string */
	public $configuration_type;
	/** @var string */
	public $configuration_value;
	/** @var string */
	public $source;
	/** @var mixed[]|null */
	public $trigger_details;
	/** @var string|null */
	public $notes;
	/** @var string|null */
	public $expires_at;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;

	/** @var string|null */
	public $country_code;

	/**
	 * The edge systems a zone `allow` exempts the address from; empty means every
	 * system. Read from a cloud listing only; never stored.
	 *
	 * @var string[]
	 */
	public $allowed_systems = array();

	/**
	 * A zone rule the local firewall cannot apply — a subnet, or an action outside the
	 * plugin's vocabulary — so it runs only at the edge. Set on a cloud listing by
	 * {@see \Durabl\Plugin\Service\WafLocalMirror::flag_edge_only()}; never stored.
	 *
	 * @var bool
	 */
	public $edge_only = false;

	/**
	 * Build an access rule from typed values.
	 *
	 * @param mixed[]|null $trigger_details
	 */
	public function __construct(
		string $id,
		string $action,
		string $configuration_type,
		string $configuration_value,
		string $source,
		?array $trigger_details,
		?string $notes,
		?string $expires_at,
		string $created_at,
		string $updated_at,
		?string $country_code = null
	) {
		$this->id                  = $id;
		$this->action              = $action;
		$this->configuration_type  = $configuration_type;
		$this->configuration_value = $configuration_value;
		$this->source              = $source;
		$this->trigger_details     = $trigger_details;
		$this->notes               = $notes;
		$this->expires_at          = $expires_at;
		$this->created_at          = $created_at;
		$this->updated_at          = $updated_at;
		$this->country_code        = $country_code;
	}

	public static function table_suffix(): string {
		return 'access_rules';
	}

	/**
	 * Hydrate an access rule from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$trigger_details = null;
		if ( ! empty( $row['trigger_details'] ) ) {
			$decoded         = json_decode( (string) $row['trigger_details'], true );
			$trigger_details = is_array( $decoded ) ? $decoded : null;
		}

		$rule = new self(
			$row['id'],
			$row['action'],
			$row['config_type'],
			$row['value'],
			$row['source'],
			$trigger_details,
			$row['notes'] ?? null,
			$row['expires_at'] ?? null,
			$row['created_at'],
			$row['updated_at'],
			isset( $row['country_code'] ) ? (string) $row['country_code'] : null
		);

		if ( isset( $row['allowed_systems'] ) && is_array( $row['allowed_systems'] ) ) {
			$rule->allowed_systems = array_values( array_map( 'strval', $row['allowed_systems'] ) );
		}

		return $rule;
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'                  => $this->id,
			'action'              => $this->action,
			'configuration_type'  => $this->configuration_type,
			'configuration_value' => $this->configuration_value,
			'source'              => $this->source,
			'trigger_details'     => $this->trigger_details,
			'notes'               => $this->notes,
			'expires_at'          => $this->expires_at,
			'created_at'          => $this->created_at,
			'updated_at'          => $this->updated_at,
			'country_code'        => $this->country_code,
			'edge_only'           => $this->edge_only,
		);
	}
}
