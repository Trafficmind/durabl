import { __ } from 'lib/i18n';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { FieldBubble } from 'components/FieldBubble';
import { Select } from 'components/Select';
import { TextArea } from 'components/TextArea';
import { TextInput } from 'components/TextInput';
import {
	DatabaseIcon,
	GlobeIcon,
	KeyRoundIcon,
	ListTodoIcon,
	RotateCcwIcon,
	ShieldCheckIcon,
} from 'assets/icons';

import { MethodSettingsCard } from '../MethodSettingsCard';
import { Note } from 'components/Note';
import { usePasskeysSettingsCard } from './hooks/usePasskeysSettingsCard';
import styles from './styles.module.css';

const ID = {
	domain: 'tm-ls-passkey-domain',
	hostnames: 'tm-ls-passkey-hostnames',
	hostnamesError: 'tm-ls-passkey-hostnames-error',
	suffixList: 'tm-ls-passkey-suffix-list',
	signCount: 'tm-ls-passkey-sign-count',
};

/**
 * Passkeys: whether the installation offers them, and where passkeys are
 * registered and accepted. The policy per role is in the Sign-in overview.
 */
export const PasskeysSettingsCard = () => {
	const card = usePasskeysSettingsCard();
	const suffixList = card.suffixList;

	const settingsRows = [
		{
			key: 'domain',
			icon: <GlobeIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Passkey domain' ),
			description: __( 'Domain associated with registered passkeys' ),
			labelFor: ID.domain,
			note: card.rpIdWarning && <Note>{ card.rpIdWarning }</Note>,
			control: (
				<TextInput
					id={ ID.domain }
					value={ card.rpIdOverride }
					placeholder={ card.rpIdPlaceholder }
					invalid={ card.rpIdInvalid }
					disabled={ card.disabled }
					onChange={ card.setRpIdOverride }
				/>
			),
		},
		{
			key: 'hostnames',
			icon: <ListTodoIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Allowed hostnames' ),
			description: __(
				'Hostnames where users can register and use passkeys'
			),
			labelFor: ID.hostnames,
			// One hostname per line: as tall as the fields beside it while the
			// list holds one, a line taller for each one added. An empty list's
			// error floats under the field, over the next row: the card's edge
			// is beside it.
			control: (
				<div className={ styles.field }>
					<TextArea
						id={ ID.hostnames }
						rows={ 1 }
						autoGrow
						value={ card.allowedHostnames }
						invalid={ card.hostnamesInvalid }
						ariaDescribedBy={
							card.hostnamesEmpty ? ID.hostnamesError : undefined
						}
						disabled={ card.disabled }
						onChange={ card.setAllowedHostnames }
					/>
					{ card.hostnamesEmpty && (
						<FieldBubble id={ ID.hostnamesError } stack>
							{ __( 'Add at least one hostname' ) }
						</FieldBubble>
					) }
				</div>
			),
		},
		{
			key: 'suffix-list',
			icon: <DatabaseIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Public Suffix List' ),
			description: __(
				'Used to determine the default passkey domain. Manual updates are rarely needed.'
			),
			titleId: ID.suffixList,
			note: suffixList.status && <Note>{ suffixList.status }</Note>,
			// The button hugs its label at the right edge, and its text runs on
			// toward it.
			align: 'end',
			control: (
				// The set's m in its neutral outline (Figma 11292:101233); the
				// boxed control slot of SettingRows draws the m.
				<Button
					variant="secondary"
					// Figma's 1.3px line on its 20px grid: 1.3 × 24 / 20.
					icon={ <RotateCcwIcon size={ 20 } strokeWidth={ 1.56 } /> }
					loading={ suffixList.busy }
					disabled={ suffixList.disabled }
					onClick={ suffixList.handleUpdate }
				>
					{ __( 'Update' ) }
				</Button>
			),
		},
		{
			key: 'sign-count',
			icon: <ShieldCheckIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Sign-in counter validation' ),
			description: __(
				'Check supported passkey counters for possible duplication'
			),
			note: card.signCountRejectsZero && (
				<Note tone="caution">
					{ __(
						'Blocks passkeys that do not count sign-ins, including Touch ID, Windows Hello and iCloud Keychain'
					) }
				</Note>
			),
			titleId: ID.signCount,
			control: (
				<Select
					options={ card.signCountOptions }
					value={ card.signCountMode }
					disabled={ card.disabled }
					ariaLabelledBy={ ID.signCount }
					onChange={ card.setSignCountMode }
				/>
			),
		},
	];

	return (
		<>
			<MethodSettingsCard
				title={ __( 'Passkey settings' ) }
				subtitle={ __(
					'Sign in using a fingerprint, face recognition or device PIN'
				) }
				enable={ {
					icon: <KeyRoundIcon size={ 24 } strokeWidth={ 1.3 } />,
					title: __( 'Enable passkeys' ),
					description: __( 'Allow users to sign in using passkeys' ),
				} }
				enabled={ card.enabled }
				switchUnknown={ card.switchUnknown }
				switchDisabled={ card.switchDisabled }
				onToggle={ card.toggleEnabled }
				offConfirm={ {
					...card.offConfirm,
					title: __( 'Disable passkeys for all users?' ),
					body: __(
						'Users won’t be able to add or sign in with passkeys. Existing keys and role policies will be saved'
					),
					confirmLabel: __( 'Disable passkeys' ),
				} }
				showPolicies={ card.showPolicies }
				offNote={ __( 'Enable passkeys to change its settings' ) }
				settingsRows={ settingsRows }
			/>
			<ConfirmModal
				open={ Boolean( suffixList.held ) }
				size="lg"
				maxWidth={ 422 }
				title={ __( 'Change the passkey domain?' ) }
				confirmLabel={ __( 'Update the list' ) }
				busy={ suffixList.busy }
				onConfirm={ suffixList.confirmHeld }
				onCancel={ suffixList.cancelHeld }
			>
				<p>
					{ __(
						'The new list changes the passkey domain of sites that already have passkeys. Passkeys registered under the current domain will no longer be offered there, and their users will need to register again.'
					) }
				</p>
				<ul>
					{ suffixList.heldLines.map( ( line ) => (
						<li key={ line }>{ line }</li>
					) ) }
				</ul>
			</ConfirmModal>
		</>
	);
};
