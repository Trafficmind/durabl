import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { useToast } from 'components/Toast';

import { useSettingsDraft } from '../../../SettingsDraft';
import { useUpdateCustomLoginMutation } from '../../../hooks/useLoginSecuritySettingsApi';
import {
	MAX_PATH_CHARS,
	OLD_ADDRESS_OPTIONS,
	isValidPath,
	normalizePath,
} from '../../../forms/customLoginForm';

export const PATH_FIELDS = [ 'login_path', 'registration_path' ];

// Each translated whole, then picked: a choice between two `__()` calls would
// be folded into one call the string extractor cannot read.
const SAVED = {
	login_path: ( url ) =>
		sprintf(
			/* translators: %s: the new address of the sign-in page */
			__( 'The sign-in page is now at %s' ),
			url
		),
	registration_path: ( url ) =>
		sprintf(
			/* translators: %s: the new address of the registration form */
			__( 'The registration form is now at %s' ),
			url
		),
};
// A path saved while the move is not in force (switch off, constant, host
// mismatch) only says it is saved: the page has not moved.
const STORED = {
	login_path: __( 'Custom login path saved' ),
	registration_path: __( 'Custom registration path saved' ),
};
const CLEARED = {
	login_path: __( 'Custom login path cleared' ),
	registration_path: __( 'Custom registration path cleared' ),
};
const URL_FIELD = {
	login_path: 'login_url',
	registration_path: 'registration_url',
};
const PATH_FORMAT = sprintf(
	/* translators: %d: the maximum number of characters. */
	__( 'Use up to %d lowercase letters, numbers, hyphens and underscores' ),
	MAX_PATH_CHARS
);

/**
 * The Custom login URL card. The switch, the old addresses' behavior and the
 * redirect target edit the tab's draft; each path is typed here and stored by
 * its own button (or Enter), so a path is never half-saved with the rest.
 *
 * @return {Object} what the card renders
 */
export const useCustomLoginSettingsCard = () => {
	const { ready, draft, errors, isSaving, updateMethod, sources } =
		useSettingsDraft();
	const stored = sources?.customLogin ?? null;
	const save = useUpdateCustomLoginMutation();
	const toast = useToast();
	// What is typed in each path field; `null` follows the stored path.
	const [ typed, setTyped ] = useState( {} );
	// The sentence a path field is refused with, by field.
	const [ refused, setRefused ] = useState( {} );
	const [ savingField, setSavingField ] = useState( null );

	const settings = draft?.customLogin;
	const enabled = Boolean( settings?.enabled );
	const disabled = ! ready || isSaving;
	const update = ( patch ) => updateMethod( 'customLogin', patch );

	const pathValue = ( field ) => typed[ field ] ?? stored?.[ field ] ?? '';
	const pathChanged = ( field ) =>
		null !== stored &&
		normalizePath( pathValue( field ) ) !== stored[ field ];

	const setPath = ( field ) => ( value ) => {
		setTyped( ( prev ) => ( { ...prev, [ field ]: value } ) );
		setRefused( ( prev ) => ( { ...prev, [ field ]: '' } ) );
	};

	const savePath = async ( field ) => {
		if ( ! ready || savingField || ! pathChanged( field ) ) {
			return;
		}
		if ( ! isValidPath( pathValue( field ) ) ) {
			setRefused( ( prev ) => ( { ...prev, [ field ]: PATH_FORMAT } ) );
			return;
		}
		setSavingField( field );
		try {
			const answer = await save.mutateAsync( {
				[ field ]: normalizePath( pathValue( field ) ),
			} );
			setTyped( ( prev ) => ( { ...prev, [ field ]: null } ) );
			const url = answer?.[ URL_FIELD[ field ] ];
			const inForce =
				Boolean( answer?.enabled ) &&
				! answer?.disabled_by_constant &&
				! answer?.host_mismatch;
			if ( ! url ) {
				toast.success( CLEARED[ field ] );
			} else {
				toast.success(
					inForce ? SAVED[ field ]( url ) : STORED[ field ]
				);
			}
		} catch ( error ) {
			// Reported by the shared mutation toast; a field the server names is
			// marked here too.
			const message = error?.data?.params?.[ field ];
			if ( 'string' === typeof message ) {
				setRefused( ( prev ) => ( { ...prev, [ field ]: message } ) );
			}
		} finally {
			setSavingField( null );
		}
	};

	return {
		enabled,
		switchUnknown: ! ready,
		switchDisabled: disabled,
		toggleEnabled: () => ready && update( { enabled: ! enabled } ),
		// Off, the card says what the switch does, and keeps the two paths, so they
		// can be chosen before anything moves. Until the draft is read the rows hold
		// their place.
		showSettings: ! ready || enabled,
		disabled,
		prefix: stored?.address_prefix ?? '',
		multisite: Boolean( stored?.multisite ),
		registrationOpen: Boolean( stored?.registration_open ),
		pathValue,
		setPath,
		pathRefused: ( field ) => refused[ field ] ?? '',
		canSavePath: ( field ) =>
			ready && ! savingField && ! isSaving && pathChanged( field ),
		savingPath: ( field ) => savingField === field,
		savePath: ( field ) => () => savePath( field ),
		// Enter in a path field saves it, as its button does.
		pathKeyDown: ( field ) => ( event ) => {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
				savePath( field );
			}
		},
		behavior: settings?.behavior ?? 'not_found',
		behaviorOptions: OLD_ADDRESS_OPTIONS,
		// A select reports a repeat pick too; that is no change.
		setBehavior: ( value ) =>
			value !== settings?.behavior && update( { behavior: value } ),
		redirectUrl: settings?.redirectUrl ?? '',
		setRedirectUrl: ( value ) => update( { redirectUrl: value } ),
		// The target matters only while the old addresses redirect to it.
		redirectWaiting: ready && 'redirect' !== settings?.behavior,
		redirectInvalid:
			Boolean( errors?.redirectUrl ) ||
			Boolean( errors?.redirectUrlRefused ),
		redirectRefused: errors?.redirectUrlRefused ?? '',
	};
};
