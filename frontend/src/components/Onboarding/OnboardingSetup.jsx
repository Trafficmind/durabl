import { OnboardingBanner } from './OnboardingBanner';
import { OnboardingDrawer } from './OnboardingDrawer';
import { useOnboardingSetup } from './hooks/useOnboardingSetup';

/**
 * The first-run banner above every admin page, and the drawer it opens. The
 * drawer is mounted only while open: its hooks read the scan status, which no
 * page but the Dashboard and Scan needs on load.
 */
export const OnboardingSetup = () => {
	const { visible, open, handleReviewSetup, handleClose } =
		useOnboardingSetup();

	if ( ! visible ) {
		return null;
	}

	return (
		<>
			<OnboardingBanner onReviewSetup={ handleReviewSetup } />
			{ open && <OnboardingDrawer open onClose={ handleClose } /> }
		</>
	);
};
