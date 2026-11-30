<?php
namespace Durabl\Plugin\Waf\AiCrawler;

use Durabl\Plugin\Compat\Cron;
use Durabl\Plugin\Http\Request;
use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\Service\BlockedCrawlersService;
use Durabl\Plugin\Tools\RobotsSnapshotRequest;
use Durabl\Plugin\Tools\UserAgent\UserAgentParser;
use Durabl\Plugin\Waf\WafErrorPage;
use Durabl\Plugin\Waf\WafExemptions;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks requests from AI/LLM crawlers the admin has locally blocked.
 *
 * The local counterpart to the crawl-control the edge enforces: the
 * blocked-code list lives in a local option ({@see BlockedCrawlersService}),
 * written by the status routes on an unbound site and mirrored from the
 * panel's statuses on a bound one. On a proxied host this layer is not
 * registered at all and the edge blocks instead; on a bound host the edge
 * does not serve, it enforces the panel's statuses from that mirror.
 *
 * Enforced on every plan (TM-2942): the list and its switches are free, so
 * no entitlement stands between a stored block and this layer.
 *
 * When the request's User-Agent resolves to a blocked crawler code it records
 * the verdict and serves the configured crawler-only 402/403 response.
 *
 * {@see UserAgentParser::UNKNOWN_CRAWLER_CODE} is one of those codes and needs no
 * branch here — what keeps a visitor out of it is the parser's pair (the bot
 * bucket *and* no resolved browser engine), not a test in this layer. Widening
 * that pair widens this block with it.
 */
class AiCrawlerFirewall {

	/** @var Request */
	private $request;
	/** @var BlockedCrawlersService */
	private $blocked;

	public static function inspect(): void {
		( new self( Request::instance(), new BlockedCrawlersService() ) )->run();
	}

	public function __construct( Request $request, BlockedCrawlersService $blocked ) {
		$this->request = $request;
		$this->blocked = $blocked;
	}

	public function run(): void {
		// An externally triggered wp-cron.php hit carries no header this layer could
		// recognise — `is_self_request()` covers only the plugin's own loopback — and
		// the common production setup (`DISABLE_WP_CRON` plus a system crontab
		// running curl) sends exactly the UA the reserved code exists to catch. Left
		// alone, an operator blocking unknown bots stops their own cron: the
		// heartbeat, the request-log trim, the scheduled scan and the rollups, with a
		// 403 in the access log as the only trace.
		//
		// Deliberately the bare `wp_doing_cron()`, the same cheap looseness
		// {@see \Durabl\Plugin\Waf\Challenge\ChallengeFirewall} takes for the
		// same reason: anyone can set `DOING_CRON` by requesting the file, and they
		// gain nothing by it — wp-cron.php serves no content, it runs due events and
		// exits, which any visitor triggers anyway on the default schedule. The rule
		// layers still police the file.
		if ( Cron::doing_cron() ) {
			return;
		}

		if ( WafExemptions::is_admin_request() ) {
			return;
		}

		if ( WafExemptions::is_self_request() ) {
			return;
		}

		// No exemption for the Altcha routes: a blocked crawler gets no cookie from
		// solving the challenge, so refusing it there loses nothing.

		// The panel's signed push, its proxy-detection callback and its performance host
		// proof callback come with a generic HTTP agent; never a crawler.
		if ( WafExemptions::is_webhook_request( $this->request ) || WafExemptions::is_proxy_detection_callback( $this->request ) || WafExemptions::is_performance_host_proof( $this->request ) ) {
			return;
		}

		// Allowlisted client: a blocked crawler code must not override the
		// operator's explicit allow rule.
		if ( WafExemptions::is_allowlisted( $this->request ) ) {
			return;
		}

		// One option read; the catalogue is consulted only once the request is a crawler.
		$stored = $this->blocked->stored_codes();
		if ( empty( $stored ) ) {
			return;
		}

		// A claim its IP ranges refute is an unknown bot (CrawlerIdentity).
		$code = CrawlerIdentity::resolve( UserAgentParser::parse( $this->request->get_user_agent() )->crawler_code, $this->request );
		if ( null === $code ) {
			return;
		}

		// A grouped crawler is blocked through its group's code; exempt ones never are.
		$listed = UserAgentParser::listed_code( $code );
		if ( null === $listed || ! in_array( $listed, BlockedCrawlersService::fold( $stored ), true ) ) {
			return;
		}

		// The plugin's own robots.txt snapshot carries a bot-shaped User-Agent. Blocked
		// here, every local robots violation would stay unevaluated on exactly the sites
		// blocking unknown bots. Its signature is checked only on the way to a block and
		// only for the public file it fetches, so it opens nothing else.
		if ( '/robots.txt' === $this->request->get_uri_path() && RobotsSnapshotRequest::matches( $this->request ) ) {
			return;
		}

		$this->request->set_verdict(
			RequestLogType::SYSTEM_TYPE_BLOCK_BY_AI_CRAWLER,
			array( 'crawler_code' => $code )
		);
		WafErrorPage::crawler_block();
	}
}
