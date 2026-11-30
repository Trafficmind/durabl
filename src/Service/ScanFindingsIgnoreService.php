<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Model\ScanIncrementalFinding;

defined( 'ABSPATH' ) || exit;

/**
 * Ignores several findings of Scan Results in one request: a plugin or theme row's
 * "Don't show again" (`POST /scanner/results/ignore`).
 *
 * Supported model. A finding is addressed by the id Scan Results lists it under,
 * which takes one of two forms:
 *
 * - `<id>`, a scan issue (`scan_issues.id`), ignored exactly as
 *   `PATCH /scanner/issues/{id}` ignores it ({@see ScanIgnoreRuleService::update_issue_status()});
 * - `monitoring-<id>`, a background-monitoring finding, ignored exactly as
 *   `PATCH /scanner/results/monitoring-{id}` ignores it ({@see IncrementalFindingsService::ignore()}).
 *
 * One request may mix both forms in any order, up to {@see self::MAX_IDS} ids. Each id
 * is ignored on its own, in the order given, and a failure of one stops none of the
 * others. The only difference from one request per id is the recount: a run whose
 * issues changed is recounted once, after the last of them, instead of once per issue,
 * which leaves the same counters.
 */
class ScanFindingsIgnoreService {

	/**
	 * The most findings one request may ignore. A client with more sends them in
	 * sequential requests of at most this many.
	 */
	public const MAX_IDS = 200;

	/** The two id forms of the supported model, as a REST argument pattern. */
	public const ID_PATTERN = '^(?:' . ScanIncrementalFinding::RESULT_SOURCE . '-)?[1-9][0-9]{0,17}$';

	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var IncrementalFindingsService */
	private $incremental;

	public function __construct( ScanIgnoreRuleService $ignore_rules, IncrementalFindingsService $incremental ) {
		$this->ignore_rules = $ignore_rules;
		$this->incremental  = $incremental;
	}

	/**
	 * Ignore every finding `$ids` names. Repeated ids are ignored once.
	 *
	 * When at least one finding was ignored, the answer lists what was ignored and what
	 * failed, each failure in the shape of the error the per-finding route answers
	 * (code, message, status and kind), so the request is a successful write with a
	 * partial result: the audit log records it, as it records each per-finding write
	 * that succeeded. When none was ignored, the answer is the first failure itself,
	 * as the per-finding route would have answered it, and nothing is recorded.
	 *
	 * @param string[] $ids    ids in the forms of {@see self::ID_PATTERN}
	 * @param string   $status `ignored` or `ignored_until`
	 * @return array{ignored: string[], failed: array<int, array{id: string, code: string, message: string, data: array{status: int, kind: string}}>}|\WP_Error
	 */
	public function ignore_many( array $ids, string $status ) {
		$prefix  = ScanIncrementalFinding::RESULT_SOURCE . '-';
		$ignored = array();
		$failed  = array();
		$first   = null;
		// Runs whose issues were ignored: each recounted once, on every way out.
		$recount = array();

		try {
			foreach ( array_values( array_unique( array_map( 'strval', $ids ) ) ) as $id ) {
				if ( 0 === strpos( $id, $prefix ) ) {
					$result = $this->incremental->ignore( (int) substr( $id, strlen( $prefix ) ), $status );
				} else {
					$result = $this->ignore_rules->update_issue_status( (int) $id, $status, false );
					if ( ! is_wp_error( $result ) ) {
						$recount[ (int) $result->scan_run_id ] = true;
					}
				}

				if ( is_wp_error( $result ) ) {
					$first    = $first ?? $result;
					$data     = $result->get_error_data();
					$failed[] = array(
						'id'      => $id,
						'code'    => (string) $result->get_error_code(),
						'message' => $result->get_error_message(),
						'data'    => array(
							'status' => is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500,
							'kind'   => is_array( $data ) && isset( $data['kind'] ) ? (string) $data['kind'] : '',
						),
					);
				} else {
					$ignored[] = $id;
				}
			}
		} finally {
			foreach ( array_keys( $recount ) as $run_id ) {
				$this->ignore_rules->recount_run( (int) $run_id );
			}
		}

		if ( array() === $ignored && null !== $first ) {
			return $first;
		}

		return array(
			'ignored' => $ignored,
			'failed'  => $failed,
		);
	}
}
