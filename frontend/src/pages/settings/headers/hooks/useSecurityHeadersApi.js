import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
	allowCspLearningSources,
	dismissCspLearningSources,
	endCspLearning,
	getCspLearning,
	getCspLearningSource,
	getCspLearningSources,
	getSecurityHeaderDefaults,
	getSecurityHeaders,
	startCspLearning,
	stopCspLearning,
	updateSecurityHeaders,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __, _n, sprintf } from 'lib/i18n';
import { toastBus } from 'lib/toastBus';
import { HeaderPolicies } from '../headerKinds';
import {
	LEARNING_POLL_MS,
	isLearningConflict,
	learningPollInterval,
} from '../learning';

/**
 * Every security header policy, `{ essential, hsts, permissions, csp, cross_origin, cors }`.
 */
export const useSecurityHeadersQuery = () =>
	useQuery( {
		queryKey: queryKeys.settingsSecurityHeaders(),
		queryFn: getSecurityHeaders,
	} );

/**
 * What "Reset to defaults" puts back — fixed for a build, so read once.
 */
export const useSecurityHeaderDefaultsQuery = () =>
	useQuery( {
		queryKey: queryKeys.settingsSecurityHeaderDefaults(),
		queryFn: getSecurityHeaderDefaults,
		staleTime: Infinity,
	} );

/**
 * Save one policy — variables `{ policy, data }`. The answer is every policy as
 * stored, which replaces the cache. A CSP save also re-reads learning mode's
 * status and sources: a source's status is computed from the CSP policy.
 */
export const useUpdateSecurityHeadersMutation = () => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: updateSecurityHeaders,
		meta: { successToast: __( 'Saved' ) },
		onSuccess: ( data, variables ) => {
			qc.setQueryData( queryKeys.settingsSecurityHeaders(), data );
			if ( HeaderPolicies.CSP === variables?.policy ) {
				qc.invalidateQueries( {
					queryKey: queryKeys.settingsCspLearning(),
				} );
				qc.invalidateQueries( {
					queryKey: queryKeys.settingsCspLearningSources(),
				} );
				qc.invalidateQueries( {
					queryKey: queryKeys.settingsCspLearningSourceAll(),
				} );
			}
		},
	} );
};

// Every learning mode write runs after the one before it (`scope`): Start,
// Stop, Done, Allow and Dismiss each decide on the state the previous one left.
// None changes a Getting started flag (`meta.setupStatus`).
const LEARNING_SCOPE = { id: 'settings/security-headers/csp/learning' };

/**
 * CSP learning mode's status, `{ state, started_at, ends_at, collector,
 * detected, pending, allowed, dismissed, truncated }`, read again every 30 s
 * while the session it last named runs and `active` holds (the Security
 * headers tab is open). A failed read keeps polling.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.active] whether the Security headers tab is open
 */
export const useCspLearningQuery = ( { active = false } = {} ) =>
	useQuery( {
		queryKey: queryKeys.settingsCspLearning(),
		queryFn: getCspLearning,
		refetchInterval: ( query ) =>
			learningPollInterval( query.state.data, active ),
	} );

/**
 * The detected sources, `{ since, counts, truncated, groups }`, read while
 * `enabled` (the panel is open) and again every `LEARNING_POLL_MS` while
 * `polling`. A failed
 * read is reported inside the panel, with its own Retry, never by the page
 * banner.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled] whether the panel is open
 * @param {boolean} [options.polling] whether the session runs and the tab is open
 */
export const useCspLearningSourcesQuery = ( {
	enabled = false,
	polling = false,
} = {} ) =>
	useQuery( {
		queryKey: queryKeys.settingsCspLearningSources(),
		queryFn: getCspLearningSources,
		enabled,
		refetchInterval: () => ( polling ? LEARNING_POLL_MS : false ),
		meta: { skipErrorBanner: true },
	} );

/**
 * One detected source with every page, read while `id` is set; its failure is
 * reported on the source's own screen.
 *
 * @param {?number} id the source's id
 */
export const useCspLearningSourceQuery = ( id ) =>
	useQuery( {
		queryKey: queryKeys.settingsCspLearningSource( id ),
		queryFn: () => getCspLearningSource( id ),
		enabled: null !== id && undefined !== id,
		meta: { skipErrorBanner: true },
	} );

// A poll of the status or the sources still in flight when a write answers
// would land after it and put back what it read before: both are cancelled
// before the answer is written.
const cancelLearningReads = ( qc ) =>
	Promise.all( [
		qc.cancelQueries( { queryKey: queryKeys.settingsCspLearning() } ),
		qc.cancelQueries( {
			queryKey: queryKeys.settingsCspLearningSources(),
		} ),
	] );

// A Start, Stop or Done answers with the status; a refusal saying the session
// moved on reads the status again instead of a toast. A new or closed session
// also changes the sources.
const useLearningStateMutation = ( mutationFn ) => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn,
		scope: LEARNING_SCOPE,
		meta: { setupStatus: true, skipErrorToast: isLearningConflict },
		onSuccess: async ( status ) => {
			await cancelLearningReads( qc );
			qc.setQueryData( queryKeys.settingsCspLearning(), status );
			qc.invalidateQueries( {
				queryKey: queryKeys.settingsCspLearningSources(),
			} );
			qc.invalidateQueries( {
				queryKey: queryKeys.settingsCspLearningSourceAll(),
			} );
		},
		onError: ( error ) => {
			if ( isLearningConflict( error ) ) {
				qc.invalidateQueries( {
					queryKey: queryKeys.settingsCspLearning(),
				} );
			}
		},
	} );
};

/** Start a session — variables: its length in days. */
export const useStartCspLearningMutation = () =>
	useLearningStateMutation( startCspLearning );

/** End the running session now. */
export const useStopCspLearningMutation = () =>
	useLearningStateMutation( stopCspLearning );

/** Done: close the review, removing what the session collected. */
export const useEndCspLearningMutation = () =>
	useLearningStateMutation( endCspLearning );

// An Allow or Dismiss answers with every policy, the status and the listing,
// written into their caches; the sources it skipped are said in a warning.
const useReviewMutation = ( mutationFn ) => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn,
		scope: LEARNING_SCOPE,
		meta: { setupStatus: true },
		onSuccess: async ( data ) => {
			await cancelLearningReads( qc );
			qc.setQueryData(
				queryKeys.settingsSecurityHeaders(),
				data.policies
			);
			qc.setQueryData( queryKeys.settingsCspLearning(), data.status );
			qc.setQueryData(
				queryKeys.settingsCspLearningSources(),
				data.sources
			);
			qc.invalidateQueries( {
				queryKey: queryKeys.settingsCspLearningSourceAll(),
			} );
			const skipped = data.skipped?.length ?? 0;
			if ( skipped ) {
				toastBus.warning(
					sprintf(
						/* translators: %d: how many detected sources were not changed. */
						_n(
							'%d source was not changed',
							'%d sources were not changed',
							skipped
						),
						skipped
					)
				);
			}
		},
	} );
};

/** Allow detected sources — variables: their ids. */
export const useAllowCspSourcesMutation = () =>
	useReviewMutation( allowCspLearningSources );

/** Dismiss detected sources — variables: their ids. */
export const useDismissCspSourcesMutation = () =>
	useReviewMutation( dismissCspLearningSources );
