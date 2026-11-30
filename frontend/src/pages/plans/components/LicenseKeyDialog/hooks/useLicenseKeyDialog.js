import { useState } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';
import { ErrorKind, errorKind, errorMessage } from 'lib/apiError';
import { useActivateLicenseMutation } from 'hooks/useLicense';

/** The dialog's steps (Plans design, "License key" boards). */
export const LicenseStep = {
	ENTER: 'enter',
	DONE: 'done',
};

const KEY_INVALID = __(
	'This subscription license key is invalid or already in use'
);
const ACTIVATE_FAILED = __(
	'The key could not be activated on this site. Try again.'
);

const host = () => {
	const { siteHost, siteDomain } = window.durabl ?? {};
	return siteHost || siteDomain || window.location.hostname;
};

/**
 * The licence key dialog: the key, then the activated licence. It activates
 * the key as Settings' licence key dialog does (`POST /license/activate`,
 * which needs a connected account), and the licence and binding reads follow
 * the answer. A key the panel does not accept is said under its field; any
 * other refusal in the panel's words, and a failure the activation's own
 * message — never a bad key. Closing it forgets the key.
 *
 * @param {Object}   props
 * @param {Function} props.onClose
 */
export const useLicenseKeyDialog = ( { onClose } ) => {
	const activate = useActivateLicenseMutation( { reportsInline: true } );

	const [ step, setStep ] = useState( LicenseStep.ENTER );
	const [ key, setKey ] = useState( '' );
	const [ result, setResult ] = useState( null );

	const busy = activate.isPending;
	// A key the panel did not accept, or one the plugin refused as malformed.
	const keyRefused =
		'license_key_invalid' === activate.error?.code ||
		ErrorKind.VALIDATION === errorKind( activate.error );

	const close = () => {
		if ( busy ) {
			return;
		}
		activate.reset();
		setStep( LicenseStep.ENTER );
		setKey( '' );
		setResult( null );
		onClose();
	};

	const submit = ( event ) => {
		event?.preventDefault();
		if ( LicenseStep.DONE === step ) {
			close();
			return;
		}
		activate.mutate(
			{ key: key.trim() },
			{
				onSuccess: ( answer ) => {
					setResult( answer );
					setStep( LicenseStep.DONE );
				},
			}
		);
	};

	// The plan is named by the add-ons the key brought.
	const plan = (
		Array.isArray( result?.feature_names ) ? result.feature_names : []
	).join( ' + ' );

	return {
		step,
		busy,
		close,
		submit,
		key,
		setKey: ( value ) => {
			activate.reset();
			setKey( value );
		},
		keyError: keyRefused ? KEY_INVALID : null,
		// Any other failure, said beside the actions rather than as a bad key.
		activateError: keyRefused
			? null
			: errorMessage( activate.error, ACTIVATE_FAILED ),
		canActivate: Boolean( key.trim() ) && ! busy,
		doneText: plan
			? sprintf(
					/* translators: 1: plan, e.g. "Edge Protection"; 2: the site's host. */
					__( '%1$s is now active on %2$s' ),
					plan,
					host()
			  )
			: sprintf(
					/* translators: %s: the site's host. */
					__( 'Durabl is now active on %s' ),
					host()
			  ),
		rows: plan ? [ { label: __( 'Plan' ), value: plan } ] : [],
	};
};
