import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { getAICrawlSettings, updateAICrawlSettings } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

export const useCrawlSettingsQuery = ( params ) => {
	return useQuery( {
		queryKey: queryKeys.aiCrawlSettings(),
		queryFn: () => getAICrawlSettings( params ),
	} );
};

export const useUpdateCrawlSettingsMutation = () => {
	const qc = useQueryClient();
	return useMutation( {
		mutationFn: ( payload ) => updateAICrawlSettings( payload ),
		meta: {
			successToast: __( 'Crawl settings saved' ),
			// A failed save is reported inline instead — SaveCancelButtons prints
			// the reason and swaps Save for Retry (TM-2675) — so the shared toast
			// would say it a second time.
			skipErrorToast: true,
		},
		onSuccess: () =>
			qc.invalidateQueries( { queryKey: queryKeys.aiCrawlSettings() } ),
	} );
};
