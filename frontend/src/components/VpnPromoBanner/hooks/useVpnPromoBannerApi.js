import { useMutation } from '@tanstack/react-query';
import { dismissVpnPromoBanner } from '@api';

/*
 * A failed dismissal is not worth a toast: the banner is already hidden on this
 * page and opens again on the next one. It changes no setup flag, so the
 * onboarding and setup statuses are not re-read.
 */
export const useDismissVpnPromoBannerMutation = () =>
	useMutation( {
		mutationFn: dismissVpnPromoBanner,
		meta: {
			skipErrorToast: true,
			onboardingStatus: true,
			setupStatus: true,
		},
	} );
