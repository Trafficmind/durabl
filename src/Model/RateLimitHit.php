<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class RateLimitHit extends Model {

	/** @var string */
	public $rule_id;
	/** @var string */
	public $ip;
	/** @var string */
	public $scope_key;
	/** @var int */
	public $window;
	/** @var int */
	public $hits;
	/** @var string */
	public $expires_at;

	public function __construct(
		string $rule_id,
		string $ip,
		string $scope_key,
		int $window,
		int $hits,
		string $expires_at
	) {
		$this->rule_id    = $rule_id;
		$this->ip         = $ip;
		$this->scope_key  = $scope_key;
		$this->window     = $window;
		$this->hits       = $hits;
		$this->expires_at = $expires_at;
	}

	public static function table_suffix(): string {
		return 'rate_limit_hits';
	}

	/**
	 * Hydrate a rate limit hit counter from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			$row['rule_id'],
			$row['ip'],
			$row['scope_key'],
			(int) $row['window'],
			(int) $row['hits'],
			$row['expires_at']
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'rule_id'    => $this->rule_id,
			'ip'         => $this->ip,
			'scope_key'  => $this->scope_key,
			'window'     => $this->window,
			'hits'       => $this->hits,
			'expires_at' => $this->expires_at,
		);
	}
}
