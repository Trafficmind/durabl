/**
 * `react-is` as recharts reads it (`RECHARTS_REACT_IS` in webpack.config.js):
 * `isFragment()` alone, the one function recharts imports, used to flatten a
 * `<Fragment>` among a chart's children.
 *
 * The page builds run on core's React, 18 today and 19 once core moves on, and
 * the element symbol differs between them (`react.element`, then
 * `react.transitional.element`). Every `react-is` release knows only its own
 * major's, so a bundled copy would stop seeing fragments on the other one and a
 * series wrapped in one would drop out of its chart. This accepts both.
 * Everything else that imports `react-is` (prop-types, emotion's statics hoisting)
 * keeps the real package.
 */
const ELEMENT_TYPES = [
	Symbol.for( 'react.element' ),
	Symbol.for( 'react.transitional.element' ),
];
const FRAGMENT_TYPE = Symbol.for( 'react.fragment' );

/**
 * @param {*} value
 * @return {boolean} Whether `value` is a `<Fragment>` element of React 18 or 19.
 */
export function isFragment( value ) {
	return (
		null !== value &&
		'object' === typeof value &&
		ELEMENT_TYPES.includes( value.$$typeof ) &&
		FRAGMENT_TYPE === value.type
	);
}
