import classNames from 'classnames';
import { components as selectParts } from 'react-select';
import { __, sprintf } from 'lib/i18n';
import { token, withAlpha } from 'lib/colors';
import MultiSelect from 'components/MultiSelect';
import { Select } from 'components/Select';
import { TextArea } from 'components/TextArea';
import { Toggle } from 'components/Toggle';
import {
	BadgeCheckLucideIcon,
	ChevronDownIcon,
	CircleCheckBigIcon,
	ClockIcon,
	EyeOffIcon,
	KeyRoundIcon,
	ListXIcon,
	LogInIcon,
	MailWarningIcon,
	MessageSquareTextIcon,
	NetworkIcon,
	ScanEyeIcon,
	ShieldBanIcon,
	ShieldCheckIcon,
	TimerIcon,
	UnplugIcon,
	UserRoundMinusIcon,
	UserRoundXIcon,
} from 'assets/icons';

import { MethodSettingsCard } from '../MethodSettingsCard';
import { Note } from 'components/Note';
import { useBruteForceSettingsCard } from './hooks/useBruteForceSettingsCard';
import { BRUTE_FORCE_ANCHOR } from './anchor';
import styles from './styles.module.css';

const titleId = ( key ) => `tm-ls-brute-force-${ key }`;
const BLOCK_MESSAGE_ID = 'tm-ls-brute-force-block-message';
const BLOCK_MESSAGE_NOTE_ID = 'tm-ls-brute-force-block-message-note';
const icon = ( Icon ) => <Icon size={ 24 } strokeWidth={ 1.3 } />;

// The usernames field's chevron is the shared Select's, as Figma draws every
// field of the card with the same one (react-select's own is a filled glyph).
const UsernamesChevron = ( props ) => (
	<selectParts.DropdownIndicator { ...props }>
		<ChevronDownIcon size={ 20 } strokeWidth={ 4 / 3 } />
	</selectParts.DropdownIndicator>
);
const USERNAMES_PARTS = { DropdownIndicator: UsernamesChevron };
// The row's other controls are 44px; the shared MultiSelect's floor is 32. Up
// to 200 names fit, so past three rows of chips the list scrolls inside. The
// scrollbar is the app's list scrollbar (a 5px thumb in a 9px gutter, as in the
// shared Select): styled, it takes its own room instead of overlaying the chips
// the way the system's overlay scrollbar does. A name too long for the column
// wraps inside its chip, and what is being typed never widens the field.
const SCROLL_THUMB = withAlpha( token( 'bg-inverse' ), 0.2 );
const USERNAMES_STYLES = {
	control: { minHeight: '44px !important' },
	valueContainer: {
		maxHeight: 72,
		overflowX: 'hidden',
		overflowY: 'auto',
		paddingRight: 4,
		// Chrome ignores the `::-webkit-scrollbar` rules below once the standard
		// properties are set, so those are for Firefox, which has no pseudo-element.
		'@supports not selector(::-webkit-scrollbar)': {
			scrollbarWidth: 'thin',
			scrollbarColor: `${ SCROLL_THUMB } transparent`,
		},
		'&::-webkit-scrollbar': { width: 9 },
		'&::-webkit-scrollbar-thumb': {
			border: '2px solid transparent',
			borderRadius: 999,
			backgroundClip: 'content-box',
			backgroundColor: SCROLL_THUMB,
		},
	},
	multiValue: { height: 'auto', maxWidth: '100%' },
	multiValueLabel: { whiteSpace: 'normal', overflowWrap: 'anywhere' },
	inputContainer: { minWidth: 0, maxWidth: '100%', overflow: 'hidden' },
};

/**
 * Brute Force Protection: how many failed sign-ins lock an address out and for
 * how long, which usernames are blocked outright, and the hardening options.
 * Every control edits the tab's draft; Save changes stores it. A link to
 * `#brute-force` lands on it.
 */
export const BruteForceSettingsCard = () => {
	const card = useBruteForceSettingsCard();

	const selectRow = ( key, Icon, title, description, field, options ) => ( {
		key,
		icon: icon( Icon ),
		title,
		description,
		titleId: titleId( key ),
		control: (
			<Select
				options={ options }
				value={ card.value( field ) }
				disabled={ card.disabled }
				ariaLabelledBy={ titleId( key ) }
				onChange={ card.set( field ) }
			/>
		),
	} );

	const toggleRow = ( key, Icon, title, description, field ) => ( {
		key,
		icon: icon( Icon ),
		title,
		description,
		align: 'end',
		onClick: card.disabled ? undefined : card.toggle( field ),
		control: (
			<Toggle
				active={ Boolean( card.value( field ) ) }
				disabled={ card.disabled }
				onClick={ card.toggle( field ) }
				label={ title }
			/>
		),
	} );

	// Figma puts 16px rather than 12 above the fields of the main list after the
	// first one; its switches and the advanced rows keep 12.
	const spaced = ( row ) => ( { ...row, spacedTop: true } );

	// Shown on every block page the plugin serves, not only on the lockout, so the
	// master switch does not gate it: with protection off it stays on the card.
	const blockMessageRow = {
		key: 'block-message',
		icon: icon( MessageSquareTextIcon ),
		title: __( 'Custom block message' ),
		description: __( 'Set a message for blocked visitors' ),
		labelFor: BLOCK_MESSAGE_ID,
		note: card.blockMessageTooLong && (
			<Note id={ BLOCK_MESSAGE_NOTE_ID } tone="caution">
				{ sprintf(
					/* translators: %d: the longest block message, in characters */
					__( 'The message can be at most %d characters long' ),
					card.blockMessageMaxChars
				) }
			</Note>
		),
		// As tall as the fields beside it while the message is one line, a line
		// taller for each line break it keeps.
		control: (
			<TextArea
				id={ BLOCK_MESSAGE_ID }
				rows={ 1 }
				autoGrow
				value={ card.value( 'blockMessage' ) ?? '' }
				placeholder={ __( 'No HTML. Line breaks kept' ) }
				invalid={ card.blockMessageTooLong }
				ariaDescribedBy={
					card.blockMessageTooLong ? BLOCK_MESSAGE_NOTE_ID : undefined
				}
				disabled={ card.disabled }
				onChange={ card.set( 'blockMessage' ) }
			/>
		),
	};

	// The Durabl logo, caption and name on the same block pages: off by default, the
	// site owner's choice (WordPress.org guideline 10). Not gated by the master switch
	// either, so it stays beside the block message when protection is off.
	const blockPageBrandingRow = toggleRow(
		'block-page-branding',
		BadgeCheckLucideIcon,
		__( 'Show Durabl branding on block pages' ),
		__(
			'Show the Durabl logo and name on the pages blocked and challenged visitors see'
		),
		'blockPageBranding'
	);

	const settingsRows = [
		{
			...selectRow(
				'attempts',
				LogInIcon,
				__( 'Failed sign-in limit' ),
				__(
					'Block an IP address after the specified number of failed attempts'
				),
				'maxAttempts',
				card.attemptOptions( 'maxAttempts' )
			),
			// How the lock is keyed when visitors collapse onto a proxy's address
			// (`IpResolver` falls back to it; `LoginLimiter`'s shared-IP rule keys
			// a CDN in an unselected preset's ranges by username). Declaring the
			// proxy is the fix that works for a public one: a declared proxy is read
			// per visitor through X-Forwarded-For or X-Real-IP, and detection's
			// answer is read only from a declared or private peer. The note stays
			// one line and points at IP Detection; the admin notice and Site Health
			// raise the CDN case once a failed sign-in actually arrives through one.
			note: (
				<Note>
					{ __(
						'Limits apply per IP address. Configure trusted proxies in Tools → IP detection to avoid locking out multiple visitors sharing a proxy address.'
					) }
				</Note>
			),
		},
		spaced(
			selectRow(
				'resets',
				KeyRoundIcon,
				__( 'Password reset limit' ),
				__(
					'Block an IP address after the specified number of password reset requests'
				),
				'maxResets',
				card.attemptOptions( 'maxResets' )
			)
		),
		spaced(
			selectRow(
				'window',
				ClockIcon,
				__( 'Counting period' ),
				__(
					'Reset the attempt counter after this period without activity'
				),
				'countWindowMinutes',
				card.minuteOptions( 'countWindowMinutes' )
			)
		),
		spaced(
			selectRow(
				'lockout',
				TimerIcon,
				__( 'Lockout duration' ),
				__( 'How long IP addresses remain blocked' ),
				'lockoutMinutes',
				card.minuteOptions( 'lockoutMinutes' )
			)
		),
		toggleRow(
			'unknown-usernames',
			UserRoundXIcon,
			__( 'Block unknown usernames' ),
			__(
				'Block IP addresses after an unknown username is used. This can affect legitimate users sharing an IP address.'
			),
			'lockInvalidUsernames'
		),
		{
			key: 'blocked-usernames',
			spacedTop: true,
			icon: icon( ListXIcon ),
			title: __( 'Blocked usernames' ),
			description: __(
				'Block IP addresses that attempt reserved usernames. Existing accounts remain subject to the configured failed-attempt limit.'
			),
			control: (
				<MultiSelect
					isCreatable
					styles={ USERNAMES_STYLES }
					components={ USERNAMES_PARTS }
					isValidNewOption={ card.canAddUsername }
					inputValue={ card.usernameInput }
					onInputChange={ card.setUsernameInput }
					isOptionDisabled={ () => card.listFull }
					value={ card.blockedUsernames }
					options={ card.usernameOptions }
					placeholder={ __( 'Add username' ) }
					aria-label={ __( 'Blocked username' ) }
					isDisabled={ card.disabled }
					onChange={ card.setBlockedUsernames }
				/>
			),
		},
		{
			...spaced(
				selectRow(
					'compromised',
					ShieldBanIcon,
					__( 'Block compromised passwords' ),
					__(
						'Reject known compromised passwords when breach checks are available. Without a Trafficmind account this needs the Breached password check consent; if checks fail, the password is accepted.'
					),
					'blockCompromisedPasswords',
					card.compromisedOptions
				)
			),
			// Both breach checks share one consent, so one line under the first.
			note: card.breachCheckWaitsForConsent && (
				<Note>
					<span>
						{ __(
							'Breach checks send nothing until you connect a Trafficmind account or turn on Breached password check in Privacy and data'
						) }{ ' ' }
						<a href={ card.privacyUrl }>{ __( 'Turn it on' ) }</a>
					</span>
				</Note>
			),
		},
		spaced(
			selectRow(
				'compromised-on-login',
				CircleCheckBigIcon,
				__( 'Check passwords at sign-in' ),
				__(
					'Check passwords against known breaches after sign-in, no more than once every seven days per account. A match requires a password reset. Without a Trafficmind account this needs the Breached password check consent; sign-in continues if the check is unavailable.'
				),
				'checkCompromisedOnLogin',
				card.compromisedOptions
			)
		),
		toggleRow(
			'share-login-failures',
			NetworkIcon,
			__( 'Threat data sharing' ),
			__( 'Share threat data to improve detection' ),
			'shareLoginFailures'
		),
	];

	const advancedRows = [
		selectRow(
			'strong-passwords',
			KeyRoundIcon,
			__( 'Enforce strong passwords' ),
			__( 'Require strong passwords for selected roles' ),
			'enforceStrongPasswords',
			card.strongPasswordOptions
		),
		toggleRow(
			'mask-errors',
			EyeOffIcon,
			__( 'Hide sign-in error details' ),
			__( 'Hide whether a username exists in sign-in errors' ),
			'maskLoginErrors'
		),
		toggleRow(
			'reserve-admin',
			UserRoundMinusIcon,
			__( 'Reserve the “admin” username' ),
			__(
				'Prevent new accounts from using “admin” through supported WordPress and WooCommerce forms. Accounts created by other plugins may not be covered.'
			),
			'reserveAdminUsername'
		),
		toggleRow(
			'enumeration',
			ScanEyeIcon,
			__( 'Prevent username discovery' ),
			__( 'Reduce username exposure through public pages and APIs' ),
			'preventUserEnumeration'
		),
		{
			...toggleRow(
				'app-passwords',
				UnplugIcon,
				__( 'Disable application passwords' ),
				__(
					'Disable WordPress application passwords for connected apps'
				),
				'disableApplicationPasswords'
			),
			note: card.value( 'disableApplicationPasswords' ) && (
				<Note tone="caution">
					{ __(
						'The WordPress mobile app and API integrations relying on application passwords will stop working'
					) }
				</Note>
			),
		},
		toggleRow(
			'missing-headers',
			MailWarningIcon,
			__( 'Block requests with missing headers' ),
			__(
				'Block POST, PUT, PATCH and DELETE requests that lack both User-Agent and Referer headers, unless explicitly allowed by a rule. This may affect API clients and scripts.'
			),
			'blockMissingHeaders'
		),
		blockMessageRow,
		blockPageBrandingRow,
		toggleRow(
			'check-passwords',
			ShieldCheckIcon,
			__( 'Check passwords on update' ),
			__(
				'Report weak passwords for privileged users without blocking password creation'
			),
			'checkPasswordsOnUpdate'
		),
	];

	return (
		<MethodSettingsCard
			ref={ card.landingRef }
			id={ BRUTE_FORCE_ANCHOR }
			className={ classNames(
				styles.target,
				card.landed && styles.landed
			) }
			title={ __( 'Brute-force protection' ) }
			subtitle={ __(
				'Limit sign-in attempts and apply password policies'
			) }
			enabled={ card.enabled }
			switchUnknown={ card.switchUnknown }
			switchDisabled={ card.switchDisabled }
			onToggle={ card.toggleEnabled }
			showPolicies={ card.showSettings }
			offNote={ __(
				'Enable brute force protection to set sign-in limits and advanced settings'
			) }
			settingsRows={ settingsRows }
			offRows={ [ blockMessageRow, blockPageBrandingRow ] }
			advancedId="tm-ls-brute-force-advanced"
			advancedRows={ advancedRows }
		/>
	);
};
