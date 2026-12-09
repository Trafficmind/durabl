import { useMemo } from '@wordpress/element';
import { menuPageUrl } from 'lib/adminMenu';
import { needsReconnect } from 'lib/installationState';
import { useHeldByAnotherAccount, useLicenseQuery } from 'hooks/useLicense';
import { useOnboardingQuery } from 'hooks/useOnboardingApi';
import { useSetupExtrasQuery } from '../../../pages/settings/general/hooks/useSetupApi';
import { useUploadValidationQuery } from '../../../pages/scan/settings/hooks/useScanSettingsApi';
import {
	buildAdditional,
	buildSetupSteps,
	setupProgress,
} from '../onboardingSteps';

const adminUrls = window.durabl?.adminUrls ?? {};

// A server-built URL with one more query argument.
const withArg = ( url, key, value ) => {
	if ( ! url ) {
		return null;
	}
	const next = new URL( url, window.location.href );
	next.searchParams.set( key, value );
	return next.toString();
};

/**
 * Every read the setup checklist is made of, and the steps, the progress and
 * the additional protection built from them — one model for the banner, the
 * Dashboard's button and the drawer, so the three count the same "N of 9".
 *
 * `GET /onboarding` is always read; the other sources only while `enabled`
 * (the banner turns them off once it is closed for good).
 *
 * @param {Object}  [options]
 * @param {boolean} [options.enabled=true] whether to read the step sources
 * @param {boolean} [options.scanRunning]  a scan runs now (the drawer's poll)
 */
export const useSetupSources = ( {
	enabled = true,
	scanRunning = false,
} = {} ) => {
	const onboarding = useOnboardingQuery();
	const extras = useSetupExtrasQuery( { enabled } );
	const upload = useUploadValidationQuery( { enabled } );
	const license = useLicenseQuery();
	const elsewhere = useHeldByAnotherAccount();

	// Read once: the admin menu does not change while the page is open.
	const urls = useMemo(
		() => ( {
			ipDetection: adminUrls.ipDetection,
			waf: adminUrls.waf,
			scan: adminUrls.scan,
			scanSettings: adminUrls.scanSettings,
			settings: adminUrls.settings,
			plans: adminUrls.plans,
			hardening: withArg( adminUrls.settings, 'subpage', 'hardening' ),
			headers: withArg( adminUrls.settings, 'subpage', 'headers' ),
			myTwoFactor: menuPageUrl( document, 'durabl-login-security', {
				subpage: 'my-2fa',
			} ),
			loginSettings: menuPageUrl( document, 'durabl-login-security', {
				subpage: 'settings',
			} ),
		} ),
		[]
	);

	const steps = useMemo(
		() =>
			buildSetupSteps(
				{
					onboarding: onboarding.data?.steps,
					extras: extras.data,
					upload: upload.data,
					owaspMode: onboarding.data?.running?.firewall?.owasp_mode,
					scanRunning,
				},
				urls
			),
		[ onboarding.data, extras.data, upload.data, scanRunning, urls ]
	);

	const additional = useMemo(
		() =>
			buildAdditional(
				{
					onboarding: onboarding.data?.steps,
					features: Array.isArray( license.data?.features )
						? license.data.features
						: null,
					reconnect: needsReconnect( { license: license.data } ),
					elsewhere,
				},
				urls
			),
		[ onboarding.data, license.data, elsewhere, urls ]
	);

	return {
		onboarding,
		// A read still in flight: the count may yet move. A failed one is
		// settled, its step counted as not done.
		loading:
			onboarding.isLoading ||
			( enabled &&
				[ extras, upload ].some( ( query ) => query.isLoading ) ),
		steps,
		progress: setupProgress( steps ),
		additional,
	};
};
