<?php

namespace Durabl\Plugin\LoginSecurity\Recaptcha;

defined( 'ABSPATH' ) || exit;

/**
 * What one `siteverify` call answered, reduced to the four outcomes the gate decides on.
 *
 * - `scored`: Google accepted the token for this form and this host and returned a score.
 * - `missing_token`: the browser sent none.
 * - `invalid_token`: Google refused the token, or accepted one fetched for another action,
 *   another host, or too long ago. The client controls all of these.
 * - `error`: the check itself could not be made — Google unreachable, an unreadable answer,
 *   or a rejected secret. The server's side of the exchange.
 *
 * Only `scored` carries a score; the other three never reach the histogram.
 */
final class RecaptchaResult {

	public const OUTCOME_SCORED        = 'scored';
	public const OUTCOME_MISSING_TOKEN = 'missing_token';
	public const OUTCOME_INVALID_TOKEN = 'invalid_token';
	public const OUTCOME_ERROR         = 'error';

	/** @var string */
	private $outcome;
	/** @var float|null */
	private $score;
	/**
	 * Error codes reported by the verification response.
	 *
	 * @var string[]
	 */
	private $error_codes;

	/**
	 * Built through the named constructors below.
	 *
	 * @param string[] $error_codes
	 */
	private function __construct(
		string $outcome,
		?float $score,
		array $error_codes
	) {
		$this->outcome     = $outcome;
		$this->score       = $score;
		$this->error_codes = $error_codes;
	}

	public static function scored( float $score ): self {
		return new self( self::OUTCOME_SCORED, round( max( 0.0, min( 1.0, $score ) ), 2 ), array() );
	}

	public static function missing_token(): self {
		return new self( self::OUTCOME_MISSING_TOKEN, null, array() );
	}

	/**
	 * A token Google refused, or one fetched for another action, host or time.
	 *
	 * @param string[] $error_codes
	 */
	public static function invalid_token( array $error_codes ): self {
		return new self( self::OUTCOME_INVALID_TOKEN, null, $error_codes );
	}

	/**
	 * A check that could not be made.
	 *
	 * @param string[] $error_codes
	 */
	public static function error( array $error_codes ): self {
		return new self( self::OUTCOME_ERROR, null, $error_codes );
	}

	public function outcome(): string {
		return $this->outcome;
	}

	public function score(): ?float {
		return $this->score;
	}

	/**
	 * Google's error codes, or ours for a check Google never answered.
	 *
	 * @return string[]
	 */
	public function error_codes(): array {
		return $this->error_codes;
	}

	/**
	 * The histogram bucket, `0` … `10`: the score's tenths, so `1.0` lands in bucket 10.
	 * Meaningful only for `scored`; every other outcome answers `0`.
	 */
	public function bucket(): int {
		if ( null === $this->score ) {
			return 0;
		}

		return (int) max( 0, min( 10, floor( round( $this->score * 10, 6 ) ) ) );
	}
}
