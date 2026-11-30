<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class BlacklistCache extends Model {

	public const VERDICT_CLEAN       = 'clean';
	public const VERDICT_BLACKLISTED = 'blacklisted';

	/** @var string */
	public $ip;
	/** @var string */
	public $verdict;
	/** @var mixed[]|null */
	public $details;
	/** @var string */
	public $checked_at;
	/** @var string */
	public $expires_at;

	/**
	 * Build a cached IP blacklist verdict from typed values.
	 *
	 * @param mixed[]|null $details
	 */
	public function __construct(
		string $ip,
		string $verdict,
		?array $details,
		string $checked_at,
		string $expires_at
	) {
		$this->ip         = $ip;
		$this->verdict    = $verdict;
		$this->details    = $details;
		$this->checked_at = $checked_at;
		$this->expires_at = $expires_at;
	}

	public static function table_suffix(): string {
		return 'blacklist_cache';
	}

	/**
	 * Hydrate a cached IP blacklist verdict from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$details = null;
		if ( ! empty( $row['details'] ) ) {
			$decoded = json_decode( (string) $row['details'], true );
			$details = is_array( $decoded ) ? $decoded : null;
		}

		return new self(
			(string) $row['ip'],
			(string) $row['verdict'],
			$details,
			(string) $row['checked_at'],
			(string) $row['expires_at']
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'ip'         => $this->ip,
			'verdict'    => $this->verdict,
			'details'    => $this->details,
			'checked_at' => $this->checked_at,
			'expires_at' => $this->expires_at,
		);
	}
}
