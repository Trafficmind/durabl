<?php
namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

class AnalyticsPeriod {

	const PERIOD_30M = '30m';
	const PERIOD_6H  = '6h';
	const PERIOD_12H = '12h';
	const PERIOD_24H = '24h';
	const PERIOD_7D  = '7d';
	const PERIOD_30D = '30d';

	/**
	 * The one period set every period-aware route declares — traffic, security,
	 * web, cache, crawler, bot-detection, DNS and CDN alike. It is the list the
	 * shared frontend selector renders (`constants/periods.js`), and both data
	 * sources accept all of it: the local tier ladder ({@see AnalyticsTier}) and
	 * the panel's `chart.period_intervals` config behind every remote proxy.
	 *
	 * Per-screen subsets are what let a page drift from the selector, so add one
	 * only for a screen with its own selector, and only after checking both
	 * sources — an enum narrower than the control is a range the user can pick
	 * and the contract says does not exist.
	 */
	const ANALYTICS_PERIODS = array(
		self::PERIOD_30M,
		self::PERIOD_6H,
		self::PERIOD_12H,
		self::PERIOD_24H,
		self::PERIOD_7D,
		self::PERIOD_30D,
	);

	/** OWASP log reports: no shared selector feeds them, hence the own set. */
	const LOG_PERIODS = array(
		self::PERIOD_24H,
		self::PERIOD_7D,
		self::PERIOD_30D,
	);

	const DEFAULT_PERIOD = self::PERIOD_24H;
}
