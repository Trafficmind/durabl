/**
 * Colour for JS-built styles (chart props, inline SVG attributes, style
 * objects). Every value here is a `var( --tmc-color-… )` reference into
 * `assets/tokens.css`, never a hex — Recharts, react-simple-maps and inline
 * SVG all render to the DOM, where the custom property resolves like it does
 * in a stylesheet. Pick the role by what is being painted, exactly as in CSS.
 */

/**
 * A colour role from `assets/tokens.css`.
 *
 * @param {string} role role name without the prefix, e.g. `text-primary`
 * @return {string} the `var()` reference
 */
export const token = ( role ) => `var( --tmc-color-${ role } )`;

/**
 * A colour at a fraction of its opacity. `color-mix()` takes a `var()` where
 * channel arithmetic on a hex string could not, so a token stays a token.
 *
 * @param {string} color any CSS colour, usually a `token()`
 * @param {number} alpha 0..1
 * @return {string} a CSS colour
 */
export const withAlpha = ( color, alpha ) =>
	`color-mix( in srgb, ${ color } ${
		Math.round( Math.min( Math.max( alpha, 0 ), 1 ) * 1000 ) / 10
	}%, transparent )`;

// Single-series accent for lines, bars and map fills.
export const CHART_ACCENT = token( 'chart-1' );

// Map hover highlight.
export const CHART_HIGHLIGHT = token( 'chart-4' );

// Categorical series colours, in assignment order (`--tmc-color-chart-1..10`).
export const CHART_SERIES = Array.from( { length: 10 }, ( _, i ) =>
	token( `chart-${ i + 1 }` )
);

/**
 * Series colour for a chart that colours by index.
 *
 * @param {number} index series index
 * @return {string} a `var()` reference, cycling through CHART_SERIES
 */
export const getColorByIndex = ( index ) =>
	CHART_SERIES[ index % CHART_SERIES.length ];

/**
 * Element of `arr` for `index`, cycling.
 *
 * @param {Array}  arr   colours
 * @param {number} index position
 * @return {*} the element
 */
export const getColorByIndexFromArr = ( arr, index ) =>
	arr[ index % arr.length ];

// Single-hue steps of the accent for stacked areas of one metric family,
// strongest first.
const ACCENT_SHADES = [ 1, 0.8, 0.64, 0.5, 0.38, 0.28 ].map( ( alpha ) =>
	withAlpha( token( 'chart-1' ), alpha )
);

/**
 * Accent shade for the `index`-th stacked area of one metric family.
 *
 * @param {number} index series index
 * @return {string} a CSS colour
 */
export const getColorShade = ( index ) =>
	ACCENT_SHADES[ index % ACCENT_SHADES.length ];
