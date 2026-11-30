import { useCallback } from '@wordpress/element';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { finishWafHandover, resolveWafSettings, runWafHandover } from '@api';
import { queryKeys } from 'lib/queryKeys';

// Every read the WAF page shows a rule or setting from. The move to the bound
// zone replaces what each of them answers with, so all of them go together.
const WAF_KEYS = [
	queryKeys.customRulesAll(),
	queryKeys.customRuleStats(),
	queryKeys.rateLimitsAll(),
	queryKeys.rateLimitStats(),
	queryKeys.wafAccessRulesAll(),
	queryKeys.lastRuleActionsAll(),
	queryKeys.owaspRulesAll(),
	queryKeys.owaspSettings(),
	queryKeys.challengeSettings(),
	queryKeys.wafEnforcement(),
];

/**
 * Re-read every WAF key, so a tab left open shows the moved rules without a
 * reload (TM-15).
 *
 * @return {Function} Invalidates the WAF page's reads.
 */
export const useInvalidateWafReads = () => {
	const qc = useQueryClient();

	return useCallback(
		() =>
			WAF_KEYS.forEach( ( queryKey ) =>
				qc.invalidateQueries( { queryKey } )
			),
		[ qc ]
	);
};

/**
 * Seed a `handover` answer into the cached `GET /waf/enforcement`, where
 * `useWafStatus` watches it and re-reads the WAF page when the move settles.
 *
 * @return {Function} Takes the `handover` object a handover route answers with.
 */
const useSeedHandover = () => {
	const qc = useQueryClient();

	return useCallback(
		( handover ) => {
			if ( ! handover || typeof handover !== 'object' ) {
				return;
			}
			qc.setQueryData( queryKeys.wafEnforcement(), ( previous ) =>
				previous ? { ...previous, handover } : previous
			);
		},
		[ qc ]
	);
};

/**
 * Run the handover now (`POST /waf/export`). The response is the `handover`
 * object `GET /waf/enforcement` carries, so it is seeded into that cache entry;
 * the caller watches the entry and re-reads the WAF page when the move settles
 * (`useWafStatus`), which is the one place that decides it — a poll that sees
 * the run finish elsewhere goes through the same step. A run is bounded in time,
 * so an answer can stay `pending` — another run holds the lock, or this one ran
 * out of its time budget and continues on its own (WP-Cron or the heartbeat);
 * either way it changes nothing here, is not retried, and the poll follows it.
 */
export const useRunWafHandoverMutation = () => {
	const seed = useSeedHandover();

	return useMutation( {
		mutationFn: runWafHandover,
		onSuccess: seed,
	} );
};

/**
 * Finish a `partial` move without the items it could not move
 * (`POST /waf/export/finish`): the zone's rules are used from then on, so an item
 * not saved in the zone is discarded from this server and one whose deletion the
 * zone refused is restored. The answer is a `complete` `handover`,
 * seeded like a run's, so the same detector re-reads the WAF page.
 */
export const useFinishWafHandoverMutation = () => {
	const seed = useSeedHandover();

	return useMutation( {
		mutationFn: finishWafHandover,
		onSuccess: seed,
	} );
};

/**
 * Answer the zone settings the local copy keeps back as weaker than this server's
 * (`POST /waf/export/settings`, `use: 'zone' | 'local'`). Either answer changes the
 * OWASP settings or Under Attack Mode on one side, so every WAF read is re-read,
 * the enforcement with them.
 */
export const useResolveWafSettingsMutation = () => {
	const invalidateWafReads = useInvalidateWafReads();

	return useMutation( {
		mutationFn: ( use ) => resolveWafSettings( use ),
		onSuccess: invalidateWafReads,
	} );
};
