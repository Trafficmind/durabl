import { useState } from '@wordpress/element';
import { useScrollToHash } from 'hooks/useScrollToHash';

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
		strongPasswordOptions: STRONG_PASSWORD_OPTIONS,
	};
};
