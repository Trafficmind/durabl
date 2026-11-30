import { __ } from 'lib/i18n';

export const STATUS_FILTER_OPTIONS = [
	{ value: 0, label: __( 'All' ) },
	{ value: 200, label: '2xx' },
	{ value: 300, label: '3xx' },
	{ value: 400, label: '4xx' },
	{ value: 500, label: '5xx' },
];

export const AI_METRIC_TYPE = {
	REQUESTS: 'requests',
	BYTES: 'bytes',
};

export const AI_REFERRAL_TRAFFIC_FILTER = {
	SOURCES: 'sources',
	DESTINATIONS: 'destinations',
};

export const AI_METRIC_SOURCE = {
	CRAWLER: 'crawler',
	CATEGORY: 'category',
	OPERATOR: 'operator',
	HTTP_CONTENT_TYPE: 'http_content_type',
	HOST: 'host',
};

export const AI_METRIC_SOURCE_LABEL = {
	[ AI_METRIC_SOURCE.CRAWLER ]: __( 'Crawler' ),
	[ AI_METRIC_SOURCE.CATEGORY ]: __( 'Category' ),
	[ AI_METRIC_SOURCE.OPERATOR ]: __( 'Operator' ),
	[ AI_METRIC_SOURCE.HTTP_CONTENT_TYPE ]: __( 'Content type' ),
	[ AI_METRIC_SOURCE.HOST ]: __( 'Host' ),
};
