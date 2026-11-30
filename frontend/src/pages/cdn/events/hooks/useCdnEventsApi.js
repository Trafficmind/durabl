import { useQuery, keepPreviousData } from '@tanstack/react-query';
import { getCdnEvents } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { buildPreviewCdnEvents } from './previewCdnEvents';

// One page of the CDN audit log (react-admin pagination on the panel side).
// Previous data is kept while a page/filter change loads so the table doesn't
// collapse between fetches.
//
// `period` is the page's selector window; it is part of the query key, so a
// new period is a new request rather than a re-filter of the cached page.
//
// Locked: the query is disabled, so it serves a sample log through
// `placeholderData` rather than an empty table (see `lib/premiumPreview`). The
// preview takes precedence over `keepPreviousData`, which only matters while
// paging between real pages — impossible when the query never runs.
export const useCdnEventsQuery = ( {
	page,
	perPage,
	actionType,
	fileName,
	period,
} ) => {
	const { enabled, preview } = usePageGate( 'cdn' );
	const range = { _start: ( page - 1 ) * perPage, _end: page * perPage };
	return useQuery( {
		queryKey: queryKeys.cdnEvents( {
			page,
			perPage,
			actionType,
			fileName,
			period,
		} ),
		queryFn: () =>
			getCdnEvents( {
				action_type: actionType || undefined,
				filename: fileName || undefined,
				period,
				...range,
			} ),
		placeholderData: preview
			? () => buildPreviewCdnEvents( { ...range, period } )
			: keepPreviousData,
		enabled,
	} );
};
