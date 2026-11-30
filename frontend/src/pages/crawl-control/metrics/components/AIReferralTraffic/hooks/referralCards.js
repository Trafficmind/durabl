import { __ } from 'lib/i18n';
import { formatNumberShort } from 'lib/utils';
import { getOperatorIconUrl } from 'lib/operatorIcons';

// As many operator cards as the report returns at most
// (`TrafficReferralQueries::traffic()` keeps the top five operators).
export const REFERRAL_CARD_LIMIT = 5;

const isLabel = ( value ) => typeof value === 'string' && '' !== value;

// getOperatorIconUrl falls back to the globe icon for a label that isn't a
// known operator, so this works for both tabs. The URL is returned; the
// component renders the <img>.
const operatorCard = ( label, series = [] ) => ( {
	key: label,
	title: label,
	iconUrl: getOperatorIconUrl( label ),
	items: [ ...series ]
		.sort( ( a, b ) => b.total - a.total )
		.map( ( seriesItem ) => ( {
			key: seriesItem.label,
			label: seriesItem.label || __( 'Unknown' ),
			value: seriesItem.total,
			valueText: formatNumberShort( seriesItem.total ),
		} ) ),
} );

/**
 * The AI referral traffic cards: one per operator in either view, listing its
 * top source hosts or destination paths as a ranked bar list.
 *
 * A period without referrals still shows its operators, each card with an
 * empty list: the operators the report named without a series, else the
 * companies the crawler summary names (`operators`), the first
 * `REFERRAL_CARD_LIMIT` of them. The local report names no operator at zero
 * traffic, so the summary is what keeps the cards on screen.
 *
 * @param {*}     items       The report's `data`: `{ label, total, series }[]`.
 * @param {Array} [operators] Company names to fall back to, in display order.
 * @return {Array} `{ key, title, iconUrl, items }` cards.
 */
export const referralCards = ( items, operators = [] ) => {
	const rows = Array.isArray( items ) ? items : [];
	const measured = rows.filter(
		( item ) => isLabel( item?.label ) && ( item.series ?? [] ).length > 0
	);
	if ( measured.length > 0 ) {
		return [ ...measured ]
			.sort( ( a, b ) => b.total - a.total )
			.map( ( item ) => operatorCard( item.label, item.series ) );
	}

	const labels = [
		...rows.map( ( item ) => item?.label ),
		...( Array.isArray( operators ) ? operators : [] ),
	].filter( isLabel );

	return [ ...new Set( labels ) ]
		.slice( 0, REFERRAL_CARD_LIMIT )
		.map( ( label ) => operatorCard( label ) );
};
