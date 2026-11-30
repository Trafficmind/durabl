<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

class ScanFileEntry extends Model {

	const STATUS_UNCHECKED  = 'unchecked'; // default; file not covered by any hash check (e.g. uploads/, cache/)
	const STATUS_KNOWN      = 'known';     // md5 matches official checksums
	const STATUS_MODIFIED   = 'modified';  // md5 differs from official checksums
	const STATUS_ADDED      = 'added';     // in a component directory but absent from official checksums
	const STATUS_OVERSIZED  = 'oversized'; // too large to hash (> MAX_FILE_SIZE)
	const STATUS_UNVERIFIED = 'unverified'; // indexed without the SHA-256 its official entry is decided on (hashed before SHA-256 existed)
	const STATUS_VENDOR     = 'vendor';     // matches a third party's map of a vendor's release: not added, still content-scanned

	/** `content_verdict`: the local content pass has not judged the current SHA-256. */
	const VERDICT_NONE = '';
	/** `content_verdict`: the local content pass read the current SHA-256 to the end with no match. */
	const VERDICT_CLEAN = 'clean';
	/** `content_verdict`: the local content pass reported the current SHA-256 — re-read by every full scan. */
	const VERDICT_FLAGGED = 'flagged';

	/** @var int */
	public $id;
	/** @var string */
	public $rel_path;
	/** @var string */
	public $abs_path;
	/** @var string */
	public $md5;
	/** @var bool */
	public $content_scannable;
	/** @var string */
	public $component_type;
	/** @var string */
	public $component_slug;
	/** @var string */
	public $component_name;
	/** @var string */
	public $component_version;
	/** @var string */
	public $file_status;
	/** @var int */
	public $last_run_id;
	/** @var string */
	public $created_at;
	/** @var string */
	public $sha256 = '';
	/** @var string */
	public $sha256_prev = '';
	/** @var string One of the VERDICT_* constants. */
	public $content_verdict = self::VERDICT_NONE;
	/** @var string The signature rule set the content pass last judged the row with ({@see \Durabl\Plugin\Scanner\ContentRulesets}). */
	public $signature_ruleset = '';
	/** @var string The domain rule set the content pass last judged the row with. */
	public $domain_ruleset = '';

	public function __construct(
		int $id,
		string $rel_path,
		string $abs_path,
		string $md5,
		bool $content_scannable,
		string $component_type,
		string $component_slug,
		string $component_name,
		string $component_version,
		string $file_status,
		int $last_run_id,
		string $created_at,
		string $sha256 = '',
		string $sha256_prev = ''
	) {
		$this->id                = $id;
		$this->rel_path          = $rel_path;
		$this->abs_path          = $abs_path;
		$this->md5               = $md5;
		$this->content_scannable = $content_scannable;
		$this->component_type    = $component_type;
		$this->component_slug    = $component_slug;
		$this->component_name    = $component_name;
		$this->component_version = $component_version;
		$this->file_status       = $file_status;
		$this->last_run_id       = $last_run_id;
		$this->created_at        = $created_at;
		$this->sha256            = $sha256;
		$this->sha256_prev       = $sha256_prev;
	}

	public static function table_suffix(): string {
		return 'scan_file_entries';
	}

	/**
	 * Hydrate a scan file index entry from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$entry = new self(
			(int) $row['id'],
			(string) $row['rel_path'],
			(string) $row['abs_path'],
			(string) $row['md5'],
			(bool) $row['content_scannable'],
			(string) $row['component_type'],
			(string) ( $row['component_slug'] ?? '' ),
			(string) $row['component_name'],
			(string) $row['component_version'],
			(string) $row['file_status'],
			(int) $row['last_run_id'],
			(string) $row['created_at'],
			(string) ( $row['sha256'] ?? '' ),
			(string) ( $row['sha256_prev'] ?? '' )
		);

		$entry->content_verdict   = (string) ( $row['content_verdict'] ?? self::VERDICT_NONE );
		$entry->signature_ruleset = (string) ( $row['signature_ruleset'] ?? '' );
		$entry->domain_ruleset    = (string) ( $row['domain_ruleset'] ?? '' );

		return $entry;
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'                => $this->id,
			'rel_path'          => $this->rel_path,
			'abs_path'          => $this->abs_path,
			'md5'               => $this->md5,
			'sha256'            => $this->sha256,
			'sha256_prev'       => $this->sha256_prev,
			'content_scannable' => $this->content_scannable,
			'component_type'    => $this->component_type,
			'component_slug'    => $this->component_slug,
			'component_name'    => $this->component_name,
			'component_version' => $this->component_version,
			'file_status'       => $this->file_status,
			'last_run_id'       => $this->last_run_id,
			'created_at'        => $this->created_at,
		);
	}
}
