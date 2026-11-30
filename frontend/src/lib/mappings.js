import { __ } from 'lib/i18n';
import { humanizeKey, ownLabel } from './humanizeKey';
import {
	ACTION_LABELS_BY_SYSTEM_TYPE,
	PLATFORM_LABELS_BY_SYSTEM_TYPE,
	SERVICE_LABELS_BY_SYSTEM_TYPE,
} from './securityEventLabels';
import { STATUS_CODE_LABELS, getReasonPhrase } from './httpStatus';

/*
 * The client, request type and cache vocabularies of the edge's request log
 * (`nginx_logs`):
 * the one place each value is named (TM-3406), with a resolver per vocabulary
 * that a chart or a breakdown of that dimension calls. A value no map names yet
 * is shown in its readable form (`humanizeKey`), an empty one as "Unknown".
 */

// An empty value, and the edge's `unknown` (and `others`) for a client it
// did not recognise: the reader cannot tell the two apart, so both read the same.
const UNKNOWN = __( 'Unknown' );

// `source_device_type`.
export const DEVICE_TYPE_LABELS = {
	desktop: __( 'Desktop' ),
	computer: __( 'Desktop' ),
	mobile: __( 'Mobile' ),
	phone: __( 'Mobile' ),
	tablet: __( 'Tablet' ),
	tv: __( 'TV' ),
	bot: __( 'Bot' ),
	console: __( 'Console' ),
	wearable: __( 'Wearable' ),
	unknown: UNKNOWN,
	others: UNKNOWN,
};

// `source_operating_system`.
export const OPERATING_SYSTEM_LABELS = {
	windows: __( 'Windows' ),
	linux: __( 'Linux' ),
	ios: __( 'iOS' ),
	iOS: __( 'iOS' ),
	android: __( 'Android' ),
	macos: __( 'macOS' ),
	mac: __( 'macOS' ),
	macosx: __( 'macOS' ),
	macOSX: __( 'macOS' ),
	chromeos: __( 'ChromeOS' ),
	windowsphone: __( 'Windows Phone' ),
	kindle: __( 'Kindle' ),
	webos: __( 'webOS' ),
	playstation: __( 'PlayStation' ),
	xbox: __( 'Xbox' ),
	tv: __( 'TV' ),
	x: __( 'X11' ),
	unknown: UNKNOWN,
};

// `source_browser`.
export const BROWSER_LABELS = {
	chrome: __( 'Chrome' ),
	safari: __( 'Safari' ),
	firefox: __( 'Firefox' ),
	opera: __( 'Opera' ),
	edge: __( 'Edge' ),
	'in-app': __( 'In-App Browser' ),
	ie: __( 'Internet Explorer' ),
	ucbrowser: __( 'UC Browser' ),
	yandex: __( 'Yandex Browser' ),
	samsung: __( 'Samsung Internet' ),
	coccoc: __( 'Cốc Cốc' ),
	qq: __( 'QQ Browser' ),
	maxthon: __( 'Maxthon' ),
	sogouexplorer: __( 'Sogou Explorer' ),
	silk: __( 'Amazon Silk' ),
	blackberry: __( 'BlackBerry' ),
	nokia: __( 'Nokia Browser' ),
	netfront: __( 'NetFront' ),
	spotify: __( 'Spotify' ),
	nintendo: __( 'Nintendo Browser' ),
	bot: __( 'Bot' ),
	unknown: UNKNOWN,
};

// The crawlers the browser dimension names on its own.
export const CRAWLER_LABELS = {
	googlebot: __( 'Googlebot' ),
	bingbot: __( 'Bingbot' ),
	applebot: __( 'Applebot' ),
	baidubot: __( 'Baiduspider' ),
	duckduckgobot: __( 'DuckDuckBot' ),
	facebookbot: __( 'Facebook Crawler' ),
	linkedinbot: __( 'LinkedInBot' ),
	msnbot: __( 'MSNBot' ),
	pingdombot: __( 'Pingdom Bot' ),
	twitterbot: __( 'Twitterbot' ),
	yandexbot: __( 'YandexBot' ),
	coccocbot: __( 'Cốc Cốc Bot' ),
	yahoobot: __( 'Yahoo! Slurp' ),
};

// Cache status: the edge's cache result. `proxy` is a request the origin
// served, so as a cache status it is dynamic content.
export const CACHE_STATUS_LABELS = {
	proxy: __( 'Dynamic' ),
	dynamic: __( 'Dynamic' ),
	cache_hit: __( 'Hit' ),
	hit: __( 'Hit' ),
	cache_miss: __( 'Miss' ),
	miss: __( 'Miss' ),
	cache_expired: __( 'Expired' ),
	expired: __( 'Expired' ),
	stale: __( 'Stale' ),
	revalidated: __( 'Revalidated' ),
	updating: __( 'Updating' ),
	bypass: __( 'Bypass' ),
	none: __( 'None' ),
};

// `request_type`: the kind of resource a request asked for, and `any` for a
// rule condition that matches every type. Not spread into the flat `dataMaps`
// below: Caching's charts draw the short content type names (`css`, `js`,
// `img`) as keys of their own, and the flat map would relabel them.
export const REQUEST_TYPE_LABELS = {
	any: __( 'Any' ),
	fetch: __( 'Fetch/XHR' ),
	img: __( 'Image' ),
	doc: __( 'Document' ),
	css: __( 'CSS' ),
	js: __( 'JavaScript' ),
	font: __( 'Font' ),
	media: __( 'Media' ),
	ws: __( 'WebSocket' ),
};

/**
 * A resolver over one vocabulary: the label of a value, matched as it is and
 * then in lower case; its readable form when no map names it; "Unknown" when
 * it is empty.
 *
 * @param {...Object} maps the vocabulary's maps, in lookup order
 * @return {function(*): string} the resolver
 */
const labelOf =
	( ...maps ) =>
	( raw ) => {
		const key = String( raw ?? '' ).trim();
		if ( ! key ) {
			return UNKNOWN;
		}
		for ( const map of maps ) {
			const label =
				ownLabel( map, key ) ?? ownLabel( map, key.toLowerCase() );
			if ( undefined !== label ) {
				return label;
			}
		}
		return humanizeKey( key );
	};

// The one key an unknown client is grouped under (`clientKeyOf()`).
export const UNKNOWN_CLIENT_KEY = 'unknown';

const UNKNOWN_CLIENT_TOKENS = [ '', UNKNOWN_CLIENT_KEY, 'others' ];

/**
 * The key a value of a client dimension is grouped under: the device type
 * (`source_device_type`), the operating system (`source_operating_system`) or
 * the browser (`source_browser`). Every chart, breakdown, legend, list or table
 * that groups by one of them groups by this key, so the unknown client is one
 * entry (its totals and per-period values summed, one colour, one legend
 * entry), never two entries with the same label. The model:
 *
 * - an empty, missing (`null`, `undefined`) or whitespace-only value, and
 *   `unknown` or `others` in any letter case and with any surrounding
 *   whitespace: `UNKNOWN_CLIENT_KEY`, which the dimension's resolver labels
 *   "Unknown";
 * - any other value: as it arrives, as a string.
 *
 * Other dimensions (countries, hosts, status codes, crawlers) keep their own
 * keys.
 *
 * @param {*} value the dimension's value
 * @return {string} the grouping key
 */
export const clientKeyOf = ( value ) => {
	const key = String( value ?? '' );
	return UNKNOWN_CLIENT_TOKENS.includes( key.trim().toLowerCase() )
		? UNKNOWN_CLIENT_KEY
		: key;
};

/**
 * The rows of one client dimension grouped by `clientKeyOf()`: one group per
 * key, in the order its first row arrives, holding every row of that key. The
 * caller sums its own measures over a group's rows.
 *
 * @param {Object[]}            rows    the rows, `[]` when not an array
 * @param {function(Object): *} valueOf the row's dimension value
 * @return {Array<{key: string, rows: Object[]}>} the groups
 */
export const groupClientRows = ( rows, valueOf ) => {
	const groups = new Map();
	( Array.isArray( rows ) ? rows : [] ).forEach( ( row ) => {
		const key = clientKeyOf( valueOf( row ) );
		if ( ! groups.has( key ) ) {
			groups.set( key, { key, rows: [] } );
		}
		groups.get( key ).rows.push( row );
	} );
	return [ ...groups.values() ];
};

// A client dimension's resolver: "Unknown" for every value `clientKeyOf()`
// groups as the unknown client, so a single value and its group read alike.
const clientLabelOf = ( ...maps ) => {
	const label = labelOf( ...maps );
	return ( raw ) =>
		UNKNOWN_CLIENT_KEY === clientKeyOf( raw ) ? UNKNOWN : label( raw );
};

export const deviceTypeLabel = clientLabelOf( DEVICE_TYPE_LABELS );
export const operatingSystemLabel = clientLabelOf( OPERATING_SYSTEM_LABELS );
export const browserLabel = clientLabelOf( BROWSER_LABELS, CRAWLER_LABELS );
export const cacheStatusLabel = labelOf( CACHE_STATUS_LABELS );
export const requestTypeLabel = labelOf( REQUEST_TYPE_LABELS );

// Labels for the keys and values the shared charts draw, by key alone. A value
// is named in its vocabulary (above, `lib/securityEventLabels`,
// `lib/httpStatus`) and spread in here; never re-declare one of them below. A
// key two vocabularies share has the same label in both
// (`test/valueLabels.test.js`), so the flat map cannot pick a wrong one; where
// the context decides (`proxy`: "Dynamic" as a cache status, "Not Mitigated"
// as a mitigation), the screen calls the vocabulary's resolver instead.
const dataMaps = {
	total: __( 'Total' ),

	// === General Request Information ===
	host: __( 'Hosts' ),
	user_agent: __( 'User Agents' ),
	ip: __( 'Source IP Addresses' ),
	uri: __( 'Paths' ),
	request_uri: __( 'Query strings' ),
	query_string: __( 'Query strings' ),
	referer: __( 'Referrers' ),
	country: __( 'Countries' ),
	request_method: __( 'HTTP Methods' ),
	server_protocol: __( 'HTTP versions' ),
	x_requested_with: __( 'X-Requested-With headers' ),

	// === WAF / Security / Rules ===
	system_type: __( 'Mitigation services' ),
	security_actions: __( 'Security actions' ),
	rule: __( 'Firewall rules' ),
	rule_action: __( 'Security events' ),
	custom_rules: __( 'Custom Rules' ),
	...SERVICE_LABELS_BY_SYSTEM_TYPE,
	...PLATFORM_LABELS_BY_SYSTEM_TYPE,
	...ACTION_LABELS_BY_SYSTEM_TYPE,

	// === Rate Limiting ===
	rate_limits: __( 'Rate Limiting Rules' ),

	// === Clients ===
	source_device_type: __( 'Source device types' ),
	source_operating_system: __( 'Source operating systems' ),
	source_browser: __( 'Source browsers' ),
	...DEVICE_TYPE_LABELS,
	...OPERATING_SYSTEM_LABELS,
	...BROWSER_LABELS,
	...CRAWLER_LABELS,

	// === HTTP Status Codes ===
	status: __( 'Edge status codes' ),
	...STATUS_CODE_LABELS,

	// === SSL / Protocol ===
	ssl_protocol: __( 'SSL Protocols' ),

	// === Cache Status ===
	cache_status: __( 'Cache statuses' ),
	cached: __( 'Cached' ),
	uncached: __( 'Uncached' ),
	...CACHE_STATUS_LABELS,

	// === Serving ===
	total_block: __( 'Mitigated by WAF' ),
	total_cache: __( 'Served by Trafficmind' ),
	total_pass: __( 'Served by origin' ),

	// === Miscellaneous ===
	'-': UNKNOWN,

	// === Security Analytics ===
	total_threats: __( 'Total Threats' ),
};
export default dataMaps;

/**
 * The label a generic chart or list gives a key it reads without knowing the
 * dimension. The model it supports:
 *
 * - a key `dataMaps` holds as its own property, matched exactly (surrounding
 *   whitespace aside): the map's label;
 * - a three-digit status code from 100 to 599: `getReasonPhrase()`;
 * - an empty value: "Unknown";
 * - anything else, as it arrives: free text (an operator, a host, a path, an
 *   address, a URL, a DNS value, a label already resolved) is never
 *   relabelled, so a key in another case (`Yandex`, `URI`) or a wire token no
 *   map names is shown unchanged.
 *
 * A chart or list whose keys are the values of one categorical dimension passes
 * that dimension's resolver (`browserLabel()`, `systemTypeLabel()`, … — on a
 * chart through `getTooltipName`), which also gives a value outside its map
 * its readable form; this function never guesses the dimension.
 *
 * @param {*} value the key or value
 * @return {string} the label
 */
export const valueLabel = ( value ) => {
	const key = String( value ?? '' ).trim();
	if ( ! key ) {
		return UNKNOWN;
	}
	const label = ownLabel( dataMaps, key );
	if ( undefined !== label ) {
		return label;
	}
	return /^[1-5]\d\d$/.test( key ) ? getReasonPhrase( key ) : String( value );
};
