export { TREND_DIRECTION } from 'constants/trends';

// A country's requests over every action. `total` is the fallback for a panel
// that predates the per-action counts: there it carried the blocked count.
export const countryRequestTotal = ( item ) =>
	( item.blocked ?? item.total ?? 0 ) +
	( item.challenged ?? 0 ) +
	( item.rate_limited ?? 0 ) +
	( item.logged ?? 0 );
