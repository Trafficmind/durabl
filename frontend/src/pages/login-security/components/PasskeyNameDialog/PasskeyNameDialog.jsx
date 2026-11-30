import { PageModal } from 'components/PageModal';
import { TextInput } from 'components/TextInput';
import { __ } from 'lib/i18n';

import styles from './styles.module.css';

// Figma 11314:260212 (Add) and 11314:260245 (Rename): 532px wide, 24px padding
// around a 484px column.
const DIALOG_MAX_WIDTH = 532;

/**
 * One name field in a dialog — the shape Add and Rename both have.
 *
 * They are one component rather than two because the field, its length cap and its
 * Enter handling are the whole of either dialog; what differs is the title and what
 * the submit does. Two copies is how the add form ends up accepting a name the
 * rename form refuses.
 *
 * The name is required rather than defaulted: it is the only thing telling two
 * passkeys apart in the list, and a person removing one needs to know which device
 * they are removing.
 *
 * Pure: mounted by the Add and Rename dialogs only while open, and every guard on
 * the submit lives in their hooks. Enter submits through the `<form>` (`asForm`).
 *
 * The design is ConfirmModal's default look with a field: the 18/500 title beside
 * its ✕, the subtitle 24px below it (`spaced`), the 44px field, a rule across the
 * dialog and two 44px buttons 16px apart at the right.
 *
 * @param {Object}   props
 * @param {string}   props.title
 * @param {string}   props.subtitle
 * @param {string}   props.submitLabel
 * @param {string}   props.value       The name being typed.
 * @param {Function} props.onChange    Receives the new name.
 * @param {Function} props.onSubmit
 * @param {Function} props.onClose
 * @param {boolean}  [props.canSubmit] Whether every precondition is met.
 * @param {boolean}  [props.busy]      A request or a ceremony is in flight.
 * @param {string}   [props.notice]    Why this cannot be done, if it cannot.
 */
export const PasskeyNameDialog = ( {
	title,
	subtitle,
	submitLabel,
	value,
	onChange,
	onSubmit,
	onClose,
	canSubmit = true,
	busy = false,
	notice = '',
} ) => (
	<PageModal
		open
		spaced
		closeButton
		divided
		buttonSize="lg"
		footerClassName={ styles.footer }
		asForm
		width="100%"
		maxWidth={ DIALOG_MAX_WIDTH }
		title={ title }
		subtitle={ subtitle }
		submitLabel={ submitLabel }
		submitDisabled={ ! canSubmit }
		busy={ busy }
		onSubmit={ onSubmit }
		onClose={ onClose }
	>
		<div className={ styles.field }>
			<TextInput
				size="xl"
				value={ value }
				onChange={ onChange }
				placeholder={ __( 'Passkey name' ) }
				ariaLabel={ __( 'Passkey name' ) }
				maxLength={ 64 }
				disabled={ busy }
			/>

			{ /* A standing reason, not a failure: the browser cannot do this, or the
			     account is at its ceiling. The submit is already refused. */ }
			{ notice && (
				<p className={ styles.notice } role="status">
					{ notice }
				</p>
			) }
		</div>
	</PageModal>
);
