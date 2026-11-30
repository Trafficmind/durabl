import { http } from './http';

export const getCrawlReportSource = () =>
	http.get( '/ai-crawlers/report-source' );

export const getCrawlControlDomain = () =>
	http.get( '/ai-crawlers/domain' ).then( ( data ) => ( { data } ) );

export const getAICrawlers = ( { period, report_source: reportSource } = {} ) =>
	http
		.get( '/ai-crawlers', { period, report_source: reportSource } )
		.then( ( data ) => ( { data } ) );

export const getCrawlersSummary = ( {
	period,
	report_source: reportSource,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http
		.get( '/ai-crawlers/crawlers-summary', {
			period,
			report_source: reportSource,
			crawler_name: crawlerName,
			company,
			category,
		} )
		.then( ( data ) => ( { data } ) );

export const updateAICrawlerStatus = ( {
	crawler_id: crawlerId,
	code,
	status,
} = {} ) =>
	http
		.put( '/ai-crawlers/status', {
			// Bound sites are addressed by integer id, unbound (local) sites by
			// catalogue code; the backend uses whichever applies to its mode.
			// Always send both keys — coalesce the absent one to its REST
			// schema default (0 / '') so JSON serialization can't drop it
			// (undefined values are omitted) and type validation still passes.
			crawler_id: crawlerId ?? 0,
			code: code ?? '',
			status,
		} )
		.then( ( data ) => ( { data } ) );

export const updateAICrawlersStatusBatch = ( {
	crawler_ids: crawlerIds,
	codes,
	status,
} = {} ) =>
	http
		.put( '/ai-crawlers/status/batch', {
			// Same dual addressing as the single-crawler endpoint above: bound
			// sites use integer ids, unbound (local) sites use catalogue codes.
			crawler_ids: crawlerIds ?? [],
			codes: codes ?? [],
			status,
		} )
		.then( ( data ) => ( { data } ) );

export const getAICrawlTotalRequestsStats = ( {
	period,
	report_source: reportSource,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http
		.get( '/ai-crawlers/total-requests', {
			period,
			report_source: reportSource,
			crawler_name: crawlerName,
			company,
			category,
		} )
		.then( ( data ) => ( { data } ) );

export const getMostCrawledPaths = ( {
	period,
	report_source: reportSource,
	_start,
	_end,
	status,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http.get( '/ai-crawlers/most-crawled-paths', {
		period,
		report_source: reportSource,
		_start,
		_end,
		status,
		crawler_name: crawlerName,
		company,
		category,
	} );

export const getMostCrawledPathPatterns = ( {
	period,
	report_source: reportSource,
	_start,
	_end,
	status,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http.get( '/ai-crawlers/most-crawled-path-patterns', {
		period,
		report_source: reportSource,
		_start,
		_end,
		status,
		crawler_name: crawlerName,
		company,
		category,
	} );

export const getRobotsStatus = () =>
	http.get( '/ai-crawlers/robots/status' ).then( ( data ) => ( { data } ) );

export const switchMarkdown = () =>
	http.put( '/ai-crawlers/markdown' ).then( ( data ) => ( { data } ) );

export const switchRobotsPolicy = ( { status } = {} ) =>
	http
		.put( '/ai-crawlers/robots', { status: !! status } )
		.then( ( data ) => ( { data } ) );

export const getAIReferralTraffic = ( {
	period,
	report_source: reportSource,
	limit,
	metric_type: metricType,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http
		.get( '/ai-crawlers/ai-referral-traffic', {
			period,
			report_source: reportSource,
			limit,
			metric_type: metricType,
			crawler_name: crawlerName,
			company,
			category,
		} )
		.then( ( data ) => ( { data } ) );

export const getAIAllowedTrafficOverTime = ( {
	period,
	report_source: reportSource,
	limit,
	source,
	metric_type: metricType,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http
		.get( '/ai-crawlers/allowed-traffic-over-time', {
			period,
			report_source: reportSource,
			limit,
			source,
			metric_type: metricType,
			crawler_name: crawlerName,
			company,
			category,
		} )
		.then( ( data ) => ( { data } ) );

export const getAIStatusCodesTraffic = ( {
	period,
	report_source: reportSource,
	limit,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http
		.get( '/ai-crawlers/status-codes-traffic', {
			period,
			report_source: reportSource,
			limit,
			crawler_name: crawlerName,
			company,
			category,
		} )
		.then( ( data ) => ( { data } ) );

export const getRobotsAvailability = ( {
	period,
	report_source: reportSource,
	_start,
	_end,
	crawler_name: crawlerName,
	company,
	category,
} = {} ) =>
	http.get( '/ai-crawlers/robots/availability', {
		period,
		report_source: reportSource,
		_start,
		_end,
		crawler_name: crawlerName,
		company,
		category,
	} );

export const getAICrawlSettings = () =>
	http.get( '/ai-crawlers/settings' ).then( ( data ) => ( { data } ) );

export const updateAICrawlSettings = ( {
	response_code: responseCode,
	response_message: responseMessage,
} = {} ) =>
	http
		.put( '/ai-crawlers/settings', {
			response_code: responseCode,
			response_message: responseMessage,
		} )
		.then( ( data ) => ( { data } ) );
