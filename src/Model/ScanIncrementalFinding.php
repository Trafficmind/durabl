<?php

namespace Durabl\Plugin\Model;

use Durabl\Plugin\Scanner\SignatureDetailsGate;

defined( 'ABSPATH' ) || exit;

/**
 * One logical malware finding detected by the incremental pipeline, keyed by the
 * ignore-rule identity. `resolution` is set only for `resolved` rows and only ever
 * to a positively confirmed state — clean, known or deleted; leaving the monitoring
 * scope is `monitored = 0` on an active row, never a resolution.
 */
class ScanIncrementalFinding extends Model {

	const STATUS_ACTIVE   = 'active';
	const STATUS_RESOLVED = 'resolved';

	const RESOLUTION_CLEAN   = 'clean';
	const RESOLUTION_KNOWN   = 'known';
	const RESOLUTION_DELETED = 'deleted';

	const ENGINE_SIGNATURE = 'signature';
	const ENGINE_REMOTE    = 'remote';

	/** `source` of a row in the Scan Results list; also the prefix of its id. */
	const RESULT_SOURCE = 'monitoring';

	/** @var int */
	public $id;
	/** @var string */
	public $identity_hash;
	/** @var string */
	public $rel_path;
	/** @var string */
	public $rel_path_hash;
	/** @var string */
	public $type;
	/** @var string */
	public $severity;
	/** @var string */
	public $status;
	/** @var string|null */
	public $resolution;
	/** @var bool */
	public $monitored;
	/** @var string */
	public $engine;
	/** @var string */
	public $content_sha256;
	/** @var string */
	public $short_message;
	/** @var string */
	public $long_message;
	/**
	 * Finding details decoded from the JSON context column.
	 *
	 * @var array<string, mixed>
	 */
	public $context;
	/** @var string */
	public $detected_at;
	/** @var string */
	public $last_confirmed_at;
	/** @var string|null */
	public $resolved_at;

	/**
	 * Finding row.
	 *
	 * @param array<string,mixed> $context Same shape as scan_issues.context.
	 */
	public function __construct(
		int $id,
		string $identity_hash,
		string $rel_path,
		string $rel_path_hash,
		string $type,
		string $severity,
		string $status,
		?string $resolution,
		bool $monitored,
		string $engine,
		string $content_sha256,
		string $short_message,
		string $long_message,
		array $context,
		string $detected_at,
		string $last_confirmed_at,
		?string $resolved_at
	) {
		$this->id                = $id;
		$this->identity_hash     = $identity_hash;
		$this->rel_path          = $rel_path;
		$this->rel_path_hash     = $rel_path_hash;
		$this->type              = $type;
		$this->severity          = $severity;
		$this->status            = $status;
		$this->resolution        = $resolution;
		$this->monitored         = $monitored;
		$this->engine            = $engine;
		$this->content_sha256    = $content_sha256;
		$this->short_message     = $short_message;
		$this->long_message      = $long_message;
		$this->context           = $context;
		$this->detected_at       = $detected_at;
		$this->last_confirmed_at = $last_confirmed_at;
		$this->resolved_at       = $resolved_at;
	}

	/**
	 * The id the file actions (view, diff, backup, repair, delete) address a finding by:
	 * negative, so it can never be a `scan_issues` id and every route, viewer and credentials
	 * prompt keeps its integer plumbing. `0` is no finding.
	 */
	public static function file_action_id( int $finding_id ): int {
		return -abs( $finding_id );
	}

	/**
	 * The finding id behind a file action id, or null when the id names a scan issue.
	 */
	public static function finding_id_of_file_action( int $action_id ): ?int {
		return $action_id < 0 ? -$action_id : null;
	}

	public static function table_suffix(): string {
		return Tables::SCAN_INCREMENTAL_FINDINGS;
	}

	/**
	 * Hydrate an incremental scan finding from a database row.
	 *
	 * @param array<string, mixed> $row
	 * @return self
	 */
	public static function from_row( array $row ) {
		$context = isset( $row['context'] ) ? json_decode( (string) $row['context'], true ) : null;
		return new self(
			(int) $row['id'],
			(string) $row['identity_hash'],
			(string) $row['rel_path'],
			(string) $row['rel_path_hash'],
			(string) $row['type'],
			(string) $row['severity'],
			(string) $row['status'],
			isset( $row['resolution'] ) ? (string) $row['resolution'] : null,
			(bool) (int) ( $row['monitored'] ?? 1 ),
			(string) $row['engine'],
			(string) ( $row['content_sha256'] ?? '' ),
			(string) $row['short_message'],
			(string) ( $row['long_message'] ?? '' ),
			is_array( $context ) ? $context : array(),
			(string) $row['detected_at'],
			(string) $row['last_confirmed_at'],
			isset( $row['resolved_at'] ) ? (string) $row['resolved_at'] : null
		);
	}

	/** The Scan Results area this finding is listed under (ScanIssue::COMPONENT_*). */
	public function component(): string {
		return ScanIssue::component_of( $this->type, $this->context );
	}

	/** The plugin or theme directory the finding names; `''` for the other areas. */
	public function component_slug(): string {
		return ScanIssue::component_slug_of( $this->type, $this->component(), $this->context );
	}

	/**
	 * A row of the Scan Results list: a ScanIssue's shape, plus `source`. The id is
	 * prefixed so it can never address a `scan_issues` row through an issue route.
	 *
	 * @return array<string,mixed>
	 */
	public function to_result_row(): array {
		// On output: the signature description is rebuilt here, never read from the stored row.
		[ $long_message, $context ] = SignatureDetailsGate::apply( $this->long_message, $this->context );

		return array(
			'id'             => self::RESULT_SOURCE . '-' . $this->id,
			'scan_run_id'    => null,
			'type'           => $this->type,
			'component'      => $this->component(),
			'component_slug' => $this->component_slug(),
			'severity'       => $this->severity,
			'status'         => ScanIssue::STATUS_NEW,
			'short_message'  => $this->short_message,
			'long_message'   => $long_message,
			'context'        => $context,
			'created_at'     => $this->detected_at,
			'updated_at'     => $this->last_confirmed_at,
			'source'         => self::RESULT_SOURCE,
			'monitored'      => $this->monitored,
		);
	}

	/**
	 * The shape of an issue in the scan page's list, plus the incremental fields.
	 *
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array {
		// On output: the signature description is rebuilt here, never read from the stored row.
		[ $long_message, $context ] = SignatureDetailsGate::apply( $this->long_message, $this->context );

		return array(
			'id'                => $this->id,
			'type'              => $this->type,
			'severity'          => $this->severity,
			'short_message'     => $this->short_message,
			'long_message'      => $long_message,
			'context'           => $context,
			'engine'            => $this->engine,
			'monitored'         => $this->monitored,
			'detected_at'       => $this->detected_at,
			'last_confirmed_at' => $this->last_confirmed_at,
		);
	}
}
