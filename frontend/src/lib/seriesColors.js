/**
 * Series colours by meaning. A series that means the same thing on more than
 * one chart (a request outcome, a WAF service, an HTTP status code, cached
 * against origin traffic, a CDN storage operation) takes its colour from here,
 * never from its rank or from its position in an API answer. The colour then
 * stays the same from chart to chart and does not move when the totals change.
 *
 * Imported relatively, not through the `lib` alias, so Jest can load it.
 */
import { CHART_SERIES, token, withAlpha } from './colors';

// What the firewall did with a request.
export const OUTCOME_COLORS = {
	passed: token( 'bg-accent' ),
	challenged: token( 'bg-caution' ),
	blocked: token( 'bg-critical' ),
};

// CDN storage operations.
export const CDN_ACTIVITY_COLORS = {
	uploads: token( 'bg-success' ),
	refreshes: token( 'bg-accent' ),
	deletions: token( 'bg-caution' ),
};

// Where a response came from: the cache on the edge, or the origin server.
// Stylesheets cannot import this map, so the CSS bars that split the same two
// shares use the same two roles: `bg-accent` for cached, `bg-success` for origin.
// The one exception is the Caching overview's Estimated caching potential card,
// which keeps the Figma colours (cached green, origin blue) at the developer's
// request.
export const DELIVERY_COLORS = {
	cached: token( 'bg-accent' ),
	origin: token( 'bg-success' ),
};

// HTTP status classes: success green, redirect blue, client error amber,
// server error red.
export const STATUS_CLASS_COLORS = {
	'1xx': token( 'bg-silver' ),
	'2xx': token( 'bg-success' ),
	'3xx': token( 'bg-accent' ),
	'4xx': token( 'bg-caution' ),
	'5xx': token( 'bg-critical' ),
};

/**
 * The class of an HTTP status code.
 *
 * @param {string|number} code a status code, such as `404` or `'404'`
 * @return {?string} the class key, such as `'4xx'`, or null for anything else
 */
export const statusClassOf = ( code ) => {
	const match = /^([1-5])\d\d$/.exec( String( code ?? '' ).trim() );
	return match ? `${ match[ 1 ] }xx` : null;
};

// Lighter steps of a class's colour, for the second, third and fourth code of
// one class on one chart.
const CLASS_STEPS = [ 1, 0.62, 0.4, 0.24 ];

/**
 * Colours for the status codes one chart draws. Each code takes its class's
 * colour. A second code of the same class takes a lighter step of it, so 301
 * and 302 stay apart on a stacked chart. Codes of one class are stepped in
 * numeric order, not by total, so a code keeps its colour when the totals
 * change.
 *
 * @param {Array<string|number>} labels   the chart's series labels
 * @param {Function}             fallback `( index ) => colour` for a label that
 *                                        is not a status code; `index` is the
 *                                        label's position in `labels`
 * @return {Object<string, string>} label → colour
 */
export const statusCodeColors = ( labels, fallback ) => {
	// One code can arrive as two labels, `200` and `'200'` (a report that
	// gap-fills with numbers), so the steps count codes, not labels.
	const codeOf = ( label ) => String( label ?? '' ).trim();
	const byClass = {};
	labels.forEach( ( label ) => {
		const statusClass = statusClassOf( label );
		if ( statusClass ) {
			( byClass[ statusClass ] ??= new Set() ).add( codeOf( label ) );
		}
	} );
	const codesByClass = Object.fromEntries(
		Object.entries( byClass ).map( ( [ statusClass, codes ] ) => [
			statusClass,
			[ ...codes ].sort( ( a, b ) => Number( a ) - Number( b ) ),
		] )
	);

	const colors = {};
	labels.forEach( ( label, index ) => {
		const statusClass = statusClassOf( label );
		if ( ! statusClass ) {
			colors[ label ] = fallback( index );
			return;
		}
		const base = STATUS_CLASS_COLORS[ statusClass ];
		const position = codesByClass[ statusClass ].indexOf( codeOf( label ) );
		const step = CLASS_STEPS[ position % CLASS_STEPS.length ];
		colors[ label ] = 1 === step ? base : withAlpha( base, step );
	} );
	return colors;
};

// Every WAF service key the Security Events and WAF Events pages name, in the
// order they claim a chart colour. A key's preferred colour is the chart slot
// of its position here, so the first ten each own one of the ten slots. The
// first ten are the layers a site meets most; Managed Challenge sits on the
// amber slot, the challenge colour of `OUTCOME_COLORS`.
export const WAF_SERVICES = [
	'block_by_ip',
	'rate_limit',
	'coraza_waf',
	'challenge',
	'block_by_country',
	'block_by_custom_rule',
	'block_by_rate_limit',
	'block_by_login_limit',
	'block_by_missing_headers',
	'block_by_ai_crawler',
	'challenge_by_ip',
	'challenge_by_country',
	'challenge_by_custom_rule',
	'challenge_by_rate_limit',
	'block_by_subnet',
	'challenge_by_subnet',
	'challenge_by_domain',
	'block_by_bot_detection',
	'challenge_by_bot_detection',
	'rate_limit_by_bot_detection',
	'block_by_ai_bot',
	'block_by_ai_crawl_control',
	'block_by_coraza_waf_bot',
	'block_by_recaptcha',
	'jwt_gateway',
	'block_by_global_ban',
	'block_by_waf_autoban',
	'block_by_waf_body_policy',
	'challenge_by_coraza_waf_bot',
	'challenge_by_browser_integrity',
];

// A stable slot for a service key this list does not know.
const hashOf = ( text ) =>
	Array.from( text ).reduce(
		( sum, char ) => ( sum * 31 + char.charCodeAt( 0 ) ) % 9973,
		7
	);

/**
 * Colours for the WAF services one chart draws. Each service takes the slot of
 * its position in `WAF_SERVICES`. When two services on the chart want the same
 * slot, the one later in that list takes the next free slot. Services are
 * settled in that list's order, never by total, so the first ten always keep
 * their own colour, and no two services share a colour while the chart has ten
 * or fewer. An unknown key comes after the known ones, in alphabetical order,
 * and prefers a slot derived from its name.
 *
 * @param {string[]} keys the chart's service keys, in any order
 * @return {Object<string, string>} key → colour
 */
export const wafServiceColors = ( keys ) => {
	const slots = CHART_SERIES.length;
	const positionOf = ( key ) => {
		const index = WAF_SERVICES.indexOf( key );
		return -1 === index ? WAF_SERVICES.length : index;
	};
	const ordered = [ ...new Set( keys ) ].sort(
		( a, b ) =>
			positionOf( a ) - positionOf( b ) || String( a ).localeCompare( b )
	);

	const taken = new Set();
	const colors = {};
	ordered.forEach( ( key ) => {
		const position = positionOf( key );
		const preferred =
			position < WAF_SERVICES.length
				? position % slots
				: hashOf( String( key ) ) % slots;
		let slot = preferred;
		for ( let step = 1; taken.has( slot ) && step < slots; step++ ) {
			slot = ( preferred + step ) % slots;
		}
		taken.add( slot );
		colors[ key ] = CHART_SERIES[ slot ];
	} );
	return colors;
};
