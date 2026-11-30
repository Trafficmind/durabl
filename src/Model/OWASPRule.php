<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class OWASPRule extends Model {

	/** @var int */
	public $id;
	/** @var int */
	public $category;
	/** @var string */
	public $severity;
	/** @var int */
	public $paranoia_level;
	/** @var bool */
	public $paranoia_enabled;
	/** @var bool|null */
	public $enabled_override;
	/** @var bool */
	public $enabled;
	/** @var string */
	public $description;
	/** @var int */
	public $events_24h;
	/**
	 * Whether the local engine runs the rule: `supported` or `inactive` ({@see \Durabl\Plugin\Waf\OWASP\RuleCatalogue}).
	 *
	 * @var string
	 */
	public $local = 'supported';
	/** @var string Why an inactive rule does not run locally; `''` for a supported one. */
	public $reason = '';

	public function __construct(
		int $id,
		int $category,
		string $severity,
		int $paranoia_level,
		bool $paranoia_enabled,
		?bool $enabled_override,
		bool $enabled,
		string $description,
		int $events_24h
	) {
		$this->id               = $id;
		$this->category         = $category;
		$this->severity         = $severity;
		$this->paranoia_level   = $paranoia_level;
		$this->paranoia_enabled = $paranoia_enabled;
		$this->enabled_override = $enabled_override;
		$this->enabled          = $enabled;
		$this->description      = $description;
		$this->events_24h       = $events_24h;
	}

	public static function table_suffix(): string {
		return 'owasp_rules';
	}

	/**
	 * Hydrate an OWASP rule from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(int) $row['category'],
			$row['severity'],
			(int) $row['paranoia_level'],
			(bool) $row['paranoia_enabled'],
			null === $row['enabled_override'] ? null : (bool) $row['enabled_override'],
			(bool) $row['enabled'],
			$row['description'],
			(int) $row['events_24h']
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'               => $this->id,
			'category'         => $this->category,
			'severity'         => $this->severity,
			'paranoia_level'   => $this->paranoia_level,
			'paranoia_enabled' => $this->paranoia_enabled,
			'enabled_override' => $this->enabled_override,
			'enabled'          => $this->enabled,
			'description'      => $this->description,
			'events_24h'       => $this->events_24h,
			'local'            => $this->local,
			'reason'           => $this->reason,
		);
	}
}
