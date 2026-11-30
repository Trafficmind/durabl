<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * An object on the CDN storage that no tracked file points at any more: the previous
 * version of a changed file, or the last version of a deleted one. It stays on the
 * storage until `retired_at` is older than the grace period, so a page cached before the
 * change still loads it ({@see \Durabl\Plugin\Service\CdnSyncService::RETIRED_GRACE_SECONDS}).
 */
class CdnRetiredObject extends Model {

	/** @var int */
	public $id;
	/** @var string */
	public $rel_path_hash;
	/** @var string */
	public $remote_key;
	/** @var string */
	public $retired_at;
	/** @var int The purge's failed deletes of the object so far. */
	public $attempts;

	public function __construct( int $id, string $rel_path_hash, string $remote_key, string $retired_at, int $attempts = 0 ) {
		$this->id            = $id;
		$this->rel_path_hash = $rel_path_hash;
		$this->remote_key    = $remote_key;
		$this->retired_at    = $retired_at;
		$this->attempts      = $attempts;
	}

	public static function table_suffix(): string {
		return Tables::CDN_RETIRED_OBJECTS;
	}

	/**
	 * Hydrate a retired object from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['rel_path_hash'],
			(string) $row['remote_key'],
			(string) $row['retired_at'],
			(int) ( $row['attempts'] ?? 0 )
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'            => $this->id,
			'rel_path_hash' => $this->rel_path_hash,
			'remote_key'    => $this->remote_key,
			'retired_at'    => $this->retired_at,
			'attempts'      => $this->attempts,
		);
	}
}
