import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from 'lib/i18n';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { IconTile } from 'components/IconTile';
import {
	CheckboxCheckIcon,
	CircleCheckIcon,
	DownloadIcon,
	FilesIcon,
	ShieldCheckIcon,
} from 'assets/icons';
import { TwoFactorDialog } from '../../../components/TwoFactorDialog';
import { METHOD } from '../../../twoFactorMethods';
import { InfoHint } from '../InfoHint';
import { useRecoveryCodesStep } from './hooks/useRecoveryCodesStep';
import styles from './styles.module.css';

// Figma 11714:129011 and 11714:129091.
const MAX_WIDTH = 503;

// One codes dialog is open at a time.
const SAVED_ID = 'tm-2fa-codes-saved';

/**
 * The codes, shown this once: after 2FA is enabled ("2FA is enabled", Figma
 * 11714:129011) and after a new set is generated — then under the Backup codes
 * header, a banner saying the old set is gone (Figma 11714:129091). Each code sits
 * in its own pill, the codes and their Copy and Download in one outlined box, and
 * Done waits, grey, for "I’ve saved my codes". Esc and the backdrop never close
 * it: the codes cannot be shown again; the ✕ does.
 *
 * @param {Object}   props
 * @param {string[]} props.codes
 * @param {string}   [props.method]    `totp` | `email`: the description
 * @param {boolean}  props.justEnabled the enable flow's variant
 * @param {Function} props.onDownload
 * @param {Function} props.onDone
 */
export const RecoveryCodesStep = ( {
	codes,
	method = METHOD.TOTP,
	justEnabled,
	onDownload,
	onDone,
} ) => {
	const { shown, copied, handleCopy, saved, handleSavedChange } =
		useRecoveryCodesStep( codes );
	// Every string is translated before one is chosen (frontend/CLAUDE.md → i18n).
	const enabledDescriptions = {
		[ METHOD.EMAIL ]: __( 'Use one if you can’t receive email codes' ),
		[ METHOD.TOTP ]: __(
			'Use one if you lose access to your authenticator app'
		),
	};
	const renewedDescriptions = {
		[ METHOD.EMAIL ]: __(
			'Use these codes if you can’t receive email codes'
		),
		[ METHOD.TOTP ]: __( 'Use these codes if you lose access to your app' ),
	};
	const variant = {
		enabled: {
			centered: true,
			descriptionTone: 'primary',
			icon: (
				<IconTile size="sm" tone="success">
					{ /* Figma's 1.3 on its 20px grid: 1.17 on this glyph's 18. */ }
					<ShieldCheckIcon size={ 20 } strokeWidth={ 1.17 } />
				</IconTile>
			),
			title: __( '2FA is enabled' ),
			description:
				enabledDescriptions[ method ] ??
				enabledDescriptions[ METHOD.TOTP ],
		},
		// The Backup codes dialog's own header (ManageCodesDialog): the md title.
		renewed: {
			size: 'md',
			title: __( 'Backup codes' ),
			description:
				renewedDescriptions[ method ] ??
				renewedDescriptions[ METHOD.TOTP ],
		},
	}[ justEnabled ? 'enabled' : 'renewed' ];
	const copyLabels = { idle: __( 'Copy' ), done: __( 'Copied' ) };

	return (
		<TwoFactorDialog
			{ ...variant }
			maxWidth={ MAX_WIDTH }
			onCloseButton={ onDone }
			footer={
				<div className={ styles.footer }>
					<label className={ styles.saved } htmlFor={ SAVED_ID }>
						<Checkbox
							id={ SAVED_ID }
							filled
							invalid
							checked={ saved }
							onChange={ handleSavedChange }
						/>
						{ __( 'I’ve saved my codes' ) }
					</label>
					<Button size="lg" disabled={ ! saved } onClick={ onDone }>
						{ __( 'Done' ) }
					</Button>
				</div>
			}
		>
			<div className={ styles.blocks }>
				<div className={ styles.codes }>
					{ ! justEnabled && (
						<p className={ styles.created }>
							<span className={ styles.createdIcon }>
								<CheckboxCheckIcon size={ 12 } />
							</span>
							<span>
								{ createInterpolateElement(
									sprintf(
										/* translators: %d: codes in the new set; <lead> marks the first sentence */
										_n(
											'<lead>%d new code created;</lead> existing codes disabled',
											'<lead>%d new codes created;</lead> existing codes disabled',
											shown.length
										),
										shown.length
									),
									{
										lead: (
											<span
												className={ styles.createdLead }
											/>
										),
									}
								) }
							</span>
						</p>
					) }
					<div className={ styles.box }>
						<ul className={ styles.grid }>
							{ shown.map( ( code ) => (
								<li key={ code } className={ styles.code }>
									{ code }
								</li>
							) ) }
						</ul>
						<div className={ styles.actions }>
							<Button
								variant="tertiary"
								size="lg"
								icon={
									copied ? (
										<CircleCheckIcon size={ 20 } />
									) : (
										<FilesIcon size={ 20 } />
									)
								}
								onClick={ handleCopy }
							>
								{ copied ? copyLabels.done : copyLabels.idle }
							</Button>
							<Button
								variant="tertiary"
								size="lg"
								icon={ <DownloadIcon size={ 20 } /> }
								onClick={ onDownload }
							>
								{ __( 'Download' ) }
							</Button>
						</div>
					</div>
				</div>
				<InfoHint
					lines={ [
						__(
							'Save them somewhere safe, like a password manager.'
						),
						__( 'You won’t see these codes again' ),
					] }
				/>
			</div>
		</TwoFactorDialog>
	);
};
