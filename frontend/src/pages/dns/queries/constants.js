import { __ } from 'lib/i18n';
import { DEFAULT_PERIOD } from 'constants/periods';

export const QUERIES_KEY = {
	QUERY_NAME: 'query_name',
	QUERY_TYPE: 'query_type',
	RESPONSE_CODE: 'response_code',
	SOURCE_IP: 'source_ip',
	DATACENTER: 'datacenter',
};

export const DNS_QUERIES_DEFAULTS = {
	period: DEFAULT_PERIOD,
	items: '5',
};

export const DNS_QUERIES_TABS = [
	{
		type: QUERIES_KEY.QUERY_NAME,
		title: __( 'Query name' ),
		itemNameKey: 'domain',
	},
	{
		type: QUERIES_KEY.QUERY_TYPE,
		title: __( 'Query type' ),
		itemNameKey: 'query_type',
	},
	{
		type: QUERIES_KEY.RESPONSE_CODE,
		title: __( 'Response code' ),
		itemNameKey: 'response_code',
	},
	{
		type: QUERIES_KEY.SOURCE_IP,
		title: __( 'Source IP' ),
		itemNameKey: 'source_ip',
	},
	{
		type: QUERIES_KEY.DATACENTER,
		title: __( 'Datacenter' ),
		itemNameKey: 'datacenter',
	},
];
