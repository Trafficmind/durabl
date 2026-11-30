import { useEffect, useRef, useState } from '@wordpress/element';

// Decelerating ease — fast out of the gate, gentle landing on the target. Reads
// well for gauges sweeping into place and for numbers counting up.
const easeOutCubic = ( t ) => 1 - Math.pow( 1 - t, 3 );

const prefersReducedMotion = () =>
	typeof window !== 'undefined' &&
	typeof window.matchMedia === 'function' &&
	window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

/**
 * Eases a number from its current value to `target` with requestAnimationFrame,
 * so gauges and counters sweep smoothly on first paint (from 0) and tween
 * between values on update instead of snapping. Honors
 * `prefers-reduced-motion` by jumping straight to the target.
 *
 * @param {number} target             the value to animate toward.
 * @param {Object} [options]
 * @param {number} [options.duration] tween length in ms (default 800).
 * @return {number} the current animated value (re-renders each frame).
 */
export const useAnimatedNumber = ( target, { duration = 800 } = {} ) => {
	const [ value, setValue ] = useState( () =>
		prefersReducedMotion() ? target : 0
	);

	// Latest rendered value, read at the start of a new tween so an update
	// mid-animation eases from where it currently is (no jump-back to 0).
	const valueRef = useRef( value );
	valueRef.current = value;

	useEffect( () => {
		if ( prefersReducedMotion() ) {
			setValue( target );
			return undefined;
		}

		const from = valueRef.current;
		if ( from === target ) {
			return undefined;
		}

		let frame = 0;
		let start = 0;
		const step = ( now ) => {
			if ( ! start ) {
				start = now;
			}
			const t = Math.min( 1, ( now - start ) / duration );
			setValue( from + ( target - from ) * easeOutCubic( t ) );
			if ( t < 1 ) {
				frame = requestAnimationFrame( step );
			}
		};
		frame = requestAnimationFrame( step );
		return () => cancelAnimationFrame( frame );
	}, [ target, duration ] );

	return value;
};
