<?php
namespace Durabl\Plugin\Waf\OWASP\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * The CRS initialization helper rules (`REQUEST-901-INITIALIZATION.conf`) that react to the
 * request's `Content-Type`: each one selects a body processor (`ctl:requestBodyProcessor`)
 * and may append the type to `tx.allowed_request_content_type`, so that rule 920420 does not
 * score a type the edge parses. They run before every other rule, in phase 1, as at the edge.
 *
 * The helpers are generated data (`resources/owasp-crs/helpers.php`, `make crs-php`); this
 * class holds no rule of its own.
 *
 * @phpstan-import-type Link from RuleEvaluator
 * @phpstan-type Helper array{processor:string, link:Link}
 */
final class InitializationHelpers {

	/**
	 * Run the helpers in id order, against the request the evaluator and the variables share.
	 *
	 * A matching helper's `setvar` and `capture` are applied by the evaluator, like any other
	 * link's; its processor is then selected on the variables, so the helper that runs last
	 * wins, as the last `ctl` does in Coraza.
	 *
	 * @param array<int, Helper> $helpers By rule id.
	 */
	public static function apply( array $helpers, RuleEvaluator $evaluator, RequestVariables $variables ): void {
		foreach ( $helpers as $helper ) {
			$matched = $evaluator->evaluate( array( 'links' => array( $helper['link'] ) ) );
			if ( null !== $matched && null === $matched['error'] ) {
				$variables->select_body_processor( $helper['processor'] );
			}
		}
	}
}
