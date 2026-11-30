import { useOnboardingReopen } from 'components/Onboarding';

/**
 * State of the header's "Setup checklist" button: it opens the setup drawer the
 * page shell mounts, and is offered once the onboarding status has loaded. The
 * badge counts the steps still to do and is left out once none are.
 */
export const useSetupChecklistButton = () => {
	const onboarding = useOnboardingReopen();
	const remaining = onboarding.remaining > 0 ? onboarding.remaining : 0;

	return {
		visible: ! onboarding.isLoading && ! onboarding.isError,
		remaining,
		showBadge: remaining > 0,
		open: onboarding.open,
		handleOpen: onboarding.handleOpen,
	};
};
