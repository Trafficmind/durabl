<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * The delta walk's metadata baseline for one monitored file: the `(size, mtime)`
 * it last saw and the token of the generation that saw it. Never a content hash —
 * the delta walk does not read files.
 */
class ScanFileState extends Model {

	/** @var int */
	public $id;
	/** @var string */
	public $rel_path;
	/** @var string */
	public $rel_path_hash;
	/** @var int */
	public $size;
	/** @var int */
	public $mtime;
	/** @var string */
	public $last_seen_token;
	/** @var string */
	public $updated_at;

	public function __construct(
		int $id,
		string $rel_path,
		string $rel_path_hash,
		int $size,
		int $mtime,
		string $last_seen_token,
		string $updated_at
	) {
		$this->id              = $id;
		$this->rel_path        = $rel_path;
		$this->rel_path_hash   = $rel_path_hash;
		$this->size            = $size;
		$this->mtime           = $mtime;
		$this->last_seen_token = $last_seen_token;
		$this->updated_at      = $updated_at;
	}

	public static function table_suffix(): string {
		return Tables::SCAN_FILE_STATE;
	}

	/**
	 * Hydrate a file's delta walk baseline from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['rel_path'],
			(string) $row['rel_path_hash'],
			(int) $row['size'],
			(int) $row['mtime'],
			(string) $row['last_seen_token'],
			(string) $row['updated_at']
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'              => $this->id,
			'rel_path'        => $this->rel_path,
			'rel_path_hash'   => $this->rel_path_hash,
			'size'            => $this->size,
			'mtime'           => $this->mtime,
			'last_seen_token' => $this->last_seen_token,
			'updated_at'      => $this->updated_at,
		);
	}
}
