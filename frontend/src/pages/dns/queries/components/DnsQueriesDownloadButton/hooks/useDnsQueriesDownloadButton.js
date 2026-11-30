import { useCsvDownload } from 'hooks/useCsvDownload';
import { datacenterLabel } from 'lib/datacenters';
import { useDnsQueriesApi } from '../../../hooks/useDnsQueriesApi';

const DOWNLOAD_HEADERS = [ 'value', 'name', 'code', 'lat', 'lon' ];

// Exported for tests.
export const DOWNLOAD_ACCESSORS = {
	value: ( item ) => item.count,
	// English panel names, so the file does not depend on the WordPress locale.
	name: ( item ) =>
		item.info?.city && item.info?.country
			? `${ item.info.city }, ${ item.info.country }`
			: datacenterLabel( item.info ),
	code: ( item ) => item.info?.code,
	lat: ( item ) => item.info?.latitude,
	lon: ( item ) => item.info?.longitude,
};

/**
 * CSV export of the datacenter breakdown. Takes the page's selected period AND
 * row count, so the file is the table the operator is looking at. Both used to
 * come from DNS_QUERIES_DEFAULTS, which exported a fixed top 5 of the last 24
 * hours whatever the screen said — and, because both are part of the query key,
 * fetched a second copy of the report to do it.
 *
 * @param {Object} root0
 * @param {string} root0.period reporting range, e.g. '24h'
 * @param {string} root0.items  top-N row count, e.g. '5'
 */
export const useDnsQueriesDownloadButton = ( { period, items } ) => {
	const { analyticsData } = useDnsQueriesApi( {
		period,
		items,
	} );

	const handleDownload = useCsvDownload( {
		headers: DOWNLOAD_HEADERS,
		data: analyticsData.datacenter_counts || [],
		accessors: DOWNLOAD_ACCESSORS,
		fileName: 'dns_queries_report.csv',
	} );

	return { handleDownload };
};
