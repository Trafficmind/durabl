import { useQuery } from '@tanstack/react-query';
import { getCdnStatistics } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { buildPreviewCdnStatistics } from './previewCdnStatistics';

/**
 * While the CDN page is locked the query is disabled, so the tab shows a
 * sample payload through `placeholderData` rather than four zeroed KPI tiles
 * and two empty charts (see `lib/premiumPreview`).
 *
 * `placeholderData` is per-observer and never written to the query cache, so
 * this cannot leak into the dashboard's CDN cards — which read the same
 * `cdnStatistics` key but must stay genuinely empty, their lock overlay being
 * hover-only and their content therefore legible at rest.
 * @param params
 */
export const useCdnStatisticsQuery = ( params ) => {
	const { enabled, preview } = usePageGate( 'cdn' );
	return useQuery( {
		queryKey: queryKeys.cdnStatistics( params ),
		queryFn: () => getCdnStatistics( params ),
		enabled,
		placeholderData: preview
			? () => buildPreviewCdnStatistics( params?.period )
			: undefined,
	} );
};
