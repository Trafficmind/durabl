import { useEffect, useState } from '@wordpress/element';

/**
 * @param {number} resendAt epoch ms when another code may be sent; 0 for now
 * @param {number} now      epoch ms
 * @return {number} whole seconds left, never negative
 */
export const secondsUntil = ( resendAt, now ) =>
	Math.max( 0, Math.ceil( ( resendAt - now ) / 1000 ) );

/**
 * Counts down to `resendAt`, re-rendering once a second while it runs.
 *
 * @param {number} resendAt epoch ms; 0 when a code may be sent now
 * @return {number} seconds left
 */
export const useResendCountdown = ( resendAt ) => {
	const [ now, setNow ] = useState( () => Date.now() );

	useEffect( () => {
		setNow( Date.now() );
		if ( ! resendAt ) {
			return undefined;
		}

		const timer = window.setInterval( () => {
			const current = Date.now();
			setNow( current );
			if ( current >= resendAt ) {
				window.clearInterval( timer );
			}
		}, 1000 );

		return () => window.clearInterval( timer );
	}, [ resendAt ] );

	return secondsUntil( resendAt, now );
};
