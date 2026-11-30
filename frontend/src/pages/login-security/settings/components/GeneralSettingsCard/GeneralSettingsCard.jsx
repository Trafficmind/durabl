import { __, _n, sprintf } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { Button } from 'components/Button';
import { ConfirmModal } from 'components/ConfirmModal';
import { NumberInput } from 'components/NumberInput';
import { Select } from 'components/Select';
import { TextArea } from 'components/TextArea';
import { TextInput } from 'components/TextInput';
import { Toggle } from 'components/Toggle';
import {
	DatabaseIcon,
	HourglassIcon,
	ListTodoIcon,
	MailIcon,
	ShieldCheckIcon,
} from 'assets/icons';

import { AdvancedSettings } from '../AdvancedSettings';
import { Note } from 'components/Note';
import { SettingRows } from 'components/SettingRows';
import { XmlrpcOverrideNote } from '../XmlrpcOverrideNote';
import { REMINDERS_ANCHOR } from './anchor';
import { useGeneralSettingsCard } from './hooks/useGeneralSettingsCard';
import styles from './styles.module.css';

const ID = {
	grace: 'tm-ls-general-grace',
	allowlist: 'tm-ls-general-allowlist',
};

const toggleRow = ( {
	key,
	icon,
	title,
	description,
	note,
	active,
	onClick,
	disabled,
} ) => ( {
	key,
	icon,
	title,
	description,
	note,
	align: 'end',
	onClick: disabled ? undefined : onClick,
	control: (
		<Toggle
			active={ active }
			disabled={ disabled }
			onClick={ onClick }
			label={ title }
		/>
	),
} );

// The Send button's label: a run that stopped part way resumes instead.
const SEND_LABEL = {
	send: __( 'Send reminder' ),
	resume: __( 'Resume sending' ),
};

// The reminder row's notes, translated unconditionally and picked afterwards,
// so the extractor sees every literal.
const NO_ROLES_NOTE = __( 'Select Required for a role to enable reminders' );
const METHOD_OFF_NOTE = __(
	'A role is set to Required, but its sign-in method is switched off'
);
const PROGRESS_NOTE =
	/* translators: 1: reminders handled so far; 2: reminders in the run */
	__( 'Sending reminders: %1$d of %2$d. Keep this page open' );
// The large-send question without a count, for an answer that carried none.
const LIMIT_NOTE = __(
	'Many users of this role still need to set up a sign-in method. Reminders go out in batches; keep this page open until sending finishes.'
);

// The reminder row's note: why there is nothing to send, how far a run is, or
// where one stopped.
const reminderNote = ( card ) => {
	if ( card.requiredMethodOff ) {
		return <Note>{ METHOD_OFF_NOTE }</Note>;
	}
	if ( card.noRequiredRoles ) {
		return <Note>{ NO_ROLES_NOTE }</Note>;
	}
	if ( card.notifyProgress ) {
		return (
			<Note>
				{ sprintf(
					PROGRESS_NOTE,
					card.notifyProgress.done,
					card.notifyProgress.total
				) }
			</Note>
		);
	}
	if ( card.notifyStopped ) {
		return (
			<Note tone="caution">
				{ sprintf(
					/* translators: 1: reminders handled; 2: reminders in the run */
					_n(
						'Sending stopped after %1$d of %2$d reminder. Resume to send the rest without duplicates.',
						'Sending stopped after %1$d of %2$d reminders. Resume to send the rest without duplicates.',
						card.notifyStopped.total
					),
					card.notifyStopped.done,
					card.notifyStopped.total
				) }
			</Note>
		);
	}
	return null;
};

/**
 * General: what every sign-in method shares — the setup period, reminders,
 * trusted addresses and XML-RPC — and the plugin's own housekeeping under
 * Advanced settings. Every field edits the tab's draft; "Send reminder" acts at
 * once.
 */
export const GeneralSettingsCard = () => {
	const card = useGeneralSettingsCard();

	const rows = [
		{
			key: 'grace',
			icon: <HourglassIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Setup period' ),
			description: __(
				'Time allowed to set up required 2FA, starting from the first sign-in'
			),
			note: card.graceZero && (
				<Note tone="caution">
					{ __(
						'With a setup period of 0, users of a role that requires 2FA who have not set it up, including new users, must set it up at their next sign-in before they can continue'
					) }
				</Note>
			),
			labelFor: ID.grace,
			control: (
				<NumberInput
					id={ ID.grace }
					value={ card.gracePeriodDays }
					min={ card.graceBounds.min }
					max={ card.graceBounds.max }
					invalid={ card.graceInvalid }
					suffix={ _n(
						'day',
						'days',
						Number( card.gracePeriodDays ) || 0
					) }
					onChange={ card.setGracePeriodDays }
				/>
			),
		},
		{
			key: 'reminders',
			icon: <MailIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Setup reminders' ),
			description: __( 'Remind users to set up required authentication' ),
			note: reminderNote( card ),
			control: (
				<div id={ REMINDERS_ANCHOR } className={ styles.stack }>
					<Select
						options={ card.roleOptions }
						value={ card.notifyRole }
						placeholder={ __( 'Select role' ) }
						ariaLabel={ __( 'Role' ) }
						disabled={ card.remindDisabled }
						onChange={ card.setNotifyRole }
					/>
					<TextInput
						value={ card.notifyUrl }
						placeholder={ __( '/my-account/' ) }
						ariaLabel={ __( 'Relative URL (optional)' ) }
						disabled={ card.remindDisabled }
						onChange={ card.setNotifyUrl }
					/>
					{ /* Figma 11314:101979: the set's m across the column's 300px,
					     which SettingRows' boxed control slot draws. */ }
					<Button
						variant="neutral"
						loading={ card.isNotifying }
						disabled={ card.remindDisabled || ! card.canNotify }
						onClick={ card.handleNotify }
					>
						{
							SEND_LABEL[
								card.notifyResumable ? 'resume' : 'send'
							]
						}
					</Button>
				</div>
			),
		},
		{
			key: 'allowlist',
			icon: <ListTodoIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Trusted IP addresses' ),
			description: __(
				'Exempt these IP addresses from 2FA requirements, passkey requirements and reCAPTCHA'
			),
			note: (
				<Note tone="caution">
					{ __(
						'Add only trusted networks. If your site uses a proxy or CDN, configure IP detection first. Unverified addresses are not trusted.'
					) }
				</Note>
			),
			labelFor: ID.allowlist,
			// One address per line: as tall as the fields beside it while the
			// list holds one, a line taller for each one added.
			control: (
				<TextArea
					id={ ID.allowlist }
					rows={ 1 }
					autoGrow
					value={ card.allowlist }
					placeholder={ __( 'Enter IP addresses' ) }
					invalid={ card.allowlistInvalid }
					disabled={ card.disabled }
					onChange={ card.setAllowlist }
				/>
			),
		},
		toggleRow( {
			key: 'xmlrpc',
			icon: <DatabaseIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Block XML-RPC sign-in' ),
			description: __(
				'Block XML-RPC sign-ins. This may affect connected applications.'
			),
			note: card.xmlrpcOverride.superseded && (
				<XmlrpcOverrideNote href={ card.xmlrpcOverride.href } />
			),
			active: card.xmlrpcAuthDisabled,
			onClick: card.toggleXmlrpcAuthDisabled,
			disabled: card.disabled,
		} ),
		toggleRow( {
			key: 'new-device',
			icon: <ShieldCheckIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __(
				'Notify administrators about sign-ins from new devices'
			),
			description: __(
				'Notifications go to the account’s email address. XML-RPC and application-password sign-ins are excluded.'
			),
			active: card.newDeviceAlert,
			onClick: card.toggleNewDeviceAlert,
			disabled: card.disabled,
		} ),
	];

	const advancedRows = [
		toggleRow( {
			key: 'menu',
			icon: <DatabaseIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Always show Login Security in the menu' ),
			description: __(
				'Keep the menu visible when passkeys and 2FA are disabled'
			),
			active: card.alwaysShowMenu,
			onClick: card.toggleAlwaysShowMenu,
			disabled: card.disabled,
		} ),
		toggleRow( {
			key: 'last-login',
			icon: <ShieldCheckIcon size={ 24 } strokeWidth={ 1.3 } />,
			title: __( 'Show last sign-in' ),
			description: __(
				'Show the last sign-in time for each user on the WordPress Users page'
			),
			active: card.lastLoginColumn,
			onClick: card.toggleLastLoginColumn,
			disabled: card.disabled,
		} ),
	];

	return (
		<PageCard
			basis="100%"
			flush
			title={ __( 'General' ) }
			subtitle={ __(
				'Configure authentication settings shared across users'
			) }
		>
			<SettingRows variant="boxed" rows={ rows } />
			<AdvancedSettings
				id="tm-ls-general-advanced"
				rows={ advancedRows }
			/>
			<ConfirmModal
				open={ card.limitConfirm }
				title={ __( 'Send to every user of this role?' ) }
				confirmLabel={ __( 'Send anyway' ) }
				onConfirm={ card.confirmNotifyAll }
				onCancel={ card.dismissNotifyAll }
			>
				<p>{ card.limitPending ?? LIMIT_NOTE }</p>
			</ConfirmModal>
		</PageCard>
	);
};
