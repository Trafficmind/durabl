import { useState } from '@wordpress/element';
import { useScrollToHash } from 'hooks/useScrollToHash';
import { useConsentsQuery } from 'hooks/useConsents';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { useLicenseQuery } from 'hooks/useLicense';
import { waitsForConsentWithoutAccount } from 'lib/accountConsent';

import { useSettingsDraft } from '../../../SettingsDraft';
import {
	COMPROMISED_OPTIONS,
	STRONG_PASSWORD_OPTIONS,
	MAX_BLOCKED_USERNAMES,
	MAX_BLOCK_MESSAGE_CHARS,
	MAX_USERNAME_CHARS,
	attemptOptions,
	canAddUsername,
	minuteOptions,
	usernameOptions,
} from '../../../forms/bruteForceForm';
import { BRUTE_FORCE_ANCHOR } from '../anchor';

// Cached reads only for the connection state: the page's own status reader owns
// the requests.
const PASSIVE_STATUS = { enabled: false };
const PASSIVE_LICENSE = { refetchOnMount: false };

const { adminUrls = {} } = window.durabl ?? {};
// Settings → General's Privacy and data card scrolls itself into view.
const PRIVACY_URL = `${
	adminUrls.settings ?? 'admin.php?page=durabl-settings'
}#privacy`;

export const useBruteForceSettingsCard = () => {
	const { ready, draft, errors, isSaving, updateMethod } = useSettingsDraft();
	const [ usernameInput, setUsernameInputState ] = useState( '' );
	// `#brute-force` lands on the card once the draft is read.
	const landing = useScrollToHash( BRUTE_FORCE_ANCHOR, ready, {
		focus: true,
	} );

	const settings = draft?.bruteForce;
	const enabled = Boolean( settings?.enabled );
	const disabled = ! ready || isSaving;
	const update = ( patch ) => updateMethod( 'bruteForce', patch );
	// A select reports a repeat pick too; that is no change.
	const set = ( field ) => ( value ) =>
		value !== settings?.[ field ] && update( { [ field ]: value } );
	const toggle = ( field ) => () =>
		ready && update( { [ field ]: ! settings[ field ] } );
	const value = ( field ) => settings?.[ field ];

	const blocked = settings?.blockedUsernames ?? [];

	// Without an account the breach lookup sends nothing until "Breached password
	// check" is granted (`CompromisedPasswordService::lookup_permitted()`); the card
	// says so while either breach check is on.
	const { data: consents } = useConsentsQuery();
	const { data: status } = useInstallationStatusQuery( PASSIVE_STATUS );
	const { data: license } = useLicenseQuery( PASSIVE_LICENSE );
	const breachCheckOn =
		( settings?.blockCompromisedPasswords ?? 'off' ) !== 'off' ||
		( settings?.checkCompromisedOnLogin ?? 'off' ) !== 'off';
	const breachCheckWaitsForConsent =
		breachCheckOn &&
		waitsForConsentWithoutAccount( {
			status,
			license,
			consents,
			agreement: 'breached_passwords',
		} );

	return {
		landingRef: landing.ref,
		landed: landing.landed,
		enabled,
		switchUnknown: ! ready,
		switchDisabled: disabled,
		toggleEnabled: toggle( 'enabled' ),
		// Off, the settings describe nothing a sign-in uses, so the card says how
		// to reach them instead. Until the draft is read the rows hold their place.
		showSettings: ! ready || enabled,
		disabled,
		value,
		set,
		toggle,
		attemptOptions: ( field ) => attemptOptions( settings?.[ field ] ),
		minuteOptions: ( field ) => minuteOptions( settings?.[ field ] ),
		blockedUsernames: blocked.map( ( name ) => ( {
			value: name,
			label: name,
		} ) ),
		usernameOptions: usernameOptions( blocked ),
		// Past the server's limit no suggestion can be picked and nothing typed added.
		listFull: blocked.length >= MAX_BLOCKED_USERNAMES,
		canAddUsername: ( input ) => canAddUsername( input, blocked ),
		// What is being typed stops at the longest name the server accepts.
		usernameInput,
		setUsernameInput: ( input ) =>
			setUsernameInputState( input.slice( 0, MAX_USERNAME_CHARS ) ),
		setBlockedUsernames: ( selected ) =>
			update( {
				blockedUsernames: ( selected ?? [] )
					.map( ( option ) => String( option.value ).trim() )
					.slice( 0, MAX_BLOCKED_USERNAMES ),
			} ),
		blockMessageTooLong: Boolean( errors?.blockMessage ),
		blockMessageMaxChars: MAX_BLOCK_MESSAGE_CHARS,
		compromisedOptions: COMPROMISED_OPTIONS,
		breachCheckWaitsForConsent,
		privacyUrl: PRIVACY_URL,
		strongPasswordOptions: STRONG_PASSWORD_OPTIONS,
	};
};
