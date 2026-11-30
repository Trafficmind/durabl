// eslint-disable-next-line import/no-extraneous-dependencies -- react-simple-maps' own d3-geo, bundled with it.
import { geoProjection } from 'd3-geo';

/**
 * Miller cylindrical projection, which d3-geo does not ship (it lives in
 * d3-geo-projection, not a dependency of this app). Its world, without
 * Antarctica, is about 2:1 — the country map's design — where the
 * equirectangular one is 2.5:1 and needs a much wider box to be shown whole.
 *
 * @param {number} lambda longitude, radians
 * @param {number} phi    latitude, radians
 * @return {number[]} planar `[ x, y ]`
 */
const millerRaw = ( lambda, phi ) => [
	lambda,
	1.25 * Math.log( Math.tan( Math.PI / 4 + 0.4 * phi ) ),
];

millerRaw.invert = ( x, y ) => [
	x,
	2.5 * Math.atan( Math.exp( 0.8 * y ) ) - 0.625 * Math.PI,
];

/**
 * A new, unconfigured Miller projection — a factory, as d3-geo's own
 * `geoEquirectangular()` is, for MapChart's `projection` prop.
 *
 * @return {Function} d3-geo projection
 */
export const geoMiller = () => geoProjection( millerRaw );
