import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { getScanStatus, startScan } from '@api';
import { queryKeys } from 'lib/queryKeys';

const SCAN_POLL_MS = 2000;

/**
 * Live scan status. Polls every 2s while a scan is active (so the check icons
 * turn green as each stage completes), idle otherwise. `is_locked` is the
 * backend's authoritative "scan running" signal — the raw status option can lag
 * behind it — and `scanActive` lets the caller flag an optimistic start so
 * polling begins immediately, before the first status refetch lands.
 * @param {Object}  [root0]
 * @param {boolean} [root0.scanActive]
 */
export const useScanStatusQuery = ( { scanActive = false } = {} ) =>
	useQuery( {
		queryKey: queryKeys.scanStatus(),
		queryFn: getScanStatus,
		refetchInterval: ( query ) => {
			const data = query.state.data;
			const active =
				scanActive ||
				!! data?.is_locked ||
				!! data?.is_stopping ||
				data?.status === 'running';
			return active ? SCAN_POLL_MS : false;
		},
	} );

/**
 * Start a scan, then refresh the status so polling kicks in. A start changes
 * none of the Getting started flags of `GET /settings/setup` (`meta.setupStatus`).
 */
export const useStartScanMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: startScan,
		meta: { setupStatus: true },
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: queryKeys.scanStatus(),
			} ),
	} );
};
