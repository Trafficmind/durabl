import { __ } from 'lib/i18n';
// ── WAF / Traffic Analysis (overview page) ───────────────────────────────────

export const TRAFFIC_ANALYTICS_SOURCES = {
	ALL: 'all',
	HTTP_REFERER: 'http_referer',
	HOST: 'host',
	COUNTRY_CODE: 'geoip2_data_country_code',
	REMOTE_ADDR: 'remote_addr',
	REQUEST_URI: 'request_uri',
	STATUS: 'status',
	ACTION: 'action',
	URI: 'uri',
	SOURCE_BROWSER: 'source_browser',
	DATA_CENTER: 'data_center',
	SOURCE_OPERATING_SYSTEM: 'source_operating_system',
	SOURCE_DEVICE_TYPE: 'source_device_type',
	SERVER_PROTOCOL: 'server_protocol',
	X_REQUESTED_WITH: 'x_requested_with',
	CACHE_STATUS: 'cache_status',
	SSL_PROTOCOL: 'ssl_protocol',
	SYSTEM_TYPE: 'system_type',
	MITIGATION_SERVICE: 'mitigation_service',
};

export const TRAFFIC_ANALYTICS_SOURCE_LABELS = {
	[ TRAFFIC_ANALYTICS_SOURCES.ALL ]: __( 'All' ),
	[ TRAFFIC_ANALYTICS_SOURCES.HTTP_REFERER ]: __( 'Referer host' ),
	[ TRAFFIC_ANALYTICS_SOURCES.HOST ]: __( 'Host' ),
	[ TRAFFIC_ANALYTICS_SOURCES.COUNTRY_CODE ]: __( 'Country' ),
	[ TRAFFIC_ANALYTICS_SOURCES.REMOTE_ADDR ]: __( 'Source IP' ),
	[ TRAFFIC_ANALYTICS_SOURCES.URI ]: __( 'Path' ),
	[ TRAFFIC_ANALYTICS_SOURCES.STATUS ]: __( 'Edge status code' ),
	[ TRAFFIC_ANALYTICS_SOURCES.ACTION ]: __( 'Security action' ),
	[ TRAFFIC_ANALYTICS_SOURCES.SOURCE_BROWSER ]: __( 'Source browser' ),
	[ TRAFFIC_ANALYTICS_SOURCES.DATA_CENTER ]: __( 'Data center' ),
	[ TRAFFIC_ANALYTICS_SOURCES.SOURCE_OPERATING_SYSTEM ]: __(
		'Source operating system'
	),
	[ TRAFFIC_ANALYTICS_SOURCES.SOURCE_DEVICE_TYPE ]:
		__( 'Source device type' ),
	[ TRAFFIC_ANALYTICS_SOURCES.SERVER_PROTOCOL ]: __( 'HTTP version' ),
	[ TRAFFIC_ANALYTICS_SOURCES.X_REQUESTED_WITH ]: __(
		'X-Requested-With header'
	),
	[ TRAFFIC_ANALYTICS_SOURCES.CACHE_STATUS ]: __( 'Cache status' ),
	[ TRAFFIC_ANALYTICS_SOURCES.SSL_PROTOCOL ]: __( 'SSL Protocol' ),
	[ TRAFFIC_ANALYTICS_SOURCES.MITIGATION_SERVICE ]:
		__( 'Mitigation service' ),
	[ TRAFFIC_ANALYTICS_SOURCES.SYSTEM_TYPE ]: __( 'Mitigation service' ),
};

// Sources backed by the analytics API and shown on the overview Traffic
// Analysis nav (keys of TRAFFIC_ANALYTICS_SOURCES).
export const TRAFFIC_ANALYTICS_SUPPORTED_SOURCES = [
	'ALL',
	'REMOTE_ADDR',
	'COUNTRY_CODE',
	'URI',
	'HTTP_REFERER',
	'SERVER_PROTOCOL',
	'STATUS',
	'SYSTEM_TYPE',
	'SOURCE_BROWSER',
	'SOURCE_OPERATING_SYSTEM',
	'SOURCE_DEVICE_TYPE',
	'SSL_PROTOCOL',
	'ACTION',
	'X_REQUESTED_WITH',
];

// ── Analytics domain constants (real-time HTTP, overview) ────────────────────

import { formatBytes, formatNumberShort, getColorShade } from 'lib/utils';
import { getCountryName } from 'lib/countries';
import {
	browserLabel,
	cacheStatusLabel,
	deviceTypeLabel,
	operatingSystemLabel,
	valueLabel,
} from 'lib/mappings';
import { getReasonPhrase } from 'lib/httpStatus';

export const TRAFFIC_METRICS = {
	REQUESTS: 'requests',
	DATA_TRANSFER: 'data_transfer',
	PAGE_VIEWS: 'page_views',
	VISITS: 'visits',
	API_REQUESTS: 'api_requests',
};

export const METRIC_CONFIG = {
	[ TRAFFIC_METRICS.REQUESTS ]: {
		// The metric the cards below chart while Users is selected: requests, not
		// the distinct visitors the Users card itself shows.
		title: __( 'Requests' ),
		// Labels that follow the selected KPI (Real-time HTTP): the Top
		// Countries footer and the sources breakdown title.
		countryTotalLabel: __( 'Total requests' ),
		breakdownTitle: __( 'Traffic breakdown' ),
		formatDisplayValue: formatNumberShort,
	},
	[ TRAFFIC_METRICS.DATA_TRANSFER ]: {
		title: __( 'Bandwidth' ),
		countryTotalLabel: __( 'Total data transfer' ),
		breakdownTitle: __( 'Data sources breakdown' ),
		formatDisplayValue: formatBytes,
	},
	[ TRAFFIC_METRICS.PAGE_VIEWS ]: {
		title: __( 'Page Views' ),
		countryTotalLabel: __( 'Total page views' ),
		breakdownTitle: __( 'View sources breakdown' ),
		formatDisplayValue: formatNumberShort,
	},
	[ TRAFFIC_METRICS.VISITS ]: {
		title: __( 'Visits' ),
		countryTotalLabel: __( 'Total visits' ),
		breakdownTitle: __( 'Visit sources breakdown' ),
		formatDisplayValue: formatNumberShort,
	},
	[ TRAFFIC_METRICS.API_REQUESTS ]: {
		title: __( 'API Requests' ),
		countryTotalLabel: __( 'Total API requests' ),
		breakdownTitle: __( 'API request sources breakdown' ),
		formatDisplayValue: formatNumberShort,
	},
};

export const OVER_TIME_SOURCES = {
	ALL: 'all',
	REFERER_HOST: 'referer_host',
	HOST: 'host',
	COUNTRY: 'country',
	PATH: 'path',
	EDGE_STATUS_CODE: 'edge_status_code',
	DATA_CENTER: 'data_center',
	SOURCE_BROWSER: 'source_browser',
	SOURCE_OS: 'source_os',
	SOURCE_DEVICE_TYPE: 'source_device_type',
	SOURCE_ASN: 'source_asn',
	SOURCE_IP: 'source_ip',
	HTTP_VERSION: 'http_version',
	CACHE_STATUS: 'cache_status',
	X_REQUESTED_WITH: 'x_requested_with',
};

const dataMapsFormatDisplayName = ( label ) => valueLabel( label );
const defaultFormatDisplayName = ( label ) =>
	! label ? __( 'Unknown' ) : label;

const getDataChartSourceAll = ( data ) => {
	const seriesData = {
		cached: { data: [], total: 0 },
		uncached: { data: [], total: 0 },
	};
	data.forEach( ( item ) => {
		seriesData.cached.total += item.cached;
		seriesData.cached.data.push( {
			period: item.period,
			label: 'cached',
			value: item.cached,
		} );
		seriesData.uncached.total += item.uncached;
		seriesData.uncached.data.push( {
			period: item.period,
			label: 'uncached',
			value: item.value,
			uncached: item.uncached,
		} );
	} );
	return seriesData;
};

const getTooltipFormatterSourceAll = ( params, getDisplayValue ) => {
	let total = 0;
	const result = params
		.map( ( { seriesName, value, marker, data } ) => {
			const customValue = data.label === 'cached' ? value : data.uncached;
			total += customValue || 0;
			return `${ marker } ${ seriesName }: <strong>${ getDisplayValue(
				customValue
			) }</strong>`;
		} )
		.join( '<br/>' );
	return (
		result +
		`<br/><strong style='margin-left: 18px'> ${ __(
			'Total:'
		) } ${ getDisplayValue( total ) }</strong>`
	);
};

export const OVER_TIME_SOURCES_CONFIG = {
	[ OVER_TIME_SOURCES.ALL ]: {
		type: OVER_TIME_SOURCES.ALL,
		title: __( 'All fields' ),
		formatDisplayName: ( label ) => dataMapsFormatDisplayName( label ),
		getDataChart: ( data ) => getDataChartSourceAll( data ),
		getTooltipFormatter: ( params, getDisplayValue ) =>
			getTooltipFormatterSourceAll( params, getDisplayValue ),
		getLineAreaStyleChart: ( index ) => ( {
			lineStyle: { color: 'transparent' },
			areaStyle: { color: getColorShade( index ) },
		} ),
	},
	[ OVER_TIME_SOURCES.REFERER_HOST ]: {
		type: OVER_TIME_SOURCES.REFERER_HOST,
		title: __( 'Referer host' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
	[ OVER_TIME_SOURCES.HOST ]: {
		type: OVER_TIME_SOURCES.HOST,
		title: __( 'Host' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
	[ OVER_TIME_SOURCES.COUNTRY ]: {
		type: OVER_TIME_SOURCES.COUNTRY,
		title: __( 'Country' ),
		formatDisplayName: getCountryName,
	},
	[ OVER_TIME_SOURCES.PATH ]: {
		type: OVER_TIME_SOURCES.PATH,
		title: __( 'Path' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
	[ OVER_TIME_SOURCES.DATA_CENTER ]: {
		type: OVER_TIME_SOURCES.DATA_CENTER,
		title: __( 'Data center' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
	[ OVER_TIME_SOURCES.EDGE_STATUS_CODE ]: {
		type: OVER_TIME_SOURCES.EDGE_STATUS_CODE,
		title: __( 'Edge status code' ),
		formatDisplayName: getReasonPhrase,
	},
	[ OVER_TIME_SOURCES.SOURCE_BROWSER ]: {
		type: OVER_TIME_SOURCES.SOURCE_BROWSER,
		title: __( 'Browser' ),
		formatDisplayName: browserLabel,
	},
	[ OVER_TIME_SOURCES.SOURCE_OS ]: {
		type: OVER_TIME_SOURCES.SOURCE_OS,
		title: __( 'Operating system' ),
		formatDisplayName: operatingSystemLabel,
	},
	[ OVER_TIME_SOURCES.SOURCE_DEVICE_TYPE ]: {
		type: OVER_TIME_SOURCES.SOURCE_DEVICE_TYPE,
		title: __( 'Device type' ),
		formatDisplayName: deviceTypeLabel,
	},
	[ OVER_TIME_SOURCES.SOURCE_ASN ]: {
		type: OVER_TIME_SOURCES.SOURCE_ASN,
		title: __( 'Source ASN' ),
		// Labels arrive as bare AS numbers (`0` = unresolved at the edge); the series
		// payload carries no organization name, unlike the breakdown card's rows.
		formatDisplayName: ( label ) =>
			! label || '0' === String( label )
				? __( 'Unknown' )
				: `AS${ label }`,
	},
	[ OVER_TIME_SOURCES.SOURCE_IP ]: {
		type: OVER_TIME_SOURCES.SOURCE_IP,
		title: __( 'Source IP' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
	[ OVER_TIME_SOURCES.HTTP_VERSION ]: {
		type: OVER_TIME_SOURCES.HTTP_VERSION,
		title: __( 'HTTP version' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
	[ OVER_TIME_SOURCES.CACHE_STATUS ]: {
		type: OVER_TIME_SOURCES.CACHE_STATUS,
		title: __( 'Cache status' ),
		formatDisplayName: cacheStatusLabel,
	},
	[ OVER_TIME_SOURCES.X_REQUESTED_WITH ]: {
		type: OVER_TIME_SOURCES.X_REQUESTED_WITH,
		title: __( 'Request header' ),
		formatDisplayName: ( label ) => defaultFormatDisplayName( label ),
	},
};

export const RANGE_MAP = {
	'30m': {
		range: 30,
		interval: 1,
		interval_str: '1m',
		interval_name: __( 'Previous 30 minutes' ),
	},
	'6h': {
		range: 60 * 6,
		interval: 10,
		interval_str: '10m',
		interval_name: __( 'Previous 6 hours' ),
	},
	'12h': {
		range: 60 * 12,
		interval: 30,
		interval_str: '30m',
		interval_name: __( 'Previous 12 hours' ),
	},
	'24h': {
		range: 60 * 24,
		interval: 60,
		interval_str: '1h',
		interval_name: __( 'Previous 24 hours' ),
	},
	'7d': {
		range: 7 * 60 * 24,
		interval: 60 * 24,
		interval_str: '1d',
		interval_name: __( 'Previous 7 days' ),
	},
	'30d': {
		range: 30 * 60 * 24,
		interval: 60 * 24,
		interval_str: '1d',
		interval_name: __( 'Previous 30 days' ),
	},
};
