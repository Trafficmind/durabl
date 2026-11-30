import { useState } from '@wordpress/element';

export const useSetup = () => {
	const [ termsAccepted, setTermsAccepted ] = useState( false );
	const [ privacyAccepted, setPrivacyAccepted ] = useState( false );

	return {
		termsAccepted,
		privacyAccepted,
		ready: termsAccepted && privacyAccepted,
		handleTermsChange: ( event ) =>
			setTermsAccepted( event.target.checked ),
		handlePrivacyChange: ( event ) =>
			setPrivacyAccepted( event.target.checked ),
	};
};
