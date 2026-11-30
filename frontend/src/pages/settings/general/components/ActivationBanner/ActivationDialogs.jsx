import { __ } from 'lib/i18n';
import { PageModal } from 'components/PageModal';
import { ConfirmModal } from 'components/ConfirmModal';
import { TextInput } from 'components/TextInput';
import { DIALOG_CLASS, DialogClose } from '../../../components/DialogClose';
import { ActivationDialogs as Dialogs } from './hooks/useActivationBanner';
import styles from './styles.module.css';

const WIDTH = 'min(460px, 92vw)';

const SUBMIT = {
	domain: { idle: __( 'Add domain' ), pending: __( 'Adding…' ) },
};

const state = ( pending ) => ( pending ? 'pending' : 'idle' );

/**
 * The activation banner's dialogs (Settings design): add the domain with the "add anyway" question a domain that did not answer
 * the ownership check gets. Pure render: everything is `useActivationBanner`.
 *
 * @param {Object} props
 * @param {Object} props.banner what `useActivationBanner` returns
 */
export const ActivationDialogs = ( { banner } ) => {
	const { dialog, close, linking } = banner;

	return (
		<>
			<PageModal
				open={ Dialogs.DOMAIN === dialog }
				onClose={ close }
				width={ WIDTH }
				className={ DIALOG_CLASS }
				title={ __( 'Add your domain' ) }
				asForm
				submitLabel={ SUBMIT.domain[ state( linking.linking ) ] }
				buttonSize="lg"
				onSubmit={ linking.link }
				submitDisabled={ ! linking.domain.trim() }
				busy={ linking.linking }
			>
				<DialogClose onClose={ close } disabled={ linking.linking } />
				<div ref={ linking.formRef } className={ styles.field }>
					<label
						htmlFor="tm-setup-domain"
						className={ styles.fieldLabel }
					>
						{ __( 'Domain' ) }
					</label>
					<TextInput
						id="tm-setup-domain"
						value={ linking.domain }
						onChange={ linking.setDomain }
						placeholder="example.com"
						invalid={ linking.domainInvalid }
						disabled={ linking.linking }
					/>
					<span className={ styles.fieldHint }>
						{ __( 'Detected from your WordPress address' ) }
					</span>
				</div>
			</PageModal>

			<ConfirmModal
				open={ linking.confirming }
				title={ __( 'Add the domain anyway?' ) }
				confirmLabel={ __( 'Add anyway' ) }
				busy={ linking.linking }
				onConfirm={ linking.force }
				onCancel={ linking.cancelForce }
			>
				{ linking.unverifiedReason ||
					__(
						'Durabl could not confirm that this domain points to this site'
					) }
			</ConfirmModal>
		</>
	);
};
