import { useState } from '@wordpress/element';

/**
 * A sign-in method's switch: turning it off for every user asks first, turning
 * it on does not. Either way only the draft changes; Save changes stores it.
 *
 * @param {boolean}  enabled    the switch as drafted
 * @param {Function} setEnabled `( enabled ) => void`, the draft's setter
 * @return {{toggle: Function, offConfirm: {open: boolean, confirm: Function, cancel: Function}}} the switch's click handler and the dialog's state
 */
export const useSwitchOffConfirm = ( enabled, setEnabled ) => {
	const [ open, setOpen ] = useState( false );

	return {
		toggle: () => ( enabled ? setOpen( true ) : setEnabled( true ) ),
		offConfirm: {
			open,
			confirm: () => {
				setEnabled( false );
				setOpen( false );
			},
			cancel: () => setOpen( false ),
		},
	};
};
