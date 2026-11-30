import { useState } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { queryKeys } from 'lib/queryKeys';
import {
	useOwaspSettingsQuery,
	useUpdateOwaspSettingsMutation,
} from '../../../hooks/useWafSettingsApi';
import {
	useChallengeSettingsQuery,
	useUpdateChallengeSettingsMutation,
} from 'hooks/useChallengeSettings';

export const useOWASPConfiguration = () => {
	const queryClient = useQueryClient();
	const {
		data: settings,
		isLoading: isSettingsLoading,
		isError: isSettingsError,
	} = useOwaspSettingsQuery();
	const {
		data: challengeSettings,
		isLoading: isChallengeLoading,
		isError: isChallengeError,
	} = useChallengeSettingsQuery();
	const updateSettings = useUpdateOwaspSettingsMutation();
	const updateChallenge = useUpdateChallengeSettingsMutation();

	const [ localSettings, setLocalSettings ] = useState( null );
	const [ localCaptchaEnabled, setLocalCaptchaEnabled ] = useState( null );

	const effectiveSettings = localSettings ?? settings;
	const effectiveCaptchaEnabled =
		localCaptchaEnabled ?? challengeSettings?.enabled;

	// Either read failing means nothing on this page can be trusted, so the
	// OWASP cards and the CAPTCHA toggle lock together and the banner names
	// whichever request actually failed.
	const isLoading = isSettingsLoading || isChallengeLoading;
	const isError = isSettingsError || isChallengeError;

	const handleChange = ( field ) => ( value ) => {
		if ( ! effectiveSettings ) {
			return;
		}
		const prev = localSettings ?? settings;
		const next = { ...effectiveSettings, [ field ]: value };
		setLocalSettings( next );
		updateSettings.mutate( next, {
			onError: () => setLocalSettings( prev ),
			onSuccess: () => {
				setLocalSettings( null );
				// Only the paranoia level (Security Level) changes which rules
				// are effectively enabled, so refetch the rules list for that
				// field alone — mode/anomaly-threshold leave it untouched.
				if ( 'paranoia_level' === field ) {
					queryClient.invalidateQueries( {
						queryKey: queryKeys.owaspRulesAll(),
					} );
				}
			},
		} );
	};

	const handleCaptchaToggle = ( checked ) => {
		if ( effectiveCaptchaEnabled === undefined ) {
			return;
		}
		const prev = effectiveCaptchaEnabled;
		setLocalCaptchaEnabled( checked );
		updateChallenge.mutate( checked, {
			onError: () => setLocalCaptchaEnabled( prev ),
			onSuccess: () => setLocalCaptchaEnabled( null ),
		} );
	};

	const isCaptchaPending = updateChallenge.isPending || isLoading || isError;

	return {
		settings: effectiveSettings,
		challengeSettings: {
			...challengeSettings,
			enabled: effectiveCaptchaEnabled,
		},
		isLoading,
		isError,
		isDisabled: updateSettings.isPending || isLoading || isError,
		isCaptchaPending,
		handleChange,
		handleCaptchaToggle,
		// A click anywhere on the CAPTCHA card flips its switch (`lib/rowClick`),
		// but only while the switch itself would take the click: not during a
		// load, a failed read, a save or an unread value.
		captchaRowAction:
			isCaptchaPending || effectiveCaptchaEnabled === undefined
				? undefined
				: () => handleCaptchaToggle( ! effectiveCaptchaEnabled ),
	};
};
