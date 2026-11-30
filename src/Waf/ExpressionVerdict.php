<?php

namespace Durabl\Plugin\Waf;

use Durabl\Plugin\Tools\Expression\ExpressionCompiler;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves an undecided expression result into a match decision.
 *
 * {@see ExpressionCompiler} matchers are tri-state: a null means the regex
 * engine could not decide (a PCRE runtime failure), not that the expression did
 * not match. The compiler cannot resolve that itself, because the safe direction
 * depends on what the rule *does* — so the resolution lives here, next to the
 * layers that know the action.
 *
 * The rule (TM-2569): **an undecided expression must never land on the
 * permissive side of a security decision.** For a restrictive action — a custom
 * rule that blocks or challenges, a rate-limit rule that counts the request —
 * "matched" is the restrictive outcome, so undecided resolves to matched. For
 * the one permissive action, a custom `allow` rule (which returns early and
 * skips every remaining custom rule), "matched" grants an exemption, so
 * undecided resolves to *not* matched and evaluation continues into the
 * block/challenge rules.
 *
 * Collapsing null to false is the fail-open this class exists to prevent;
 * collapsing it to true unconditionally reintroduces the same bug for `allow`.
 */
class ExpressionVerdict {

	/**
	 * Whether a rule with this expression result should be treated as matched.
	 *
	 * @param bool|null $result            Matcher output: true, false, or null when undecided.
	 * @param bool      $permissive_action True when matching this rule would relax the
	 *                                     security decision (a custom `allow` rule).
	 */
	public static function matched( ?bool $result, bool $permissive_action ): bool {
		if ( null !== $result ) {
			return $result;
		}

		return ! $permissive_action;
	}

	/**
	 * Diagnostic markers describing an undecided evaluation, for a verdict's
	 * `details`. Deliberately carries no request bytes — the failing subject is
	 * attacker-chosen and has no diagnostic value.
	 *
	 * @return array<string,string>
	 */
	public static function engine_error_details(): array {
		$details = array( 'evaluation' => 'engine_error' );

		$error = ExpressionCompiler::last_engine_error();
		if ( null !== $error ) {
			$details['engine_error'] = $error;
		}

		return $details;
	}
}
