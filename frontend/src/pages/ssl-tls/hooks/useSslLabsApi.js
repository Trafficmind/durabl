import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getSslLabs, startSslLabsScan } from '@api';
import { queryKeys } from 'lib/queryKeys';

// Just above the server's poll interval for a running assessment (10 s), so
// request jitter does not land inside the window and skip an upstream poll.
const POLL_MS = 11000;

export const useSslLabsQuery = () =>
	useQuery( {
		queryKey: queryKeys.sslLabs(),
		queryFn: getSslLabs,
		refetchInterval: ( query ) =>
			'running' === query.state.data?.assessment?.status
				? POLL_MS
				: false,
	} );

// The write answers with the fresh state, so the cache takes it as is.
export const useStartSslLabsScanMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: startSslLabsScan,
		onSuccess: ( state ) => qc.setQueryData( queryKeys.sslLabs(), state ),
	} );
};
