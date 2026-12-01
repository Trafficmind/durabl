/**
 * `react/jsx-runtime` for the page builds, over core's `React.createElement`.
 *
 * webpack resolves every `react/jsx-runtime` import here (`REACT_JSX_RUNTIME` in
 * webpack.config.js): our own JSX and the compiled packages that import it
 * (`@emotion/react`). WordPress registers React 18 from 6.2 but its
 * `react-jsx-runtime` only from 6.6, and React's own runtime may not be bundled:
 * Plugin Check fails a file carrying a copy, and a copy reads the internals of
 * the React major it was built for, so it would throw once core moves on.
 * `createElement` is public API on every major, so these elements are core's own.
 *
 * The automatic transform passes `key` apart and `children` inside the props.
 * `jsx` hands both to `createElement` in its config; `jsxs` (children the
 * compiler saw as a static list) passes them as arguments, as the classic
 * transform did, since React checks the keys of a children array in the config
 * but not of positional children.
 *
 * Jest resolves React's own runtime (the alias is webpack's); `test/jsxRuntime`
 * imports this file by path and compares the two.
 */
import { createElement, Fragment } from 'react';

export { Fragment };

/**
 * @param {*}      type
 * @param {Object} props
 * @param {*}      [key]
 * @return {*} A React element.
 */
export function jsx( type, props, key ) {
	return createElement(
		type,
		undefined === key ? props : Object.assign( {}, props, { key } )
	);
}

/**
 * @param {*}      type
 * @param {Object} props
 * @param {*}      [key]
 * @return {*} A React element.
 */
export function jsxs( type, props, key ) {
	const { children, ...rest } = props;
	if ( undefined !== key ) {
		rest.key = key;
	}

	return Array.isArray( children )
		? createElement( type, rest, ...children )
		: createElement( type, rest, children );
}

export const jsxDEV = jsx;
