import { useQuery } from '@tanstack/react-query';
import { getSslTlsStats } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { usePageGate } from 'hooks/useFeatureGate';
import { buildPreviewTlsStats } from './previewTlsStats';

export const useTlsStats = () => {
	const { enabled, preview } = usePageGate( 'sslTls' );
	const { data, isLoading, isError } = useQuery( {
		queryKey: queryKeys.sslTlsStats( '24h' ),
		queryFn: getSslTlsStats,
		enabled,
		placeholderData: preview ? buildPreviewTlsStats : undefined,
		select: ( stats ) => ( Array.isArray( stats ) ? stats : [] ),
	} );

	return {
		stats: data ?? [],
		loading: isLoading && ! preview,
		unavailable: isError,
	};
};
