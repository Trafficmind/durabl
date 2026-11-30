import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { applySetupStep, getSetupExtras } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { SetupSteps } from '../setupChecklist';

/**
 * The Getting started steps the onboarding status does not report — the
 * account's own 2FA, brute force protection, scan report emails and the
 * recommended security headers. Every successful write elsewhere re-reads it
 * (`lib/queryClient`), since those steps are finished on other tabs and screens.
 */
export const useSetupExtrasQuery = () =>
	useQuery( {
		queryKey: queryKeys.settingsSetupExtras(),
		queryFn: getSetupExtras,
	} );

// The flags of `GET /settings/setup`, picked out of an action's answer.
const setupFlags = ( data ) => ( {
	two_factor: Boolean( data?.two_factor ),
	two_factor_available: Boolean( data?.two_factor_available ),
	brute_force: Boolean( data?.brute_force ),
	scan_reports: Boolean( data?.scan_reports ),
	security_headers: Boolean( data?.security_headers ),
} );

/**
 * Finish one Getting started step that needs no input (`POST /settings/setup/{step}`)
 * — variables: the step key. The answer carries the refreshed flags, which seed
 * the setup query (so the shared re-read skips it, `meta.setupStatus`); the
 * onboarding status the other steps read is re-read by the shared
 * `MutationCache` after every successful write. The firewall step changes the
 * OWASP mode, so it also re-reads the OWASP settings the page header's OWASP
 * chip shows; the security headers step changes the essential policy, so it
 * re-reads the policies the Security headers tab shows (that tab stays mounted
 * once opened).
 *
 * @param {Object}   [options]
 * @param {string}   [options.successToast]   the toast a confirmed action shows
 * @param {Function} [options.skipErrorToast] `meta.skipErrorToast` predicate:
 *                                            the failures the caller reports itself
 */
export const useApplySetupStepMutation = ( {
	successToast,
	skipErrorToast,
} = {} ) => {
	const qc = useQueryClient();

	return useMutation( {
		mutationFn: applySetupStep,
		meta: { successToast, skipErrorToast, setupStatus: true },
		onSuccess: ( data, step ) => {
			qc.setQueryData(
				queryKeys.settingsSetupExtras(),
				setupFlags( data )
			);
			if ( SetupSteps.FIREWALL === step ) {
				qc.invalidateQueries( { queryKey: queryKeys.owaspSettings() } );
			}
			if ( SetupSteps.SECURITY_HEADERS === step ) {
				qc.invalidateQueries( {
					queryKey: queryKeys.settingsSecurityHeaders(),
				} );
			}
		},
	} );
};
