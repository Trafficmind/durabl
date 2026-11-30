<?php

namespace Durabl\Plugin\Service;

use Durabl\Plugin\Logging\Logger;
use Durabl\Plugin\Model\ScanIssue;
use Durabl\Plugin\Repository\ScanIssuesRepository;
use Durabl\Plugin\Scanner\ScanStatus;

defined( 'ABSPATH' ) || exit;

/**
 * What a stopped, timed-out or failed run found, kept when it gives way to the retained
 * complete run ({@see ScanRunService::conclude_aborted_run()}): its open findings the retained
 * run does not hold are moved onto that run, which is then recounted. Without this a scan that
 * keeps running out of time would never show what it finds.
 *
 * Best-effort: a failure is logged and the aborted run's rows go with it, as before.
 */
class AbortedRunFindings {

	private const PAGE_SIZE = 500;

	/** @var ScanIssuesRepository */
	private $issues;
	/** @var ScanIgnoreRuleService */
	private $ignore_rules;
	/** @var ScanRunRecount */
	private $recount;

	public function __construct( ScanIssuesRepository $issues, ScanIgnoreRuleService $ignore_rules, ScanRunRecount $recount ) {
		$this->issues       = $issues;
		$this->ignore_rules = $ignore_rules;
		$this->recount      = $recount;
	}

	/**
	 * Moves the open findings of `$from_run_id` that `$to_run_id` holds no open finding for
	 * onto it, and recounts it.
	 *
	 * @return array{count:int,severity:string} How many were carried and the highest severity
	 *                                          among them ('' when none was).
	 */
	public function carry( int $from_run_id, int $to_run_id ): array {
		$none = array(
			'count'    => 0,
			'severity' => '',
		);

		try {
			$held = array();
			foreach ( $this->open_issues( $to_run_id ) as $issue ) {
				$held[ $this->identity( $issue ) ] = true;
			}

			$ids     = array();
			$highest = null;
			foreach ( $this->open_issues( $from_run_id ) as $issue ) {
				$key = $this->identity( $issue );
				if ( isset( $held[ $key ] ) ) {
					continue;
				}
				$held[ $key ] = true;
				$ids[]        = (int) $issue->id;
				$highest      = ScanStatus::higher_severity( $highest, $issue->severity );
			}

			if ( array() === $ids ) {
				return $none;
			}

			$this->issues->move_to_run( $ids, $to_run_id );
			$this->recount->recount_run( $to_run_id );

			return array(
				'count'    => count( $ids ),
				'severity' => (string) $highest,
			);
		} catch ( \Throwable $e ) {
			Logger::log_warning(
				'Scanner: carrying an aborted run\'s findings onto the retained run failed.',
				array(
					'run_id'    => $from_run_id,
					'exception' => get_class( $e ),
				)
			);

			return $none;
		}
	}

	/**
	 * The run's open findings, a page at a time.
	 *
	 * @return \Generator<int, ScanIssue>
	 */
	private function open_issues( int $run_id ): \Generator {
		$filters = array( 'status' => ScanIssue::STATUS_NEW );
		for ( $offset = 0; ; $offset += self::PAGE_SIZE ) {
			$page = $this->issues->find_slice_by_run( $run_id, $filters, $offset, self::PAGE_SIZE );
			foreach ( $page as $issue ) {
				yield $issue;
			}
			if ( count( $page ) < self::PAGE_SIZE ) {
				return;
			}
		}
	}

	/**
	 * The key two runs' findings are matched by: the identity ignore rules use, or the
	 * stored row itself for a finding without one.
	 */
	private function identity( ScanIssue $issue ): string {
		$context  = is_array( $issue->context ) ? $issue->context : array();
		$identity = $this->ignore_rules->identity_hash_of( $issue->type, $context, $issue->short_message );

		return null !== $identity
			? $identity
			: 'row:' . md5( $issue->type . '|' . $issue->short_message . '|' . (string) wp_json_encode( $context ) );
	}
}
