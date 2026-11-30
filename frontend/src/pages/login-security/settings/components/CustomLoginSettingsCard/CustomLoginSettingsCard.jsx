import { __ } from 'lib/i18n';
import { IconButton } from 'components/IconButton';
import { Note } from 'components/Note';
import { Select } from 'components/Select';
import { TextInput } from 'components/TextInput';
import {
	BanIcon,
	ExternalLinkIcon,
	LogInIcon,
	SaveIcon,
	UserPlusIcon,
} from 'assets/icons';

import { MethodSettingsCard } from '../MethodSettingsCard';
import { useCustomLoginSettingsCard } from './hooks/useCustomLoginSettingsCard';
import styles from './styles.module.css';

const icon = ( Icon ) => <Icon size={ 24 } strokeWidth={ 1.3 } />;

const BEHAVIOR_ID = 'tm-ls-custom-login-behavior';
const REDIRECT_ID = 'tm-ls-custom-login-redirect';
const REDIRECT_NOTE_ID = 'tm-ls-custom-login-redirect-note';

const PATHS = {
	login_path: {
		key: 'login-path',
		id: 'tm-ls-custom-login-path',
		Icon: LogInIcon,
		title: __( 'Custom login path' ),
		description: __(
			'Replace /wp-login.php with a custom sign-in address'
		),
		save: __( 'Save the custom login path' ),
	},
	registration_path: {
		key: 'registration-path',
		id: 'tm-ls-custom-registration-path',
		Icon: UserPlusIcon,
		title: __( 'Custom registration path' ),
		description: __(
			'Replace /wp-signup.php with a custom registration address'
		),
		save: __( 'Save the custom registration path' ),
	},
};

const NETWORK_NOTE = __(
	'Every site of the network uses this path at its own address'
);
const REGISTRATION_CLOSED_NOTE = __(
	'Registration is closed on this site; the path applies once it is open'
);
const REDIRECT_FORMAT = __(
	'Enter a full http or https address that is not a sign-in or admin page'
);

/**
 * Custom login URL: moves the sign-in and registration pages away from the
 * default WordPress addresses and chooses what a signed-out visitor gets there.
 * The switch, the old addresses' behavior and the redirect URL edit the tab's
 * draft; each path is saved by its own button.
 */
export const CustomLoginSettingsCard = () => {
	const card = useCustomLoginSettingsCard();

	const pathRow = ( field, note ) => {
		const path = PATHS[ field ];
		const refused = card.pathRefused( field );
		const noteId = `${ path.id }-note`;
		return {
			key: path.key,
			icon: icon( path.Icon ),
			title: path.title,
			description: path.description,
			labelFor: path.id,
			align: 'lead',
			note:
				( refused && (
					<Note id={ noteId } tone="caution">
						{ refused }
					</Note>
				) ) ||
				( note && <Note id={ noteId }>{ note }</Note> ) ||
				undefined,
			control: (
				<div className={ styles.path }>
					<span className={ styles.prefix } title={ card.prefix }>
						{ card.prefix }
					</span>
					<TextInput
						id={ path.id }
						value={ card.pathValue( field ) }
						invalid={ Boolean( refused ) }
						ariaDescribedBy={ refused || note ? noteId : undefined }
						disabled={ card.disabled }
						maxLength={ 128 }
						notCredential
						onChange={ card.setPath( field ) }
						onKeyDown={ card.pathKeyDown( field ) }
					/>
					<IconButton
						outlined
						className={ styles.save }
						label={ path.save }
						disabled={ ! card.canSavePath( field ) }
						onClick={ card.savePath( field ) }
					>
						<SaveIcon size={ 20 } />
					</IconButton>
				</div>
			),
		};
	};

	const loginNote = card.multisite ? NETWORK_NOTE : '';
	const pathRows = [
		pathRow( 'login_path', loginNote ),
		pathRow(
			'registration_path',
			card.registrationOpen ? '' : REGISTRATION_CLOSED_NOTE
		),
	];

	const settingsRows = [
		...pathRows,
		{
			key: 'old-address',
			icon: icon( BanIcon ),
			title: __( 'Old address behavior' ),
			description: __(
				'Choose what signed-out visitors see at /wp-login.php, /wp-signup.php and /wp-admin'
			),
			titleId: BEHAVIOR_ID,
			control: (
				<Select
					options={ card.behaviorOptions }
					value={ card.behavior }
					disabled={ card.disabled }
					ariaLabelledBy={ BEHAVIOR_ID }
					onChange={ card.setBehavior }
					align="right"
				/>
			),
		},
		{
			key: 'redirect-url',
			icon: icon( ExternalLinkIcon ),
			title: __( 'Redirect URL' ),
			description: __(
				'Send signed-out visitors from /wp-login.php, /wp-signup.php and /wp-admin to this URL'
			),
			labelFor: REDIRECT_ID,
			disabled: card.redirectWaiting,
			note: ! card.redirectWaiting && card.redirectInvalid && (
				<Note id={ REDIRECT_NOTE_ID } tone="caution">
					{ card.redirectRefused || REDIRECT_FORMAT }
				</Note>
			),
			control: (
				<TextInput
					id={ REDIRECT_ID }
					type="url"
					value={ card.redirectUrl }
					placeholder="https://"
					invalid={ ! card.redirectWaiting && card.redirectInvalid }
					ariaDescribedBy={
						! card.redirectWaiting && card.redirectInvalid
							? REDIRECT_NOTE_ID
							: undefined
					}
					disabled={ card.disabled || card.redirectWaiting }
					onChange={ card.setRedirectUrl }
				/>
			),
		},
	];

	return (
		<MethodSettingsCard
			title={ __( 'Custom login URL' ) }
			subtitle={ __(
				'Move the sign-in page away from the default WordPress address'
			) }
			enabled={ card.enabled }
			switchUnknown={ card.switchUnknown }
			switchDisabled={ card.switchDisabled }
			onToggle={ card.toggleEnabled }
			showPolicies={ card.showSettings }
			settingsRows={ settingsRows }
			offRows={ pathRows }
		/>
	);
};
