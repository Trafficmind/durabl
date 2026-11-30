import { useState } from '@wordpress/element';
import { useResetSettingsMutation } from '../../../hooks/useResetSettingsApi';

/**
 * The card's confirmation: the button opens it, confirming resets and closes it
 * once the request settles.
 */
export const useResetSettingsCard = () => {
	const [ confirming, setConfirming ] = useState( false );
	const reset = useResetSettingsMutation();

	return {
		confirming,
		busy: reset.isPending,
		handleOpen: () => setConfirming( true ),
		handleCancel: () => setConfirming( false ),
		handleConfirm: () =>
			reset.mutate( undefined, {
				onSettled: () => setConfirming( false ),
			} ),
	};
};
