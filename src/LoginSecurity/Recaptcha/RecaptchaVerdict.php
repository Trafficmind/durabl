<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

defined( 'ABSPATH' ) || exit;

/**
 * What {@see RecaptchaGate::evaluate()} decided for one submission.
 *
 * `exempt` means the check did not apply at all. A sign-in let through by its email link
 * is `passed` with no result. Only a verdict with a score is counted in `recaptcha_scores`.
 */
final class RecaptchaVerdict {

	public const EXEMPT = 'exempt';

	public const PASSED = 'passed';

	/** A registration refused. */
	public const BLOCKED = 'blocked';

	/** A sign-in refused; a correct password earns the email link. */
	public const VERIFY_EMAIL = 'verify_email';

	/** Test mode: let through, but refused otherwise. */
	public const WOULD_BLOCK = 'would_block';

	/** @var string */
	private $decision;
	/** @var RecaptchaResult|null */
	private $result;

	private function __construct(
		string $decision,
		?RecaptchaResult $result
	) {
		$this->decision = $decision;
		$this->result   = $result;
	}

	public static function exempt(): self {
		return new self( self::EXEMPT, null );
	}

	public static function decided( string $decision, ?RecaptchaResult $result ): self {
		return new self( $decision, $result );
	}

	/** One of this class's decision constants. */
	public function decision(): string {
		return $this->decision;
	}

	/** Whether the submission may go on: exempt, passed, or let through by test mode. */
	public function passes(): bool {
		return in_array( $this->decision, array( self::EXEMPT, self::PASSED, self::WOULD_BLOCK ), true );
	}

	/** Whether the refusal is for a token the browser never sent. */
	public function missing_token(): bool {
		return null !== $this->result && RecaptchaResult::OUTCOME_MISSING_TOKEN === $this->result->outcome();
	}
}
