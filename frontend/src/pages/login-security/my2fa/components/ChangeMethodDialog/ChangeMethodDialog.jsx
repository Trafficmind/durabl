import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { TwoFactorDialog } from '../../../components/TwoFactorDialog';
import { MethodOptions } from '../MethodOptions';

/**
 * @param {Object}   props
 * @param {string}   props.method     the selected method
 * @param {string}   props.current    the active method, which is not offered
 * @param {Function} props.onSelect
 * @param {Function} props.onCancel
 * @param {Function} props.onContinue
 */
export const ChangeMethodDialog = ( {
	method,
	current,
	onSelect,
	onCancel,
	onContinue,
} ) => (
	<TwoFactorDialog
		onClose={ onCancel }
		// Figma 11639:104469: 600px, the line under the header across the dialog
		// and the buttons at the right.
		maxWidth={ 600 }
		separator="top"
		footerAlign="end"
		title={ __( 'Change verification method' ) }
		description={ __( 'Choose how to verify your sign-in' ) }
		footer={
			<>
				<Button size="lg" variant="tertiary" onClick={ onCancel }>
					{ __( 'Cancel' ) }
				</Button>
				<Button size="lg" onClick={ onContinue }>
					{ __( 'Continue' ) }
				</Button>
			</>
		}
	>
		<MethodOptions
			value={ method }
			onChange={ onSelect }
			unavailable={ current }
			stacked
		/>
	</TwoFactorDialog>
);
