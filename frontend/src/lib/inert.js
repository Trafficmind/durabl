/**
 * The `inert` prop, for whichever React core registers.
 *
 * React 18 does not know `inert`: it passes the value through as a string
 * attribute, so an empty string sets it and `true` is refused with a warning.
 * React 19 knows it as a boolean: `true` sets it, and an empty string now reads
 * as false — the attribute is left off and the locked content stays clickable.
 * The pages run on core's React (18 from WordPress 6.2, 19 once core moves on),
 * so the value is picked by the React actually loaded.
 */
import { version } from 'react';

/**
 * @param {boolean} on           Whether the element is inert.
 * @param {string}  reactVersion React's version string.
 * @return {true|string|undefined} The `inert` prop's value.
 */
export const inertFor = ( on, reactVersion ) => {
	if ( ! on ) {
		return undefined;
	}

	return parseInt( reactVersion, 10 ) >= 19 ? true : '';
};

/**
 * @param {boolean} on Whether the element is inert.
 * @return {true|string|undefined} The `inert` prop's value for the loaded React.
 */
export const inert = ( on ) => inertFor( on, version );
