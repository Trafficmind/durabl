import { ArrowRightIcon, FingerprintIcon, LockLucideIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { PageCard } from 'components/PageCard';
import { RadioCard } from 'components/RadioCard';
import { __ } from 'lib/i18n';

import { useSignInMethodCard } from './hooks/useSignInMethodCard';

import styles from './styles.module.css';

// Figma 11525:327873: 532px, the 18px title with its ✕ 24px above the message,
// the buttons at the right — the default look with `spaced`, like Remove Passkey?.
const DIALOG_MAX_WIDTH = 532;

// `value` is what the server stores: whether the password is still accepted.
// Figma 11525:327332: lucide `lock` and `fingerprint-pattern` in 40px tiles.
const OPTIONS = [
	{
		value: true,
		icon: <LockLucideIcon />,
		title: __( 'Passkey with password backup' ),
		body: __( 'Sign in with a passkey or your password' ),
	},
	{
		value: false,
		icon: <FingerprintIcon />,
		title: __( 'Passkeys only' ),
		body: __( 'Passkey only — no password, no 2FA code' ),
	},
];

/**
 * How this account signs in (Figma 11525:327332). Mounted by the tab only once the
 * account holds a credential (see `showsSignInPreference`).
 *
 * A pick is applied by Continue at the header's right, not by the click on the
 * card: the design's two option cards (`RadioCard` `lg` with 40px tiles) only
 * choose, and Continue stays inert until the choice differs from the stored one.
 */
export const SignInMethodCard = () => {
	const {
		selected,
		changed,
		busy,
		handleSelect,
		handleContinue,
		confirming,
		confirmPasskeysOnly,
		cancelPasskeysOnly,
	} = useSignInMethodCard();

	return (
		<PageCard
			rounded
			title={ __( 'Sign-in preference' ) }
			titleClassName={ styles.title }
			subtitle={ __( 'Choose how you want to sign in' ) }
			subtitleClassName={ styles.subtitle }
			persistentActions={
				<Button
					size="lg"
					loading={ busy }
					disabled={ ! changed }
					trailingIcon={ <ArrowRightIcon /> }
					onClick={ handleContinue }
				>
					{ __( 'Continue' ) }
				</Button>
			}
		>
			<div
				className={ styles.options }
				role="radiogroup"
				aria-label={ __( 'Sign-in preference' ) }
			>
				{ OPTIONS.map( ( option ) => (
					<RadioCard
						key={ String( option.value ) }
						size="lg"
						iconSize="sm"
						descriptionTone="primary"
						name="tm-passkey-signin"
						value={ option.value }
						checked={ selected === option.value }
						disabled={ busy }
						onChange={ handleSelect }
						icon={ option.icon }
						title={ option.title }
						description={ option.body }
					/>
				) ) }
			</div>

			{ /* Not `destructive`: the component would append "this action cannot be
			     undone", and the whole point of the sentence below is that it can. */ }
			<ConfirmModal
				open={ confirming }
				spaced
				maxWidth={ DIALOG_MAX_WIDTH }
				confirmVariant="danger"
				title={ __( 'Turn off password sign-in' ) }
				confirmLabel={ __( 'Turn it off' ) }
				busy={ busy }
				onConfirm={ confirmPasskeysOnly }
				onCancel={ cancelPasskeysOnly }
			>
				<span className={ styles.message }>
					{ __(
						'This account will require a passkey for sign-in. Password and two-factor authentication will be disabled. If the device is lost, reset the password on the login page to re-enable password sign-in.'
					) }
				</span>
			</ConfirmModal>
		</PageCard>
	);
};
