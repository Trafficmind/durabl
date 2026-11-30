<?php
namespace Durabl\Plugin\Waf\AiCrawler;

use Durabl\Plugin\Http\Request;
use Durabl\Plugin\Tools\UserAgent\CrawlerSignatures;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;

defined( 'ABSPATH' ) || exit;

/**
 * The crawler a request is (TM-2942): the code its User-Agent claims, unless the
 * claim is checked against the crawler's published IP ranges and fails — then
 * {@see UserAgentParser::UNKNOWN_CRAWLER_CODE}, as the edge's `crawlerCodeFor`
 * answers. The one place {@see AiCrawlerFirewall} and the request recorder take
 * the code from, so what is blocked and what is counted cannot disagree.
 *
 * One deliberate difference from the edge: where the edge drops the code when
 * it cannot verify ({@see CrawlerIpVerifier::UNAVAILABLE}), this keeps the
 * User-Agent's. Missing data is a common, lasting state here (no download yet,
 * a panel that stopped refreshing it), and dropping every crawler's identity
 * then would empty the Crawl Control table and lift every crawler block.
 *
 * Without a code there is nothing to verify, and the reserved unknown-bot code
 * names no vendor, so neither costs a lookup. An exempt crawler (webhooks) is
 * never blocked, so it is never verified either: ranges trailing a vendor would
 * otherwise turn a payment or repository delivery into a blockable unknown bot. The firewall and the recorder ask
 * about the same request, so the answer is kept for that request object.
 */
final class CrawlerIdentity {

	/** @var array{request: Request, code: string, resolved: string}|null */
	private static $memo;

	public static function resolve( ?string $user_agent_code, Request $request ): ?string {
		if ( null === $user_agent_code || UserAgentParser::UNKNOWN_CRAWLER_CODE === $user_agent_code || CrawlerSignatures::is_exempt( $user_agent_code ) ) {
			return $user_agent_code;
		}
		if ( null !== self::$memo && self::$memo['request'] === $request && self::$memo['code'] === $user_agent_code ) {
			return self::$memo['resolved'];
		}

		$resolved   = CrawlerIpVerifier::MISMATCHED === CrawlerIpVerifier::verdict( $user_agent_code, $request )
			? UserAgentParser::UNKNOWN_CRAWLER_CODE
			: $user_agent_code;
		self::$memo = array(
			'request'  => $request,
			'code'     => $user_agent_code,
			'resolved' => $resolved,
		);

		return $resolved;
	}

	/** Forget the remembered answer, e.g. after the crawler IP data changed. */
	public static function reset(): void {
		self::$memo = null;
	}
}
