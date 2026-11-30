import { useEffect, useState } from '@wordpress/element';

// Most callers also disable a switch while its save is in flight; greying it
// for that moment reads as "moved, then turned blue". The grey look follows
// `disabled` at once on first render and on re-enable, but only after this
// delay when a switch becomes disabled later.
export const DISABLED_LOOK_DELAY_MS = 1000;

/**
 * Whether the switch should look disabled (grey) — see the delay above.
 * @param {boolean} disabled  the switch's `disabled` prop
 * @param {boolean} [delayed] hold the grey back when it becomes disabled;
 *                            false for a switch disabled by a choice on the
 *                            screen rather than by a save, which greys at once
 * @return {boolean} paint the disabled look
 */
export const useDisabledLook = ( disabled, delayed = true ) => {
	const [ look, setLook ] = useState( !! disabled );

	useEffect( () => {
		if ( ! disabled ) {
			setLook( false );
			return undefined;
		}
		const timer = setTimeout(
			() => setLook( true ),
			DISABLED_LOOK_DELAY_MS
		);
		return () => clearTimeout( timer );
	}, [ disabled ] );

	return !! disabled && ( look || ! delayed );
};
