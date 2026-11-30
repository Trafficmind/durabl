import { previewPage } from 'lib/premiumPreview';

/**
 * Sample rows for a locked DNS → Records tab, so the table reads as a
 * configured zone rather than an empty grid.
 *
 * Only ever rendered behind the upsell overlay; see `lib/premiumPreview`.
 *
 * `type` drives the Proxy Status badge via `dnsProxyRecordTypes` (`A`/`CNAME`
 * proxy, everything else is DNS-only) and `ttl` must be one of
 * `TTL_SELECT_OPTIONS`'s values or the cell falls back to the raw number.
 */
const RECORDS = [
	{ type: 'A', name: '@', content: '203.0.113.10', ttl: 0 },
	{ type: 'A', name: 'www', content: '203.0.113.10', ttl: 0 },
	{ type: 'CNAME', name: 'cdn', content: 'cdn.example.com', ttl: 0 },
	{ type: 'MX', name: '@', content: 'mail.example.com', ttl: 3600 },
	{
		type: 'TXT',
		name: '@',
		content: 'v=spf1 include:_spf.example.com ~all',
		ttl: 3600,
	},
	{ type: 'AAAA', name: '@', content: '2001:db8::10', ttl: 0 },
	{ type: 'NS', name: '@', content: 'ns1.trafficmind.net', ttl: 86400 },
	{ type: 'CNAME', name: 'mail', content: 'mail.example.com', ttl: 300 },
];

/**
 * `getDnsRecords` envelope — the endpoint returns the paginated REST body
 * directly, so the shape is `{ data, totalCount }` rather than a `{ data }`
 * wrapper. Honours the caller's `_start`/`_end` window.
 *
 * @param {Object} params { _start, _end, … }
 */
export const buildPreviewDnsRecords = ( params = {} ) => {
	const all = RECORDS.map( ( record, index ) => ( {
		id: index + 1,
		...record,
		proxy_status: index % 3 !== 0,
	} ) );

	return previewPage( all, params );
};
