import { PageModal } from 'components/PageModal';
import { __ } from 'lib/i18n';
import styles from './styles.module.css';

const CONFIRM_LABEL = {
	idle: __( 'Confirm' ),
	pending: __( 'Changing…' ),
};

/**
 * The downgrade's confirmation (Plans): what the change does, the next invoice
 * with the credit for the unused time, and Confirm. Nothing is charged, so
 * there is no card form.
 *
 * @param {Object} props
 * @param {Object} props.downgrade what `useDowngrade` returns
 */
export const DowngradeDialog = ( { downgrade } ) => (
	<PageModal
		open={ downgrade.isOpen }
		onClose={ downgrade.close }
		title={ downgrade.title }
		width={ 532 }
		closeButton
		divided
		spaced
		buttonSize="lg"
		onSubmit={ downgrade.confirm }
		submitLabel={ CONFIRM_LABEL[ downgrade.saving ? 'pending' : 'idle' ] }
		submitDisabled={ ! downgrade.ready }
		busy={ downgrade.saving }
	>
		<p className={ styles.text }>{ downgrade.text }</p>
		{ downgrade.invoice && (
			<p className={ styles.invoice }>{ downgrade.invoice }</p>
		) }
		{ downgrade.loading && ! downgrade.invoice && (
			<p className={ styles.hint }>{ __( 'Loading…' ) }</p>
		) }
		<span className={ styles.error } aria-live="polite">
			{ downgrade.error }
		</span>
	</PageModal>
);
