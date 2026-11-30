import { __ } from 'lib/i18n';
import { RotateCcwIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { useResetSettingsCard } from './hooks/useResetSettingsCard';
import styles from './styles.module.css';

/**
 * "Reset Durabl settings", the foot of the Privacy and data card (Settings design,
 * Figma 11057:272158). The button asks for confirmation, then resets through
 * `POST /settings/reset`.
 */
export const ResetSettingsCard = () => {
	const { confirming, busy, handleOpen, handleCancel, handleConfirm } =
		useResetSettingsCard();

	return (
		<section
			className={ styles.reset }
			aria-label={ __( 'Reset Durabl settings' ) }
		>
			<div className={ styles.text }>
				<span className={ styles.title }>
					{ __( 'Reset Durabl settings' ) }
				</span>
				<span className={ styles.description }>
					{ __(
						'Restore Durabl’s default settings on this site. This action cannot be undone, so export your current settings first.'
					) }
				</span>
			</div>
			<Button
				variant="secondary"
				size="lg"
				icon={ <RotateCcwIcon size={ 20 } strokeWidth={ 1.5 } /> }
				onClick={ handleOpen }
			>
				{ __( 'Reset to defaults' ) }
			</Button>
			<ConfirmModal
				open={ confirming }
				title={ __( 'Reset Durabl settings?' ) }
				confirmLabel={ __( 'Reset to defaults' ) }
				confirmVariant="danger"
				confirmIcon={ null }
				busy={ busy }
				onConfirm={ handleConfirm }
				onCancel={ handleCancel }
			>
				<p>
					{ __(
						'Durabl settings return to the values of a new installation.'
					) }{ ' ' }
					{ __(
						'Protections you turned on are switched off, among them: WAF mode back to Detection Only (on the edge too when a domain is connected), origin lock, Site hardening, two-factor and passkeys required for roles, XML-RPC sign-in blocking, Visitor Lockout, reCAPTCHA and upload checks.'
					) }
				</p>
				<p>
					{ __(
						'Live Traffic privacy options return to their defaults.'
					) }{ ' ' }
					{ __(
						'Two-factor and passkeys are switched back on for accounts that already set them up.'
					) }{ ' ' }
					{ __(
						'Your consents, connection, rules and lists stay as they are.'
					) }
				</p>
			</ConfirmModal>
		</section>
	);
};
