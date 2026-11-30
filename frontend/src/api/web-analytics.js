import { http } from './http';

const R = '/analytics/web';

const dimensionParams = ( {
	period,
	isVisitStatistic,
	items,
	limit,
	type,
} = {} ) => {
	const params = {};
	if ( period !== undefined ) {
		params.period = period;
	}
	if ( isVisitStatistic !== undefined ) {
		params.isVisitStatistic = isVisitStatistic;
	}
	const resolvedItems = items ?? limit;
	if ( resolvedItems !== undefined ) {
		params.items = resolvedItems;
	}
	if ( type !== undefined ) {
		params.type = type;
	}
	return params;
};

// ── Visitor Analytics — metric toggle ─────────────────────────────────
export const getMetricCheckStatus = () => http.get( `${ R }/metric-status` );

export const setMetricCheckStatus = ( { status } = {} ) =>
	http.put( `${ R }/metric-status`, { status: !! status } );

// ── Visitor Analytics — totals (visits & page views) ─────────────────
export const getTotalPageStatistic = ( params = {} ) =>
	http.get( `${ R }/total-visits-views`, dimensionParams( params ) );

// ── Visitor Analytics — breakdown tabs ───────────────────────────────
export const getWebAnalyticsStatisticReferer = ( params = {} ) =>
	http.get( `${ R }/statistic-referer`, dimensionParams( params ) );

export const getWebAnalyticsStatisticHost = ( params = {} ) =>
	http.get( `${ R }/statistic-host`, dimensionParams( params ) );

export const getWebAnalyticsStatisticCountry = ( params = {} ) =>
	http.get( `${ R }/statistic-country`, dimensionParams( params ) );

export const getWebAnalyticsStatisticPath = ( params = {} ) =>
	http.get( `${ R }/statistic-path`, dimensionParams( params ) );

export const getWebAnalyticsStatisticBrowser = ( params = {} ) =>
	http.get( `${ R }/statistic-browser`, dimensionParams( params ) );

// ── Visitor Analytics — statistic breakdown cards ────────────────────
export const getWebAnalyticsStatistics = ( params = {} ) =>
	http.get( `${ R }/list-request`, dimensionParams( params ) );

// ── Visitor Analytics — map ───────────────────────────────────────────
export const getWebAnalyticsStatisticMapCountry = ( params = {} ) =>
	http.get( `${ R }/map-country`, dimensionParams( params ) );

export const getUniqueCountriesAndIPs = ( { period } = {} ) =>
	http.get( `${ R }/total-country-ips`, { period } );

// ── Load Time (RUM) ───────────────────────────────────────────────────
export const getPageLoadSummary = ( params = {} ) =>
	http.get( `${ R }/page-load-summary`, dimensionParams( params ) );

export const getWebStatisticsWithPageLoad = ( params = {} ) =>
	http.get( `${ R }/page-load-statistic-summary`, dimensionParams( params ) );

export const getWebStatisticCountryWithPageLoad = ( params = {} ) =>
	http.get( `${ R }/page-load-country-summary`, dimensionParams( params ) );

// ── Core Web Vitals (RUM) ─────────────────────────────────────────────
export const getAllWebVitalsStatistics = ( params = {} ) =>
	http.get( `${ R }/core-web-vitals-all`, dimensionParams( params ) );

export const getStatisticINPValues = ( params = {} ) =>
	http.get( `${ R }/core-web-vitals-inp`, dimensionParams( params ) );

export const getStatisticCLSValues = ( params = {} ) =>
	http.get( `${ R }/core-web-vitals-cls`, dimensionParams( params ) );

export const getLCPPercentiles = ( params = {} ) =>
	http.get( `${ R }/core-web-vitals-percentiles`, dimensionParams( params ) );

export const getLCPByElements = ( params = {} ) =>
	http.get( `${ R }/core-web-vitals-lcp-element`, dimensionParams( params ) );
