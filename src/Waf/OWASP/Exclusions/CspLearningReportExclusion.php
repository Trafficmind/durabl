<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * The one argument of a CSP learning report that a CRS rule reads as an anomaly although
 * it is the collector's own: `rest_route`.
 *
 * The report route (`csp-learning/v1/report`) has no WAF exemption and is inspected like
 * any request. Its body, `{ "p": "<hex>", "i": [ [ d, k, v, n ] ] }`, holds only
 * lowercase hexadecimal and integers, which no rule scores at any paranoia level
 * (`CspLearningOwaspInspectionTest` replays a corpus at levels 1 to 4), so no body
 * argument is left out. Under the query-form URL (the collector's address under plain
 * permalinks, and a page cached before a switch to pretty ones), `rest_route` is
 * `/csp-learning/v1/report`, and level 4's strict character set (920273) refuses its
 * slashes. Under pretty permalinks the collector posts to the path form, which has no
 * query argument.
 *
 * - **Rule and argument:** 920273 on `rest_route` only. Every other rule reads it, and
 *   920273 reads every other argument.
 * - **Route:** only the report as the collector sends it
 *   ({@see WafExemptions::is_csp_learning_report()}: method, media type, route and URL),
 *   which pins the value of `rest_route` to the report route.
 */
class CspLearningReportExclusion {

	/** CRS rule => the arguments it leaves out: 920273 (strict character set). */
	private const RULES = array(
		920273 => array( 'rest_route' ),
	);

	/** @var Request */
	private $request;

	/** @var bool|null Memoized: the request is the collector's report. */
	private $is_report;

	public function __construct( Request $request ) {
		$this->request = $request;
	}

	/**
	 * The argument names a rule leaves out for this request.
	 *
	 * @return list<string>
	 */
	public function excluded_args( int $rule_id ): array {
		if ( ! isset( self::RULES[ $rule_id ] ) ) {
			return array();
		}

		if ( null === $this->is_report ) {
			$this->is_report = WafExemptions::is_csp_learning_report( $this->request );
		}

		return $this->is_report ? self::RULES[ $rule_id ] : array();
	}
}
