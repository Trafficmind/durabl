import { useQuery, useQueryClient } from '@tanstack/react-query';
import { getCrawlReportSource } from '@api';
import { queryKeys } from 'lib/queryKeys';

const sourceKey = queryKeys.crawlReportSource();
const selectionKey = queryKeys.crawlReportSelection();
// Mirrors Service\CrawlReportSource::SOURCE_*; anything else falls back to `auto`.
const initialSelection = () => {
	const selected = new URL( window.location.href ).searchParams.get(
		'report_source'
	);
	return [ 'local', 'edge' ].includes( selected ) ? selected : 'auto';
};

/** One source choice shared by every Crawl Control report, including the dashboard card. */
export const useCrawlReportSource = () => {
	const qc = useQueryClient();
	const metadata = useQuery( {
		queryKey: sourceKey,
		queryFn: getCrawlReportSource,
		staleTime: 0,
		refetchInterval: 60000,
	} );
	const { data: selected } = useQuery( {
		queryKey: selectionKey,
		queryFn: initialSelection,
		initialData: initialSelection,
		enabled: false,
	} );
	const source = metadata.data?.available_sources.includes( selected )
		? selected
		: metadata.data?.source;
	return {
		...metadata,
		source,
		fingerprint: metadata.data
			? `${ metadata.data.revision }:${ source }`
			: null,
		setSource: ( value ) => {
			if ( ! metadata.data?.available_sources.includes( value ) ) {
				return;
			}
			qc.setQueryData( selectionKey, value );
			const url = new URL( window.location.href );
			url.searchParams.set( 'report_source', value );
			window.history.replaceState( null, '', url );
		},
	};
};

/**
 * Source and coverage are part of the key; an old response can never fill the new view.
 *
 * @param {Function} keyFactory  Existing report key factory.
 * @param {Function} fetchReport Report API function.
 * @param {Object}   params      Report filters and pagination.
 * @param {Object}   options     Additional query options.
 */
export const useCrawlReportQuery = (
	keyFactory,
	fetchReport,
	params,
	options = {}
) => {
	const metadata = useCrawlReportSource();
	const qc = useQueryClient();
	const query = useQuery( {
		...options,
		queryKey: [ ...keyFactory( params ), metadata.fingerprint ],
		queryFn: async () => {
			try {
				return await fetchReport( {
					...params,
					report_source: metadata.source,
				} );
			} catch ( error ) {
				if ( error?.code === 'crawl_report_source_changed' ) {
					qc.invalidateQueries( { queryKey: sourceKey } );
				}
				throw error;
			}
		},
		enabled: !! metadata.fingerprint && options.enabled !== false,
		meta: { crawlReport: true, fingerprint: metadata.fingerprint },
	} );
	return metadata.isError
		? {
				...query,
				isLoading: false,
				isPending: false,
				isError: true,
				error: metadata.error,
		  }
		: {
				...query,
				isLoading:
					options.enabled !== false &&
					( ! metadata.fingerprint || query.isLoading ),
		  };
};
