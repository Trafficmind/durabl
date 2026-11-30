import { __ } from 'lib/i18n';

import { PasskeyNameDialog } from '../../../components/PasskeyNameDialog';
import { useRenamePasskeyDialog } from './hooks/useRenamePasskeyDialog';

/**
 * @param {Object}   props
 * @param {Object}   props.passkey The row being renamed.
 * @param {Function} props.onClose
 */
export const RenamePasskeyDialog = ( { passkey, onClose } ) => {
	const { label, setLabel, canSubmit, busy, handleSubmit, handleClose } =
		useRenamePasskeyDialog( { passkey, onClose } );

	return (
		<PasskeyNameDialog
			title={ __( 'Rename passkey' ) }
			subtitle={ __(
				'Update the name so you can easily recognize and manage this passkey'
			) }
			submitLabel={ __( 'Save changes' ) }
			value={ label }
			onChange={ setLabel }
			onSubmit={ handleSubmit }
			onClose={ handleClose }
			canSubmit={ canSubmit }
			busy={ busy }
		/>
	);
};
