import { http } from './http';

const R = '/ai-bot-detection';

export const getBotDetectionDomain = () =>
	http.get( `${ R }/domain` ).then( ( data ) => ( { data } ) );

export const getAiBotClientSettings = () =>
	http.get( `${ R }/settings` ).then( ( data ) => ( { data } ) );

export const updateAiBotClientSettings = ( {
	mode,
	scoring_rule: scoringRule,
	modules,
} = {} ) =>
	http
		.put( `${ R }/settings`, {
			mode,
			scoring_rule: scoringRule,
			modules,
		} )
		.then( ( data ) => ( { data, status: 200 } ) );

export const getBotBlacklistCategories = ( {
	name,
	type,
	_start,
	_end,
} = {} ) =>
	http.get( `${ R }/blacklist-categories`, {
		name,
		type,
		_start,
		_end,
	} );

export const setBotBlacklistCategoriesStatus = ( {
	category_ids: categoryIds,
	enabled,
} = {} ) =>
	http.put( `${ R }/blacklist-categories/status`, {
		category_ids: categoryIds,
		enabled,
	} );

export const getDomainBotDetectionAnalytics = ( { period } = {} ) =>
	http.get( `${ R }/analytics`, { period } ).then( ( data ) => ( { data } ) );

export const getDomainBotDetectionActions = ( {
	mode,
	domain,
	action_type: actionType,
	status,
	ip,
	date_from: dateFrom,
	date_to: dateTo,
	score_from: scoreFrom,
	score_to: scoreTo,
	_sort,
	_order,
	_start,
	_end,
} = {} ) =>
	http.get( `${ R }/actions`, {
		mode,
		domain,
		action_type: actionType,
		status,
		ip,
		date_from: dateFrom,
		date_to: dateTo,
		score_from: scoreFrom,
		score_to: scoreTo,
		_sort,
		_order,
		_start,
		_end,
	} );

export const createDomainBotDetectionAction = ( {
	domain,
	ip,
	action,
	duration,
} = {} ) =>
	http
		.post( `${ R }/actions`, { ip, action, duration, domain } )
		.then( ( data ) => ( { data } ) );

export const unlockDomainBotDetectionAction = ( { id } = {} ) => {
	if ( id === undefined || id === null || id === '' ) {
		return Promise.reject(
			new Error(
				'unlockDomainBotDetectionAction requires a non-empty id'
			)
		);
	}
	return http
		.put( `${ R }/actions/${ encodeURIComponent( id ) }/unlock` )
		.then( ( data ) => ( { data } ) );
};
