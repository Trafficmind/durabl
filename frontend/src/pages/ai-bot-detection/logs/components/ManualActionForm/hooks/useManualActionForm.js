import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from 'lib/i18n';
import { useToast } from 'components/Toast';
import { useFocusFirstInvalid } from 'hooks/useFocusFirstInvalid';
import { useCreateBotDetectionActionMutation } from '../../../hooks/useBotDetectionLogsApi';

const DEFAULT_MANUAL_ACTION = {
	ip: '',
	action: 'block',
	duration: 86400,
};

const IPV4 = /^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/;
// Loose IPv6 matcher — enough to reject obviously-wrong input on the client;
// the platform is the authoritative validator.
const IPV6 = /^([0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}$/;

/**
 * Validate an IPv4/IPv6 address with an optional CIDR suffix. Returns an error
 * message (already translated) or null when the value is acceptable.
 *
 * @param {string} raw the raw IP / CIDR input
 * @return {?string} error message, or null when valid
 */
const validateIpOrCidr = ( raw ) => {
	const value = raw.trim();
	if ( ! value ) {
		return __( 'Enter an IP address or CIDR range' );
	}

	const parts = value.split( '/' );
	if ( parts.length > 2 ) {
		return __( 'Enter a valid IP address or CIDR range' );
	}

	const [ addr, prefix ] = parts;
	const isV4 = IPV4.test( addr );
	const isV6 = IPV6.test( addr );
	if ( ! isV4 && ! isV6 ) {
		return __( 'Enter a valid IP address or CIDR range' );
	}

	if ( parts.length === 2 ) {
		const max = isV4 ? 32 : 128;
		const n = Number( prefix );
		if ( ! /^\d+$/.test( prefix ) || n < 0 || n > max ) {
			return __(
				'Enter a valid CIDR prefix (0–32 for IPv4, 0–128 for IPv6)'
			);
		}
	}

	return null;
};

/**
 * Owns the manual action form draft, IP validation and submission. Exposes
 * `ipError`, the message the IP field shows in its error bubble (and frames
 * the field in red for) — set on client-side validation and when the create
 * request itself fails.
 *
 * The action always targets the currently bound domain — it is never picked in
 * the form, so the domain only enters the draft on submit.
 *
 * @param {Object} root0               hook options
 * @param {Object} root0.currentDomain the bound zone domain `{ name }`
 */
export const useManualActionForm = ( { currentDomain } ) => {
	// A refused IP focuses the field.
	const { ref: ipFieldRef, focusInvalid } = useFocusFirstInvalid();
	const [ showModal, setShowModal ] = useState( false );
	const [ manualAction, setManualAction ] = useState( DEFAULT_MANUAL_ACTION );
	const [ ipError, setIpError ] = useState( null );
	const createMutation = useCreateBotDetectionActionMutation();
	const toast = useToast();
	const domainName = currentDomain?.name || '';

	// Clear the field error as soon as the user edits the IP.
	useEffect( () => {
		setIpError( null );
	}, [ manualAction.ip ] );

	const handleCreate = useCallback( () => {
		if ( ! domainName ) {
			return;
		}

		const validationError = validateIpOrCidr( manualAction.ip );
		if ( validationError ) {
			setIpError( validationError );
			focusInvalid();
			return;
		}
		setIpError( null );

		createMutation.mutate(
			{
				ip: manualAction.ip.trim(),
				domain: domainName,
				action: manualAction.action,
				duration: manualAction.duration,
			},
			{
				onSuccess: ( response ) => {
					// A falsy body means the panel rejected the action (bad IP,
					// already actioned…) despite resolving — treat as a field
					// error, said on the IP field (its bubble), no toast.
					if ( ! response ) {
						setIpError(
							__(
								'Could not create the action. Please check the IP address and try again.'
							)
						);
						focusInvalid();
						return;
					}
					toast.success( __( 'Manual action applied' ) );
					setShowModal( false );
					setManualAction( DEFAULT_MANUAL_ACTION );
				},
				// A thrown error is likewise treated as a field problem — said on
				// the input (the create mutation opts out of the global toast).
				onError: () => {
					setIpError(
						__(
							'Could not create the action. Please check the IP address and try again.'
						)
					);
					focusInvalid();
				},
			}
		);
	}, [ manualAction, domainName, createMutation, toast, focusInvalid ] );

	return {
		ipFieldRef,
		showModal,
		setShowModal,
		manualAction,
		setManualAction,
		ipError,
		isSubmitting: createMutation.isPending,
		canSubmit:
			!! manualAction.ip && !! domainName && ! createMutation.isPending,
		handleCreate,
	};
};
