import {
	keepPreviousData,
	useMutation,
	useQuery,
	useQueryClient,
} from '@tanstack/react-query';
import {
	clearLiveTrafficEntries,
	createIgnoreRule,
	deleteIgnoreRule,
	getIgnoreRules,
	getLiveTrafficSettings,
	getLiveTrafficUsage,
	getRequestLogs,
	updateIgnoreRule,
	updateLiveTrafficSettings,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

/**
 * Data hooks for Live Traffic: the request log and the Options form's settings.
 */

/**
 * One page of the request log. `refresh` is part of the key only, so Refresh
 * reads the same page again.
 *
 * @param {Object} params  the request-log filters, page and grouping
 * @param {number} refresh bumped by Refresh
 */
export const useRequestLogsQuery = ( params, refresh ) =>
	useQuery( {
		queryKey: queryKeys.requestLogs( { ...params, refresh } ),
		queryFn: () => getRequestLogs( params ),
		// Keep the current rows on screen while the next page loads so
		// pagination doesn't collapse and re-expand the table.
		placeholderData: keepPreviousData,
	} );

/**
 * The Live Traffic settings. `select` fills in what an older backend leaves
 * out; the cache keeps the server's answer as it came.
 *
 * @param {Function} select maps the answer onto the form's shape
 */
export const useLiveTrafficSettingsQuery = ( select ) =>
	useQuery( {
		queryKey: queryKeys.liveTrafficSettings(),
		queryFn: getLiveTrafficSettings,
		select,
	} );

/**
 * Saves the settings. The answer is an envelope, not the bare settings: a
 * refusal comes back 200 with the switch already rolled back, so `settings` is
 * what stuck, never the payload sent — and that is what the cache keeps.
 *
 * Every failed save takes the shared error toast, a field-level refusal
 * included: the form maps `data.params` onto its fields, but the inputs only
 * turn red — they print no message. The toast carries the validator's own
 * reason ("max_rows must be …"), which lib/queryClient reads out of
 * core's `rest_invalid_param` wrapper. The border says where, the toast says
 * why.
 *
 * Crawl Control's report source follows the crawler-data switch, so it is read
 * again.
 */
export const useUpdateLiveTrafficSettingsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: updateLiveTrafficSettings,
		meta: { successToast: __( 'Settings saved' ) },
		onSuccess: ( result ) => {
			queryClient.setQueryData(
				queryKeys.liveTrafficSettings(),
				result.settings
			);
			queryClient.invalidateQueries( {
				queryKey: queryKeys.crawlReportSource(),
			} );
		},
	} );
};

/**
 * How many entries the log holds now, for the bar under the retention fields.
 * Every request the site serves can add one, so it is read again every minute.
 */
export const useLiveTrafficUsageQuery = () =>
	useQuery( {
		queryKey: queryKeys.liveTrafficUsage(),
		queryFn: getLiveTrafficUsage,
		refetchInterval: 60000,
	} );

/**
 * Deletes every log entry. The answer carries the usage left, so the bar
 * updates without another read; the log itself and Crawl Control's numbers
 * are read again.
 */
export const useClearLiveTrafficMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: clearLiveTrafficEntries,
		meta: { successToast: __( 'Log entries deleted' ) },
		onSuccess: ( result ) => {
			queryClient.setQueryData( queryKeys.liveTrafficUsage(), {
				used: result.used,
				limit: result.limit,
			} );
			queryClient.invalidateQueries( { queryKey: [ 'requestLogs' ] } );
		},
	} );
};

/**
 * One page of the exclusion rules. The rows stay on screen while the next page
 * loads, so the pager does not collapse.
 *
 * @param {Object} params `{ search, page, per_page }`
 */
export const useIgnoreRulesQuery = ( params ) =>
	useQuery( {
		queryKey: queryKeys.ignoreRules( params ),
		queryFn: () => getIgnoreRules( params ),
		placeholderData: keepPreviousData,
	} );

// A rule changes what the recorder leaves out, so every page of the list is
// read again.
const useRuleMutation = ( mutationFn, successToast ) => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn,
		meta: { successToast },
		onSuccess: () =>
			queryClient.invalidateQueries( { queryKey: [ 'ignoreRules' ] } ),
	} );
};

export const useCreateIgnoreRuleMutation = () =>
	useRuleMutation( createIgnoreRule, __( 'Rule created' ) );

export const useUpdateIgnoreRuleMutation = () =>
	useRuleMutation( updateIgnoreRule, __( 'Rule saved' ) );

export const useDeleteIgnoreRuleMutation = () =>
	useRuleMutation( deleteIgnoreRule, __( 'Rule deleted' ) );
