<?php

namespace Durabl\Plugin\Model;

use Durabl\Plugin\Scanner\DeletePolicy;

defined( 'ABSPATH' ) || exit;

/**
 * The copy of a file the scanner deleted. The bytes are in the private tree under
 * `token`; the token is never part of the REST shape.
 */
class ScanFileBackup extends Model {

	public const STATE_STORED   = 'stored';
	public const STATE_RESTORED = 'restored';

	/** @var int */
	public $id;
	/** @var string */
	public $token;
	/** @var string */
	public $file_path;
	/** @var int */
	public $size;
	/** @var string */
	public $sha256;
	/** @var int */
	public $file_mode;
	/** @var string */
	public $finding_type;
	/** @var int */
	public $deleted_by;
	/** @var string */
	public $state;
	/** @var string */
	public $expires_at;
	/** @var string */
	public $created_at;
	/** @var string|null */
	public $restored_at;

	public function __construct(
		int $id,
		string $token,
		string $file_path,
		int $size,
		string $sha256,
		int $file_mode,
		string $finding_type,
		int $deleted_by,
		string $state,
		string $expires_at,
		string $created_at,
		?string $restored_at
	) {
		$this->id           = $id;
		$this->token        = $token;
		$this->file_path    = $file_path;
		$this->size         = $size;
		$this->sha256       = $sha256;
		$this->file_mode    = $file_mode;
		$this->finding_type = $finding_type;
		$this->deleted_by   = $deleted_by;
		$this->state        = $state;
		$this->expires_at   = $expires_at;
		$this->created_at   = $created_at;
		$this->restored_at  = $restored_at;
	}

	public static function table_suffix(): string {
		return Tables::SCAN_FILE_BACKUPS;
	}

	/**
	 * Hydrate a backup from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['token'],
			(string) $row['file_path'],
			(int) $row['size'],
			(string) $row['sha256'],
			(int) $row['file_mode'],
			(string) $row['finding_type'],
			(int) $row['deleted_by'],
			(string) $row['state'],
			(string) $row['expires_at'],
			(string) $row['created_at'],
			isset( $row['restored_at'] ) ? (string) $row['restored_at'] : null
		);
	}

	/**
	 * The REST shape: what the Deleted Files list shows, never the token.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'           => $this->id,
			'file'         => DeletePolicy::relative_to_root( $this->file_path ),
			'size'         => $this->size,
			'finding_type' => $this->finding_type,
			'deleted_by'   => $this->deleted_by,
			'state'        => $this->state,
			'deleted_at'   => $this->created_at,
			'expires_at'   => $this->expires_at,
			'restored_at'  => $this->restored_at,
		);
	}
}
