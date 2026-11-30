import { PageModal } from 'components/PageModal';
import { Button } from 'components/Button';
import { TextInput } from 'components/TextInput';
import { CheckLucideIcon } from 'assets/icons';
import { __ } from 'lib/i18n';
import { LicenseStep, useLicenseKeyDialog } from './hooks/useLicenseKeyDialog';
import styles from './styles.module.css';

// Each step's title; translated one by one (see frontend/CLAUDE.md → i18n).
const TITLE = {
	[ LicenseStep.ENTER ]: __( 'Enter license key' ),
	[ LicenseStep.DONE ]: __( 'License activated' ),
};

/**
 * Enter license key (Plans design, Figma 12097:111649, License_Modal_*): a 532px
 * dialog — the 18px title with its ✕, the line under it, the key under its
 * label with where to find it, a rule across the dialog, then Cancel and
 * Activate. Opened by "Have a license key?". Activated keeps the same shell
 * around what the key brought.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {Function} props.onClose
 */
export const LicenseKeyDialog = ( { open, onClose } ) => {
	const dialog = useLicenseKeyDialog( { onClose } );
	const done = LicenseStep.DONE === dialog.step;

	return (
		<PageModal
			open={ open }
			onClose={ dialog.close }
			title={ TITLE[ dialog.step ] }
			width={ 532 }
			closeButton
			divided
			spaced
			buttonSize="lg"
			asForm
			onSubmit={ dialog.submit }
			submitLabel={ __( 'Activate' ) }
			submitDisabled={ ! dialog.canActivate }
			busy={ dialog.busy }
			// `undefined` keeps PageModal's Cancel / Activate pair.
			footer={
				done ? (
					<Button type="submit" size="lg">
						{ __( 'Done' ) }
					</Button>
				) : undefined
			}
		>
			{ done ? (
				<div className={ styles.done }>
					<span className={ styles.ok } aria-hidden="true">
						<CheckLucideIcon size={ 24 } strokeWidth={ 2 } />
					</span>
					<p className={ styles.doneText }>{ dialog.doneText }</p>
					<dl className={ styles.rows }>
						{ dialog.rows.map( ( row ) => (
							<div key={ row.label } className={ styles.row }>
								<dt>{ row.label }</dt>
								<dd>{ row.value }</dd>
							</div>
						) ) }
					</dl>
				</div>
			) : (
				<div className={ styles.field }>
					<p className={ styles.subtitle }>
						{ __( 'Activate Durabl on this site with your key' ) }
					</p>
					<label
						className={ styles.label }
						htmlFor="durabl-license-key"
					>
						{ __( 'License key' ) }
					</label>
					<TextInput
						id="durabl-license-key"
						size="xl"
						value={ dialog.key }
						onChange={ dialog.setKey }
						placeholder="XXXX-XXXX-XXXX-XXXX"
						ariaDescribedBy="durabl-license-key-hint durabl-license-key-error"
						invalid={ Boolean( dialog.keyError ) }
						disabled={ dialog.busy }
						notCredential
					/>
					<span
						id="durabl-license-key-hint"
						className={ styles.hint }
					>
						{ __(
							'Find it in your Trafficmind account or ask your provider'
						) }
					</span>
					<span
						id="durabl-license-key-error"
						className={ styles.error }
						role="alert"
					>
						{ dialog.keyError || dialog.activateError }
					</span>
				</div>
			) }
		</PageModal>
	);
};
