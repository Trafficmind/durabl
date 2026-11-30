import { QRCodeSVG } from 'qrcode.react';
import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { CircleCheckIcon, FilesIcon } from 'assets/icons';
import { TwoFactorDialog } from '../../../components/TwoFactorDialog';
import { useCopyText } from 'hooks/useCopyText';
import styles from './styles.module.css';

/**
 * @param {Object}   props
 * @param {string}   props.secret
 * @param {string}   props.otpauthUri
 * @param {Function} props.onBack
 * @param {Function} props.onContinue
 */
export const QrStep = ( { secret, otpauthUri, onBack, onContinue } ) => {
	const { copied, handleCopy } = useCopyText( secret );

	return (
		<TwoFactorDialog
			onClose={ onBack }
			centered
			// Figma: 482px.
			maxWidth={ 482 }
			title={ __( 'Set up authenticator app' ) }
			description={ __(
				'Scan this QR code with your authenticator app'
			) }
			footer={
				<>
					<Button size="lg" variant="tertiary" onClick={ onBack }>
						{ __( 'Back' ) }
					</Button>
					<Button size="lg" onClick={ onContinue }>
						{ __( 'Continue' ) }
					</Button>
				</>
			}
		>
			<div className={ styles.body }>
				<div className={ styles.qr }>
					<QRCodeSVG
						value={ otpauthUri }
						size={ 220 }
						marginSize={ 0 }
						title={ __( 'Two-factor authentication QR code' ) }
					/>
				</div>
				<div className={ styles.secretBlock }>
					<span className={ styles.secretLabel }>
						{ __( 'Setup key' ) }
					</span>
					<div className={ styles.secretRow }>
						<code className={ styles.secret }>
							{ secret.replace( /(.{4})/g, '$1 ' ).trim() }
						</code>
						<button
							type="button"
							className={ styles.copy }
							onClick={ handleCopy }
							aria-label={
								copied ? __( 'Copied' ) : __( 'Copy' )
							}
							title={ copied ? __( 'Copied' ) : __( 'Copy' ) }
						>
							{ /* Figma "files", 20px, 1.2 stroke; the check takes
							     the same slot once the key is copied. */ }
							{ copied ? (
								<CircleCheckIcon size={ 20 } />
							) : (
								<FilesIcon strokeWidth={ 1.2 } />
							) }
						</button>
					</div>
				</div>
			</div>
		</TwoFactorDialog>
	);
};
