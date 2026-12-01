import {
	useDismissOnboardingMutation,
	useOnboardingQuery,
} from 'hooks/useOnboardingApi';
import { useSetupSources } from './useSetupSources';

/**
 * The compact setup banner above every admin page, counting the drawer's own
 * nine steps (`useSetupSources`).
 *
 * Shown while the setup is unfinished — once no step's source is still being
 * read, so it never claims a count a read may still change (a failed read
 * counts its step as not done) — until the
 * operator closes it with its cross. Closing sets the onboarding `dismissed`
 * flag for good, and from then on the step sources are not read here; the
 * Dashboard's "Setup checklist" button still opens the drawer.
 */
export const useOnboardingBanner = () => {
	const query = useOnboardingQuery();
	const dismiss = useDismissOnboardingMutation();
	const open = Boolean( query.data ) && ! query.data.dismissed;
	const { loading, progress } = useSetupSources( { enabled: open } );

	return {
		visible:
			open &&
			! query.isError &&
			! loading &&
			progress.done < progress.total,
		progress,
		remaining: progress.total - progress.done,
		busy: dismiss.isPending,
		handleDismiss: () => dismiss.mutate( true ),
	};
};
