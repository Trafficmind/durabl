<?php
namespace Durabl\Plugin\Scanner\Checks;

defined( 'ABSPATH' ) || exit;

class CheckRunResult {

	/**
	 * Result returned by a single CheckInterface::run() invocation.
	 *
	 * @param CheckFinding[] $findings   Zero or more findings produced by this execution step.
	 * @param array<string, mixed>|null $next_state Null means the check is complete. A non-null array is
	 *                                   opaque state passed back to run() on the next request,
	 *                                   allowing the check to resume where it left off.
	 * @var CheckFinding[]
	 */
	public $findings;
	/** @var array<string, mixed>|null */
	public $next_state;

	/**
	 * The step finished without looking at what the check is about (a lookup that was
	 * not allowed or not answered), so "no finding" from this run proves nothing.
	 *
	 * @var bool
	 */
	public $unverified;

	/**
	 * Creates a result.
	 *
	 * @param CheckFinding[]            $findings   Findings produced by this execution step.
	 * @param array<string, mixed>|null $next_state Continuation state, or null when the check is complete.
	 * @param bool                      $unverified Whether the step finished without looking.
	 */
	public function __construct( array $findings, ?array $next_state = null, bool $unverified = false ) {
		$this->findings   = $findings;
		$this->next_state = $next_state;
		$this->unverified = $unverified;
	}

	/**
	 * Whether this step leaves the check unverified: flagged as such, or carrying a
	 * finding that reports a coverage gap ({@see CheckFinding::DATA_COVERAGE_GAP}).
	 */
	public function is_unverified(): bool {
		if ( $this->unverified ) {
			return true;
		}
		foreach ( $this->findings as $finding ) {
			if ( $finding instanceof CheckFinding && ! empty( $finding->data[ CheckFinding::DATA_COVERAGE_GAP ] ) ) {
				return true;
			}
		}

		return false;
	}
}
