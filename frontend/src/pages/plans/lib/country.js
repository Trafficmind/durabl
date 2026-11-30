/** The checkout's country until the buyer or the account names another. */
export const DEFAULT_COUNTRY = 'CH';

/**
 * Codes the country list knows that the panel does not bill: placeholders,
 * territories with no billing country of their own and sanctioned countries.
 * The panel refuses them for the catalog and the account, so the checkout does
 * not offer them.
 */
export const UNBILLED_COUNTRIES = new Set( [
	'XX',
	'EU',
	'AQ',
	'AX',
	'BQ',
	'BV',
	'BY',
	'CC',
	'CP',
	'CU',
	'CX',
	'DG',
	'GG',
	'GS',
	'HM',
	'IC',
	'IM',
	'IR',
	'JE',
	'KP',
	'PC',
	'PN',
	'RU',
	'SJ',
	'SY',
	'TF',
	'UM',
	'UN',
	'VI',
] );
