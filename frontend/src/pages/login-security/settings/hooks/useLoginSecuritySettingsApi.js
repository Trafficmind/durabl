import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import {
	getLoginSecuritySettings,
	setLoginSecurityMethodEnabled,
	getLoginSecuritySummary,
	getLoginSecurityPasskeys,
	updateLoginSecurityPasskeys,
	getLoginSecurityTwoFactor,
	updateLoginSecurityTwoFactor,
	getLoginSecurityGeneral,
	updateLoginSecurityGeneral,
	getLoginSecurityIntegrations,
	updateLoginSecurityIntegrations,
	getCustomLoginSettings,
	updateCustomLoginSettings,
	sendLoginSecurityNotification,
	updatePublicSuffixList,
	confirmPublicSuffixList,
	getLoginLimitSettings,
	updateLoginLimitSettings,
	getRecaptchaSettings,
	updateRecaptchaSettings,
	getRecaptchaStats,
	resetRecaptchaStats,
	getLoginSecurityTodo,
} from '@api';
import { queryKeys } from 'lib/queryKeys';
import { __ } from 'lib/i18n';

import {
	readSettings,
	requireShape,
	isMethodSwitches,
	isLoginLimitSettings,
	isPasskeysSettings,
	isTwoFactorSettings,
	isGeneralSettings,
	isIntegrationsSettings,
	isCustomLoginSettings,
	isRecaptchaSettings,
	isRecaptchaStats,
} from './settingsResponse';

// `enabled` keeps the read off the other tabs: the Settings draft is mounted
// around the whole page, so its queries would otherwise run on every tab.
export const useLoginSecuritySummaryQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecuritySummary(),
		queryFn: getLoginSecuritySummary,
		enabled,
	} );

// Which sign-in methods the installation offers — `{ passkeys_enabled,
// two_factor_enabled }`.
export const useLoginSecuritySettingsQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecuritySettings(),
		queryFn: async () =>
			requireShape( isMethodSwitches )(
				await getLoginSecuritySettings()
			),
		enabled,
	} );

// One switch per call (`{ passkeys_enabled }` or `{ two_factor_enabled }`), as the
// route wants. No success toast: Save changes reports the whole draft once.
// The Passkeys and 2FA tabs read the same switches to decide what to offer;
// the Summary's figures and General's `required_roles` are derived from them on
// the server. Returned, so the save resolves once those are re-read, for the same
// reason as `useSaveSettingsMutation` below.
export const useSetMethodEnabledMutation = () => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn: setLoginSecurityMethodEnabled,
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKeys.loginSecuritySettings(), data );
			return Promise.all(
				[
					queryKeys.passkeys(),
					queryKeys.twoFactorStatus(),
					queryKeys.loginSecuritySummary(),
					queryKeys.loginSecurityGeneral(),
					queryKeys.loginSecurityTodo(),
				].map( ( queryKey ) =>
					queryClient.invalidateQueries( { queryKey } )
				)
			);
		},
	} );
};

export const useLoginSecurityPasskeysQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecurityPasskeys(),
		queryFn: readSettings( getLoginSecurityPasskeys, isPasskeysSettings ),
		enabled,
	} );

export const useLoginSecurityTwoFactorQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecurityTwoFactor(),
		queryFn: readSettings( getLoginSecurityTwoFactor, isTwoFactorSettings ),
		enabled,
	} );

export const useLoginSecurityGeneralQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecurityGeneral(),
		queryFn: readSettings( getLoginSecurityGeneral, isGeneralSettings ),
		enabled,
	} );

// The brute force settings — local on every install, the edge cannot see a
// failed password.
export const useLoginLimitQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginLimit(),
		queryFn: async () =>
			requireShape( isLoginLimitSettings )(
				await getLoginLimitSettings()
			),
		enabled,
	} );

// No success toast: Save changes reports the whole draft once.
export const useUpdateLoginLimitMutation = () => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn: updateLoginLimitSettings,
		onSuccess: ( data ) =>
			queryClient.setQueryData( queryKeys.loginLimit(), data ),
	} );
};

// What each card's save makes stale elsewhere. The other cards' cross-card
// fields (General's `required_roles`, the Summary's counts) are derived on the
// server from what is stored, so they are re-read rather than patched from this
// card's draft.
const DEPENDENTS = {
	// The role policy decides whether the To do card offers the passkey task.
	passkeys: [
		queryKeys.loginSecurityGeneral(),
		queryKeys.loginSecuritySummary(),
		queryKeys.loginSecurityTodo(),
	],
	twoFactor: [
		queryKeys.loginSecurityGeneral(),
		queryKeys.loginSecuritySummary(),
		queryKeys.loginSecurityTodo(),
	],
	general: [ queryKeys.loginSecurityTodo() ],
};

const useSaveSettingsMutation = ( mutationFn, queryKey, dependents, toast ) => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn,
		meta: toast ? { successToast: toast } : undefined,
		// Returned, so the save resolves once the dependents are re-read: the
		// Settings draft saves its sections one after another, and a re-read
		// still in flight would land after the next section's write and put
		// the old answer back.
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKey, data );
			return Promise.all(
				dependents.map( ( key ) =>
					queryClient.invalidateQueries( { queryKey: key } )
				)
			);
		},
	} );
};

// No toast: Save changes reports the whole draft once.
export const useUpdateLoginSecurityPasskeysMutation = () =>
	useSaveSettingsMutation(
		updateLoginSecurityPasskeys,
		queryKeys.loginSecurityPasskeys(),
		DEPENDENTS.passkeys,
		null
	);

// No toast: Save changes reports the whole draft once.
export const useUpdateLoginSecurityTwoFactorMutation = () =>
	useSaveSettingsMutation(
		updateLoginSecurityTwoFactor,
		queryKeys.loginSecurityTwoFactor(),
		DEPENDENTS.twoFactor,
		null
	);

// No toast: Save changes reports the whole draft once.
export const useUpdateLoginSecurityGeneralMutation = () =>
	useSaveSettingsMutation(
		updateLoginSecurityGeneral,
		queryKeys.loginSecurityGeneral(),
		DEPENDENTS.general,
		null
	);

export const useLoginSecurityIntegrationsQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.loginSecurityIntegrations(),
		queryFn: () =>
			getLoginSecurityIntegrations().then(
				requireShape( isIntegrationsSettings )
			),
		enabled,
	} );

// The header saves the section: the answer is the full stored state,
// written into the cache; a failure is the shared toast.
export const useUpdateLoginSecurityIntegrationsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) =>
			updateLoginSecurityIntegrations( data ).then(
				requireShape( isIntegrationsSettings )
			),
		onSuccess: ( data ) => {
			queryClient.setQueryData(
				queryKeys.loginSecurityIntegrations(),
				data
			);
		},
	} );
};

export const useCustomLoginQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.customLogin(),
		queryFn: () =>
			getCustomLoginSettings().then(
				requireShape( isCustomLoginSettings )
			),
		enabled,
	} );

// Saves a path (the card's own buttons) or the draft's fields (Save changes):
// the answer is the full stored state, written into the cache. A refused field
// is named in `data.params`, which the caller shows beside it; the shared toast
// reports the failure.
export const useUpdateCustomLoginMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) =>
			updateCustomLoginSettings( data ).then(
				requireShape( isCustomLoginSettings )
			),
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKeys.customLogin(), data );
		},
	} );
};

// One batch of a reminder run per call. No success toast: the card reports the
// run's totals once it is over. `409 limit_exceeded` is the large-send
// confirmation — a run with more recipients than `CONFIRM_ABOVE` is refused until
// the same request carries `notify_all`; the per-run cap (`MAX_RECIPIENTS`) never
// refuses, it only truncates the run. `useReminderRun` handles that confirmation
// (it offers to send anyway), so only that one failure skips the shared error toast.
// The batch that ends a run re-reads the To do card, whose reminder task it meets.
export const useSendLoginSecurityNotificationMutation = () => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn: sendLoginSecurityNotification,
		meta: {
			skipErrorToast: ( error ) => 'limit_exceeded' === error?.code,
		},
		onSuccess: ( data ) =>
			null === data?.next_cursor &&
			queryClient.invalidateQueries( {
				queryKey: queryKeys.loginSecurityTodo(),
			} ),
	} );
};

// The Public Suffix List behind the automatic passkey domain. No toast meta:
// what to say depends on the answer (stored, unchanged, or held for a
// confirmation), so the card says it. A stored list comes back with the re-read
// card, which is written over the passkeys read — source metadata only, so an
// unsaved draft is not reseeded.
const usePublicSuffixListMutation = ( mutationFn ) => {
	const queryClient = useQueryClient();

	return useMutation( {
		mutationFn,
		onSuccess: ( data ) => {
			if ( data?.passkeys && isPasskeysSettings( data.passkeys ) ) {
				queryClient.setQueryData(
					queryKeys.loginSecurityPasskeys(),
					data.passkeys
				);
			}
		},
	} );
};

export const useUpdatePublicSuffixListMutation = () =>
	usePublicSuffixListMutation( updatePublicSuffixList );

export const useConfirmPublicSuffixListMutation = () =>
	usePublicSuffixListMutation( confirmPublicSuffixList );

export const useRecaptchaSettingsQuery = ( { enabled = true } = {} ) =>
	useQuery( {
		queryKey: queryKeys.recaptchaSettings(),
		queryFn: () =>
			getRecaptchaSettings().then( requireShape( isRecaptchaSettings ) ),
		enabled,
	} );

const useRecaptchaSettingsWrite = ( meta ) => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: ( data ) =>
			updateRecaptchaSettings( data ).then(
				requireShape( isRecaptchaSettings )
			),
		meta,
		onSuccess: ( data ) => {
			queryClient.setQueryData( queryKeys.recaptchaSettings(), data );
		},
	} );
};

// The switch, the threshold and test mode, saved by the Settings tab's Save
// Changes, which reports the outcome itself; a failure is the shared toast.
export const useSaveRecaptchaSettingMutation = () =>
	useRecaptchaSettingsWrite( undefined );

export const useSaveRecaptchaKeysMutation = () =>
	useRecaptchaSettingsWrite( {
		successToast: __( 'reCAPTCHA keys saved' ),
	} );

export const useRecaptchaStatsQuery = () =>
	useQuery( {
		queryKey: queryKeys.recaptchaStats(),
		queryFn: () =>
			getRecaptchaStats().then( requireShape( isRecaptchaStats ) ),
	} );

export const useResetRecaptchaStatsMutation = () => {
	const queryClient = useQueryClient();
	return useMutation( {
		mutationFn: resetRecaptchaStats,
		meta: { successToast: __( 'reCAPTCHA statistics reset' ) },
		onSuccess: () =>
			queryClient.invalidateQueries( {
				queryKey: queryKeys.recaptchaStats(),
			} ),
	} );
};

// The To do checklist of the Settings tab. Always re-read when the card mounts:
// what it reports changes on the other tabs (the account's own 2FA, a user's).
export const useLoginSecurityTodoQuery = () =>
	useQuery( {
		queryKey: queryKeys.loginSecurityTodo(),
		queryFn: getLoginSecurityTodo,
		staleTime: 0,
	} );
