import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
	checkConnectivity,
	checkTime,
	emailSiteReport,
	getSiteInfo,
	sendSupportRequest,
	testConnection,
} from '@api';
import { __ } from 'lib/i18n';
import { queryKeys } from 'lib/queryKeys';

/** Data hooks for the Site Information tab. */
export const useSiteInfoQuery = () =>
	useQuery( {
		queryKey: queryKeys.siteInfo(),
		queryFn: () => getSiteInfo(),
	} );

/**
 * The masked report Copy sends, read when the user asks for it:
 * the screen shows the plain one, which can hold addresses and server paths.
 *
 * @return {Function} `() => Promise<Object>` the masked report
 */
export const useMaskedSiteInfo = () => {
	const client = useQueryClient();
	return () =>
		client.fetchQuery( {
			queryKey: queryKeys.siteInfoMasked(),
			queryFn: () => getSiteInfo( { masked: true } ),
			staleTime: 0,
		} );
};

// The two checks request other servers, so they run once per visit and again
// only on "Check again"; a failed check is an answer, not an error.
const CHECK_OPTIONS = { staleTime: Infinity, gcTime: 0 };

export const useTimeCheckQuery = () =>
	useQuery( {
		queryKey: queryKeys.siteTimeCheck(),
		queryFn: checkTime,
		...CHECK_OPTIONS,
	} );

export const useConnectivityCheckQuery = () =>
	useQuery( {
		queryKey: queryKeys.siteConnectivityCheck(),
		queryFn: checkConnectivity,
		...CHECK_OPTIONS,
	} );

// A failed connection comes back as an answer; only a refused request
// (an address the route will not try) is an error, and the toast reports it.
export const useConnectionTestMutation = () =>
	useMutation( {
		mutationFn: testConnection,
	} );

// Email PDF to me. A failure is reported by the shared mutation toast.
export const useEmailSiteReportMutation = () =>
	useMutation( {
		mutationFn: emailSiteReport,
		meta: { errorToast: __( 'The report could not be emailed' ) },
	} );

// Send to support. The dialog shows every failure inline, with the fallback.
export const useSendSupportRequestMutation = () =>
	useMutation( {
		mutationFn: sendSupportRequest,
		meta: { skipErrorToast: true },
	} );
