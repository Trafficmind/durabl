<?php
namespace Durabl\Plugin\Waf\OWASP\Exclusions;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * The two arguments of the Altcha requests that CRS rules read as anomalies although they are
 * the widget's own: `payload` (random text) and `rest_route` (a path).
 *
 * The OWASP engine inspects the Altcha routes like every other request. Two of their
 * arguments trip rules at the strict paranoia levels:
 *
 * - **`json.payload`** of the verify request is the base64 of a JSON solution (salt, hashes,
 *   nonce), so its characters are random. At level 2 and above a few CRS rules match such text
 *   now and then (about one payload in five at levels 2 and 3, nearly all at level 4), and the
 *   visitor who just solved the challenge would be refused.
 * - **`rest_route`** is `/altcha/v1/…` under plain permalinks; level 4's strict character set
 *   (920273) refuses the slashes.
 *
 * Each exclusion is as narrow as it can be:
 *
 * - **Rules:** only those listed in {@see self::RULES}, each with its own arguments, all
 *   seen on real widget requests. Every other rule still reads both arguments.
 * - **Arguments:** `json.payload` only while every value of that name is a plain base64
 *   string of a sane length (a quote, a space, an angle bracket or a longer value is
 *   inspected in full); `rest_route` only because the request is the endpoint, which
 *   already pins its value to one of the two Altcha routes.
 * - **Route:** only the request the challenge page makes
 *   ({@see WafExemptions::is_challenge_endpoint()}: route, method, URL and shape).
 *
 * The server only base64-decodes `payload` and checks its HMAC (`AltchaService`); it is never
 * stored, run or echoed, so skipping these rules for it hides nothing from a plugin.
 * Headers, cookies and every other argument are not touched.
 */
class ChallengePayloadExclusion {

	/**
	 * CRS rule => arguments it leaves out: 920273 (strict character set), 942120 and 942432
	 * (SQL anomaly).
	 */
	private const RULES = array(
		920273 => array( 'json.payload', 'rest_route' ),
		942120 => array( 'json.payload' ),
		942432 => array( 'json.payload' ),
	);

	private const PAYLOAD = 'json.payload';

	/** Largest value treated as a payload: a real one is about 400 characters. */
	private const MAX_LENGTH = 2048;

	/** @var Request */
	private $request;

	/** @var bool|null Memoized: the request is the widget's own. */
	private $is_endpoint;

	/** @var bool|null Memoized: the request carries a plain base64 payload. */
	private $has_plain_payload;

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

		if ( null === $this->is_endpoint ) {
			$this->is_endpoint = WafExemptions::is_challenge_endpoint( $this->request );
		}

		if ( ! $this->is_endpoint ) {
			return array();
		}

		$excluded = array();
		foreach ( self::RULES[ $rule_id ] as $name ) {
			if ( self::PAYLOAD !== $name || $this->has_plain_payload() ) {
				$excluded[] = $name;
			}
		}

		return $excluded;
	}

	private function has_plain_payload(): bool {
		if ( null === $this->has_plain_payload ) {
			$this->has_plain_payload = $this->scan_payload();
		}

		return $this->has_plain_payload;
	}

	private function scan_payload(): bool {
		if ( 'POST' !== $this->request->get_method() ) {
			return false;
		}

		$found = false;
		foreach ( $this->request->args()->args() as $member ) {
			if ( self::PAYLOAD !== $member['name'] ) {
				continue;
			}
			if ( 1 !== preg_match( '/^[A-Za-z0-9+\/=]{1,' . self::MAX_LENGTH . '}$/D', $member['value'] ) ) {
				return false;
			}
			$found = true;
		}

		return $found;
	}
}
