import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { applySetupStep, getSetupExtras } from '@api';
import { queryKeys } from 'lib/queryKeys';
import { SetupSteps } from '../setupChecklist';

/**
 * The Getting started steps the onboarding status does not report — the
 * account's own 2FA, the administrators' 2FA policy, brute force protection,
 * scan report emails, the recommended hardening switches and security headers. Every successful write elsewhere re-reads it
 * (`lib/queryClient`), since those steps are finished on other tabs and screens.
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled=true] whether to read it
 */
export const useSetupExtrasQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.settingsSetupExtras(),
		queryFn: getSetupExtras,
		enabled,
	} );

// The flags of `GET /settings/setup`, picked out of an action's answer.
const setupFlags = ( data ) => ( {
	two_factor: Boolean( data?.two_factor ),
	two_factor_available: Boolean( data?.two_factor_available ),
	brute_force: Boolean( data?.brute_force ),
	scan_reports: Boolean( data?.scan_reports ),
	security_headers: Boolean( data?.security_headers ),
	two_factor_enabled: Boolean( data?.two_factor_enabled ),
	admin_two_factor: Boolean( data?.admin_two_factor ),
	admins_without_two_factor: data?.admins_without_two_factor ?? null,
	site_hardening: Boolean( data?.site_hardening ),
	hardening_to_enable: Array.isArray( data?.hardening_to_enable )
		? data.hardening_to_enable
		: [],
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
 * once opened); the administrators' 2FA step re-reads Login Security's 2FA card
 * and what derives from it, and the hardening step the Site hardening switches.
 * A refused hardening step can still have turned some switches on (the server
 * stops at the first refusal and keeps the ones before it), so a failure
 * re-reads the setup flags, the switches and Security Tasks too.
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
			if ( SetupSteps.ADMIN_TWO_FACTOR === step ) {
				[
					queryKeys.loginSecurityTwoFactor(),
					queryKeys.loginSecurityGeneral(),
					queryKeys.loginSecurityTodo(),
				].forEach( ( queryKey ) =>
					qc.invalidateQueries( { queryKey } )
				);
			}
			if ( SetupSteps.SITE_HARDENING === step ) {
				qc.invalidateQueries( {
					queryKey: queryKeys.settingsHardening(),
				} );
			}
		},
		onError: ( _error, step ) => {
			if ( SetupSteps.SITE_HARDENING !== step ) {
				return;
			}
			[
				queryKeys.settingsSetupExtras(),
				queryKeys.settingsHardening(),
				queryKeys.securityTasks(),
			].forEach( ( queryKey ) => qc.invalidateQueries( { queryKey } ) );
		},
	} );
};
