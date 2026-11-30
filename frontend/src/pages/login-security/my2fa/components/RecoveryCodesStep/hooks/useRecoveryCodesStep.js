import { useState } from '@wordpress/element';
import { displayRecoveryCode } from '../../../recoveryCodesFile';
import { useCopyText } from 'hooks/useCopyText';

/**
 * @param {string[]} codes the codes, as the server issued them
 */
export const useRecoveryCodesStep = ( codes ) => {
	const shown = codes.map( displayRecoveryCode );
	const { copied, handleCopy } = useCopyText( shown.join( '\n' ) );
	// "I’ve saved my codes": Done waits for it, since the set is never shown again.
	const [ saved, setSaved ] = useState( false );

	return {
		shown,
		copied,
		handleCopy,
		saved,
		handleSavedChange: ( event ) => setSaved( event.target.checked ),
	};
};
