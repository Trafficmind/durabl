/**
 * Caching Overview colour roles (JS side), as `var()` references into
 * `assets/tokens.css` — recharts renders to SVG in the DOM, where the custom
 * properties resolve like they do in a stylesheet.
 *
 * Cache-status colours are keyed by the RAW system-type value that the API
 * returns (named by `cacheStatusLabel` in lib/mappings). The mapping is
 * stable per status (not rank-based), so the donut, the traffic-source bars
 * and every legend agree on which colour means which status. A hit is served
 * from the cache and a miss by the origin, so both take the colours every
 * chart gives cached and origin traffic (`lib/seriesColors`).
 */

import { token } from 'lib/colors';
import { DELIVERY_COLORS } from 'lib/seriesColors';

// Figma colour roles.
export const COLORS = {
	accent: token( 'bg-accent' ), // Background/Accent
	success: token( 'bg-success' ), // Background/Success-primary
	caution: token( 'bg-caution' ), // Background/Caution-primary
	critical: token( 'bg-critical' ), // Background/Critical
	silver: token( 'bg-silver' ), // Background/Silver-primary
};

// Raw system-type → colour.
export const STATUS_COLORS = {
	proxy: COLORS.silver, // Dynamic
	cache_hit: DELIVERY_COLORS.cached, // Hit
	cache_miss: DELIVERY_COLORS.origin, // Miss
	none: COLORS.critical, // None
	cache_expired: COLORS.caution, // Expired
};

// Fixed status order used by the donut and the traffic-source legend, so the
// legend order does not follow the data.
export const STATUS_ORDER = [
	'proxy',
	'cache_hit',
	'cache_miss',
	'none',
	'cache_expired',
];

// Traffic-source legend order (Figma: Hit / Miss / Dynamic / None / Expired).
export const TRAFFIC_STATUS_ORDER = [
	'cache_hit',
	'cache_miss',
	'proxy',
	'none',
	'cache_expired',
];

// Activity Overview "Served by" split.
export const SERVED_BY_COLORS = {
	origin: DELIVERY_COLORS.origin, // Served by origin
	trafficmind: DELIVERY_COLORS.cached, // Served by Trafficmind, from its cache
};

// Chart styling passed to the shared recharts wrappers as props.
export const CHART = {
	gridColor: token( 'border-neutral-low' ),
	axisFontSize: 12, // Table/Cell small
	axisFontSizeMobile: 10, // −2px mobile type scale
};

// Shared axis/grid prop bundle for the overview's recharts charts — spread
// into AreaChartGraphic/ColumnGraphic so the Figma axis styling is declared
// once, the app's axis style (`standardAxes`) with it. `axisFontSize` comes
// from useAxisFontSize() (responsive).
export const chartAxisProps = ( axisFontSize ) => ( {
	XAxisFontSize: axisFontSize,
	YAxisFontSize: axisFontSize,
	standardAxes: true,
	gridColor: CHART.gridColor,
	showXAxisLine: false,
	dxYAxis: -4,
	hideCursor: true,
} );
