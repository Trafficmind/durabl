<?php

namespace Durabl\Plugin\Model;

defined( 'ABSPATH' ) || exit;

/**
 * One path waiting for (or undergoing) targeted analysis. Rows are untrusted
 * data: the path is re-validated by ScanPathPolicy every time one is claimed.
 *
 * There is no failed/dropped status on purpose — a row leaves the queue only
 * with a confirmed outcome; everything else returns it to `pending`.
 */
class ScanPathQueueItem extends Model {

	const STATUS_PENDING  = 'pending';
	const STATUS_CLAIMED  = 'claimed';
	const STATUS_AWAITING = 'awaiting';

	const PHASE_ANALYZE = 'analyze';
	const PHASE_POLL    = 'poll';

	const SOURCE_HOOK      = 'hook';
	const SOURCE_DELTA     = 'delta';
	const SOURCE_RECONCILE = 'reconcile';

	/** @var int */
	public $id;
	/** @var string */
	public $rel_path;
	/** @var string */
	public $rel_path_hash;
	/** @var string */
	public $source;
	/** @var string */
	public $status;
	/** @var string|null */
	public $phase;
	/** @var bool */
	public $dirty;
	/** @var string|null */
	public $claim_token;
	/** @var string|null */
	public $lease_until;
	/** @var int */
	public $attempts;
	/** @var int */
	public $retry_count;
	/** @var string|null */
	public $last_error;
	/** @var string */
	public $available_at;
	/** @var string|null */
	public $analysis_sha256;
	/** @var string|null */
	public $submitted_at;
	/** @var string|null */
	public $next_poll_at;
	/** @var string */
	public $created_at;
	/** @var string */
	public $updated_at;
	/** @var string|null */
	public $analysis_md5;

	public function __construct(
		int $id,
		string $rel_path,
		string $rel_path_hash,
		string $source,
		string $status,
		?string $phase,
		bool $dirty,
		?string $claim_token,
		?string $lease_until,
		int $attempts,
		int $retry_count,
		?string $last_error,
		string $available_at,
		?string $analysis_sha256,
		?string $submitted_at,
		?string $next_poll_at,
		string $created_at,
		string $updated_at,
		?string $analysis_md5 = null
	) {
		$this->id              = $id;
		$this->rel_path        = $rel_path;
		$this->rel_path_hash   = $rel_path_hash;
		$this->source          = $source;
		$this->status          = $status;
		$this->phase           = $phase;
		$this->dirty           = $dirty;
		$this->claim_token     = $claim_token;
		$this->lease_until     = $lease_until;
		$this->attempts        = $attempts;
		$this->retry_count     = $retry_count;
		$this->last_error      = $last_error;
		$this->available_at    = $available_at;
		$this->analysis_sha256 = $analysis_sha256;
		$this->submitted_at    = $submitted_at;
		$this->next_poll_at    = $next_poll_at;
		$this->created_at      = $created_at;
		$this->updated_at      = $updated_at;
		$this->analysis_md5    = $analysis_md5;
	}

	public static function table_suffix(): string {
		return Tables::SCAN_PATH_QUEUE;
	}

	/**
	 * Hydrate a targeted analysis queue item from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			(int) $row['id'],
			(string) $row['rel_path'],
			(string) $row['rel_path_hash'],
			(string) ( $row['source'] ?? '' ),
			(string) $row['status'],
			isset( $row['phase'] ) ? (string) $row['phase'] : null,
			(bool) (int) ( $row['dirty'] ?? 0 ),
			isset( $row['claim_token'] ) ? (string) $row['claim_token'] : null,
			isset( $row['lease_until'] ) ? (string) $row['lease_until'] : null,
			(int) ( $row['attempts'] ?? 0 ),
			(int) ( $row['retry_count'] ?? 0 ),
			isset( $row['last_error'] ) ? (string) $row['last_error'] : null,
			(string) $row['available_at'],
			isset( $row['analysis_sha256'] ) ? (string) $row['analysis_sha256'] : null,
			isset( $row['submitted_at'] ) ? (string) $row['submitted_at'] : null,
			isset( $row['next_poll_at'] ) ? (string) $row['next_poll_at'] : null,
			(string) ( $row['created_at'] ?? '' ),
			(string) ( $row['updated_at'] ?? '' ),
			isset( $row['analysis_md5'] ) ? (string) $row['analysis_md5'] : null
		);
	}

	/**
	 * Serialises the record for JSON output.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		return array(
			'id'           => $this->id,
			'rel_path'     => $this->rel_path,
			'source'       => $this->source,
			'status'       => $this->status,
			'phase'        => $this->phase,
			'dirty'        => $this->dirty,
			'attempts'     => $this->attempts,
			'retry_count'  => $this->retry_count,
			'last_error'   => $this->last_error,
			'available_at' => $this->available_at,
		);
	}
}
