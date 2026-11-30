// Relative, not the `lib` alias: Jest (test/providerInitials.test.js) has no alias.
import { token, CHART_SERIES } from '../../../../lib/colors';

// The chart slot painted in the caution yellow, which white text cannot sit on.
const LIGHT_SLOT = 3;

// Providers the mockups give a lettered mark (Figma 9727:112837, 9727:112914),
// keyed by lower-cased name: their initials and the colour role closest to the
// mockup's fill. `dark` marks a fill light enough to need primary text.
const KNOWN = {
	phishtank: { initials: 'PT', color: token( 'bg-provider-phishtank' ) },
	urlhaus: { initials: 'UH', color: token( 'bg-provider-urlhaus' ) },
	surbl: { initials: 'SU', color: token( 'bg-provider-surbl' ) },
	uribl: { initials: 'UR', color: token( 'bg-provider-uribl' ) },
	'norton safe web': {
		initials: 'NS',
		color: token( 'bg-provider-norton' ),
		dark: true,
	},
	'spamhaus zen': { initials: 'SH', color: token( 'bg-critical' ) },
	spamcop: { initials: 'SC', color: token( 'bg-turquoise' ) },
	'uceprotect l2': { initials: 'UC', color: token( 'bg-critical' ) },
	spamrats: { initials: 'SR', color: token( 'bg-success-active' ) },
	mailspike: { initials: 'MS', color: token( 'bg-orange' ) },
	dronebl: { initials: 'DB', color: token( 'bg-inverse' ) },
	invaluement: { initials: 'IV', color: token( 'bg-mint' ) },
};

const hashOf = ( text ) =>
	Array.from( text ).reduce(
		( sum, char ) => ( sum * 31 + char.charCodeAt( 0 ) ) % 9973,
		7
	);

/**
 * The lettered mark of a reputation provider: the mockup's own for a known
 * one, otherwise the first letters of its first two words (or the first two
 * letters of a single word) on a chart colour picked by the name, so the same
 * provider keeps its colour from one scan to the next.
 *
 * @param {string} name Provider name as the gateway reports it.
 * @return {{initials: string, color: string, dark: boolean}} Mark.
 */
export const providerInitials = ( name ) => {
	const key = String( name ?? '' )
		.trim()
		.toLowerCase();
	// Own keys only: a name such as `constructor` must not reach the prototype.
	if ( Object.prototype.hasOwnProperty.call( KNOWN, key ) ) {
		return { dark: false, ...KNOWN[ key ] };
	}
	const words = key.split( /\s+/ ).filter( Boolean );
	const letters =
		words.length > 1
			? words[ 0 ][ 0 ] + words[ 1 ][ 0 ]
			: ( words[ 0 ] ?? '' ).slice( 0, 2 );
	const slot = hashOf( key ) % CHART_SERIES.length;
	return {
		initials: letters.toUpperCase(),
		color: CHART_SERIES[ slot ],
		dark: slot === LIGHT_SLOT,
	};
};
