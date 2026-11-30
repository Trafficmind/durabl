<?php

namespace Durabl\Plugin\Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * The answer of DeletePolicy for one file: a verdict and the reason behind it.
 * The reason selects the finding text and the confirmation warning.
 */
final class DeleteDecision {

	/** Delete may be offered, behind a warning. */
	public const ALLOW_AFTER_WARNING = 'allow_after_warning';

	/** Delete is never offered; the official original can be restored. */
	public const REPAIR_ONLY = 'repair_only';

	/** Delete is never offered and there is no original to restore. */
	public const FORBIDDEN = 'forbidden';

	/** @var string */
	private $verdict;

	/** @var string */
	private $reason;

	public function __construct( string $verdict, string $reason ) {
		$this->verdict = $verdict;
		$this->reason  = $reason;
	}

	public function verdict(): string {
		return $this->verdict;
	}

	/** One of the DeletePolicy::REASON_* codes. */
	public function reason(): string {
		return $this->reason;
	}

	public function may_offer_delete(): bool {
		return self::ALLOW_AFTER_WARNING === $this->verdict;
	}
}
