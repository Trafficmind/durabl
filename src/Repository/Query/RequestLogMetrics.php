<?php
namespace Durabl\Plugin\Repository\Query;

use Durabl\Plugin\RequestLog\RequestLogType;
use Durabl\Plugin\RequestLog\RequestType;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical SQL conditions behind every counter the traffic rollup stores — the one
 * definition of what a "page view", a "visit", an "event" or a "threat" is. The
 * three content conditions mirror the platform's inputs column for column:
 * response Content-Type, `request_type`, response status.
 *
 * Raw, unwrapped column conditions with exactly two consumers:
 * {@see \Durabl\Plugin\Tools\Analytics\TrafficMetrics} and
 * {@see \Durabl\Plugin\Tools\Analytics\CrawlerMetrics} build the fold
 * expressions from them, and every report reads those counters. Defining a
 * condition anywhere else is how two pages start counting different populations;
 * `RequestLogMetricsTest` guards the derivation.
 *
 * Hardcoded, never user input. '%%' is a literal LIKE wildcard that survives
 * $wpdb->prepare() as a single '%' — every consumer routes through prepare().
 */
final class RequestLogMetrics {

	/**
	 * Raw condition: an HTML document served OK. The `request_type` test is what
	 * keeps an AJAX call answering with HTML out of the page-view count; a row the
	 * recorder could not classify ({@see RequestType::UNKNOWN}) is excluded, so this
	 * is a lower bound rather than a guess.
	 */
	public const PAGE_VIEWS = "`sent_mime_type` LIKE 'text/html%%' AND `request_type` = '" . RequestType::DOC . "' AND `response_status` = 200";

	/** Raw condition: a page view entered from another host (a "visit"). */
	public const VISITS = self::PAGE_VIEWS . " AND `referer` NOT LIKE CONCAT('%%', `host`, '%%')";

	/** Raw condition: a JSON/XML response (an "API request"). */
	public const API_REQUESTS = "(`sent_mime_type` LIKE 'application/json%%' OR `sent_mime_type` LIKE 'application/xml%%')";

	/**
	 * Raw condition: a WAF/security event — a non-proxy verdict, or a proxied
	 * request OWASP still scored. Stored as the `waf_events` counter, which the
	 * `events_*` reports read.
	 */
	public const WAF_EVENTS = "`system_type` <> 'proxy' OR `anomaly_score` > 0";

	/**
	 * Raw condition: a threat — a request some layer blocked or challenged.
	 *
	 * Deliberately narrower than {@see self::WAF_EVENTS}, which also counts a proxied
	 * request OWASP merely scored — every scored row while OWASP runs in LOG mode.
	 * Collapsing the two counters would inflate the threat cards on any site not
	 * running OWASP in BLOCK mode.
	 */
	public const THREATS = "`system_type` <> 'proxy'";

	/**
	 * Raw condition: a crawler request the proxy let through — what Crawl Control
	 * calls "allowed" / "successful" traffic.
	 *
	 * Deliberately `= 'proxy'` rather than `NOT IN (blocked…)`: the two differ on any
	 * future verdict that is neither, and these reports count the positive case.
	 */
	public const CRAWL_ALLOWED = "`system_type` = '" . RequestLogType::SYSTEM_TYPE_PROXY . "'";

	/**
	 * Raw condition: a crawler request some layer blocked or challenged.
	 *
	 * Built from the {@see RequestLogType} vocabulary rather than an inline verdict
	 * list, so a new blocking verdict counts the moment it is added. Never user input;
	 * `CrawlerMetricsTest` pins the set.
	 *
	 * @phpstan-return literal-string
	 */
	public static function crawl_blocked(): string {
		$types = array_merge( RequestLogType::SYSTEM_TYPES_BLOCK, RequestLogType::SYSTEM_TYPES_CHALLENGE );

		return "`system_type` IN ('" . implode( "', '", $types ) . "')";
	}

	/**
	 * Raw condition: a request some layer blocked (no challenges) — the population of the
	 * "Blocked requests" figures, which read the {@see RequestLogType::SYSTEM_TYPES_BLOCK}
	 * labels of the `system_type` dimension. Stored as the visitors' `blocked` counter.
	 *
	 * @phpstan-return literal-string
	 */
	public static function blocked(): string {
		return "`system_type` IN ('" . implode( "', '", RequestLogType::SYSTEM_TYPES_BLOCK ) . "')";
	}
}
